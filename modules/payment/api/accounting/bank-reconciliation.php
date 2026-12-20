<?php
declare(strict_types=1);

/**
 * Phase 3C: Bank Reconciliation Workspace JSON API.
 * Enforces server-side granular RBAC (no second-person approval), CSRF on POST,
 * audit logging, and safe error responses.
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/security.php';
require_once ROOT_PATH . '/includes/audit.php';
require_once ROOT_PATH . '/modules/payment/database/db_connect.php';
require_once ROOT_PATH . '/modules/payment/includes/bank_recon/BankReconciliationWorkflowService.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentSafeError.php';

header('Content-Type: application/json; charset=utf-8');
requireAuth();

function brRespond(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function brRequirePermission(string $permission): void
{
    if (!paymentEffectivePermission(getCurrentUserRoleKey(), $permission)) {
        smsLogAccessDenied('Permission ' . $permission);
        brRespond([
            'success' => false,
            'error' => 'FORBIDDEN',
            'message' => 'Missing required permission (' . $permission . ').',
        ], 403);
    }
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$actorId = (int) (getCurrentUserId() ?? 0);
$actorRole = smsNormalizeRoleKey(getCurrentUserRoleKey());

global $pdo;
$service = new BankReconciliationWorkflowService($pdo);

try {
    if ($method === 'GET') {
        $action = trim((string) ($_GET['action'] ?? 'transactions'));
        switch ($action) {
            case 'statement_overview':
                brRequirePermission('payment.reconciliation.view');
                $statementId = (int) ($_GET['statement_id'] ?? 0);
                if ($statementId <= 0) {
                    brRespond(['success' => false, 'error' => 'INVALID_STATEMENT_ID', 'message' => 'Valid statement ID is required.'], 400);
                }
                brRespond(['success' => true, 'data' => $service->getStatementOverview($statementId)]);

            case 'transactions':
                brRequirePermission('payment.reconciliation.view');
                $res = $service->listTransactions([
                    'statement_id' => isset($_GET['statement_id']) && $_GET['statement_id'] !== '' ? (int) $_GET['statement_id'] : null,
                    'status' => (string) ($_GET['status'] ?? ''),
                    'near_duplicate_only' => ($_GET['near_duplicate_only'] ?? '0') === '1',
                    'q' => (string) ($_GET['q'] ?? ''),
                    'page' => (int) ($_GET['page'] ?? 1),
                    'page_size' => (int) ($_GET['page_size'] ?? 25),
                ]);
                brRespond(['success' => true, 'data' => $res]);

            case 'row_detail':
                brRequirePermission('payment.reconciliation.view');
                $bankRowId = (int) ($_GET['bank_row_id'] ?? 0);
                if ($bankRowId <= 0) {
                    brRespond(['success' => false, 'error' => 'INVALID_ROW_ID', 'message' => 'Valid bank row ID is required.'], 400);
                }
                brRespond(['success' => true, 'data' => $service->getRowDetail($bankRowId)]);

            case 'payment_search':
                brRequirePermission('payment.reconciliation.process');
                $hits = $service->searchCandidatePayments([
                    'query' => (string) ($_GET['query'] ?? ''),
                    'amount' => (string) ($_GET['amount'] ?? ''),
                    'payment_status' => (string) ($_GET['payment_status'] ?? ''),
                    'only_unmatched' => ($_GET['include_matched'] ?? '0') !== '1',
                ]);
                brRespond(['success' => true, 'data' => $hits]);

            case 'audit_history':
                brRequirePermission('payment.reconciliation.view');
                $sid = isset($_GET['statement_id']) && $_GET['statement_id'] !== '' ? (int) $_GET['statement_id'] : null;
                $rid = isset($_GET['bank_row_id']) && $_GET['bank_row_id'] !== '' ? (int) $_GET['bank_row_id'] : null;
                brRespond(['success' => true, 'data' => $service->getAuditHistory($sid, $rid)]);

            default:
                brRespond(['success' => false, 'error' => 'UNKNOWN_ACTION', 'message' => 'Unsupported reconciliation action.'], 400);
        }
    }

    if ($method !== 'POST') {
        brRespond(['success' => false, 'error' => 'METHOD_NOT_ALLOWED'], 405);
    }

    $raw = (string) file_get_contents('php://input');
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $csrfToken = (string) ($input['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!verifyCsrfToken($csrfToken)) {
        brRespond(['success' => false, 'error' => 'CSRF_FAILED', 'message' => 'Invalid security token.'], 403);
    }

    $action = trim((string) ($input['action'] ?? ''));
    $bankRowId = (int) ($input['bank_row_id'] ?? 0);
    $statementId = (int) ($input['statement_id'] ?? 0);

    switch ($action) {
        case 'evaluate_row':
            brRequirePermission('payment.reconciliation.process');
            $res = $service->evaluateRowCandidates($bankRowId, true, $actorId);
            brRespond(['success' => true, 'data' => $res]);

        case 'confirm_match':
            brRequirePermission('payment.reconciliation.process');
            $res = $service->confirmMatch(
                $bankRowId,
                (int) ($input['payment_id'] ?? 0),
                $actorId,
                $actorRole,
                (string) ($input['notes'] ?? ''),
                !empty($input['discrepancy_resolved'])
            );
            logActivity('bank_recon_confirm_match', 'Confirmed Bank Row #' . $bankRowId . ' match', 'payment', $actorId);
            brRespond(['success' => true, 'data' => $res]);

        case 'unlink_match':
            brRequirePermission('payment.reconciliation.unlink');
            $res = $service->unlinkMatch($bankRowId, $actorId, $actorRole, (string) ($input['reason'] ?? ''));
            logActivity('bank_recon_unlink_match', 'Unlinked Bank Row #' . $bankRowId . ' from Payment #' . $res['previous_payment_id'], 'payment', $actorId);
            brRespond(['success' => true, 'data' => $res]);

        case 'investigate_exception':
            brRequirePermission('payment.reconciliation.process');
            $res = $service->investigateException($bankRowId, $actorId, $actorRole, (string) ($input['notes'] ?? ''));
            logActivity('bank_recon_investigate_exception', 'Updated investigation notes on Exception #' . $res['exception_id'], 'payment', $actorId);
            brRespond(['success' => true, 'data' => $res]);

        case 'mark_not_applicable':
            brRequirePermission('payment.reconciliation.not_applicable');
            $res = $service->markNotApplicable($bankRowId, $actorId, $actorRole, (string) ($input['reason'] ?? ''));
            logActivity('bank_recon_mark_not_applicable', 'Marked Bank Row #' . $bankRowId . ' Not Applicable', 'payment', $actorId);
            brRespond(['success' => true, 'data' => $res]);

        case 'link_concern':
            brRequirePermission('payment.reconciliation.process');
            $res = $service->linkConcernToBankRow($bankRowId, (int) ($input['concern_id'] ?? 0), $actorId, $actorRole, (string) ($input['notes'] ?? ''));
            logActivity('bank_recon_link_concern', 'Linked Bank Row #' . $bankRowId . ' to Concern #' . $res['concern_id'], 'payment', $actorId);
            brRespond(['success' => true, 'data' => $res]);

        case 'complete_statement':
            brRequirePermission('payment.reconciliation.complete');
            $res = $service->completeStatement($statementId, $actorId, $actorRole);
            logActivity('bank_recon_complete_statement', 'Completed Bank Statement #' . $statementId, 'payment', $actorId);
            brRespond(['success' => true, 'data' => $res]);

        case 'reopen_statement':
            brRequirePermission('payment.reconciliation.reopen');
            $res = $service->reopenStatement($statementId, $actorId, $actorRole, (string) ($input['reason'] ?? ''));
            logActivity('bank_recon_reopen_statement', 'Reopened Bank Statement #' . $statementId, 'payment', $actorId);
            brRespond(['success' => true, 'data' => $res]);

        default:
            brRespond(['success' => false, 'error' => 'UNKNOWN_ACTION', 'message' => 'Unsupported reconciliation action.'], 400);
    }
} catch (BankReconciliationWorkflowException $e) {
    brRespond(['success' => false, 'error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
} catch (Throwable $e) {
    $safe = PaymentSafeError::forUser($e, 'bank-reconciliation');
    brRespond([
        'success' => false,
        'error' => 'RECONCILIATION_ERROR',
        'message' => is_array($safe) ? ($safe['message'] ?? 'Unable to complete the reconciliation action.') : (string) $safe,
    ], 500);
}
