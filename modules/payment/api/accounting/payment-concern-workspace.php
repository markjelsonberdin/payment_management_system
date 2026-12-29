<?php
declare(strict_types=1);

/**
 * Phase 3B: Payment Concern Review Workspace & Availability API.
 * Enforces server-side granular RBAC (payment_concern.* + legacy payment.concern.* compatibility),
 * CSRF verification on all mutating POST actions, and safe error handling.
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/security.php';
require_once ROOT_PATH . '/includes/audit.php';
require_once ROOT_PATH . '/modules/payment/database/db_connect.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentConcernWorkflowService.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentNotificationService.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentSafeError.php';

header('Content-Type: application/json; charset=utf-8');
requireAuth();

function pcwRespond(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Checks granular payment_concern.* permission with safe fallback to legacy payment.concern.* key.
 */
function pcwRequireCapability(string $granularKey, ?string $legacyFallback = null): void
{
    $role = getCurrentUserRoleKey();
    if (paymentEffectivePermission($role, $granularKey)) {
        return;
    }
    if ($legacyFallback !== null && paymentEffectivePermission($role, $legacyFallback)) {
        return;
    }
    smsLogAccessDenied('Permission ' . $granularKey);
    pcwRespond([
        'success' => false,
        'error' => 'FORBIDDEN',
        'message' => 'You do not have the required permission (' . $granularKey . ') for this action.',
    ], 403);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$actorId = (int) (getCurrentUserId() ?? 0);
$actorName = (string) getCurrentUserName();
$actorRole = smsNormalizeRoleKey(getCurrentUserRoleKey());

global $pdo;
$workflowService = new PaymentConcernWorkflowService($pdo);
$availabilityService = new PaymentConcernAvailabilityService($pdo);
$bankMatchingService = new PaymentConcernBankMatchingService($pdo);

try {
    if ($method === 'GET') {
        $action = trim((string) ($_GET['action'] ?? 'overview'));
        switch ($action) {
            case 'overview':
                pcwRequireCapability('payment_concern.view', 'payment.concern.view');
                $assignedOnly = isset($_GET['mine']) && $_GET['mine'] === '1' ? $actorId : null;
                $statusFilter = isset($_GET['status']) ? trim((string) $_GET['status']) : null;
                pcwRespond(['success' => true, 'data' => $workflowService->getQueueOverview($assignedOnly, $statusFilter)]);

            case 'detail':
                pcwRequireCapability('payment_concern.view', 'payment.concern.view');
                $concernId = (int) ($_GET['concern_id'] ?? 0);
                if ($concernId <= 0) {
                    pcwRespond(['success' => false, 'error' => 'INVALID_CONCERN_ID', 'message' => 'Valid concern ID is required.'], 400);
                }
                pcwRespond(['success' => true, 'data' => $workflowService->getWorkspaceDetail($concernId)]);

            case 'availability':
                if (!paymentEffectivePermission($actorRole, 'payment_concern.view')
                    && !paymentEffectivePermission($actorRole, 'payment.concern.view')
                    && !paymentEffectivePermission($actorRole, 'payment_concern.availability.override')) {
                    smsLogAccessDenied('Permission payment_concern.view');
                    pcwRespond(['success' => false, 'error' => 'FORBIDDEN', 'message' => 'Access denied.'], 403);
                }
                pcwRespond(['success' => true, 'data' => $availabilityService->listStaffAvailability()]);

            case 'bank_search':
                pcwRequireCapability('payment_concern.bank_link', 'payment.concern.verify');
                $results = $bankMatchingService->searchBankTransactions([
                    'query' => (string) ($_GET['query'] ?? ''),
                    'amount' => (string) ($_GET['amount'] ?? ''),
                    'date_from' => (string) ($_GET['date_from'] ?? ''),
                    'date_to' => (string) ($_GET['date_to'] ?? ''),
                    'only_unmatched' => ($_GET['include_matched'] ?? '0') !== '1',
                ]);
                pcwRespond(['success' => true, 'data' => $results]);

            case 'billing_preview':
                if (!paymentEffectivePermission($actorRole, 'payment_concern.verify')
                    && !paymentEffectivePermission($actorRole, 'payment.concern.verify')
                    && !paymentEffectivePermission($actorRole, 'payment_concern.financial_correction')
                    && !paymentEffectivePermission($actorRole, 'billing.correction.request')) {
                    smsLogAccessDenied('Permission payment_concern.verify');
                    pcwRespond([
                        'success' => false,
                        'error' => 'FORBIDDEN',
                        'message' => 'You do not have the required permission (payment_concern.verify) for this action.',
                    ], 403);
                }
                $concernId = (int) ($_GET['concern_id'] ?? 0);
                if ($concernId <= 0) {
                    pcwRespond(['success' => false, 'error' => 'INVALID_CONCERN_ID', 'message' => 'Valid concern ID is required.'], 400);
                }
                pcwRespond(['success' => true, 'data' => $workflowService->getBillingSelectionPreview($concernId)]);

            default:
                pcwRespond(['success' => false, 'error' => 'UNKNOWN_ACTION', 'message' => 'Unsupported workspace action.'], 400);
        }
    }

    if ($method !== 'POST') {
        pcwRespond(['success' => false, 'error' => 'METHOD_NOT_ALLOWED'], 405);
    }

    $raw = (string) file_get_contents('php://input');
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $csrfToken = (string) ($input['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!verifyCsrfToken($csrfToken)) {
        pcwRespond(['success' => false, 'error' => 'CSRF_FAILED', 'message' => 'Invalid security token.'], 403);
    }

    $action = trim((string) ($input['action'] ?? ''));
    $concernId = (int) ($input['concern_id'] ?? 0);

    switch ($action) {
        case 'set_availability':
            if (!paymentEffectivePermission($actorRole, 'payment_concern.review')
                && !paymentEffectivePermission($actorRole, 'payment.concern.decision')
                && !paymentEffectivePermission($actorRole, 'payment.concern.verify')) {
                smsLogAccessDenied('Permission payment_concern.review');
                pcwRespond([
                    'success' => false,
                    'error' => 'FORBIDDEN',
                    'message' => 'Only operational Accounting Officers can update concern assignment availability.',
                ], 403);
            }
            $res = $availabilityService->setOwnStatus($actorId, $actorName, $actorRole, (string) ($input['status'] ?? ''));
            logActivity('payment_concern_availability', 'Set own availability to ' . $res['availability_status'], 'payment', $actorId);
            pcwRespond(['success' => true, 'data' => $res]);

        case 'admin_override_availability':
            pcwRequireCapability('payment_concern.availability.override');
            $res = $availabilityService->adminOverrideStatus(
                $actorId,
                $actorRole,
                (int) ($input['target_staff_user_id'] ?? 0),
                (string) ($input['target_staff_name'] ?? ''),
                (string) ($input['status'] ?? ''),
                (string) ($input['reason'] ?? '')
            );
            logActivity('payment_concern_availability_override', 'Admin overrode Staff #' . $res['staff_user_id'] . ' to ' . $res['availability_status'], 'payment', $actorId);
            pcwRespond(['success' => true, 'data' => $res]);

        case 'request_information':
            pcwRequireCapability('payment_concern.request_information', 'payment.concern.decision');
            $reqInfoMsg = (string) ($input['message'] ?? '');
            $res = $workflowService->requestInformation($concernId, $actorId, $actorRole, $reqInfoMsg);
            logActivity('payment_concern_request_info', 'Requested student info for Concern #' . $concernId, 'payment', $actorId);
            try {
                $sQ = $pdo->prepare('SELECT student_id FROM payment_concerns WHERE concern_id = ? LIMIT 1');
                $sQ->execute([$concernId]);
                $concernStudentId = (int) $sQ->fetchColumn();
                if ($concernStudentId > 0) {
                    (new PaymentNotificationService($pdo))->notifyStudentConcernUpdate(
                        $concernStudentId,
                        $concernId,
                        'Waiting for Student',
                        trim($reqInfoMsg) !== '' ? ('Additional information requested: ' . trim($reqInfoMsg)) : 'Accounting requested additional information for your payment concern.'
                    );
                }
            } catch (Throwable $notifyErr) {
                error_log('Concern request_information student notify failed: ' . $notifyErr->getMessage());
            }
            pcwRespond(['success' => true, 'data' => $res]);

        case 'mark_waiting_bank':
            pcwRequireCapability('payment_concern.review', 'payment.concern.decision');
            $res = $workflowService->markWaitingForBankVerification($concernId, $actorId, $actorRole, (string) ($input['notes'] ?? ''));
            logActivity('payment_concern_waiting_bank', 'Marked Concern #' . $concernId . ' Waiting for Bank Verification', 'payment', $actorId);
            pcwRespond(['success' => true, 'data' => $res]);

        case 'confirm_bank_checked_no_match':
            pcwRequireCapability('payment_concern.bank_link', 'payment.concern.verify');
            $res = $workflowService->confirmBankStatementCheckedNoMatch(
                $concernId,
                (int) ($input['statement_id'] ?? 0),
                $actorId,
                $actorRole,
                (string) ($input['notes'] ?? '')
            );
            logActivity('payment_concern_bank_checked_no_match', 'Confirmed Statement #' . $res['checked_statement_id'] . ' had no match for Concern #' . $concernId, 'payment', $actorId);
            pcwRespond(['success' => true, 'data' => $res]);

        case 'reassign':
            pcwRequireCapability('payment_concern.reassign', 'payment.concern.decision');
            $res = $workflowService->manualReassign($concernId, (int) ($input['new_staff_user_id'] ?? 0), $actorId, $actorRole, (string) ($input['reason'] ?? ''));
            logActivity('payment_concern_reassign', 'Reassigned Concern #' . $concernId . ' to Staff #' . $res['new_handler_id'], 'payment', $actorId);
            pcwRespond(['success' => true, 'data' => $res]);

        case 'escalate':
            pcwRequireCapability('payment_concern.escalate', 'payment.concern.decision');
            $res = $workflowService->escalate($concernId, $actorId, $actorRole, (string) ($input['reason'] ?? ''));
            logActivity('payment_concern_escalate', 'Escalated Concern #' . $concernId, 'payment', $actorId);
            pcwRespond(['success' => true, 'data' => $res]);

        case 'evaluate_bank_match':
            pcwRequireCapability('payment_concern.bank_link', 'payment.concern.evidence.review');
            $res = $bankMatchingService->evaluateMatchesForConcern($concernId, true, $actorId);
            pcwRespond(['success' => true, 'data' => $res]);

        case 'link_bank_transaction':
            pcwRequireCapability('payment_concern.bank_link', 'payment.concern.verify');
            $res = $bankMatchingService->manualLinkBankTransaction($concernId, (int) ($input['bank_row_id'] ?? 0), $actorId, $actorRole, (string) ($input['notes'] ?? ''));
            logActivity('payment_concern_bank_link', 'Linked Bank Row #' . $res['linked_bank_row_id'] . ' to Concern #' . $concernId, 'payment', $actorId);
            pcwRespond(['success' => true, 'data' => $res]);

        case 'record_verified_details':
            pcwRequireCapability('payment_concern.verify', 'payment.concern.verify');
            $res = $workflowService->recordVerifiedDetails($concernId, $actorId, $actorRole, $input);
            logActivity('payment_concern_record_verified', 'Recorded verified bank details for Concern #' . $concernId, 'payment', $actorId);
            pcwRespond(['success' => true, 'data' => $res]);

        case 'apply_to_billing':
            pcwRequireCapability('payment_concern.verify', 'payment.concern.verify');
            $res = $workflowService->applyToBilling(
                $concernId,
                (int) ($input['billing_id'] ?? 0),
                $actorId,
                $actorRole,
                !empty($input['review_confirmed']),
                (string) ($input['notes'] ?? '')
            );
            logActivity('payment_concern_apply_billing', 'Applied unposted bank-verified payment #' . $res['payment_id'] . ' for Concern #' . $concernId, 'payment', $actorId);
            pcwRespond(['success' => true, 'data' => $res]);

        case 'initiate_financial_correction':
            pcwRequireCapability('payment_concern.financial_correction', 'billing.correction.request');
            $res = $workflowService->initiatePostedFinancialCorrection(
                $concernId,
                (int) ($input['billing_item_id'] ?? 0),
                $actorId,
                $actorName,
                $actorRole,
                (string) ($input['requested_amount'] ?? ''),
                (string) ($input['reason'] ?? ''),
                (string) ($input['evidence_reference'] ?? ''),
                (string) ($input['evidence_file_ref'] ?? '')
            );
            logActivity('payment_concern_or03_correction', 'Submitted OR-03 correction #' . $res['correction_request_id'] . ' from Concern #' . $concernId, 'payment', $actorId);
            try {
                $reqId = (int) ($res['correction_request_id'] ?? 0);
                if ($reqId > 0) {
                    $or03 = is_array($res['or03_request'] ?? null) ? $res['or03_request'] : [];
                    $actorLabel = trim((string) ($or03['requested_by_name'] ?? $actorName));
                    $feeName = trim((string) ($or03['fee_name_snapshot'] ?? 'Billing Item'));
                    $origAmt = (string) ($or03['original_amount'] ?? '0.00');
                    $reqAmt = (string) ($or03['requested_amount'] ?? ($input['requested_amount'] ?? '0.00'));
                    $evRef = trim((string) ($or03['evidence_reference'] ?? ($input['evidence_reference'] ?? 'N/A')));
                    $body = sprintf(
                        '%s requested Billing Correction #%d from Concern #%d (%s: PHP %s -> PHP %s). Ref: %s.',
                        $actorLabel !== '' ? $actorLabel : 'Accounting Officer',
                        $reqId,
                        $concernId,
                        $feeName !== '' ? $feeName : 'Billing Item',
                        $origAmt,
                        $reqAmt,
                        $evRef !== '' ? $evRef : 'N/A'
                    );
                    (new PaymentNotificationService($pdo))->notifyAccountingManagers(
                        "mgr-or03-concern:{$reqId}",
                        "Billing Correction #{$reqId} Pending (Concern #{$concernId})",
                        $body,
                        '/modules/payment/pages/accounting_manager/dashboard.php#modalBillingCorrections'
                    );
                }
            } catch (Throwable $notifyErr) {
                error_log('Concern OR-03 manager notification failed: ' . $notifyErr->getMessage());
            }
            pcwRespond(['success' => true, 'data' => $res]);

        case 'resolve':
            pcwRequireCapability('payment_concern.resolve', 'payment.concern.verify');
            $resSummary = (string) ($input['resolution_summary'] ?? '');
            $res = $workflowService->resolveConcern($concernId, $actorId, $actorRole, $resSummary);
            logActivity('payment_concern_resolve', 'Resolved Concern #' . $concernId, 'payment', $actorId);
            try {
                $sQ = $pdo->prepare('SELECT student_id FROM payment_concerns WHERE concern_id = ? LIMIT 1');
                $sQ->execute([$concernId]);
                $concernStudentId = (int) $sQ->fetchColumn();
                if ($concernStudentId > 0) {
                    (new PaymentNotificationService($pdo))->notifyStudentConcernUpdate(
                        $concernStudentId,
                        $concernId,
                        'Resolved',
                        trim($resSummary) !== '' ? ('Your payment concern has been resolved: ' . trim($resSummary)) : 'Your payment concern has been resolved.'
                    );
                }
            } catch (Throwable $notifyErr) {
                error_log('Concern resolve student notify failed: ' . $notifyErr->getMessage());
            }
            pcwRespond(['success' => true, 'data' => $res]);

        case 'reject':
            pcwRequireCapability('payment_concern.reject', 'payment.concern.decision');
            $rejReason = (string) ($input['rejection_reason'] ?? '');
            $res = $workflowService->rejectConcern($concernId, $actorId, $actorRole, $rejReason);
            logActivity('payment_concern_reject', 'Rejected Concern #' . $concernId, 'payment', $actorId);
            try {
                $sQ = $pdo->prepare('SELECT student_id FROM payment_concerns WHERE concern_id = ? LIMIT 1');
                $sQ->execute([$concernId]);
                $concernStudentId = (int) $sQ->fetchColumn();
                if ($concernStudentId > 0) {
                    (new PaymentNotificationService($pdo))->notifyStudentConcernUpdate(
                        $concernStudentId,
                        $concernId,
                        'Rejected',
                        trim($rejReason) !== '' ? ('Your payment concern was closed: ' . trim($rejReason)) : 'Your payment concern was closed after review.'
                    );
                }
            } catch (Throwable $notifyErr) {
                error_log('Concern reject student notify failed: ' . $notifyErr->getMessage());
            }
            pcwRespond(['success' => true, 'data' => $res]);

        case 'reopen':
            pcwRequireCapability('payment_concern.resolve', 'payment.concern.decision');
            $reopenReason = (string) ($input['reopen_reason'] ?? '');
            $res = $workflowService->reopenConcern($concernId, $actorId, $actorRole, $reopenReason);
            logActivity('payment_concern_reopen', 'Reopened Concern #' . $concernId, 'payment', $actorId);
            try {
                $sQ = $pdo->prepare('SELECT student_id FROM payment_concerns WHERE concern_id = ? LIMIT 1');
                $sQ->execute([$concernId]);
                $concernStudentId = (int) $sQ->fetchColumn();
                if ($concernStudentId > 0) {
                    (new PaymentNotificationService($pdo))->notifyStudentConcernUpdate(
                        $concernStudentId,
                        $concernId,
                        'Reopened',
                        trim($reopenReason) !== '' ? ('Your payment concern was reopened for review: ' . trim($reopenReason)) : 'Your payment concern was reopened for review.'
                    );
                }
            } catch (Throwable $notifyErr) {
                error_log('Concern reopen student notify failed: ' . $notifyErr->getMessage());
            }
            pcwRespond(['success' => true, 'data' => $res]);

        default:
            pcwRespond(['success' => false, 'error' => 'UNKNOWN_ACTION', 'message' => 'Unsupported workspace action.'], 400);
    }
} catch (PaymentConcernWorkflowException|PaymentConcernAvailabilityException|PaymentConcernBankMatchException|BillingCorrectionWorkflowException $e) {
    pcwRespond([
        'success' => false,
        'error' => $e->errorCode,
        'message' => $e->getMessage(),
    ], $e->httpStatus);
} catch (Throwable $e) {
    $safe = PaymentSafeError::forUser($e, 'payment-concern-workspace');
    pcwRespond([
        'success' => false,
        'error' => 'WORKSPACE_ERROR',
        'message' => is_array($safe) ? ($safe['message'] ?? 'Unable to complete the requested action.') : (string) $safe,
    ], 500);
}
