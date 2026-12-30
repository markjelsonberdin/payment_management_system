<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();
requirePaymentPermission('billing.bulk.view');

$roleKey = getCurrentUserRoleKey();
$canIndividual = paymentEffectivePermission($roleKey, 'billing.individual.process');
$canPreview = paymentEffectivePermission($roleKey, 'billing.bulk.preview');
$canCreate = paymentEffectivePermission($roleKey, 'billing.bulk.create');
$canProcess = paymentEffectivePermission($roleKey, 'billing.bulk.process') && $canCreate;
$canRetry = $canProcess && paymentEffectivePermission($roleKey, 'billing.bulk.retry');
$canApprove = paymentEffectivePermission($roleKey, 'billing.bulk.approve');
$canCreditRequest = paymentEffectivePermission($roleKey, 'billing.correction.request');

$requestedTab = strtolower(trim((string) ($_GET['tab'] ?? 'bulk')));
$startIndividual = ($requestedTab === 'individual' && $canIndividual);
$startCredits = ($requestedTab === 'credits' && $canCreditRequest);

$activeModule = 'payment';
$activePage = 'accounting/student-billing-invoicing';
$pageTitle = 'Student Billing & Invoicing';
$extraHeadCss = [
    BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=9',
    BASE_URL . '/modules/payment/assets/css/ready-to-bill.css?v=3',
];
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Student Billing & Invoicing', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<main class="container-fluid payment-page pms-ui accounting-dashboard py-4">
<section class="ready-billing p-0" id="readyBilling" aria-label="Student billing workspace"
    data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/ready-to-bill.php', ENT_QUOTES, 'UTF-8') ?>"
    data-individual-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/published-schedule-billing.php', ENT_QUOTES, 'UTF-8') ?>"
    data-search-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/search-student.php', ENT_QUOTES, 'UTF-8') ?>"
    data-soa-url="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/view-soa.php', ENT_QUOTES, 'UTF-8') ?>"
    data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>"
    data-individual="<?= $canIndividual ? '1' : '0' ?>"
    data-preview="<?= $canPreview ? '1' : '0' ?>"
    data-process="<?= $canProcess ? '1' : '0' ?>"
    data-retry="<?= $canRetry ? '1' : '0' ?>"
    data-approve="<?= $canApprove ? '1' : '0' ?>">

    <!-- 1. Compact MIS/Stitch Header -->
    <header class="mgr-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-calculator" aria-hidden="true"></i></span>
            <div>
                <div class="mgr-header__title-row">
                    <h1>Student Billing &amp; Invoicing</h1>
                    <span class="mgr-code-pill">Accounting Officer</span>
                </div>
                <p class="mgr-header__sub">Prepare Bulk Billing runs for Manager approval or assess individual students from active published fee schedules.</p>
            </div>
        </div>
        <div class="mgr-header__actions">
            <?php paymentUserGuideButton('accounting_officer', 'student_billing'); ?>
            <span class="mgr-status-pill is-success" id="rbTerm">Loading open academic term…</span>
            <button type="button" class="accounting-dashboard__refresh-button" id="rbReload">
                <i class="ti ti-refresh" aria-hidden="true"></i>
                <span>Refresh</span>
            </button>
        </div>
    </header>

    <!-- 2. 3 Compact Term Billing KPI Cards (3px top accent) -->
    <section class="accounting-dashboard__kpis" aria-label="Term billing totals">
        <article class="accounting-kpi">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Waiting to be Billed</span>
                <span class="accounting-kpi__icon"><i class="ti ti-users" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="rbWaiting">—</p>
            <div class="accounting-kpi__foot"><span>Active open term</span></div>
        </article>
        <article class="accounting-kpi is-danger">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Needs Attention</span>
                <span class="accounting-kpi__icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="rbNeeds">—</p>
            <div class="accounting-kpi__foot"><span>Requires Registrar correction</span></div>
        </article>
        <article class="accounting-kpi is-success">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Already Billed This Term</span>
                <span class="accounting-kpi__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="rbBilled">—</p>
            <div class="accounting-kpi__foot"><span>Posted assessments</span></div>
        </article>
    </section>

    <!-- 3. Dual-Tab Navigation (Bulk Billing + Individual Student Billing) -->
    <section class="accounting-panel mb-4 py-0 px-3" aria-label="Billing modes">
        <ul class="nav mgr-tabs-underline border-bottom-0" id="billingModeTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link py-3 <?= ($startIndividual || $startCredits) ? '' : 'active' ?>" id="btnTabBulkBilling" data-bs-toggle="tab" data-bs-target="#tabBulkBilling" type="button" role="tab" aria-controls="tabBulkBilling" aria-selected="<?= ($startIndividual || $startCredits) ? 'false' : 'true' ?>">
                    <i class="ti ti-stack-2 me-1" aria-hidden="true"></i>Bulk Billing (Ready to Bill) <span class="mgr-code-pill ms-1">OR-05</span>
                </button>
            </li>
            <?php if ($canIndividual): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link py-3 <?= $startIndividual ? 'active' : '' ?>" id="btnTabIndividualBilling" data-bs-toggle="tab" data-bs-target="#tabIndividualBilling" type="button" role="tab" aria-controls="tabIndividualBilling" aria-selected="<?= $startIndividual ? 'true' : 'false' ?>">
                    <i class="ti ti-user-check me-1" aria-hidden="true"></i>Individual Student Billing
                </button>
            </li>
            <?php endif; ?>
            <?php if ($canCreditRequest): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link py-3 <?= $startCredits ? 'active' : '' ?>" id="btnTabStudentCredits" data-bs-toggle="tab" data-bs-target="#tabStudentCredits" type="button" role="tab" aria-controls="tabStudentCredits" aria-selected="<?= $startCredits ? 'true' : 'false' ?>">
                    <i class="ti ti-wallet me-1" aria-hidden="true"></i>Student Credit Applications <span class="mgr-code-pill ms-1">G-3</span>
                </button>
            </li>
            <?php endif; ?>
        </ul>
    </section>

    <div class="tab-content">
        <!-- TAB 1: BULK BILLING (READY TO BILL · OR-05) -->
        <div class="tab-pane fade <?= ($startIndividual || $startCredits) ? '' : 'show active' ?>" id="tabBulkBilling" role="tabpanel" aria-labelledby="btnTabBulkBilling">
            <section class="accounting-panel rb-workspace" aria-labelledby="rbSectionTitle">
                <div class="accounting-panel__heading flex-wrap">
                    <div>
                        <h2 id="rbSectionTitle">Waiting to be billed</h2>
                        <p>Select course/year groups to preview before submitting for Accounting Manager approval.</p>
                    </div>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="rbAttention"><i class="ti ti-alert-triangle" aria-hidden="true"></i><span>View Needs attention</span></button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="rbMissing"><i class="ti ti-plus" aria-hidden="true"></i><span>Supplemental / Add new fees</span></button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="rbWaitingView" hidden><i class="ti ti-users" aria-hidden="true"></i><span>Waiting to be billed</span></button>
                        <?php if ($canPreview && $canProcess): ?>
                            <button type="button" class="btn btn-outline-primary btn-sm rb-write" id="rbAll" disabled><i class="ti ti-eye" aria-hidden="true"></i><span>Preview all</span></button>
                        <?php else: ?>
                            <span class="mgr-status-pill is-neutral">View only</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="rb-tabs" role="tablist" aria-label="Student type">
                    <?php foreach (['New', 'Transferee', 'Returning', 'Continuing', 'All'] as $type): ?>
                        <button class="rb-tab" type="button" role="tab" id="rbTab<?= $type ?>" aria-controls="rbGroups" aria-selected="<?= $type === 'All' ? 'true' : 'false' ?>" tabindex="<?= $type === 'All' ? '0' : '-1' ?>" data-tab="<?= $type ?>"><?= $type ?> <span data-count="<?= $type ?>">—</span></button>
                    <?php endforeach; ?>
                </div>

                <form id="rbFilters" class="rb-filters" role="search">
                    <div>
                        <label for="rbSearch" class="form-label small fw-semibold">Find course or student</label>
                        <input class="form-control form-control-sm" id="rbSearch" name="search" maxlength="120" placeholder="Search course, name, or student number" autocomplete="off">
                    </div>
                    <div>
                        <label for="rbSince" class="form-label small fw-semibold">Joined since</label>
                        <input class="form-control form-control-sm" type="datetime-local" id="rbSince" name="joined_since">
                    </div>
                    <button class="btn btn-outline-primary btn-sm" type="submit"><i class="ti ti-filter" aria-hidden="true"></i><span>Filter</span></button>
                </form>

                <div id="rbGroups" role="tabpanel" aria-labelledby="rbTabAll" aria-busy="true"><p class="rb-muted" role="status">Loading students and published fee schedule…</p></div>
                <div id="rbPagination" class="rb-pagination mt-3"></div>

                <?php if ($canPreview && $canProcess): ?>
                <div class="mgr-decision-bar mt-4">
                    <div>
                        <strong class="d-block small" id="rbSelected">No groups selected</strong>
                        <small class="text-muted">No billing is posted until Accounting Manager approves the submitted snapshot.</small>
                    </div>
                    <button class="btn btn-primary btn-sm rb-write" id="rbSelectedPreview" type="button" disabled><i class="ti ti-eye-check" aria-hidden="true"></i><span>Preview selected groups</span></button>
                </div>
                <?php endif; ?>
                <p class="rb-footnote">Totals may vary based on prior One-Time fees. Full breakdown, exclusions, and duplicate checks appear in the preview.</p>
            </section>

            <!-- Bulk Billing Runs & Approval Status -->
            <section class="accounting-panel mt-4" aria-labelledby="rbRunsHeading">
                <div class="accounting-panel__heading flex-wrap">
                    <div>
                        <h2 id="rbRunsHeading">Bulk Billing Runs &amp; Approval Status</h2>
                        <p>Submitted runs require Accounting Manager approval within 7 calendar days before posting.</p>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <select class="form-select form-select-sm w-auto" id="rbRunStatusFilter" style="min-width:200px" aria-label="Filter runs by status">
                            <option value="">All statuses</option>
                            <option value="DRAFT">Draft</option>
                            <option value="SUBMITTED">Submitted</option>
                            <option value="RETURNED_FOR_CORRECTION">Returned for correction</option>
                            <option value="RESUBMITTED">Resubmitted</option>
                            <option value="APPROVED_PENDING_POSTING">Approved (pending posting)</option>
                            <option value="POSTED">Posted</option>
                            <option value="POSTING_FAILED">Posting failed</option>
                            <option value="EXPIRED">Expired</option>
                            <option value="CANCELLED">Cancelled</option>
                        </select>
                        <button type="button" class="btn btn-outline-primary btn-sm" id="rbRefreshRuns"><i class="ti ti-refresh" aria-hidden="true"></i><span>Refresh runs</span></button>
                    </div>
                </div>
                <div id="rbRunsList" aria-live="polite"><p class="rb-muted">Loading Bulk Billing runs…</p></div>
            </section>

            <section class="accounting-panel mt-4" aria-label="Billing history">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                    <div>
                        <h2 class="h6 fw-bold mb-1">Payment &amp; Billing History</h2>
                        <p class="small text-muted mb-0">Open a course group to inspect individual Statements of Account or view the full payment ledger.</p>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <a href="<?= BASE_URL ?>/modules/payment/pages/accounting/payment-history-ledger-system.php" class="btn btn-outline-primary btn-sm"><i class="ti ti-history" aria-hidden="true"></i><span>Payment history</span></a>
                        <?php if ($canApprove): ?>
                            <a href="<?= BASE_URL ?>/modules/payment/pages/accounting_manager/bulk-billing-approvals.php" class="btn btn-primary btn-sm"><i class="ti ti-checklist" aria-hidden="true"></i><span>Manager Approval Queue</span></a>
                        <?php endif; ?>
                    </div>
                </div>
            </section>
            <div id="rbConfirmedRequests"></div>
        </div>

        <!-- TAB 2: INDIVIDUAL STUDENT BILLING (published-schedule-billing.php) -->
        <?php if ($canIndividual): ?>
        <div class="tab-pane fade <?= $startIndividual ? 'show active' : '' ?>" id="tabIndividualBilling" role="tabpanel" aria-labelledby="btnTabIndividualBilling">
            <div class="row g-4 align-items-start">
                <!-- Left (5 cols): Find Student & Academic Context -->
                <div class="col-12 col-xl-5">
                    <section class="accounting-panel">
                        <div class="accounting-panel__heading">
                            <div>
                                <h2>Find Student &amp; Academic Context</h2>
                                <p>Look up a student by canonical Student Number (e.g., S202600142) to pull Registrar context.</p>
                            </div>
                        </div>
                        <form id="indStudentSearchForm" class="mb-4">
                            <label for="indStudentSearch" class="form-label small fw-semibold">Student Number</label>
                            <div class="input-group input-group-sm">
                                <span class="input-group-text"><i class="ti ti-search" aria-hidden="true"></i></span>
                                <input type="text" id="indStudentSearch" class="form-control" maxlength="16" placeholder="S202600142" autocomplete="off" required>
                                <button type="submit" class="btn btn-primary" id="btnIndLookup"><i class="ti ti-search" aria-hidden="true"></i><span>Lookup Student</span></button>
                            </div>
                            <div class="form-text small">Uses canonical S + 9 digits format synchronized with Registrar.</div>
                        </form>

                        <div id="indStudentEmpty" class="mgr-modal-empty py-4">
                            <span class="mgr-modal-empty__icon"><i class="ti ti-user-search" aria-hidden="true"></i></span>
                            <h3>Search for a student</h3>
                            <p>Enter a student number above to inspect eligibility and preview active published fees.</p>
                        </div>

                        <div id="indStudentContextCard" class="d-none">
                            <div class="ss-action-strip mb-3">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                    <div>
                                        <div class="fw-bold" id="indCtxName">—</div>
                                        <small class="text-muted mgr-tabular" id="indCtxNumber">—</small>
                                    </div>
                                    <span class="mgr-status-pill is-success" id="indCtxStatus">Enrolled</span>
                                </div>
                                <div class="row g-2 small mt-2 pt-2 border-top">
                                    <div class="col-6"><span class="text-muted d-block">Program Code</span><strong id="indCtxProgram">—</strong></div>
                                    <div class="col-6"><span class="text-muted d-block">Year Level</span><strong id="indCtxYear">—</strong></div>
                                    <div class="col-6"><span class="text-muted d-block">Student Type</span><strong id="indCtxType">—</strong></div>
                                    <div class="col-6"><span class="text-muted d-block">Existing SOA</span><span id="indCtxSoa">Not yet billed</span></div>
                                </div>
                            </div>
                            <button type="button" class="btn btn-primary btn-sm w-100" id="btnIndPreview">
                                <i class="ti ti-eye me-1" aria-hidden="true"></i>Preview Published Fees
                            </button>
                        </div>
                    </section>
                </div>

                <!-- Right (7 cols): Published Fee Schedule Preview & Assessment -->
                <div class="col-12 col-xl-7">
                    <section class="accounting-panel">
                        <div class="accounting-panel__heading">
                            <div>
                                <h2>Published Fee Schedule Preview &amp; Assessment</h2>
                                <p>Review itemized Standard and One-Time fees for the Open academic term before generating billing.</p>
                            </div>
                        </div>
                        <div id="indPreviewPanel" aria-live="polite">
                            <div class="mgr-modal-empty py-5">
                                <span class="mgr-modal-empty__icon"><i class="ti ti-file-invoice" aria-hidden="true"></i></span>
                                <h3>No preview generated yet</h3>
                                <p>Look up a student on the left and click <strong>Preview Published Fees</strong> to inspect exact charges.</p>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($canCreditRequest): ?>
        <!-- TAB 3: STUDENT CREDIT APPLICATIONS (G-3 · OFFICER -> MANAGER) -->
        <div class="tab-pane fade <?= $startCredits ? 'show active' : '' ?>" id="tabStudentCredits" role="tabpanel" aria-labelledby="btnTabStudentCredits">
            <div id="officerStudentCreditsApp"
                 data-credit-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/student-credit-requests.php', ENT_QUOTES, 'UTF-8') ?>"
                 data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                <div class="row g-4">
                    <div class="col-12 col-xl-5">
                        <section class="accounting-panel">
                            <div class="accounting-panel__heading">
                                <div>
                                    <h2>Apply Student Credit to Unpaid Fee</h2>
                                    <p>Student Credit is never auto-applied. Select a student with available credit and submit a target fee application for Accounting Manager approval.</p>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="offCreditSearch" class="form-label small fw-semibold">Search Student with Credit</label>
                                <div class="input-group input-group-sm">
                                    <input type="text" class="form-control" id="offCreditSearch" placeholder="Student ID or name…">
                                    <button type="button" class="btn btn-outline-primary" id="btnOffCreditSearch"><i class="ti ti-search" aria-hidden="true"></i><span>Search</span></button>
                                </div>
                                <div id="offCreditStudentResults" class="mt-2 small" aria-live="polite"></div>
                            </div>
                            <form id="offCreditApplyForm" class="d-none">
                                <input type="hidden" id="offCreditStudentId">
                                <div class="p-3 rounded border mb-3 small" id="offCreditSelectedCard"></div>
                                <div class="mb-3">
                                    <label for="offCreditTargetItem" class="form-label small fw-semibold">Target Unpaid Billing Item</label>
                                    <select class="form-select form-select-sm" id="offCreditTargetItem" required></select>
                                </div>
                                <div class="row g-2 mb-3">
                                    <div class="col-6">
                                        <label for="offCreditAmount" class="form-label small fw-semibold">Amount to Apply (PHP)</label>
                                        <input type="text" class="form-control form-control-sm mgr-tabular" id="offCreditAmount" placeholder="0.00" required>
                                    </div>
                                    <div class="col-6">
                                        <label for="offCreditRef" class="form-label small fw-semibold">Authorization / Form Ref #</label>
                                        <input type="text" class="form-control form-control-sm" id="offCreditRef" maxlength="120" placeholder="e.g. CRF-2026-001" required>
                                    </div>
                                </div>
                                <div class="mb-3">
                                    <label for="offCreditReason" class="form-label small fw-semibold">Reason / Student Instruction</label>
                                    <textarea class="form-control form-control-sm" id="offCreditReason" rows="2" maxlength="500" placeholder="Document student request to apply credit to selected fee…" required></textarea>
                                </div>
                                <button type="submit" class="btn btn-primary btn-sm w-100" id="btnOffCreditSubmit">
                                    <i class="ti ti-send me-1" aria-hidden="true"></i>Submit Credit Application to Manager
                                </button>
                            </form>
                        </section>
                    </div>
                    <div class="col-12 col-xl-7">
                        <section class="accounting-panel">
                            <div class="accounting-panel__heading flex-wrap">
                                <div>
                                    <h2>Credit Application Requests</h2>
                                    <p>Track Manager approval and immutable ledger posting status.</p>
                                </div>
                                <button type="button" class="btn btn-outline-secondary btn-sm" id="btnOffCreditRefresh">
                                    <i class="ti ti-refresh me-1" aria-hidden="true"></i>Refresh
                                </button>
                            </div>
                            <div id="offCreditRequestsList" aria-live="polite">Loading credit applications…</div>
                        </section>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <dialog id="rbDialog" class="rb-dialog" aria-labelledby="rbDialogTitle">
        <div class="rb-dialog-content">
            <div class="rb-dialog-heading">
                <h2 id="rbDialogTitle" tabindex="-1"></h2>
                <button type="button" class="rb-close" aria-label="Close dialog">×</button>
            </div>
            <div id="rbDialogBody"></div>
            <div id="rbDialogActions" class="rb-dialog-actions"></div>
        </div>
    </dialog>
    <noscript><p class="rb-muted">JavaScript is required for the billing preview and approval workflow.</p></noscript>
</section>
</main>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/billing-invoicing.js?v=6"></script>
<?php if ($canCreditRequest): ?><script src="<?= BASE_URL ?>/modules/payment/assets/js/officer-student-credits.js?v=2"></script><?php endif; ?>
<?php paymentUserGuideDrawer('accounting_officer', 'student_billing'); ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
