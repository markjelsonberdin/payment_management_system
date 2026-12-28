<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/BillingCorrectionRequestService.php';
require_once __DIR__ . '/../../includes/PaymentNotificationService.php';

function billingCorrectionRespond(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function billingCorrectionInput(): array
{
    $raw = (string)file_get_contents('php://input');
    if ($raw === '') return $_POST;
    $value = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($value)) throw new InvalidArgumentException('Request must be an object.');
    return $value;
}

try {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        billingCorrectionRespond(['ok' => false, 'error' => 'METHOD_NOT_ALLOWED'], 405);
    }
    $input = billingCorrectionInput();
    $csrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $input['csrf_token'] ?? '');
    if (!verifyCsrfToken($csrf)) {
        billingCorrectionRespond(['ok' => false, 'error' => 'CSRF_INVALID'], 403);
    }

    $service = new BillingCorrectionRequestService($pdo);
    $action = (string)($input['action'] ?? '');
    $actor = (int)(getCurrentUserId() ?? 0);
    $role = getCurrentUserRoleKey();

    if ($action === 'request_amount_change' && !paymentEffectivePermission($role, 'billing.correction.request')) {
        smsLogAccessDenied('OR-03 correction request denied');
        billingCorrectionRespond(['ok' => false, 'error' => 'CORRECTION_REQUEST_FORBIDDEN', 'message' => 'Accounting Officer correction-request authority is required.'], 403);
    }
    if (in_array($action, ['list_pending', 'list_recent_decisions', 'decide', 'post_adjustment'], true)) {
        $perm = $action === 'list_pending' ? 'billing.correction.view' : 'billing.correction.approve';
        if (!paymentEffectivePermission($role, $perm)) {
            smsLogAccessDenied('OR-03 Manager action denied: ' . $action);
            billingCorrectionRespond(['ok' => false, 'error' => 'CORRECTION_MANAGER_FORBIDDEN', 'message' => 'Accounting Manager correction authority is required.'], 403);
        }
    }

    $data = match ($action) {
        'request_amount_change' => $service->submitAmountChange(
            (int)($input['billing_item_id'] ?? 0),
            $actor,
            getCurrentUserName(),
            (string)($input['requested_amount'] ?? ''),
            (string)($input['reason'] ?? ''),
            (string)($input['evidence_reference'] ?? ''),
            (string)($input['evidence_file_ref'] ?? ''),
            (string)($input['source_module'] ?? 'BILLING'),
            isset($input['source_reference_id']) ? (string)$input['source_reference_id'] : null,
            isset($input['evidence_content_hash']) ? (string)$input['evidence_content_hash'] : null
        ),
        'list_pending' => $service->listPending((int)($input['limit'] ?? 50)),
        'list_recent_decisions' => ['decisions' => $service->listRecentDecisions((int)($input['limit'] ?? 20))],
        'decide' => !empty($input['auto_post'])
            ? $service->decideAndPost(
                (int)($input['correction_request_id'] ?? 0),
                $actor,
                getCurrentUserName(),
                (string)($input['decision'] ?? ''),
                (string)($input['decision_reason'] ?? '')
            )
            : $service->decide(
                (int)($input['correction_request_id'] ?? 0),
                $actor,
                getCurrentUserName(),
                (string)($input['decision'] ?? ''),
                (string)($input['decision_reason'] ?? '')
            ),
        'post_adjustment' => $service->postApprovedAdjustment(
            (int)($input['correction_request_id'] ?? 0),
            $actor,
            getCurrentUserName()
        ),
        default => throw new BillingCorrectionWorkflowException('UNKNOWN_ACTION', 'Unknown correction workflow action.', 404),
    };

    if (in_array($action, ['request_amount_change', 'decide', 'post_adjustment'], true)) {
        logActivity('billing_correction_' . $action, 'OR-03 correction workflow action ' . $action, 'payment');
        try {
            $notifier = new PaymentNotificationService($pdo);
            $reqId = (int)($data['correction_request_id'] ?? $input['correction_request_id'] ?? 0);
            if ($action === 'request_amount_change' && $reqId > 0) {
                $actorLabel = trim((string)($data['requested_by_name'] ?? getCurrentUserName() ?? 'Accounting Officer'));
                $feeName = trim((string)($data['fee_name_snapshot'] ?? 'Billing Item'));
                $origAmt = (string)($data['original_amount'] ?? '0.00');
                $reqAmt = (string)($data['requested_amount'] ?? '0.00');
                $evRef = trim((string)($data['evidence_reference'] ?? $input['evidence_reference'] ?? 'N/A'));
                $body = sprintf(
                    '%s requested Billing Correction #%d (%s: PHP %s -> PHP %s). Ref: %s.',
                    $actorLabel !== '' ? $actorLabel : 'Accounting Officer',
                    $reqId,
                    $feeName !== '' ? $feeName : 'Billing Item',
                    $origAmt,
                    $reqAmt,
                    $evRef !== '' ? $evRef : 'N/A'
                );
                $notifier->notifyAccountingManagers(
                    "mgr-corr-submit:{$reqId}",
                    "Billing Correction #{$reqId} Pending",
                    $body,
                    '/modules/payment/pages/accounting_manager/dashboard.php#modalBillingCorrections'
                );
            } elseif (in_array($action, ['decide', 'post_adjustment'], true) && $reqId > 0) {
                $officerId = (int)($data['requested_by'] ?? 0);
                $billingId = (int)($data['billing_id'] ?? 0);
                if ($officerId <= 0 || $billingId <= 0) {
                    $qOfficer = $pdo->prepare('SELECT requested_by, billing_id FROM billing_correction_requests WHERE correction_request_id = ? LIMIT 1');
                    $qOfficer->execute([$reqId]);
                    $reqMeta = $qOfficer->fetch(PDO::FETCH_ASSOC) ?: [];
                    if ($officerId <= 0) {
                        $officerId = (int)($reqMeta['requested_by'] ?? 0);
                    }
                    if ($billingId <= 0) {
                        $billingId = (int)($reqMeta['billing_id'] ?? 0);
                    }
                }
                if ($officerId > 0) {
                    $status = (string)($data['status'] ?? '');
                    if ($action === 'post_adjustment') {
                        $decision = 'Posted';
                        $decisionReason = trim((string)($data['decision_reason'] ?? ''));
                        if ($decisionReason === '') {
                            $decisionReason = "Approved Billing Correction #{$reqId} was posted to the ledger.";
                        }
                    } else {
                        $decision = match ($status) {
                            'Posted' => 'Posted',
                            'ApprovedPendingPosting' => 'Approved',
                            'Rejected' => 'Rejected',
                            'Stale' => 'Stale',
                            default => ucfirst(strtolower(trim((string)($input['decision'] ?? 'Decided')))),
                        };
                        $decisionReason = trim((string)($data['decision_reason'] ?? $input['decision_reason'] ?? ''));
                        if ($decisionReason === '') {
                            $decisionReason = "Billing Correction #{$reqId} status updated to {$decision}.";
                        }
                    }
                    $targetUrl = $billingId > 0
                        ? "/modules/payment/pages/accounting/view-soa.php?id={$billingId}"
                        : '/modules/payment/pages/accounting/student-billing-invoicing.php';
                    $notifier->notifyStaffWorkflowDecision(
                        $officerId,
                        "off-corr-decision:{$reqId}:{$decision}",
                        "Billing Correction #{$reqId} {$decision}",
                        $decisionReason,
                        $targetUrl
                    );
                }
            }
        } catch (Throwable $notifyErr) {
            error_log('Billing correction notification failed: ' . $notifyErr->getMessage());
        }
    }
    billingCorrectionRespond(['ok' => true, 'data' => $data, 'csrf_token' => generateCsrfToken()]);
} catch (BillingCorrectionWorkflowException $e) {
    billingCorrectionRespond(['ok' => false, 'error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
} catch (InvalidArgumentException | JsonException) {
    billingCorrectionRespond(['ok' => false, 'error' => 'VALIDATION_FAILED', 'message' => 'Invalid correction workflow request.'], 422);
} catch (Throwable $e) {
    error_log('Billing correction API failure: ' . $e->getMessage());
    billingCorrectionRespond(['ok' => false, 'error' => 'CORRECTION_WORKFLOW_UNAVAILABLE', 'message' => 'Billing correction workflow is temporarily unavailable.'], 500);
}
