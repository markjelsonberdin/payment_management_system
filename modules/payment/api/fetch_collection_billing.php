<?php
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../database/db_connect.php';
require_once __DIR__ . '/../includes/RegistrarStudentClient.php';
require_once __DIR__ . '/../includes/billing/PublishedBillingCategoryMap.php';
require_once __DIR__ . '/../includes/PaymentAllocationService.php';
require_once __DIR__ . '/../includes/ledger/PaymentLedgerPosting.php';

header('Content-Type: application/json');

if (!isAuthenticated()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'AUTHENTICATION_REQUIRED', 'message' => 'Please log in.']);
    exit;
}

if (!userCanAccessModule('payment.collection')) {
    smsLogAccessDenied('Collection billing lookup');
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'FORBIDDEN', 'message' => 'Unauthorized access.']);
    exit;
}

$student_number = $_GET['student_number'] ?? '';

if(empty($student_number)) {
    echo json_encode(['success' => false, 'message' => 'Empty student number.']);
    exit;
}

try {
    // 1. Fetch Student from Registrar API (and sync locally)
    $client = new RegistrarStudentClient($pdo);
    $student = $client->getAndSyncStudent($student_number);
    
    if (!$student) {
        echo json_encode(['success' => false, 'message' => 'Student not found in Registrar records.']);
        exit;
    }
    
    $student_id = $student['student_id'];
    smsLogStudentRecordView((string) ($student['student_number'] ?? $student_number), 'Fees and remaining balance');

    // 2. Query Payment Database for active billing using the student_id
    $stmt = $pdo->prepare("
        SELECT 
            billing_id, 
            billing_type,
            academic_year,
            semester,
            total_amount,
            remaining_balance
        FROM billing
        WHERE student_id = :sid
        AND billing_status IN ('Unpaid', 'Partial')
        ORDER BY created_at DESC LIMIT 1
    ");
    $stmt->execute([':sid' => $student_id]);
    $billing = $stmt->fetch(PDO::FETCH_ASSOC);

    if($billing) {
        $course_str = ($student['course_id'] ?? 'N/A') . ' - ' . ($student['year_level'] ?? 'N/A') . ' Year';

        // Fetch unpaid billing items for the breakdown
        $categoryIdSql = PublishedBillingCategoryMap::sql();
        $itemOrderSql = PaymentAllocationService::billingItemOrderSql();
        $itemEligibilitySql = PaymentAllocationService::billingItemEligibilitySql();
        $stmtItems = $pdo->prepare("
            SELECT 
                bi.billing_item_id, 
                bi.fee_name,
                {$categoryIdSql} AS category_id,
                CASE WHEN bi.fee_group_version_id IS NOT NULL THEN bi.fee_catalog_group_id_snapshot END AS fee_catalog_group_id,
                CASE WHEN bi.fee_group_version_id IS NOT NULL AND bi.excluded_from_enrollment_priority_snapshot = 1 THEN 1 ELSE 0 END AS is_tuition_group,
                COALESCE(bi.group_name_snapshot, fc.category_name) AS category_name,
                bi.remaining_amount, 
                bi.source_context, 
                fc.priority_order
            FROM billing_items bi
            JOIN fees f ON bi.fee_id = f.fee_id
            LEFT JOIN fee_categories fc ON f.category_id = fc.category_id
            WHERE bi.billing_id = :billing_id 
              AND bi.status != 'Paid'
              AND bi.remaining_amount > 0
              AND {$itemEligibilitySql}
            {$itemOrderSql}
        ");
        $stmtItems->execute([':billing_id' => $billing['billing_id']]);
        $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

        $breakdownCentavos = 0;
        $groupedBreakdown = [];
        $orderedBreakdown = [];
        $lastGroupKey = null;

        foreach ($items as $item) {
            $remainingCentavos = LedgerMoney::storedToCentavos($item['remaining_amount']);
            $breakdownCentavos += $remainingCentavos;
            $cat = $item['category_name'];
            $categoryId = $item['category_id'] === null ? null : (int)$item['category_id'];
            $groupId = $item['fee_catalog_group_id'] === null ? null : (int)$item['fee_catalog_group_id'];
            $groupKey = $groupId === null ? 'legacy:'.($categoryId ?? 'none') : 'schedule:'.$groupId;
            if (!isset($groupedBreakdown[$groupKey])) {
                $groupedBreakdown[$groupKey] = [
                    'category_id' => $categoryId,
                    'fee_catalog_group_id' => $groupId,
                    'is_tuition_group' => (bool)$item['is_tuition_group'],
                    'category_name' => $cat,
                    'category_total_centavos' => 0,
                    'fees' => []
                ];
            }
            $fee = [
                'billing_item_id' => $item['billing_item_id'],
                'category_id' => $categoryId,
                'fee_catalog_group_id' => $groupId,
                'is_tuition_group' => (bool)$item['is_tuition_group'],
                'fee_name' => $item['fee_name'],
                'remaining_amount' => $item['remaining_amount'],
                'source_context' => $item['source_context'],
                'priority_order' => $item['priority_order']
            ];
            $groupedBreakdown[$groupKey]['fees'][] = $fee;
            $groupedBreakdown[$groupKey]['category_total_centavos'] += $remainingCentavos;
            // Contiguous display sections preserve allocation order even when equal legacy priorities interleave.
            if ($lastGroupKey !== $groupKey) {
                $section = $groupedBreakdown[$groupKey];
                $section['fees'] = [];
                $section['category_total_centavos'] = 0;
                $orderedBreakdown[] = $section;
                $lastGroupKey = $groupKey;
            }
            $sectionIndex = count($orderedBreakdown) - 1;
            $orderedBreakdown[$sectionIndex]['fees'][] = $fee;
            $orderedBreakdown[$sectionIndex]['category_total_centavos'] += $remainingCentavos;
        }
        $finishGroup = static function(array $group): array {
            $group['category_total'] = LedgerMoney::fromCentavos($group['category_total_centavos']);
            unset($group['category_total_centavos']);
            return $group;
        };
        $groupedBreakdown = array_map($finishGroup, $groupedBreakdown);
        $orderedBreakdown = array_map($finishGroup, $orderedBreakdown);

        // Consistency Check
        if ($breakdownCentavos !== LedgerMoney::storedToCentavos($billing['remaining_balance']) && count($items) > 0) {
            // Consistency error
            $breakdownResponse = [
                'has_error' => true,
                'error_message' => "Internal Consistency Error: Sum of unpaid fees (₱" . LedgerMoney::formatCentavos($breakdownCentavos) . ") does not match total billing balance (₱" . LedgerMoney::formatCentavos(LedgerMoney::storedToCentavos($billing['remaining_balance'])) . ").",
                'categories' => []
            ];
            error_log("Billing Consistency Error: Student {$student_number}, Billing ID {$billing['billing_id']}");
        } else {
            $breakdownResponse = [
                'has_error' => false,
                'error_message' => null,
                'categories' => array_values($groupedBreakdown),
                'ordered_categories' => $orderedBreakdown
            ];
        }

        echo json_encode([
            'success' => true,
            'billing_id' => $billing['billing_id'],
            'student_id' => $student_id,
            'name' => trim($student['full_name'] ?? 'Unknown Student'),
            'student_number' => $student['student_number'],
            'course_year' => $course_str,
            'billing_type' => $billing['billing_type'],
            'academic_year' => $billing['academic_year'],
            'semester' => $billing['semester'],
            'year_level' => $student['year_level'] ?? null,
            'total_amount' => $billing['total_amount'],
            'balance' => $billing['remaining_balance'],
            'items' => $items,
            'breakdown' => $breakdownResponse
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'No active billing found for this student. Please create one in Billing & Invoicing.']);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'INTERNAL_SERVER_ERROR', 'message' => 'An unexpected error occurred.']);
}
?>
