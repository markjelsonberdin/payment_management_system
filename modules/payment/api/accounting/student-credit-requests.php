<?php
declare(strict_types=1);

/**
 * Cross-Portal Student Credit Application & Credit Refund API (G-3).
 *
 * Roles & Authority:
 * - Accounting Officer (`billing.correction.request`): submit CREDIT_APPLICATION requests, view credit students/applications.
 * - Cashier (`cashier.void.request` + `cashier.void.execute`): submit CREDIT_REFUND requests, execute Manager-approved cash refunds.
 * - Accounting Manager (`billing.correction.approve` + `cashier.void.approve`): review, approve/reject requests, view recent decisions.
 */

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/audit.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/StudentCreditRequestService.php';
require_once __DIR__ . '/../../includes/PaymentNotificationService.php';
require_once __DIR__ . '/../../includes/PaymentSafeError.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function creditApiJson(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** @param list<array<string,mixed>> $rows */
function creditApiAttachStaffNames(array $rows): array
{
    $ids = [];
    foreach ($rows as $row) {
        foreach (['requested_by', 'reviewed_by', 'executed_by'] as $col) {
            if (!empty($row[$col])) {
                $ids[] = (int) $row[$col];
            }
        }
    }
    $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    $names = [];
    if ($ids !== []) {
        try {
            $core = db();
            if ($core instanceof PDO) {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $st = $core->prepare("SELECT id, full_name FROM users WHERE id IN ({$ph})");
                $st->execute($ids);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
                    $names[(int) $u['id']] = (string) $u['full_name'];
                }
            }
        } catch (Throwable $e) {
            // Non-fatal fallback to Staff #ID
        }
    }
    foreach ($rows as &$row) {
        $row['requested_by_name'] = !empty($row['requested_by']) ? ($names[(int) $row['requested_by']] ?? ('Staff #' . (int) $row['requested_by'])) : null;
        $row['reviewed_by_name'] = !empty($row['reviewed_by']) ? ($names[(int) $row['reviewed_by']] ?? ('Staff #' . (int) $row['reviewed_by'])) : null;
        $row['executed_by_name'] = !empty($row['executed_by']) ? ($names[(int) $row['executed_by']] ?? ('Staff #' . (int) $row['executed_by'])) : null;
    }
    unset($row);
    return $rows;
}

requireAuth();
$userId = (int) getCurrentUserId();
$roleKey = smsNormalizeRoleKey(getCurrentUserRoleKey());
$actorName = trim((string) ($_SESSION['full_name'] ?? ''));

$isOfficer = paymentEffectivePermission($roleKey, 'billing.correction.request');
$isCashier = paymentEffectivePermission($roleKey, 'cashier.void.request')
    && paymentEffectivePermission($roleKey, 'cashier.void.execute');
$isManager = paymentEffectivePermission($roleKey, 'billing.correction.approve')
    && paymentEffectivePermission($roleKey, 'cashier.void.approve');

if (!$isOfficer && !$isCashier && !$isManager) {
    creditApiJson(403, ['ok' => false, 'code' => 'FORBIDDEN', 'error' => 'You do not have permission to access Student Credit workflows.']);
}

$service = new StudentCreditRequestService($pdo);
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    if ($method === 'GET') {
        $action = trim((string) ($_GET['action'] ?? 'list'));
        if ($action === 'search_students') {
            $q = trim((string) ($_GET['q'] ?? ''));
            $students = $service->searchStudentsWithCredit($q, 25);
            creditApiJson(200, [
                'ok' => true,
                'schema_ready' => $service->isSchemaReady(),
                'students' => $students,
            ]);
        }

        if ($action === 'student_summary') {
            $studentId = (int) ($_GET['student_id'] ?? 0);
            $summary = $service->getStudentCreditSummary($studentId);
            creditApiJson(200, [
                'ok' => true,
                'schema_ready' => $service->isSchemaReady(),
                'summary' => $summary,
            ]);
        }

        if ($action === 'recent_decisions') {
            if (!$isManager) {
                creditApiJson(403, ['ok' => false, 'code' => 'FORBIDDEN', 'error' => 'Accounting Manager permission is required to view recent decisions.']);
            }
            $rows = creditApiAttachStaffNames($service->listRecentDecisions(20));
            creditApiJson(200, [
                'ok' => true,
                'schema_ready' => $service->isSchemaReady(),
                'requests' => $rows,
            ]);
        }

        // Default GET: list requests scoped by role
        $status = trim((string) ($_GET['status'] ?? ''));
        $type = trim((string) ($_GET['type'] ?? ''));
        if ($isManager) {
            $rows = $service->listRequests($status !== '' ? $status : null, $type !== '' ? $type : null, null, 60);
        } elseif ($isOfficer) {
            $rows = $service->listRequests($status !== '' ? $status : null, 'CREDIT_APPLICATION', null, 60);
        } else {
            $rows = $service->listRequests($status !== '' ? $status : null, 'CREDIT_REFUND', null, 60);
        }
        $rows = creditApiAttachStaffNames($rows);
        creditApiJson(200, [
            'ok' => true,
            'schema_ready' => $service->isSchemaReady(),
            'pending_count' => $service->pendingCount(),
            'requests' => $rows,
        ]);
    }

    if ($method !== 'POST') {
        creditApiJson(405, ['ok' => false, 'code' => 'METHOD_NOT_ALLOWED', 'error' => 'Method not allowed.']);
    }

    $rawBody = (string) file_get_contents('php://input');
    $input = json_decode($rawBody, true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    $csrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($input['csrf_token'] ?? ''));
    requireCsrf($csrf);
    $action = trim((string) ($input['action'] ?? ''));
    $notifier = new PaymentNotificationService($pdo);

    if ($action === 'submit_application') {
        if (!$isOfficer) {
            creditApiJson(403, ['ok' => false, 'code' => 'FORBIDDEN', 'error' => 'Only Accounting Officers can submit Student Credit application requests.']);
        }
        $idem = trim((string) ($input['idempotency_key'] ?? ''));
        if ($idem === '') {
            $idem = 'credit-app-' . $userId . '-' . bin2hex(random_bytes(8));
        }
        $data = $service->submitApplicationRequest(
            (int) ($input['student_id'] ?? 0),
            (int) ($input['billing_id'] ?? 0),
            (int) ($input['billing_item_id'] ?? 0),
            trim((string) ($input['amount'] ?? '')),
            trim((string) ($input['reference_number'] ?? '')),
            trim((string) ($input['reason'] ?? '')),
            $userId,
            $idem
        );
        $reqId = (int) $data['request_id'];
        logActivity(
            'submit_student_credit_application',
            "Submitted Student Credit Application #{$reqId} for {$data['student_number']} (PHP {$data['amount']}) to {$data['target_fee_name']}",
            'payment',
            $userId
        );
        try {
            $notifier->notifyAccountingManagers(
                "mgr-credit-req:{$reqId}",
                "Student Credit Application #{$reqId} Pending",
                sprintf(
                    '%s requested applying PHP %s Student Credit for %s (%s) toward %s. Ref: %s.',
                    $actorName !== '' ? $actorName : 'Accounting Officer',
                    $data['amount'],
                    $data['full_name'],
                    $data['student_number'],
                    $data['target_fee_name'] ?: 'Fee Item',
                    $data['reference_number']
                ),
                '/modules/payment/pages/accounting_manager/dashboard.php#modalStudentCredits'
            );
        } catch (Throwable $notifyErr) {
            error_log('Student credit manager notify failed: ' . $notifyErr->getMessage());
        }
        creditApiJson(200, ['ok' => true, 'request' => creditApiAttachStaffNames([$data])[0]]);
    }

    if ($action === 'submit_refund') {
        if (!$isCashier) {
            creditApiJson(403, ['ok' => false, 'code' => 'FORBIDDEN', 'error' => 'Only Cashiers can submit Student Credit cash refund requests.']);
        }
        $idem = trim((string) ($input['idempotency_key'] ?? ''));
        if ($idem === '') {
            $idem = 'credit-ref-' . $userId . '-' . bin2hex(random_bytes(8));
        }
        $data = $service->submitRefundRequest(
            (int) ($input['student_id'] ?? 0),
            trim((string) ($input['amount'] ?? '')),
            trim((string) ($input['reference_number'] ?? '')),
            trim((string) ($input['reason'] ?? '')),
            $userId,
            $idem
        );
        $reqId = (int) $data['request_id'];
        logActivity(
            'submit_student_credit_refund',
            "Submitted Student Credit Refund #{$reqId} for {$data['student_number']} (PHP {$data['amount']})",
            'payment',
            $userId
        );
        try {
            $notifier->notifyAccountingManagers(
                "mgr-credit-req:{$reqId}",
                "Student Credit Refund #{$reqId} Pending",
                sprintf(
                    '%s requested PHP %s cash refund from Student Credit for %s (%s). Ref: %s.',
                    $actorName !== '' ? $actorName : 'Cashier',
                    $data['amount'],
                    $data['full_name'],
                    $data['student_number'],
                    $data['reference_number']
                ),
                '/modules/payment/pages/accounting_manager/dashboard.php#modalStudentCredits'
            );
        } catch (Throwable $notifyErr) {
            error_log('Student credit refund manager notify failed: ' . $notifyErr->getMessage());
        }
        creditApiJson(200, ['ok' => true, 'request' => creditApiAttachStaffNames([$data])[0]]);
    }

    if ($action === 'decide') {
        if (!$isManager) {
            creditApiJson(403, ['ok' => false, 'code' => 'FORBIDDEN', 'error' => 'Only Accounting Managers can approve or reject Student Credit requests.']);
        }
        $reqId = (int) ($input['request_id'] ?? 0);
        $decision = trim((string) ($input['decision'] ?? ''));
        $remarks = trim((string) ($input['remarks'] ?? ''));
        $data = $service->decideRequest($reqId, $decision, $remarks, $userId);
        logActivity(
            'decide_student_credit_request',
            "Manager {$decision}d Student Credit {$data['request_type']} #{$reqId} (PHP {$data['amount']}); Remarks: " . substr($remarks, 0, 200),
            'payment',
            $userId
        );
        try {
            $requesterId = (int) $data['requested_by'];
            if ($requesterId > 0) {
                $isApp = ($data['request_type'] === 'CREDIT_APPLICATION');
                $targetUrl = $isApp
                    ? '/modules/payment/pages/accounting/student-billing-invoicing.php?tab=credits'
                    : '/modules/payment/pages/cashier/school-sale-void-requests.php?tab=credit-refunds';
                $label = $isApp ? 'Credit Application' : 'Credit Refund';
                $statusWord = $data['status'] === 'Executed'
                    ? 'Approved & Posted'
                    : ($data['status'] === 'Approved' ? 'Approved (Ready for Payout)' : 'Rejected');
                $notifier->notifyStaffWorkflowDecision(
                    $requesterId,
                    "staff-credit-decision:{$reqId}:{$data['status']}",
                    "{$label} #{$reqId} {$statusWord}",
                    sprintf(
                        'Accounting Manager marked %s #%d for %s (PHP %s) as %s. Remarks: %s',
                        $label,
                        $reqId,
                        $data['full_name'],
                        $data['amount'],
                        $statusWord,
                        $remarks
                    ),
                    $targetUrl
                );
            }
            if ($data['status'] === 'Executed' && $data['request_type'] === 'CREDIT_APPLICATION' && !empty($data['student_id'])) {
                $notifier->notifyStudentCreditUpdate(
                    (int) $data['student_id'],
                    'CREDIT_APPLICATION',
                    (string) $data['amount'],
                    sprintf(
                        'Your Student Credit of %s was applied to %s. Reference: %s.',
                        PaymentMoney::formatPeso((string) $data['amount']),
                        trim((string) ($data['target_fee_name'] ?? '')) ?: 'your billing assessment',
                        (string) ($data['reference_number'] ?? ('Credit #' . $reqId))
                    ),
                    $reqId
                );
            }
        } catch (Throwable $notifyErr) {
            error_log('Student credit decision staff notify failed: ' . $notifyErr->getMessage());
        }
        creditApiJson(200, ['ok' => true, 'request' => creditApiAttachStaffNames([$data])[0]]);
    }

    if ($action === 'execute_refund') {
        if (!$isCashier) {
            creditApiJson(403, ['ok' => false, 'code' => 'FORBIDDEN', 'error' => 'Only Cashiers can execute approved Student Credit cash refunds.']);
        }
        $reqId = (int) ($input['request_id'] ?? 0);
        $execRef = trim((string) ($input['execution_reference'] ?? ''));
        $data = $service->executeApprovedRefund($reqId, $execRef, $userId);
        logActivity(
            'execute_student_credit_refund',
            "Executed approved Student Credit Refund #{$reqId} for {$data['student_number']} (PHP {$data['amount']}); Slip: {$execRef}",
            'payment',
            $userId
        );
        try {
            $approverId = (int) ($data['reviewed_by'] ?? 0);
            if ($approverId > 0) {
                $notifier->notifyStaffWorkflowDecision(
                    $approverId,
                    "mgr-credit-refund-exec:{$reqId}",
                    "Credit Refund #{$reqId} Executed",
                    sprintf(
                        '%s executed approved PHP %s cash refund for %s (%s). Disbursement ref: %s.',
                        $actorName !== '' ? $actorName : 'Cashier',
                        $data['amount'],
                        $data['full_name'],
                        $data['student_number'],
                        $execRef
                    ),
                    '/modules/payment/pages/accounting_manager/dashboard.php#modalStudentCredits'
                );
            }
            if (!empty($data['student_id'])) {
                $notifier->notifyStudentCreditUpdate(
                    (int) $data['student_id'],
                    'CREDIT_REFUND',
                    (string) $data['amount'],
                    sprintf(
                        'Your Student Credit cash refund of %s has been released. Disbursement reference: %s.',
                        PaymentMoney::formatPeso((string) $data['amount']),
                        $execRef !== '' ? $execRef : ('Refund #' . $reqId)
                    ),
                    $reqId
                );
            }
        } catch (Throwable $notifyErr) {
            error_log('Student credit execute notify failed: ' . $notifyErr->getMessage());
        }
        creditApiJson(200, ['ok' => true, 'request' => creditApiAttachStaffNames([$data])[0]]);
    }

    creditApiJson(422, ['ok' => false, 'code' => 'INVALID_ACTION', 'error' => 'Unsupported action.']);
} catch (StudentCreditException $e) {
    creditApiJson($e->httpStatus, ['ok' => false, 'code' => $e->errorCode, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    creditApiJson(500, ['ok' => false, 'code' => 'SERVER_ERROR', 'error' => PaymentSafeError::forUser($e, 'student-credit-requests')]);
}
