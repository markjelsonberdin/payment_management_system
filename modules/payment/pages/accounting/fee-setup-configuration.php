<?php
declare(strict_types=1);

/*
 * Legacy Fee Setup page, READ-ONLY since FS-T10 (2026-11-15).
 *
 * OD-1 (keep and freeze): legacy fees, versions, and applicability stay exactly as they are and are only
 * shown. All fee changes are made in the new Fee Setup page (Fee Schedule, Fee Catalogue, Academic Terms).
 * Removed here: Add Fee, Legacy Classification, and the identity, version, and classification editors with
 * their Optional / Manual / Required? controls and the free-text Academic Year (J4, FS-T1 section 5.6).
 * The legacy API refuses every write (modules/payment/api/accounting/fee-setup.php); hiding buttons here is
 * not the control. Messages are pop-ups (no banners), per CLAUDE.md section 14.
 */

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/breadcrumbs.php';
requireAuth();
requirePaymentPermission('fee.view');

require_once ROOT_PATH . '/modules/payment/database/db_connect.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeSetupService.php';

// No write permission is passed to the screen: the old editor is frozen for everyone.
$feeSetupBootstrap = ['taxonomy' => [], 'catalog' => [], 'legacy' => [], 'read_only' => true,
    'permissions' => ['manage' => false, 'activate' => false]];
try {
    $feeSetupService = new FeeSetupService($pdo);
    $feeSetupBootstrap['taxonomy'] = $feeSetupService->taxonomy();
    $feeSetupBootstrap['catalog'] = $feeSetupService->catalog();
    $feeSetupBootstrap['csrf_token'] = generateCsrfToken();
} catch (Throwable $e) {
    error_log('Fee Setup page bootstrap failed: ' . $e->getMessage());
    // Shown as a pop-up by fee-setup.js, not as a banner.
    $feeSetupBootstrap['load_error'] = 'Fee Setup data is temporarily unavailable.';
}
$newFeeSetupUrl = paymentFeeSetupTabsEnabled() ? BASE_URL . '/modules/payment/pages/accounting/fee-setup.php' : null;

$pageTitle = 'Fee Setup';
$activeModule = 'payment';
$activePage = 'accounting/fee-setup-configuration';
$breadcrumbs = [
    ['label' => 'Accounting Admin', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Fee Setup Configuration', 'url' => null],
];
require_once ROOT_PATH . '/modules/payment/includes/payment-ui-assets.php';
paymentUiUseSharedCss(['css/fee-setup.css?v=4']);
require_once ROOT_PATH . '/includes/layout-start.php';
?>
<?php renderBreadcrumbs($breadcrumbs); ?>

<div class="container-fluid py-4 fee-setup payment-page pms-ui" id="feeSetupApp"
     data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/fee-setup.php', ENT_QUOTES, 'UTF-8') ?>">
    <div class="payment-page-header">
        <div class="payment-page-header-text">
            <?php /* Q1-b merge: main's header card (e02478f: badge, h1, title) + FS-T10 view-only pill and lede. */ ?>
            <span class="pms-head__badge"><i class="ti ti-shield-lock" aria-hidden="true"></i>RBAC scoped: fee.view · Fee catalog</span>
            <h1 class="payment-page-title">Fee Setup Configuration <span class="payment-status is-muted ms-1"><i class="ti ti-eye" aria-hidden="true"></i>View-only</span></h1>
            <p class="payment-page-lede">Earlier fee setup, kept as history. It can no longer be changed<?= $newFeeSetupUrl ? '; use the new Fee Setup for changes' : '' ?>.</p>
        </div>
        <div class="payment-page-actions">
            <div class="input-group w-auto shadow-sm fee-search-box">
                <span class="input-group-text border-end-0"><i class="ti ti-search text-muted" aria-hidden="true"></i></span>
                <input class="form-control border-start-0 ps-0" id="feeSearch" placeholder="Search fee name or code...">
            </div>
            <button class="btn btn-outline-secondary shadow-sm fw-bold px-4" id="archivesButton" type="button">
                <i class="ti ti-archive me-1" aria-hidden="true"></i> Archives
            </button>
            <?php if ($newFeeSetupUrl): ?>
            <a class="btn btn-primary shadow-sm fw-bold px-4" href="<?= htmlspecialchars($newFeeSetupUrl, ENT_QUOTES, 'UTF-8') ?>">
                <i class="ti ti-adjustments-dollar me-1"></i> Open Fee Setup
            </a>
            <?php endif; ?>
        </div>
    </div>

    <div class="accordion mb-4" id="feesAccordion"></div>
    <div class="text-center text-muted py-5 d-none" id="feesEmpty">
        <i class="ti ti-receipt-off fs-1 d-block mb-2"></i>No managed fees found.
    </div>
</div>

<!-- Version history (view only). The "new version" buttons were removed in FS-T10; the empty
     container stays because fee-setup.js toggles it. -->
<div class="modal fade payment-modal" id="versionsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content shadow-lg">
        <div class="modal-header border-bottom pb-3"><div><h5 class="modal-title fw-bold text-primary"><i class="ti ti-versions me-2" aria-hidden="true"></i><span id="versionsTitle">Fee Versions</span></h5><small class="text-muted" id="versionsCode"></small></div><button class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body fee-modal-surface p-4"><div class="d-none" id="newVersionActions"></div><div id="versionsList"></div></div>
        <div class="modal-footer border-0"><button class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
    </div></div>
</div>

<div class="modal fade payment-modal" id="archivesModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable"><div class="modal-content shadow-lg">
        <div class="modal-header"><div><h5 class="modal-title fw-bold"><i class="ti ti-archive me-2" aria-hidden="true"></i>Archives</h5><small class="text-muted">Read-only managed fee history.</small></div><button class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body fee-modal-surface p-4"><div id="archivesLoading" class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm me-2"></span>Loading archives...</div>
            <!-- Load failure: an empty-state card with a retry button, not an alert. -->
            <div id="archivesError" class="payment-empty-state d-none"><i class="ti ti-cloud-off" aria-hidden="true"></i><p class="mb-2" id="archivesErrorText"></p><button class="btn btn-sm btn-outline-primary" id="archivesRetry" type="button">Try again</button></div>
            <div id="archivesContent" class="d-none"><h6 class="payment-modal-section-title">Archived Fee Identities</h6><div class="payment-operational-table border-0 shadow-sm mb-4"><div class="table-responsive"><table class="table mb-0"><thead><tr><th class="ps-4">Fee</th><th>Classification</th><th>Versions</th><th>Archived</th></tr></thead><tbody id="archivedIdentityRows"></tbody></table></div></div><h6 class="payment-modal-section-title">Archived Fee Versions</h6><div class="payment-operational-table border-0 shadow-sm"><div class="table-responsive"><table class="table mb-0"><thead><tr><th class="ps-4">Fee</th><th>Version / Term</th><th>Configuration</th><th>Archived</th></tr></thead><tbody id="archivedVersionRows"></tbody></table></div></div><div id="archivesEmpty" class="text-center text-muted py-4 d-none">No archived managed fees or versions.</div></div></div>
        <div class="modal-footer"><button class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
    </div></div>
</div>

<script>
window.FEE_SETUP_BOOTSTRAP = <?= json_encode($feeSetupBootstrap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
</script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/fee-setup.js?v=7"></script>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
