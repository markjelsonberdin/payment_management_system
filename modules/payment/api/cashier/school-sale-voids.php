<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../database/db_connect.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesCatalogMutationInfrastructure.php';
require_once __DIR__ . '/../../includes/CashierSaleVoidService.php';
require_once __DIR__ . '/../../includes/PaymentNotificationService.php';

function cashierVoidRespond(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function cashierVoidInput(): array
{
    $raw = (string) file_get_contents('php://input');
    if ($raw === '') return $_POST;
    $value = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($value)) throw new InvalidArgumentException('Request must be an object.');
    return $value;
}

try {
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        cashierVoidRespond(['ok' => false, 'error' => 'METHOD_NOT_ALLOWED', 'message' => 'Use POST.'], 405);
    }
    $input = cashierVoidInput();
    $csrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $input['csrf_token'] ?? '');
    if (!verifyCsrfToken($csrf)) {
        cashierVoidRespond(['ok' => false, 'error' => 'CSRF_INVALID', 'message' => 'Your security token is invalid or expired.'], 403);
    }
    if (!CashierSaleVoidService::enabled()) {
        cashierVoidRespond(['ok' => false, 'error' => 'SCHOOL_SALE_VOID_DISABLED', 'message' => 'School Sale void requests are disabled until the C4 schema preflight and owner deployment gate are complete.'], 503);
    }

    $actor = (int) (getCurrentUserId() ?? 0);
    $action = (string) ($input['action'] ?? '');
    $corePdo = db();
    $coreWriter = $corePdo instanceof PDO ? new StructuredActivityAuditWriter($corePdo) : null;
    $outbox = new PaymentAuditOutboxService($pdo, $coreWriter);
    $service = new CashierSaleVoidService($pdo, $outbox);
    $actorContext = [
        'user_id' => $actor,
        'user_name' => getCurrentUserName(),
        'role_key' => getCurrentUserRoleKey(),
        'ip_address' => function_exists('smsClientIp') ? smsClientIp() : ($_SERVER['REMOTE_ADDR'] ?? null),
        'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
    ];

    $permission = match ($action) {
        'available_lines', 'my_requests', 'request' => 'cashier.void.request',
        'execute' => 'cashier.void.execute',
        'manager_queue', 'recent_decisions', 'approve', 'reject' => 'cashier.void.approve',
        default => '',
    };
    if ($permission === '') cashierVoidRespond(['ok' => false, 'error' => 'UNKNOWN_ACTION', 'message' => 'Unknown School Sale void action.'], 404);
    if (!paymentEffectivePermission(getCurrentUserRoleKey(), $permission)) {
        cashierVoidRespond(['ok' => false, 'error' => 'VOID_PERMISSION_DENIED', 'message' => 'Your Payment role does not have authority for this void action.'], 403);
    }

    $data = match ($action) {
        'available_lines' => ['lines' => $service->availableLines($actor)],
        'my_requests' => ['requests' => $service->requests($actor, false, (string) ($input['status'] ?? ''))],
        'manager_queue' => ['requests' => $service->requests($actor, true, (string) ($input['status'] ?? 'Pending'))],
        'recent_decisions' => ['decisions' => $service->listRecentDecisions((int) ($input['limit'] ?? 20))],
        'request' => $service->request((int) ($input['cash_sale_line_id'] ?? 0), $actor, (string) ($input['reason'] ?? ''), $actorContext),
        'approve' => $service->decide((int) ($input['request_id'] ?? 0), $actor, true, (string) ($input['decision_note'] ?? ''), $actorContext),
        'reject' => $service->decide((int) ($input['request_id'] ?? 0), $actor, false, (string) ($input['decision_note'] ?? ''), $actorContext),
        'execute' => $service->execute((int) ($input['request_id'] ?? 0), $actor, $actorContext),
    };

    if (in_array($action, ['request', 'approve', 'reject'], true)) {
        try {
            $notifier = new PaymentNotificationService($pdo);
            $voidId = (int) ($data['request_id'] ?? $input['request_id'] ?? 0);
            if ($action === 'request' && $voidId > 0) {
                $itemName = trim((string) ($data['item_name_snapshot'] ?? 'School Sale Item'));
                $refundTotal = (string) ($data['refund_total'] ?? '0.00');
                $receiptNo = trim((string) ($data['receipt_number'] ?? ''));
                $reasonText = trim((string) ($data['reason'] ?? $input['reason'] ?? ''));
                $body = sprintf(
                    'Cashier requested full-line void #%d for %s (PHP %s%s).%s',
                    $voidId,
                    $itemName !== '' ? $itemName : 'School Sale Item',
                    $refundTotal,
                    $receiptNo !== '' ? ', OR ' . $receiptNo : '',
                    $reasonText !== '' ? ' Reason: ' . $reasonText : ''
                );
                $notifier->notifyAccountingManagers(
                    "mgr-void-submit:{$voidId}",
                    "Cashier Void Request #{$voidId}",
                    $body,
                    '/modules/payment/pages/accounting_manager/dashboard.php#managerTaskReminders',
                    $corePdo instanceof PDO ? $corePdo : null
                );
            } elseif (in_array($action, ['approve', 'reject'], true) && $voidId > 0) {
                $cashierId = (int) ($data['requesting_cashier_user_id'] ?? 0);
                if ($cashierId <= 0) {
                    $qCashier = $pdo->prepare('SELECT requesting_cashier_user_id FROM cashier_sale_void_requests WHERE request_id = ? LIMIT 1');
                    $qCashier->execute([$voidId]);
                    $cashierId = (int) $qCashier->fetchColumn();
                }
                if ($cashierId > 0) {
                    $decisionLabel = $action === 'approve' ? 'Approved' : 'Rejected';
                    $note = trim((string) ($data['decision_note'] ?? $input['decision_note'] ?? ''));
                    if ($note === '') {
                        $note = $action === 'approve'
                            ? "Accounting Manager approved Void Request #{$voidId}. You may now execute the refund."
                            : "Accounting Manager rejected Void Request #{$voidId}.";
                    }
                    $notifier->notifyStaffWorkflowDecision(
                        $cashierId,
                        "cashier-void-decision:{$voidId}:{$action}",
                        "Void Request #{$voidId} {$decisionLabel}",
                        $note,
                        '/modules/payment/pages/cashier/school-sale-void-requests.php'
                    );
                }
            }
        } catch (Throwable $notifyErr) {
            error_log('Cashier School Sale void notification failed: ' . $notifyErr->getMessage());
        }
    }

    cashierVoidRespond(['ok' => true, 'data' => $data]);
} catch (CashierSaleVoidException $e) {
    cashierVoidRespond(['ok' => false, 'error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
} catch (JsonException|InvalidArgumentException $e) {
    cashierVoidRespond(['ok' => false, 'error' => 'REQUEST_INVALID', 'message' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log('Cashier School Sale void API: ' . $e->getMessage());
    cashierVoidRespond(['ok' => false, 'error' => 'VOID_SERVICE_UNAVAILABLE', 'message' => 'The School Sale void service is temporarily unavailable.'], 500);
}
