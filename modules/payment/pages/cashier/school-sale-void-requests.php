<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../../includes/CashierSaleVoidService.php';

requireAuth();
requirePaymentPermission('cashier.void.request');
requirePaymentPermission('cashier.void.execute');

$cashierVoidEnabled = CashierSaleVoidService::enabled();
$pageTitle = 'School Sale Void Requests';
$activeModule = 'payment';
$activePage = 'cashier/school-sale-void-requests';
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Cashier', 'url' => BASE_URL . '/modules/payment/pages/cashier/dashboard.php'],
    ['label' => 'School Sale Void Requests', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<main class="container-fluid payment-page pms-ui py-4">
    <header class="mb-4">
        <span class="badge text-bg-primary">Cashier</span>
        <h1 class="h3 mt-2 mb-1">School Sale Void Requests</h1>
        <p class="text-muted mb-0">Request a full-line cash refund for an eligible completed School Sale. An Accounting Manager must approve or reject the request before you can execute it.</p>
    </header>
    <?php if ($cashierVoidEnabled): ?>
        <section class="card border-0 shadow-sm" id="cashierVoidRequestsApp"
            data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/cashier/school-sale-voids.php', ENT_QUOTES, 'UTF-8') ?>"
            data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <div class="card-body">
                <h2 class="h5">Eligible School Sale Lines</h2>
                <p class="small text-muted">Only completed School-Sales-only transactions created by your cashier account are shown. Partial quantities, academic fee payments, mixed transactions, and stock changes are not supported.</p>
                <div id="cashierVoidNotice" class="small mb-2" aria-live="polite"></div>
                <div id="cashierVoidAvailableLines" aria-live="polite">Loading eligible sale lines…</div>
                <hr class="my-4">
                <h2 class="h5">My Void Requests</h2>
                <div id="cashierVoidMyRequests" aria-live="polite">Loading your requests…</div>
            </div>
        </section>
    <?php else: ?>
        <div class="alert alert-secondary">This workflow is not enabled yet. It requires the C4 Cashier transaction schema and its preflight checks before the feature flag can be enabled.</div>
    <?php endif; ?>
</main>
<?php if ($cashierVoidEnabled): ?><script src="<?= BASE_URL ?>/modules/payment/assets/js/cashier-sale-void-requests.js?v=1"></script><?php endif; ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
