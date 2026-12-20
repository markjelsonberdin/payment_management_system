<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();
requirePaymentPermission('school_sales.catalog.view');
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit('CATALOG_MUTATIONS_PENDING: School Sales catalog changes must use the approved JSON API.');
}
$role = getCurrentUserRoleKey();
$canManage = paymentRoleAllowsPermission($role, 'school_sales.catalog.manage') && userCanAccessModule('school_sales.catalog.manage');
$canActivate = paymentRoleAllowsPermission($role, 'school_sales.catalog.activate') && userCanAccessModule('school_sales.catalog.activate');
$catalogBootstrap = ['api' => BASE_URL . '/modules/payment/api/accounting/school-sales-catalog.php', 'csrf_token' => generateCsrfToken(), 'permissions' => ['view' => true, 'manage' => $canManage, 'activate' => $canActivate]];
$pageTitle = 'School Item Configuration'; $activeModule = 'payment'; $activePage = 'accounting_admin/school-sales-catalog';
$breadcrumbs = [['label' => 'Accounting Admin', 'url' => BASE_URL . '/modules/payment/index.php'], ['label' => 'School Item Configuration', 'url' => null]];
require_once ROOT_PATH . '/includes/breadcrumbs.php'; require_once ROOT_PATH . '/includes/layout-start.php'; renderBreadcrumbs($breadcrumbs);
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/modules/payment/assets/css/school-sales-catalog.css?v=1">
<main class="container-fluid payment-page pms-ui py-4 school-sales-catalog" id="schoolSalesCatalogApp">
 <header class="payment-page-header"><div class="payment-page-header-text"><span class="pms-head__badge"><i class="ti ti-shield-lock" aria-hidden="true"></i>RBAC scoped: school_sales.catalog.view · School items</span><h1 class="h3 payment-page-title">School Item Configuration</h1><p>Manage items, variants, prices, and cashier applicability.</p></div><?php if ($canManage): ?><div class="payment-page-actions"><button class="btn btn-primary" type="button" data-command="create-item"><i class="ti ti-plus me-1" aria-hidden="true"></i>New Draft Item</button></div><?php endif; ?></header>
 <div id="catalogAlert" class="alert d-none" role="status"><span id="catalogAlertText"></span><button id="catalogRetry" class="btn btn-sm btn-outline-dark ms-2 d-none" type="button">Retry same request</button></div>
 <div class="row g-4">
  <aside class="col-12 col-xl-4"><section class="card border-0 shadow-sm catalog-list-card"><div class="card-body border-bottom"><div class="input-group mb-3"><span class="input-group-text bg-body"><i class="ti ti-search"></i></span><input id="catalogSearch" class="form-control" type="search" placeholder="Search code or item" aria-label="Search catalog"></div><div class="row g-2"><div class="col-6"><label class="form-label small" for="catalogStatus">Status</label><select id="catalogStatus" class="form-select form-select-sm"><option value="">All statuses</option><option>Draft</option><option>Active</option><option>Inactive</option><option>Archived</option></select></div><div class="col-6"><label class="form-label small" for="catalogType">Type</label><select id="catalogType" class="form-select form-select-sm"><option value="">All types</option></select></div></div></div><div id="catalogListLoading" class="catalog-state"><span class="spinner-border spinner-border-sm me-2"></span>Loading catalog…</div><div id="catalogListEmpty" class="catalog-state d-none">No matching catalog items.</div><div id="catalogList" class="list-group list-group-flush catalog-list" aria-label="Catalog items"></div></section></aside>
  <section class="col-12 col-xl-8">
   <div id="catalogWelcome" class="card border-0 shadow-sm"><div class="card-body catalog-welcome text-center"><i class="ti ti-package"></i><h2 class="h5 mt-3">Select a catalog item</h2><p class="text-muted mb-0">Review variants, pricing, applicability, Book metadata, and activation readiness.</p></div></div>
   <div id="catalogDetailLoading" class="card border-0 shadow-sm d-none"><div class="catalog-state"><span class="spinner-border spinner-border-sm me-2"></span>Loading item details…</div></div>
   <div id="catalogDetail" class="d-none">
    <section class="card border-0 shadow-sm mb-4"><div class="card-body"><div class="d-flex flex-wrap justify-content-between gap-3"><div><div class="d-flex align-items-center gap-2"><h2 id="detailName" class="h4 mb-0"></h2><span id="detailStatus" class="badge"></span></div><div id="detailCode" class="text-muted font-monospace small mt-1"></div><p id="detailDescription" class="mt-3 mb-0 text-muted"></p></div><div id="itemActions" class="catalog-actions"></div></div><div id="detailMeta" class="row g-3 mt-2"></div></div></section>
    <section class="card border-0 shadow-sm mb-4"><div class="card-header bg-body d-flex justify-content-between align-items-center"><div><h3 class="h6 mb-1">Activation readiness</h3><small class="text-muted">Server-evaluated prerequisites</small></div><span id="readinessBadge" class="badge"></span></div><div id="readinessBody" class="card-body"></div></section>
    <section class="card border-0 shadow-sm mb-4"><div class="card-header bg-body d-flex justify-content-between align-items-center"><div><h3 class="h6 mb-1">Variants and effective prices</h3><small class="text-muted">Current official price and complete history</small></div><div id="variantHeaderActions" class="catalog-actions"></div></div><div id="variantList" class="card-body p-0"></div></section>
    <section class="card border-0 shadow-sm mb-4"><div class="card-header bg-body d-flex justify-content-between align-items-center"><div><h3 class="h6 mb-1">Applicability</h3><small class="text-muted">Eligibility filtering only; never billing or debt.</small></div><div id="applicabilityActions" class="catalog-actions"></div></div><div id="applicabilityBody" class="card-body"></div></section>
    <section id="bookSection" class="card border-0 shadow-sm mb-4 d-none"><div class="card-header bg-body d-flex justify-content-between align-items-center"><div><h3 class="h6 mb-1">Book metadata</h3><small class="text-muted">Descriptive metadata only</small></div><div id="bookActions" class="catalog-actions"></div></div><div id="bookBody" class="card-body"></div></section>
   </div>
  </section>
 </div>
 <section class="mt-4 pt-3 border-top" id="schoolSalesAdminOps"
  data-categories-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/school-sales-categories.php', ENT_QUOTES, 'UTF-8') ?>"
  data-inventory-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/school-sales-inventory.php', ENT_QUOTES, 'UTF-8') ?>"
  data-csrf="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>"
  data-can-manage="<?= $canManage ? '1' : '0' ?>">
  <div class="row g-4">
   <div class="col-12 col-xl-5">
    <div class="card border-0 shadow-sm h-100">
     <div class="card-header bg-body"><h2 class="h6 mb-1">Flexible Product Categories (SS-BR-01)</h2><small class="text-muted">Configure non-hardcoded School Sales categories.</small></div>
     <div class="card-body">
      <?php if ($canManage): ?>
      <div class="row g-2 mb-3">
       <div class="col-4"><input id="ssCatCode" class="form-control form-control-sm" type="text" placeholder="Code (e.g. LAB_KIT)"></div>
       <div class="col-5"><input id="ssCatName" class="form-control form-control-sm" type="text" placeholder="Category name"></div>
       <div class="col-3"><input id="ssCatSort" class="form-control form-control-sm" type="number" value="100" min="1" aria-label="Sort order"></div>
       <div class="col-12"><button id="ssBtnCreateCategory" type="button" class="btn btn-sm btn-primary"><i class="ti ti-plus me-1" aria-hidden="true"></i>Add Category</button></div>
      </div>
      <?php endif; ?>
      <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Code</th><th>Category</th><th>Sort</th><th>Status</th><th class="text-end">Action</th></tr></thead><tbody id="ssAdminCategoriesBody"><tr><td colspan="5" class="text-muted small">Loading categories…</td></tr></tbody></table></div>
     </div>
    </div>
   </div>
   <div class="col-12 col-xl-7">
    <div class="card border-0 shadow-sm h-100">
     <div class="card-header bg-body d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div><h2 class="h6 mb-1">School Sales Inventory &amp; Movement Ledger (SS-BR-06)</h2><small class="text-muted">Live stock on hand, low-stock alerts, and append-only audit movements.</small></div>
      <div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" id="ssInvLowOnly"><label class="form-check-label small" for="ssInvLowOnly">Low stock only</label></div>
     </div>
     <div class="card-body">
      <div class="table-responsive mb-3"><table class="table table-sm align-middle mb-0"><thead><tr><th>Item / Variant</th><th>Category</th><th class="text-end">On Hand</th><th class="text-end">Alert</th><th>Updated</th><th class="text-end">Actions</th></tr></thead><tbody id="ssAdminInventoryBody"><tr><td colspan="6" class="text-muted small">Loading inventory…</td></tr></tbody></table></div>
      <?php if ($canManage): ?>
      <div class="border rounded p-3 bg-light-subtle mb-3" id="ssInvActionCard">
       <div class="small fw-semibold mb-2">Stock Update Action — Selected Variant: <span id="ssInvSelectedLabel" class="text-primary">Select a variant above</span></div>
       <input type="hidden" id="ssInvVariantId" value="">
       <div class="row g-2">
        <div class="col-md-4"><select id="ssInvActionType" class="form-select form-select-sm"><option value="stock_in">Stock-In (+Qty)</option><option value="configure_initial">Configure Initial Stock</option><option value="manual_adjustment">Manual Adjustment (+/-Qty)</option></select></div>
        <div class="col-md-3"><input id="ssInvQty" class="form-control form-control-sm" type="number" placeholder="Qty / Delta"></div>
        <div class="col-md-3"><input id="ssInvThreshold" class="form-control form-control-sm" type="number" min="0" placeholder="Low threshold (opt)"></div>
        <div class="col-md-2"><button id="ssBtnSubmitInventory" type="button" class="btn btn-sm btn-primary w-100">Apply</button></div>
        <div class="col-12"><input id="ssInvReason" class="form-control form-control-sm" type="text" placeholder="Mandatory documented reason for audit trail"></div>
       </div>
      </div>
      <?php endif; ?>
      <div id="ssInvMovementsBody" class="small text-muted">Click <strong>Ledger</strong> on any variant to inspect its append-only movement history.</div>
     </div>
    </div>
   </div>
  </div>
 </section>
</main>
<div class="modal fade" id="catalogEditorModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content"><div class="modal-header"><h2 id="catalogEditorTitle" class="modal-title fs-5"></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div id="catalogEditorBody" class="modal-body"></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button id="catalogEditorSave" type="button" class="btn btn-primary">Save</button></div></div></div></div>
<div class="modal fade" id="catalogConfirmModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog"><div class="modal-content"><div class="modal-header"><h2 id="catalogConfirmTitle" class="modal-title fs-5">Confirm action</h2><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><p id="catalogConfirmText" class="mb-0"></p></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button id="catalogConfirmRun" type="button" class="btn btn-danger">Continue</button></div></div></div></div>
<script>window.SCHOOL_SALES_CATALOG_BOOTSTRAP = <?= json_encode($catalogBootstrap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;</script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/school-sales-catalog.js?v=1"></script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/school-sales-inventory-admin.js?v=1"></script>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
