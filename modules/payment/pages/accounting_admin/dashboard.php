<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/ServiceSettingsRepository.php';

requireAuth();
requirePaymentPermission('report.admin_dashboard.view');

$tblExists = static function (PDO $db, string $table): bool {
    try {
        $st = $db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
        $st->execute([$table]);
        return (bool) $st->fetchColumn();
    } catch (Throwable) {
        return false;
    }
};

$stats = [
    'open_terms' => 0,
    'active_term_label' => 'None Open',
    'active_fee_versions' => 0,
    'draft_fee_versions' => 0,
    'active_sales_items' => 0,
    'low_stock_count' => 0,
    'fee_policy' => 'absorb_by_school',
];
$lowStockItems = [];

try {
    $repo = new ServiceSettingsRepository($pdo);
    $stats['fee_policy'] = $repo->get(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy', 'absorb_by_school');

    if ($tblExists($pdo, 'academic_terms')) {
        $stats['open_terms'] = (int) $pdo->query("SELECT COUNT(*) FROM academic_terms WHERE status = 'Open'")->fetchColumn();
        $term = $pdo->query("SELECT ay_code, semester_type FROM academic_terms WHERE status = 'Open' ORDER BY academic_term_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($term) {
            $stats['active_term_label'] = (string) $term['ay_code'] . ' · ' . (string) $term['semester_type'];
        }
    }
    if ($tblExists($pdo, 'fee_group_versions')) {
        $stats['active_fee_versions'] = (int) $pdo->query("SELECT COUNT(*) FROM fee_group_versions WHERE status = 'Active'")->fetchColumn();
        $stats['draft_fee_versions'] = (int) $pdo->query("SELECT COUNT(*) FROM fee_group_versions WHERE status = 'Draft'")->fetchColumn();
    }
    if ($tblExists($pdo, 'school_sale_items')) {
        $stats['active_sales_items'] = (int) $pdo->query("SELECT COUNT(*) FROM school_sale_items WHERE status = 'Active'")->fetchColumn();
    }
    if ($tblExists($pdo, 'school_sales_inventory') && $tblExists($pdo, 'school_sale_item_variants') && $tblExists($pdo, 'school_sale_items')) {
        $lowStockItems = $pdo->query(
            "SELECT i.item_name, v.variant_name, inv.stock_on_hand, inv.low_stock_threshold
             FROM school_sales_inventory inv
             INNER JOIN school_sale_item_variants v ON v.sale_variant_id = inv.sale_variant_id
             INNER JOIN school_sale_items i ON i.sale_item_id = v.sale_item_id
             WHERE inv.stock_on_hand <= inv.low_stock_threshold
             ORDER BY inv.stock_on_hand ASC
             LIMIT 10"
        )->fetchAll(PDO::FETCH_ASSOC);
        $stats['low_stock_count'] = count($lowStockItems);
    }
} catch (Throwable $e) {
    error_log('Accounting Admin configuration dashboard fallback: ' . $e->getMessage());
}

$feePolicyLabel = $stats['fee_policy'] === 'pass_to_student' ? 'Pass to Student' : 'Absorb by School';

$pageTitle = 'Accounting Admin Dashboard';
$activeModule = 'payment';
$activePage = 'accounting_admin/dashboard';
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Accounting Admin Dashboard', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<main class="container-fluid payment-page pms-ui py-4">
    <header class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <span class="pms-head__badge"><i class="ti ti-settings" aria-hidden="true"></i>Accounting Admin · Configuration &amp; Policy Ownership</span>
            <h1 class="h3 mt-2 mb-1">Accounting Configuration Overview</h1>
            <p class="text-muted mb-0">Manage Academic Terms, Fee Setup v2 versions, Online Payment Fee Policy, and School Sales Catalog &amp; Inventory. Financial collection insights and approvals are owned exclusively by the Accounting Manager.</p>
        </div>
    </header>

    <section class="row g-3 mb-4" aria-label="Configuration metrics">
        <div class="col-12 col-md-6 col-xl-3">
            <div class="card border-0 shadow-sm h-100 border-start border-4 border-primary">
                <div class="card-body">
                    <div class="small text-uppercase fw-semibold text-muted">Active Academic Term</div>
                    <div class="h5 fw-bold my-2 text-primary"><?= htmlspecialchars($stats['active_term_label'], ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="small text-muted"><?= number_format($stats['open_terms']) ?> open academic term(s)</div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-6 col-xl-3">
            <div class="card border-0 shadow-sm h-100 border-start border-4 border-success">
                <div class="card-body">
                    <div class="small text-uppercase fw-semibold text-muted">Fee Setup v2 Versions</div>
                    <div class="h4 fw-bold my-2 text-dark"><?= number_format($stats['active_fee_versions']) ?> Active</div>
                    <div class="small text-muted"><?= number_format($stats['draft_fee_versions']) ?> draft version(s) pending activation</div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-6 col-xl-3">
            <div class="card border-0 shadow-sm h-100 border-start border-4 <?= $stats['low_stock_count'] > 0 ? 'border-danger' : 'border-info' ?>">
                <div class="card-body">
                    <div class="small text-uppercase fw-semibold text-muted">School Sales Catalog</div>
                    <div class="h4 fw-bold my-2 text-dark"><?= number_format($stats['active_sales_items']) ?> Active Item(s)</div>
                    <div class="small <?= $stats['low_stock_count'] > 0 ? 'text-danger fw-semibold' : 'text-muted' ?>"><?= number_format($stats['low_stock_count']) ?> low-stock alert(s)</div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-6 col-xl-3">
            <div class="card border-0 shadow-sm h-100 border-start border-4 border-secondary">
                <div class="card-body">
                    <div class="small text-uppercase fw-semibold text-muted">Online Fee Policy</div>
                    <div class="h5 fw-bold my-2 text-dark"><?= htmlspecialchars($feePolicyLabel, ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="small text-muted">Convenience fee responsibility rule</div>
                </div>
            </div>
        </div>
    </section>

    <section class="row g-3 mb-4" aria-label="Configuration workspaces">
        <div class="col-12 col-md-4">
            <a class="card border-0 shadow-sm h-100 text-decoration-none hover-card" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/fee-setup-configuration.php', ENT_QUOTES, 'UTF-8') ?>">
                <div class="card-body">
                    <h2 class="h6 fw-bold text-primary mb-1"><i class="ti ti-list-details me-1" aria-hidden="true"></i>Fee Setup Configuration</h2>
                    <p class="small text-muted mb-0">Manage Academic Years, Terms, Fee Categories, Fee Groups, Fee Types, and activate Fee Versions.</p>
                </div>
            </a>
        </div>
        <div class="col-12 col-md-4">
            <a class="card border-0 shadow-sm h-100 text-decoration-none hover-card" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_admin/school-sales-catalog.php', ENT_QUOTES, 'UTF-8') ?>">
                <div class="card-body">
                    <h2 class="h6 fw-bold text-primary mb-1"><i class="ti ti-building-store me-1" aria-hidden="true"></i>School Item Configuration &amp; Inventory</h2>
                    <p class="small text-muted mb-0">Configure flexible product categories, variants, effective-dated prices, applicability, and stock ledger.</p>
                </div>
            </a>
        </div>
        <div class="col-12 col-md-4">
            <a class="card border-0 shadow-sm h-100 text-decoration-none hover-card" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_admin/payment-fee-policy.php', ENT_QUOTES, 'UTF-8') ?>">
                <div class="card-body">
                    <h2 class="h6 fw-bold text-primary mb-1"><i class="ti ti-percentage me-1" aria-hidden="true"></i>Payment Fee Policies</h2>
                    <p class="small text-muted mb-0">Configure whether PayMongo convenience fees are absorbed by the school or passed to students.</p>
                </div>
            </a>
        </div>
    </section>

    <section class="card border-0 shadow-sm">
        <div class="card-header bg-white d-flex justify-content-between align-items-center">
            <div>
                <h2 class="h6 mb-1">Inventory Low-Stock Alerts (SS-BR-06)</h2>
                <p class="small text-muted mb-0">School Sales variants at or below their configured alert threshold.</p>
            </div>
            <a class="btn btn-outline-primary btn-sm" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_admin/school-sales-catalog.php#schoolSalesAdminOps', ENT_QUOTES, 'UTF-8') ?>">Manage Inventory</a>
        </div>
        <div class="card-body">
            <?php if (empty($lowStockItems)): ?>
                <p class="small text-muted mb-0">All configured School Sales variants are above their low-stock thresholds.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Item</th><th>Variant</th><th class="text-end">On Hand</th><th class="text-end">Threshold</th></tr></thead>
                        <tbody>
                            <?php foreach ($lowStockItems as $row): ?>
                                <tr>
                                    <td class="fw-semibold"><?= htmlspecialchars((string) $row['item_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string) $row['variant_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="text-end text-danger fw-bold"><?= (int) $row['stock_on_hand'] ?></td>
                                    <td class="text-end"><?= (int) $row['low_stock_threshold'] ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
</main>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
