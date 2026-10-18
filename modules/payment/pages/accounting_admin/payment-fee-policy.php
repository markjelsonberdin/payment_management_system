<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();
if (smsNormalizeRoleKey(getCurrentUserRoleKey()) !== 'accounting_admin') {
    http_response_code(403);
    exit('This workflow is restricted to Accounting Admin.');
}
requirePaymentPermission('fee.manage');
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/PaymentFeePolicyService.php';

$corePdo = db();
$service = new PaymentFeePolicyService(
    $pdo,
    new SchoolSalesCatalogMutationInfrastructure(
        $pdo,
        new PaymentAuditOutboxService($pdo, $corePdo ? new StructuredActivityAuditWriter($corePdo) : null)
    )
);
$actorId = (int) (getCurrentUserId() ?? 0);
$actorName = getCurrentUserName();
$actor = ['id' => $actorId, 'name' => $actorName, 'role' => 'accounting_admin'];

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    if (!verifyCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        exit('The request could not be verified. Refresh the page and try again.');
    }
    try {
        if (!array_key_exists('fee_policy', $_POST)) throw new InvalidArgumentException('FEE_POLICY_INVALID');
        $correlationId = trim((string) ($_POST['correlation_id'] ?? ''));
        if ($correlationId === '') $correlationId = CatalogCorrelationId::generate();
        $result = $service->update($_POST['fee_policy'], $correlationId, $actor);
        if (empty($result['committed']) || !in_array($result['audit_status'] ?? '', ['delivered', 'pending', 'failed'], true)) {
            throw new RuntimeException('FEE_POLICY_SAVE_UNCONFIRMED');
        }
        $_SESSION['payment_fee_policy_saved'] = [
            'policy' => $result['result']['fee_policy'] ?? (string) $_POST['fee_policy'],
            'audit_status' => $result['audit_status'],
        ];
        header('Location: payment-fee-policy.php');
        exit;
    } catch (Throwable $e) {
        error_log('Payment fee policy update failed: ' . get_class($e));
        $_SESSION['payment_fee_policy_error'] = $e instanceof InvalidArgumentException
            ? 'Choose one of the supported fee responsibility policies.'
            : 'The policy could not be saved. No successful confirmation was recorded.';
        header('Location: payment-fee-policy.php');
        exit;
    }
}

$saved = $_SESSION['payment_fee_policy_saved'] ?? null;
$error = $_SESSION['payment_fee_policy_error'] ?? null;
unset($_SESSION['payment_fee_policy_saved'], $_SESSION['payment_fee_policy_error']);
$current = $service->current();
$history = $service->history();
$policyLabels = [
    'pass_to_student' => 'Pass the processing fee to the student',
    'absorb_by_school' => 'Absorb the processing fee by the school',
];
$pageTitle = 'Payment Fee Policy';
$activeModule = 'payment';
$activePage = 'accounting_admin/payment-fee-policy';
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Accounting Admin Dashboard', 'url' => BASE_URL . '/modules/payment/pages/accounting_admin/dashboard.php'],
    ['label' => 'Payment Fee Policy', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<main class="container-fluid payment-page py-4" id="paymentFeePolicyPage">
    <header class="payment-page-header">
        <div class="payment-page-header-text">
            <h1 class="h3 payment-page-title"><i class="ti ti-percentage me-2" aria-hidden="true"></i>Payment Fee Policy</h1>
            <p>Set the financial policy used when calculating online payment processing fees.</p>
        </div>
        <div class="payment-page-actions">
            <a class="btn btn-outline-primary" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_admin/dashboard.php', ENT_QUOTES, 'UTF-8') ?>">Accounting Admin Dashboard</a>
        </div>
    </header>

    <?php if (is_string($error) && $error !== ''): ?><div class="alert alert-danger" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if (is_array($saved)): ?>
        <div class="modal fade show" id="feePolicySavedModal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="feePolicySavedTitle" style="display:block;background:rgba(0,0,0,.45)">
            <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                <div class="modal-header"><h2 class="modal-title h5" id="feePolicySavedTitle">Fee policy saved</h2><a class="btn-close" href="payment-fee-policy.php" aria-label="Close"></a></div>
                <div class="modal-body">
                    <p class="mb-2">The active policy is <strong><?= htmlspecialchars($policyLabels[$saved['policy']] ?? 'updated', ENT_QUOTES, 'UTF-8') ?></strong>.</p>
                    <p class="small mb-0">Audit record: <?= htmlspecialchars(strtoupper((string) $saved['audit_status']), ENT_QUOTES, 'UTF-8') ?><?= $saved['audit_status'] === 'delivered' ? '' : ' — the durable audit event remains in the outbox for delivery.' ?></p>
                </div>
                <div class="modal-footer"><a class="btn btn-primary" href="payment-fee-policy.php">Done</a></div>
            </div></div>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-12 col-xl-5">
            <section class="card payment-card h-100" aria-labelledby="feePolicyFormTitle">
                <div class="card-header bg-body"><h2 class="h5 mb-1" id="feePolicyFormTitle">Processing fee responsibility</h2><p class="small text-muted mb-0">This financial policy is managed by Accounting Admin, separately from gateway credentials and channel settings.</p></div>
                <div class="card-body">
                    <form method="post" action="payment-fee-policy.php">
                        <?= csrfField(); ?>
                        <input type="hidden" name="correlation_id" value="<?= htmlspecialchars(CatalogCorrelationId::generate(), ENT_QUOTES, 'UTF-8') ?>">
                        <label class="form-label fw-semibold" for="feePolicy">Who pays the processing fee?</label>
                        <select class="form-select" id="feePolicy" name="fee_policy" required>
                            <?php foreach ($policyLabels as $value => $label): ?>
                                <option value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>" <?= $current['value'] === $value ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="form-text">Current processing fallback: <?= $current['persisted'] ? 'saved policy' : 'Absorb by school (fallback; not saved)' ?>.</p>
                        <button class="btn btn-primary mt-3" type="submit"><i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save fee policy</button>
                    </form>
                </div>
            </section>
        </div>
        <div class="col-12 col-xl-7">
            <section class="card payment-card" aria-labelledby="feePolicyHistoryTitle">
                <div class="card-header bg-body"><h2 class="h5 mb-1" id="feePolicyHistoryTitle">Policy change history</h2><p class="small text-muted mb-0">Saved changes, actor, timestamp, and audit delivery state.</p></div>
                <div class="table-responsive"><table class="table align-middle mb-0">
                    <thead><tr><th scope="col">Changed</th><th scope="col">Actor</th><th scope="col">Before</th><th scope="col">After</th><th scope="col">Audit</th></tr></thead>
                    <tbody>
                    <?php if ($history === []): ?><tr><td colspan="5" class="text-muted text-center py-4">No policy changes recorded.</td></tr>
                    <?php else: foreach ($history as $event): $beforePolicy = $event['before_state']['fee_policy'] ?? null; $afterPolicy = $event['after_state']['fee_policy'] ?? null; ?>
                        <tr>
                            <td><?= htmlspecialchars((string) $event['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string) ($event['actor_user_name'] ?? 'Unknown'), ENT_QUOTES, 'UTF-8') ?><small class="d-block text-muted"><?= htmlspecialchars((string) ($event['actor_role_key'] ?? ''), ENT_QUOTES, 'UTF-8') ?></small></td>
                            <td><?= htmlspecialchars($policyLabels[$beforePolicy] ?? 'Not set (fallback applied)', ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($policyLabels[$afterPolicy] ?? 'Unknown', ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars(strtoupper((string) $event['delivery_status']), ENT_QUOTES, 'UTF-8') ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table></div>
            </section>
        </div>
    </div>
</main>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
