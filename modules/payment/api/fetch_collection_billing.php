<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../database/db_connect.php';
require_once __DIR__ . '/../includes/RegistrarStudentClient.php';
require_once __DIR__ . '/../includes/billing/PublishedBillingCategoryMap.php';
require_once __DIR__ . '/../includes/PaymentAllocationService.php';
require_once __DIR__ . '/../includes/StudentBalanceReadModelService.php';
require_once __DIR__ . '/../includes/ledger/PaymentLedgerPosting.php';

header('Content-Type: application/json; charset=utf-8');

if (!isAuthenticated()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'AUTHENTICATION_REQUIRED', 'message' => 'Please log in.']);
    exit;
}

if (!paymentEffectivePermission(getCurrentUserRoleKey(), 'payment.collection')) {
    smsLogAccessDenied('Collection billing lookup');
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'FORBIDDEN', 'message' => 'Unauthorized access.']);
    exit;
}

$student_number = trim((string) ($_GET['student_number'] ?? ''));

if ($student_number === '') {
    echo json_encode(['success' => false, 'message' => 'Empty student number.']);
    exit;
}

$requestedBillingId = null;
if (isset($_GET['billing_id']) && trim((string) $_GET['billing_id']) !== '') {
    $rawBillingId = trim((string) $_GET['billing_id']);
    if (!preg_match('/^[1-9]\d*$/D', $rawBillingId)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Invalid billing_id parameter.']);
        exit;
    }
    $requestedBillingId = (int) $rawBillingId;
}

try {
    // 1. Fetch Student from Registrar API (and sync locally)
    $client = new RegistrarStudentClient($pdo);
    $student = $client->getAndSyncStudent($student_number);

    if (!$student) {
        echo json_encode(['success' => false, 'message' => 'Student not found in Registrar records.']);
        exit;
    }

    $student_id = (int) $student['student_id'];
    smsLogStudentRecordView((string) ($student['student_number'] ?? $student_number), 'Fees and remaining balance');

    // 2. Query ALL billings for this student (OPEN term first, then newest AY / semester / billing_id)
    $hasAcademicTerms = false;
    try {
        $atStmt = $pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'academic_terms' LIMIT 1");
        $hasAcademicTerms = (bool) ($atStmt ? $atStmt->fetchColumn() : false);
    } catch (Throwable) {
        $hasAcademicTerms = false;
    }

    if ($hasAcademicTerms) {
        $stmtAll = $pdo->prepare("
            SELECT
                b.billing_id,
                b.academic_term_id,
                b.billing_type,
                b.academic_year,
                b.semester,
                b.total_amount,
                b.discount_amount,
                b.remaining_balance,
                b.billing_status,
                COALESCE(at.status, 'LEGACY') AS term_status
            FROM billing b
            LEFT JOIN academic_terms at ON at.academic_term_id = b.academic_term_id
            WHERE b.student_id = :sid
            ORDER BY
                CASE WHEN at.status = 'OPEN' THEN 0 ELSE 1 END ASC,
                b.academic_year DESC,
                FIELD(b.semester, 'Summer', '2nd', '1st') ASC,
                b.billing_id DESC
        ");
    } else {
        $stmtAll = $pdo->prepare("
            SELECT
                b.billing_id,
                b.academic_term_id,
                b.billing_type,
                b.academic_year,
                b.semester,
                b.total_amount,
                b.discount_amount,
                b.remaining_balance,
                b.billing_status,
                'LEGACY' AS term_status
            FROM billing b
            WHERE b.student_id = :sid
            ORDER BY
                b.academic_year DESC,
                FIELD(b.semester, 'Summer', '2nd', '1st') ASC,
                b.billing_id DESC
        ");
    }
    $stmtAll->execute([':sid' => $student_id]);
    $allBillings = $stmtAll->fetchAll(PDO::FETCH_ASSOC);

    $readModel = new StudentBalanceReadModelService($pdo);
    $unpaidBillings = [];
    $unpaidMap = [];

    foreach ($allBillings as $row) {
        $bid = (int) $row['billing_id'];
        $summary = null;
        try {
            $summary = $readModel->billingSummary($bid);
        } catch (Throwable) {
            $summary = null;
        }

        $hasAdjOrCredits = $summary !== null && (
            (int) $summary['debit_adjustments_centavos'] > 0
            || (int) $summary['credit_adjustments_centavos'] > 0
            || (int) $summary['credit_applications_centavos'] > 0
            || (int) $summary['allocation_reversals_centavos'] > 0
        );

        $outstandingCentavos = $hasAdjOrCredits
            ? (int) $summary['outstanding_balance_centavos']
            : LedgerMoney::storedToCentavos($row['remaining_balance']);

        if ($outstandingCentavos <= 0) {
            continue;
        }

        $outstandingDecimal = LedgerMoney::fromCentavos($outstandingCentavos);
        $entry = [
            'billing_id' => $bid,
            'academic_year' => (string) ($row['academic_year'] ?? ''),
            'semester' => (string) ($row['semester'] ?? ''),
            'term_status' => (string) ($row['term_status'] ?? 'LEGACY'),
            'billing_type' => (string) ($row['billing_type'] ?? 'Assessment'),
            'outstanding_balance' => $outstandingDecimal,
        ];
        $unpaidBillings[] = $entry;
        $unpaidMap[$bid] = [
            'row' => $row,
            'summary' => $summary,
            'has_adj_or_credits' => $hasAdjOrCredits,
            'outstanding_centavos' => $outstandingCentavos,
            'outstanding_decimal' => $outstandingDecimal,
        ];
    }

    if ($unpaidBillings === []) {
        echo json_encode(['success' => false, 'message' => 'No active billing found for this student. Please create one in Billing & Invoicing.']);
        exit;
    }

    if ($requestedBillingId !== null) {
        if (!isset($unpaidMap[$requestedBillingId])) {
            echo json_encode(['success' => false, 'message' => 'Selected billing record was not found or has no remaining balance for this student.']);
            exit;
        }
        $selectedEntry = $unpaidMap[$requestedBillingId];
    } else {
        $selectedEntry = $unpaidMap[$unpaidBillings[0]['billing_id']];
    }

    $billing = $selectedEntry['row'];
    $summary = $selectedEntry['summary'];
    $hasAdjOrCredits = $selectedEntry['has_adj_or_credits'];
    $authoritativeBalanceCentavos = $selectedEntry['outstanding_centavos'];
    $authoritativeBalanceDecimal = $selectedEntry['outstanding_decimal'];
    $course_str = ($student['course_id'] ?? 'N/A') . ' - ' . ($student['year_level'] ?? 'N/A') . ' Year';

    // Fetch eligible billing items in canonical allocation order (exact regex-tested SQL contract).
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
            bi.amount AS original_amount,
            bi.remaining_amount, 
            bi.source_context, 
            fc.priority_order,
            f.category_id AS raw_fee_category_id,
            bi.fee_group_version_id
        FROM billing_items bi
        JOIN fees f ON bi.fee_id = f.fee_id
        LEFT JOIN fee_categories fc ON f.category_id = fc.category_id
        WHERE bi.billing_id = :billing_id 
          AND {$itemEligibilitySql}
        {$itemOrderSql}
    ");
    $stmtItems->execute([':billing_id' => $billing['billing_id']]);
    $rawItems = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

    $summaryItemsById = [];
    if ($summary !== null && isset($summary['items']) && is_array($summary['items'])) {
        foreach ($summary['items'] as $si) {
            $summaryItemsById[(int) $si['billing_item_id']] = $si;
        }
    }

    $items = [];
    $enrollmentScopeCentavos = 0;
    foreach ($rawItems as $rawItem) {
        $iid = (int) $rawItem['billing_item_id'];
        $si = $summaryItemsById[$iid] ?? null;
        $itemRemainingCentavos = ($hasAdjOrCredits && $si !== null)
            ? (int) $si['outstanding_centavos']
            : LedgerMoney::storedToCentavos($rawItem['remaining_amount']);

        if ($itemRemainingCentavos <= 0) {
            continue;
        }

        $isScheduleItem = $rawItem['fee_group_version_id'] !== null;
        $rawFeeCatId = $rawItem['raw_fee_category_id'] === null ? null : (int) $rawItem['raw_fee_category_id'];
        $excludedFromEnrollment = (bool) $rawItem['is_tuition_group']
            || (!$isScheduleItem && $rawFeeCatId === PaymentAllocationService::TUITION_CATEGORY_ID);
        $inEnrollmentScope = in_array((string) $rawItem['source_context'], ['Enrollment Assessment', 'Enrollment'], true)
            && ($isScheduleItem || ($rawFeeCatId !== null && $rawFeeCatId !== PaymentAllocationService::TUITION_CATEGORY_ID));

        if ($inEnrollmentScope) {
            $enrollmentScopeCentavos += $itemRemainingCentavos;
        }

        $rawItem['remaining_amount'] = LedgerMoney::fromCentavos($itemRemainingCentavos);
        $rawItem['original_amount'] = $si !== null ? (string) $si['original_amount'] : (string) $rawItem['original_amount'];
        $rawItem['debit_adjustments'] = $si !== null ? (string) $si['debit_adjustments'] : '0.00';
        $rawItem['credit_adjustments'] = $si !== null ? (string) $si['credit_adjustments'] : '0.00';
        $rawItem['credit_applications'] = $si !== null ? (string) $si['credit_applications'] : '0.00';
        $rawItem['excluded_from_enrollment_priority'] = $excludedFromEnrollment;
        $rawItem['in_enrollment_priority'] = $inEnrollmentScope;
        $items[] = $rawItem;
    }

    $enrollmentScopeCentavos = min($enrollmentScopeCentavos, $authoritativeBalanceCentavos);
    $enrollmentMinimumCentavos = $enrollmentScopeCentavos > 0
        ? min(PostPaymentCommand::ENROLLMENT_MINIMUM_CENTAVOS, $enrollmentScopeCentavos)
        : 0;

    $breakdownCentavos = 0;
    $groupedBreakdown = [];
    $orderedBreakdown = [];
    $lastGroupKey = null;

    foreach ($items as $item) {
        $remainingCentavos = LedgerMoney::storedToCentavos($item['remaining_amount']);
        $breakdownCentavos += $remainingCentavos;
        $cat = $item['category_name'];
        $categoryId = $item['category_id'] === null ? null : (int) $item['category_id'];
        $groupId = $item['fee_catalog_group_id'] === null ? null : (int) $item['fee_catalog_group_id'];
        $groupKey = $groupId === null ? 'legacy:' . ($categoryId ?? 'none') : 'schedule:' . $groupId;
        if (!isset($groupedBreakdown[$groupKey])) {
            $groupedBreakdown[$groupKey] = [
                'category_id' => $categoryId,
                'fee_catalog_group_id' => $groupId,
                'is_tuition_group' => (bool) $item['is_tuition_group'],
                'category_name' => $cat,
                'category_total_centavos' => 0,
                'fees' => []
            ];
        }
        $fee = [
            'billing_item_id' => $item['billing_item_id'],
            'category_id' => $categoryId,
            'fee_catalog_group_id' => $groupId,
            'is_tuition_group' => (bool) $item['is_tuition_group'],
            'excluded_from_enrollment_priority' => (bool) ($item['excluded_from_enrollment_priority'] ?? $item['is_tuition_group']),
            'in_enrollment_priority' => (bool) ($item['in_enrollment_priority'] ?? false),
            'fee_name' => $item['fee_name'],
            'original_amount' => $item['original_amount'] ?? $item['remaining_amount'],
            'debit_adjustments' => $item['debit_adjustments'] ?? '0.00',
            'credit_adjustments' => $item['credit_adjustments'] ?? '0.00',
            'credit_applications' => $item['credit_applications'] ?? '0.00',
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
    $finishGroup = static function (array $group): array {
        $group['category_total'] = LedgerMoney::fromCentavos($group['category_total_centavos']);
        unset($group['category_total_centavos']);
        return $group;
    };
    $groupedBreakdown = array_map($finishGroup, $groupedBreakdown);
    $orderedBreakdown = array_map($finishGroup, $orderedBreakdown);

    // Consistency Check
    $discountCentavos = LedgerMoney::storedToCentavos($billing['discount_amount'] ?? '0.00');
    $expectedFromItemsCentavos = max(0, $breakdownCentavos - $discountCentavos);
    if ($expectedFromItemsCentavos !== $authoritativeBalanceCentavos && count($items) > 0) {
        $breakdownResponse = [
            'has_error' => true,
            'error_message' => "Internal Consistency Error: Sum of unpaid fees (₱" . LedgerMoney::formatCentavos($expectedFromItemsCentavos) . ") does not match total billing balance (₱" . LedgerMoney::formatCentavos($authoritativeBalanceCentavos) . ").",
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

    $originalGrossDecimal = $summary !== null ? (string) $summary['original_gross'] : LedgerMoney::fromCentavos(LedgerMoney::storedToCentavos($billing['total_amount']));
    $debitAdjDecimal = $summary !== null ? (string) $summary['debit_adjustments'] : '0.00';
    $creditAdjDecimal = $summary !== null ? (string) $summary['credit_adjustments'] : '0.00';
    $creditAppDecimal = $summary !== null ? (string) $summary['credit_applications'] : '0.00';
    $effectiveTotalDecimal = $hasAdjOrCredits && $summary !== null
        ? (string) $summary['effective_total']
        : LedgerMoney::fromCentavos(LedgerMoney::storedToCentavos($billing['total_amount']));
    $netAllocatedDecimal = $summary !== null ? (string) $summary['net_allocated'] : '0.00';

    echo json_encode([
        'success' => true,
        'billing_id' => (int) $billing['billing_id'],
        'student_id' => $student_id,
        'name' => trim((string) ($student['full_name'] ?? 'Unknown Student')),
        'student_number' => (string) $student['student_number'],
        'course_year' => $course_str,
        'billing_type' => (string) $billing['billing_type'],
        'academic_year' => (string) $billing['academic_year'],
        'semester' => (string) $billing['semester'],
        'term_status' => (string) ($billing['term_status'] ?? 'LEGACY'),
        'year_level' => $student['year_level'] ?? null,
        'total_amount' => $effectiveTotalDecimal,
        'balance' => $authoritativeBalanceDecimal,
        'unpaid_billings' => $unpaidBillings,
        'authoritative_summary' => [
            'original_gross' => $originalGrossDecimal,
            'debit_adjustments' => $debitAdjDecimal,
            'credit_adjustments' => $creditAdjDecimal,
            'credit_applications' => $creditAppDecimal,
            'effective_total' => $effectiveTotalDecimal,
            'net_allocated' => $netAllocatedDecimal,
            'outstanding_balance' => $authoritativeBalanceDecimal,
            'has_adjustments_or_credits' => $hasAdjOrCredits,
        ],
        'enrollment_scope_remaining' => LedgerMoney::fromCentavos($enrollmentScopeCentavos),
        'enrollment_minimum' => LedgerMoney::fromCentavos($enrollmentMinimumCentavos),
        'items' => $items,
        'breakdown' => $breakdownResponse,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'INTERNAL_SERVER_ERROR', 'message' => 'An unexpected error occurred.']);
}
