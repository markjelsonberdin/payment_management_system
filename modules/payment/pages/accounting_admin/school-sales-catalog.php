<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../../includes/AccountingAdminNavigationValidator.php';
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
$initialCatalogTab = AccountingAdminNavigationValidator::resolveSchoolSalesTab($_GET);
$catalogBootstrap = [
    'api' => BASE_URL . '/modules/payment/api/accounting/school-sales-catalog.php',
    'csrf_token' => generateCsrfToken(),
    'permissions' => ['view' => true, 'manage' => $canManage, 'activate' => $canActivate],
];
$pageTitle = 'School Item Configuration';
$activeModule = 'payment';
$activePage = 'accounting_admin/school-sales-catalog';
$extraHeadCss = [
    BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=7',
    BASE_URL . '/modules/payment/assets/css/school-sales-catalog.css?v=3',
];
$breadcrumbs = [
    ['label' => 'Accounting Admin', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'School Item Configuration', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<main class="container-fluid payment-page pms-ui accounting-dashboard py-4 school-sales-catalog" id="schoolSalesCatalogApp">
    <!-- 1. Compact Header (MIS Admin + Stitch School Item Configuration standard) -->
    <header class="mgr-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-building-store" aria-hidden="true"></i></span>
            <div>
                <div class="mgr-header__title-row">
                    <h1>School Item Configuration</h1>
                    <span class="mgr-code-pill">Non-Academic Catalog</span>
                </div>
                <p class="mgr-header__sub">Manage school items, variants, official prices, flexible product categories, and stock ledger.</p>
            </div>
        </div>
        <div class="mgr-header__actions">
            <?php paymentUserGuideButton('accounting_admin', 'school_sales_catalog'); ?>
            <?php if ($canManage): ?>
            <button class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1" type="button" data-command="create-item">
                <i class="ti ti-plus" aria-hidden="true"></i>
                <span>New Draft Item</span>
            </button>
            <?php endif; ?>
        </div>
    </header>

    <!-- 2. 4 Compact Live KPI Summary Cards (3px top accent) -->
    <section class="mgr-kpi-4grid" aria-label="School Sales catalog summary">
        <article class="accounting-kpi">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Active Catalog Items</span>
                <span class="accounting-kpi__icon"><i class="ti ti-building-store" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="kpiSsActiveItems">—</p>
            <div class="accounting-kpi__foot"><span>Available at Cashier POS</span></div>
        </article>
        <article class="accounting-kpi">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Draft / Pending Activation</span>
                <span class="accounting-kpi__icon"><i class="ti ti-file-pencil" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="kpiSsDraftItems">—</p>
            <div class="accounting-kpi__foot"><span>Needs readiness check</span></div>
        </article>
        <article class="accounting-kpi is-success">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Product Categories</span>
                <span class="accounting-kpi__icon"><i class="ti ti-category" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="kpiSsCategories">—</p>
            <div class="accounting-kpi__foot"><span>Organize sellable school items</span></div>
        </article>
        <article class="accounting-kpi is-danger">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Low-Stock Alerts</span>
                <span class="accounting-kpi__icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="kpiSsLowStock">—</p>
            <div class="accounting-kpi__foot"><span>At or below alert level</span></div>
        </article>
    </section>

    <!-- Process-First Setup Flow Guide -->
    <div class="pms-step-flow mb-3" aria-label="Recommended configuration sequence">
        <span class="pms-step-flow__item"><span class="pms-step-flow__num">1</span>Create Product Categories</span>
        <i class="ti ti-chevron-right" aria-hidden="true"></i>
        <span class="pms-step-flow__item"><span class="pms-step-flow__num">2</span>Add Items, Variants &amp; Prices</span>
        <i class="ti ti-chevron-right" aria-hidden="true"></i>
        <span class="pms-step-flow__item"><span class="pms-step-flow__num">3</span>Configure Initial Stock</span>
    </div>

    <!-- 3. Dedicated Underlined 3-Tab Navigation Workspace (Process-First Order) -->
    <section class="accounting-panel mb-4 py-0 px-3" aria-label="School Sales management sections">
        <ul class="nav mgr-tabs-underline border-bottom-0" id="schoolSalesConfigTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $initialCatalogTab === 'categories' ? ' active' : '' ?> py-3" id="btnTabSsCategories" data-tab-key="categories" data-bs-toggle="tab" data-bs-target="#tabSsCategories" type="button" role="tab" aria-controls="tabSsCategories" aria-selected="<?= $initialCatalogTab === 'categories' ? 'true' : 'false' ?>">
                    <i class="ti ti-category me-1" aria-hidden="true"></i>1. Product Categories <span class="ms-1 text-muted small mgr-tabular" id="tabCountCategories"></span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $initialCatalogTab === 'items' ? ' active' : '' ?> py-3" id="btnTabSsItems" data-tab-key="items" data-bs-toggle="tab" data-bs-target="#tabSsItems" type="button" role="tab" aria-controls="tabSsItems" aria-selected="<?= $initialCatalogTab === 'items' ? 'true' : 'false' ?>">
                    <i class="ti ti-package me-1" aria-hidden="true"></i>2. Items &amp; Pricing <span class="ms-1 text-muted small mgr-tabular" id="tabCountItems"></span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $initialCatalogTab === 'inventory' ? ' active' : '' ?> py-3" id="btnTabSsInventory" data-tab-key="inventory" data-bs-toggle="tab" data-bs-target="#tabSsInventory" type="button" role="tab" aria-controls="tabSsInventory" aria-selected="<?= $initialCatalogTab === 'inventory' ? 'true' : 'false' ?>">
                    <i class="ti ti-box me-1" aria-hidden="true"></i>3. Inventory &amp; Stock <span class="ms-1 text-muted small mgr-tabular" id="tabCountLowStock"></span>
                </button>
            </li>
        </ul>
    </section>

    <div class="tab-content" id="schoolSalesAdminOps"
         data-categories-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/school-sales-categories.php', ENT_QUOTES, 'UTF-8') ?>"
         data-inventory-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/school-sales-inventory.php', ENT_QUOTES, 'UTF-8') ?>"
         data-csrf="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>"
         data-can-manage="<?= $canManage ? '1' : '0' ?>">

        <!-- STEP 1: Product Categories -->
        <div class="tab-pane fade<?= $initialCatalogTab === 'categories' ? ' show active' : '' ?>" id="tabSsCategories" role="tabpanel" aria-labelledby="btnTabSsCategories">
            <section class="accounting-panel">
                <div class="accounting-panel__heading">
                    <div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <h2 class="mb-0">Product Categories</h2>
                            <span class="mgr-code-pill">Step 1 · Item Groups</span>
                        </div>
                        <p class="mb-0">Create product categories first (e.g., Uniforms, Books, ID Lanyards, Lab Kits) before adding sellable school items.</p>
                    </div>
                </div>
                <?php if ($canManage): ?>
                <div class="ss-action-strip mb-4">
                    <div class="row g-2 align-items-end">
                        <div class="col-12 col-sm-3">
                            <label class="form-label small fw-semibold mb-1" for="ssCatCode">Category Code <span class="pms-req-badge">Required</span></label>
                            <input id="ssCatCode" class="form-control form-control-sm" type="text" placeholder="e.g. LAB_KIT" maxlength="40" autocomplete="off">
                            <div class="pms-field-error" id="ssCatCodeErr" hidden></div>
                        </div>
                        <div class="col-12 col-sm-5">
                            <label class="form-label small fw-semibold mb-1" for="ssCatName">Category Name <span class="pms-req-badge">Required</span></label>
                            <input id="ssCatName" class="form-control form-control-sm" type="text" placeholder="e.g. Lab Kits &amp; Supplies" maxlength="100" autocomplete="off">
                            <div class="pms-field-error" id="ssCatNameErr" hidden></div>
                        </div>
                        <div class="col-6 col-sm-2">
                            <label class="form-label small fw-semibold mb-1" for="ssCatSort">Sort Order <span class="pms-opt-badge">Optional</span></label>
                            <input id="ssCatSort" class="form-control form-control-sm" type="number" value="100" min="1" aria-label="Sort order">
                            <div class="pms-field-error" id="ssCatSortErr" hidden></div>
                        </div>
                        <div class="col-6 col-sm-2">
                            <button id="ssBtnCreateCategory" type="button" class="btn btn-sm btn-primary w-100"><i class="ti ti-plus" aria-hidden="true"></i><span>Add Category</span></button>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
                <div class="table-responsive mgr-desktop-table">
                    <table class="table table-hover table-sm align-middle mb-0">
                        <thead><tr><th>Code</th><th>Category Name</th><th class="text-center">Sort Order</th><th>Status</th><th class="text-end">Action</th></tr></thead>
                        <tbody id="ssAdminCategoriesBody"><tr><td colspan="5" class="text-muted small py-3 text-center">Loading categories…</td></tr></tbody>
                    </table>
                </div>
                <div id="ssAdminCategoriesMobile" class="mgr-mobile-cards" aria-label="Product categories mobile list"></div>
            </section>
        </div>

        <!-- STEP 2: Items & Pricing (Master-Detail 4/8 Split) -->
        <div class="tab-pane fade<?= $initialCatalogTab === 'items' ? ' show active' : '' ?>" id="tabSsItems" role="tabpanel" aria-labelledby="btnTabSsItems">
            <div class="row g-4 align-items-start">
                <aside class="col-12 col-xl-4">
                    <section class="accounting-panel p-0 overflow-hidden catalog-list-card">
                        <div class="p-3 border-bottom">
                            <div class="input-group input-group-sm mb-3">
                                <span class="input-group-text"><i class="ti ti-search" aria-hidden="true"></i></span>
                                <input id="catalogSearch" class="form-control" type="search" placeholder="Search item code or name…" aria-label="Search catalog">
                            </div>
                            <div class="row g-2">
                                <div class="col-6">
                                    <label class="form-label small fw-semibold mb-1" for="catalogStatus">Status</label>
                                    <select id="catalogStatus" class="form-select form-select-sm">
                                        <option value="">All statuses</option>
                                        <option>Draft</option>
                                        <option>Active</option>
                                        <option>Inactive</option>
                                        <option>Archived</option>
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label class="form-label small fw-semibold mb-1" for="catalogType">Type</label>
                                    <select id="catalogType" class="form-select form-select-sm">
                                        <option value="">All types</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        <div id="catalogListLoading" class="catalog-state"><span class="spinner-border spinner-border-sm me-2"></span>Loading catalog…</div>
                        <div id="catalogListEmpty" class="catalog-state d-none">No matching catalog items.</div>
                        <div id="catalogList" class="list-group list-group-flush catalog-list" aria-label="Catalog items"></div>
                    </section>
                </aside>
                <section class="col-12 col-xl-8">
                    <div id="catalogWelcome" class="accounting-panel">
                        <div class="mgr-modal-empty">
                            <span class="mgr-modal-empty__icon"><i class="ti ti-package" aria-hidden="true"></i></span>
                            <h3>Select a catalog item</h3>
                            <p>Review variants, official pricing, applicability, Book metadata, and activation readiness.</p>
                        </div>
                    </div>
                    <div id="catalogDetailLoading" class="accounting-panel d-none">
                        <div class="catalog-state"><span class="spinner-border spinner-border-sm me-2"></span>Loading item details…</div>
                    </div>
                    <div id="catalogDetail" class="d-none">
                        <section class="accounting-panel mb-4">
                            <div class="d-flex flex-wrap justify-content-between gap-3">
                                <div>
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <h2 id="detailName" class="h4 fw-bold mb-0"></h2>
                                        <span id="detailStatus" class="badge"></span>
                                    </div>
                                    <div id="detailCode" class="text-muted font-monospace small mt-1"></div>
                                    <p id="detailDescription" class="mt-2 mb-0 small text-muted"></p>
                                </div>
                                <div id="itemActions" class="catalog-actions"></div>
                            </div>
                            <div id="detailMeta" class="row g-3 mt-2"></div>
                        </section>

                        <section class="accounting-panel mb-4">
                            <div class="accounting-panel__heading">
                                <div>
                                    <h3 class="h6 fw-bold mb-0">Activation Readiness</h3>
                                    <p class="mb-0">Checks required before this item can be sold at the Cashier Counter</p>
                                </div>
                                <span id="readinessBadge" class="badge"></span>
                            </div>
                            <div id="readinessBody"></div>
                        </section>

                        <section class="accounting-panel mb-4">
                            <div class="accounting-panel__heading">
                                <div>
                                    <h3 class="h6 fw-bold mb-0">Variants &amp; Official Prices</h3>
                                    <p class="mb-0">Current selling price and full price change history</p>
                                </div>
                                <div id="variantHeaderActions" class="catalog-actions"></div>
                            </div>
                            <div id="variantList"></div>
                        </section>

                        <section class="accounting-panel mb-4">
                            <div class="accounting-panel__heading">
                                <div>
                                    <h3 class="h6 fw-bold mb-0">Who Can Buy (Applicability)</h3>
                                    <p class="mb-0">Optional program or year-level filter; never creates student billing or debt.</p>
                                </div>
                                <div id="applicabilityActions" class="catalog-actions"></div>
                            </div>
                            <div id="applicabilityBody"></div>
                        </section>

                        <section id="bookSection" class="accounting-panel mb-4 d-none">
                            <div class="accounting-panel__heading">
                                <div>
                                    <h3 class="h6 fw-bold mb-0">Book Details</h3>
                                    <p class="mb-0">Title, author, publisher, and ISBN information</p>
                                </div>
                                <div id="bookActions" class="catalog-actions"></div>
                            </div>
                            <div id="bookBody"></div>
                        </section>
                    </div>
                </section>
            </div>
        </div>

        <!-- STEP 3: Inventory & Stock Movement Ledger -->
        <div class="tab-pane fade<?= $initialCatalogTab === 'inventory' ? ' show active' : '' ?>" id="tabSsInventory" role="tabpanel" aria-labelledby="btnTabSsInventory">
            <section class="accounting-panel">
                <div class="accounting-panel__heading flex-wrap">
                    <div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <h2 class="mb-0">Inventory &amp; Stock Movement Ledger</h2>
                            <span class="mgr-code-pill">Step 3 · Stock Ledger</span>
                        </div>
                        <p class="mb-0">Track live stock on hand, set low-stock alerts, and record every stock delivery or adjustment.</p>
                    </div>
                    <div class="form-check form-switch mb-0">
                        <input class="form-check-input" type="checkbox" id="ssInvLowOnly">
                        <label class="form-check-label small fw-semibold" for="ssInvLowOnly">Low Stock Only</label>
                    </div>
                </div>

                <?php if ($canManage): ?>
                <div class="ss-action-strip mb-4" id="ssInvActionCard">
                    <div class="small fw-semibold mb-2">Stock Movement Action — Selected Variant <span class="pms-req-badge">Required</span>: <span id="ssInvSelectedLabel" class="text-primary">Select a variant below</span></div>
                    <input type="hidden" id="ssInvVariantId" value="">
                    <div class="row g-2 align-items-end">
                        <div class="col-12 col-md-3">
                            <label class="form-label small fw-semibold mb-1" for="ssInvActionType">Action <span class="pms-req-badge">Required</span></label>
                            <select id="ssInvActionType" class="form-select form-select-sm">
                                <option value="stock_in">Stock-In (+Qty)</option>
                                <option value="configure_initial">Configure Initial Stock</option>
                                <option value="manual_adjustment">Manual Adjustment (+/-Qty)</option>
                            </select>
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label small fw-semibold mb-1" for="ssInvQty">Qty / Delta <span class="pms-req-badge">Required</span></label>
                            <input id="ssInvQty" class="form-control form-control-sm" type="number" placeholder="+25">
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label small fw-semibold mb-1" for="ssInvThreshold">Low Threshold <span class="pms-opt-badge">Optional</span></label>
                            <input id="ssInvThreshold" class="form-control form-control-sm" type="number" min="0" placeholder="Optional">
                        </div>
                        <div class="col-12 col-md-3">
                            <label class="form-label small fw-semibold mb-1" for="ssInvReason">Reason <span class="pms-req-badge">Required</span></label>
                            <input id="ssInvReason" class="form-control form-control-sm" type="text" placeholder="e.g. Supplier delivery DR #4092">
                        </div>
                        <div class="col-12 col-md-2">
                            <button id="ssBtnSubmitInventory" type="button" class="btn btn-sm btn-primary w-100"><i class="ti ti-transfer-in" aria-hidden="true"></i><span>Post Movement</span></button>
                        </div>
                        <div class="col-12"><div class="pms-field-error" id="ssInvErr" hidden></div></div>
                    </div>
                </div>
                <?php endif; ?>

                <div class="table-responsive mgr-desktop-table mb-3">
                    <table class="table table-hover table-sm align-middle mb-0">
                        <thead><tr><th>Item / Variant</th><th>Category</th><th class="text-end">On Hand</th><th class="text-end">Threshold</th><th>Updated</th><th class="text-end">Actions</th></tr></thead>
                        <tbody id="ssAdminInventoryBody"><tr><td colspan="6" class="text-muted small py-3 text-center">Loading inventory…</td></tr></tbody>
                    </table>
                </div>
                <div id="ssAdminInventoryMobile" class="mgr-mobile-cards mb-3" aria-label="Inventory mobile list"></div>

                <div id="ssInvMovementsBody" class="small text-muted pt-3 border-top">Click <strong>Ledger</strong> on any variant to inspect its movement history.</div>
            </section>
        </div>
    </div>
</main>

<div class="modal fade mgr-modal" id="catalogEditorModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 id="catalogEditorTitle" class="modal-title fs-5 mb-0"></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div id="catalogEditorBody" class="modal-body"></div>
            <div class="mgr-modal-footer">
                <p class="mgr-modal-footer__note">All catalog changes are recorded in the audit log.</p>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i><span>Cancel</span></button>
                    <button id="catalogEditorSave" type="button" class="btn btn-primary btn-sm"><i class="ti ti-device-floppy" aria-hidden="true"></i><span>Save</span></button>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="modal fade mgr-modal" id="catalogConfirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 id="catalogConfirmTitle" class="modal-title fs-5 mb-0">Confirm action</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body"><p id="catalogConfirmText" class="mb-0 small"></p></div>
            <div class="mgr-modal-footer">
                <p class="mgr-modal-footer__note">Status changes are verified on the server.</p>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i><span>Cancel</span></button>
                    <button id="catalogConfirmRun" type="button" class="btn btn-danger btn-sm"><i class="ti ti-check" aria-hidden="true"></i><span>Continue</span></button>
                </div>
            </div>
        </div>
    </div>
</div>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<script>window.SCHOOL_SALES_CATALOG_BOOTSTRAP = <?= json_encode($catalogBootstrap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;</script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/school-sales-catalog.js?v=3"></script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/school-sales-inventory-admin.js?v=6"></script>
<?php paymentUserGuideDrawer('accounting_admin', 'school_sales_catalog'); ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
