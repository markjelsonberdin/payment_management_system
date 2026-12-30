<?php
declare(strict_types=1);

/*
 * New Fee Setup page (FS-T5b onward): one menu item, three tabs (Fee Schedule, Fee Catalogue,
 * Academic Terms), following the approved FS-T5a mockup (docs/payment-rebuild/04-ui/).
 *
 * - Behind PAYMENT_FEE_SETUP_TABS_ENABLED until FS-T10 passes. When the flag is off this page sends
 *   the user to the legacy page, which stays unchanged.
 * - FS-08: Accounting Admin only (fee.view). The Academic Terms tab also needs academic_term.manage
 *   (explicit grant). Every action is checked again by the API; hiding a button is not security.
 * - Owner rule (CLAUDE.md section 14): no banners and no inline alerts. Results and errors are shown
 *   with smsPopup.notify / smsPopup.confirm. The modals here are forms and confirmation dialogs.
 */

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/AccountingAdminNavigationValidator.php';
requireAuth();

if (!paymentFeeSetupTabsEnabled()) {
    header('Location: ' . BASE_URL . '/modules/payment/pages/accounting/fee-setup-configuration.php');
    exit;
}
requirePaymentPermission('fee.view');

$role = getCurrentUserRoleKey();
$canManageTerms = paymentEffectivePermission($role, 'academic_term.manage');
// FS-T7: the Fee Catalogue tab is readable with fee.view (already required above); changes need fee.manage.
$canManageFees = paymentEffectivePermission($role, 'fee.manage');
// FS-T8: activation needs fee.activate (explicit grant); the button is hidden without it, and the API refuses.
$canActivateFees = paymentEffectivePermission($role, 'fee.activate');
$navContext = AccountingAdminNavigationValidator::resolveFeeSetupContext($pdo ?? null, $_GET, $canManageTerms);
$initialTab = $navContext['initial_tab'];
$initialTermId = $navContext['initial_term_id'];

$pageTitle = 'Fee Setup';
$activeModule = 'payment';
$activePage = 'accounting/fee-setup';
$breadcrumbs = [
    ['label' => 'Accounting Admin', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Fee Setup', 'url' => null],
];
require_once ROOT_PATH . '/modules/payment/includes/payment-ui-assets.php';
paymentUiUseSharedCss(['css/accounting-admin-dashboard.css?v=7', 'css/fee-setup-tabs.css?v=11']);
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
require_once ROOT_PATH . '/includes/layout-start.php';
$e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>
<?php renderBreadcrumbs($breadcrumbs); ?>

<div class="container-fluid payment-page accounting-dashboard py-4" id="feeSetupPage"
     data-terms-api="<?= $e(BASE_URL . '/modules/payment/api/accounting/academic-terms.php') ?>"
     data-can-manage-terms="<?= $canManageTerms ? '1' : '0' ?>"
     data-catalogue-api="<?= $e(BASE_URL . '/modules/payment/api/accounting/fee-catalog.php') ?>"
     data-can-manage-fees="<?= $canManageFees ? '1' : '0' ?>"
     data-schedule-api="<?= $e(BASE_URL . '/modules/payment/api/accounting/fee-schedule.php') ?>"
     data-can-activate-fees="<?= $canActivateFees ? '1' : '0' ?>"
     data-initial-tab="<?= $e($initialTab) ?>"
     data-tab-fallback="<?= $e((string) ($navContext['tab_fallback_reason'] ?? '')) ?>"
     data-initial-term-id="<?= $initialTermId !== null ? $e((string) $initialTermId) : '' ?>">
    <!-- FS-UI-R1 + Stitch page shell: MIS icon-tile header with context-aware tab actions. -->
    <header class="mgr-header fs-page-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-adjustments-horizontal" aria-hidden="true"></i></span>
            <div>
                <div class="mgr-header__title-row">
                    <h1 class="payment-page-title">Fee Setup</h1>
                    <span class="mgr-code-pill">Accounting Admin</span>
                </div>
                <p class="mgr-header__sub">Configure term fee schedules, manage the fee catalogue, and control academic term lifecycles.</p>
            </div>
        </div>
        <div class="mgr-header__actions d-flex align-items-center gap-2 flex-wrap">
            <?php paymentUserGuideButton('accounting_admin', 'fee_setup'); ?>
            <div class="payment-page-actions" id="termsPageActions" hidden>
                <button type="button" class="btn btn-primary" data-action="create-ay"><i class="ti ti-plus" aria-hidden="true"></i>Add academic year</button>
            </div>
            <div class="payment-page-actions" id="schedulePageActions" hidden>
                <!-- Primary only while the term has no versions; fee-setup-schedule.js switches the style. -->
                <button type="button" class="btn btn-outline-primary" id="schCopyBtn" data-sch-action="copy"><i class="ti ti-copy" aria-hidden="true"></i>Copy schedule</button>
            </div>
            <div class="payment-page-actions" id="cataloguePageActions" hidden>
                <button type="button" class="btn btn-primary" data-cat-action="add-group"><i class="ti ti-plus" aria-hidden="true"></i>Add group</button>
                <div class="dropdown">
                    <button type="button" class="btn btn-outline-primary dropdown-toggle" id="catMoreBtn" data-bs-toggle="dropdown" aria-expanded="false"><i class="ti ti-dots-vertical" aria-hidden="true"></i>More</button>
                    <ul class="dropdown-menu dropdown-menu-end fs-menu" aria-labelledby="catMoreBtn">
                        <li><button type="button" class="dropdown-item" data-cat-action="codes"><i class="ti ti-code me-2" aria-hidden="true"></i>Program codes</button></li>
                        <li><button type="button" class="dropdown-item" data-cat-action="priority"><i class="ti ti-list-numbers me-2" aria-hidden="true"></i>Set payment priority</button></li>
                    </ul>
                </div>
            </div>
        </div>
    </header>

    <ul class="nav fs-tabs" role="tablist">
        <li class="nav-item" role="presentation"><button class="nav-link<?= $initialTab === 'terms' ? ' active' : '' ?>" type="button" role="tab" id="tabbtn-terms" data-tab="terms" aria-controls="tab-terms" aria-selected="<?= $initialTab === 'terms' ? 'true' : 'false' ?>" tabindex="<?= $initialTab === 'terms' ? '0' : '-1' ?>" aria-label="Academic Terms"><span class="fs-step-num" aria-hidden="true">1</span><i class="ti ti-calendar-event" aria-hidden="true"></i><span class="fs-tab-label"><span class="fs-tab-prefix">Academic </span>Terms</span></button></li>
        <li class="nav-item" role="presentation"><button class="nav-link<?= $initialTab === 'catalogue' ? ' active' : '' ?>" type="button" role="tab" id="tabbtn-catalogue" data-tab="catalogue" aria-controls="tab-catalogue" aria-selected="<?= $initialTab === 'catalogue' ? 'true' : 'false' ?>" tabindex="<?= $initialTab === 'catalogue' ? '0' : '-1' ?>" aria-label="Fee Catalogue"><span class="fs-step-num" aria-hidden="true">2</span><i class="ti ti-category" aria-hidden="true"></i><span class="fs-tab-label"><span class="fs-tab-prefix">Fee </span>Catalogue</span></button></li>
        <li class="nav-item" role="presentation"><button class="nav-link<?= $initialTab === 'schedule' ? ' active' : '' ?>" type="button" role="tab" id="tabbtn-schedule" data-tab="schedule" aria-controls="tab-schedule" aria-selected="<?= $initialTab === 'schedule' ? 'true' : 'false' ?>" tabindex="<?= $initialTab === 'schedule' ? '0' : '-1' ?>" aria-label="Fee Schedule"><span class="fs-step-num" aria-hidden="true">3</span><i class="ti ti-list-details" aria-hidden="true"></i><span class="fs-tab-label"><span class="fs-tab-prefix">Fee </span>Schedule</span></button></li>
    </ul>

    <!-- Step 1: Academic Terms -->
    <section id="tab-terms" role="tabpanel" aria-labelledby="tabbtn-terms"<?= $initialTab !== 'terms' ? ' hidden' : '' ?>>
        <?php if (!$canManageTerms): ?>
            <div class="fs-card"><div class="payment-empty-state">
                <i class="ti ti-lock" aria-hidden="true"></i>
                <p class="fw-semibold mb-1">You cannot manage academic terms</p>
                <p class="mb-0">Ask the MIS Admin to grant the Academic Terms permission to Accounting Admin.</p>
            </div></div>
        <?php else: ?>
            <div class="fs-toolbar-sticky fs-toolbar" id="termsToolbar" hidden>
                <div class="payment-filter-bar">
                    <div>
                        <label class="form-label" for="fAy">Academic Year</label>
                        <input class="form-control" id="fAy" type="search" placeholder="Search, e.g. 2026" autocomplete="off">
                    </div>
                    <div>
                        <label class="form-label" for="fStatus">Term status</label>
                        <select class="form-select" id="fStatus">
                            <option value="">All statuses</option>
                            <option value="UPCOMING">Upcoming</option><option value="OPEN">Open</option>
                            <option value="CLOSED">Closed</option><option value="ARCHIVED">Archived</option>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="fSort">Sort</label>
                        <select class="form-select" id="fSort"><option value="new">Newest first</option><option value="old">Oldest first</option></select>
                    </div>
                </div>
            </div>
            <div id="ayLoading"><div class="fs-skeleton-list" role="status"><span class="visually-hidden">Loading…</span><div class="fs-skeleton-row" aria-hidden="true"><span></span><span></span><span></span></div><div class="fs-skeleton-row" aria-hidden="true"><span></span><span></span><span></span></div><div class="fs-skeleton-row" aria-hidden="true"><span></span><span></span><span></span></div></div></div>
            <div id="ayList" aria-live="polite"></div>
            <div id="ayEmpty" class="fs-empty" hidden>
                <p class="fs-meta">No academic years yet. Add one, then add its terms.</p>
                <button type="button" class="btn btn-sm btn-outline-primary" data-action="create-ay"><i class="ti ti-plus" aria-hidden="true"></i>Add academic year</button>
            </div>
            <div id="ayLoadFailed" class="fs-empty" hidden>
                <p class="fs-meta">Academic years could not be loaded.</p>
                <button type="button" class="btn btn-sm btn-outline-primary" data-action="reload"><i class="ti ti-refresh" aria-hidden="true"></i>Retry</button>
            </div>
        <?php endif; ?>
    </section>

    <!-- Step 2: Fee Catalogue (FS-T7): groups, breakdowns, priority, order, program codes. -->
    <section id="tab-catalogue" role="tabpanel" aria-labelledby="tabbtn-catalogue"<?= $initialTab !== 'catalogue' ? ' hidden' : '' ?>>
        <div class="fs-toolbar-sticky fs-toolbar-row">
            <div class="form-check form-switch m-0" title="Show archived groups and breakdowns. Changes here apply to new drafts only; active schedules and bills keep their names and amounts.">
                <input class="form-check-input" type="checkbox" id="showArchived">
                <label class="form-check-label" for="showArchived">Show archived</label>
            </div>
        </div>
        <div id="catalogueLoading"><div class="fs-skeleton-list" role="status"><span class="visually-hidden">Loading…</span><div class="fs-skeleton-row" aria-hidden="true"><span></span><span></span><span></span></div><div class="fs-skeleton-row" aria-hidden="true"><span></span><span></span><span></span></div><div class="fs-skeleton-row" aria-hidden="true"><span></span><span></span><span></span></div></div></div>
        <div id="catalogueFailed" class="fs-empty" hidden><p class="fs-meta">The fee catalogue could not be loaded.</p>
            <button type="button" class="btn btn-sm btn-outline-primary" data-cat-action="reload"><i class="ti ti-refresh" aria-hidden="true"></i>Retry</button></div>
        <div id="catalogueBody" aria-live="polite"></div>
    </section>

    <!-- Step 3: Fee Schedule (FS-T8, frames 1-2): term bar, group versions, drafts, activation. -->
    <section id="tab-schedule" role="tabpanel" aria-labelledby="tabbtn-schedule"<?= $initialTab !== 'schedule' ? ' hidden' : '' ?>>
        <div class="fs-toolbar-sticky fs-termbar">
            <div class="fs-termbar-fields">
                <div><label for="tbTerm">Term</label><select class="form-select form-select-sm" id="tbTerm"></select></div>
                <span id="tbStatus"></span>
            </div>
            <span class="fs-termbar-hint" id="tbHint"></span>
        </div>
        <div id="scheduleLoading"><div class="fs-skeleton-list" role="status"><span class="visually-hidden">Loading…</span><div class="fs-skeleton-row" aria-hidden="true"><span></span><span></span><span></span></div><div class="fs-skeleton-row" aria-hidden="true"><span></span><span></span><span></span></div><div class="fs-skeleton-row" aria-hidden="true"><span></span><span></span><span></span></div></div></div>
        <div id="scheduleBody" aria-live="polite"></div>
    </section>
</div>

<?php if ($canManageTerms): ?>
<!-- ============ Academic Year form ============ -->
<div class="modal fade fs-dialog" id="ayModal" tabindex="-1" aria-labelledby="ayModalTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered fs-w-sm"><div class="modal-content">
        <div class="modal-header"><div><h2 class="modal-title" id="ayModalTitle">Add academic year</h2></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" title="Close"></button></div>
        <div class="modal-body">
            <div class="mb-3">
                <label class="form-label" for="ayLabel">Academic Year <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label>
                <input class="form-control" id="ayLabel" placeholder="2027-2028" maxlength="9" autocomplete="off">
                <div class="pms-field-error" id="ayLabelErr" hidden></div>
                <div class="fs-lock-hint" id="ayLabelLock" hidden><i class="ti ti-lock" aria-hidden="true"></i><span></span></div>
            </div>
            <div class="row g-3 mb-3">
                <div class="col-sm-6"><label class="form-label" for="ayStart">Start date <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label><input class="form-control" id="ayStart" type="date"></div>
                <div class="col-sm-6"><label class="form-label" for="ayEnd">End date <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label><input class="form-control" id="ayEnd" type="date"></div>
                <div class="col-12"><div class="pms-field-error" id="ayDateErr" hidden></div></div>
                <div class="col-12"><div class="fs-lock-hint" id="ayDatesHint" hidden><i class="ti ti-info-circle" aria-hidden="true"></i><span>Dates can change only if every term stays inside the new range.</span></div></div>
            </div>
            <div class="mb-3"><label class="form-label" for="ayDesc">Description <span class="fs-optional">(optional)</span></label><textarea class="form-control" id="ayDesc" rows="2" maxlength="500"></textarea></div>
            <div id="ayReasonWrap" hidden><label class="form-label" for="ayReason">Reason <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label><textarea class="form-control" id="ayReason" rows="3" maxlength="500" placeholder="Why is this changing?"></textarea></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i>Cancel</button>
            <button type="button" class="btn btn-primary" id="aySave" data-label="Save" data-busy="Saving…" data-icon="ti-device-floppy"><i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save</button></div>
    </div></div>
</div>

<!-- ============ Term form ============ -->
<div class="modal fade fs-dialog" id="termModal" tabindex="-1" aria-labelledby="termModalTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered fs-w-md"><div class="modal-content">
        <div class="modal-header"><div><h2 class="modal-title" id="termModalTitle">Add term</h2></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" title="Close"></button></div>
        <div class="modal-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="tAy">Academic Year <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label>
                    <select class="form-select" id="tAy"></select>
                    <div class="fs-lock-hint" data-lock="ay" hidden><i class="ti ti-lock" aria-hidden="true"></i><span></span></div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="tSem">Semester <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label>
                    <select class="form-select" id="tSem"><option value="1st">1st Semester</option><option value="2nd">2nd Semester</option><option value="Summer">Summer</option></select>
                    <div class="fs-lock-hint" data-lock="sem" hidden><i class="ti ti-lock" aria-hidden="true"></i><span></span></div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="tName">Term name <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label>
                    <input class="form-control" id="tName" maxlength="100" placeholder="1st Semester, AY 2027-2028" autocomplete="off">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="tStart">Start date <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label>
                    <input class="form-control" id="tStart" type="date">
                    <div class="fs-lock-hint" data-lock="start" hidden><i class="ti ti-lock" aria-hidden="true"></i><span></span></div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="tEnd">End date <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label>
                    <input class="form-control" id="tEnd" type="date">
                    <div class="fs-lock-hint" data-lock="end" hidden><i class="ti ti-lock" aria-hidden="true"></i><span></span></div>
                </div>
                <div class="col-12"><div class="pms-field-error" id="tDateErr" hidden></div></div>
                <div class="col-12">
                    <label class="form-label" for="tDesc">Description <span class="fs-optional">(optional)</span></label>
                    <textarea class="form-control" id="tDesc" rows="2" maxlength="500"></textarea>
                </div>
                <div class="col-12" id="tReasonWrap" hidden>
                    <label class="form-label" for="tReason">Reason <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label>
                    <textarea class="form-control" id="tReason" rows="3" maxlength="500" placeholder="Why is this changing?"></textarea>
                </div>
            </div>
            <p class="fs-dialog-sub mb-0 mt-3" id="tHelp">Dates are calendar days in Manila time. Start and end days are included.</p>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i>Cancel</button>
            <button type="button" class="btn btn-primary" id="termSave" data-label="Save" data-busy="Saving…" data-icon="ti-device-floppy"><i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save</button></div>
    </div></div>
</div>

<!-- ============ Open term: confirmation summary (J5.43). FS-UI-R1 dialog anatomy: title, context line, body, footer. ============ -->
<div class="modal fade fs-dialog" id="openModal" tabindex="-1" aria-labelledby="openModalTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable fs-w-md"><div class="modal-content">
        <div class="modal-header"><div><h2 class="modal-title" id="openModalTitle">Open this term?</h2><p class="fs-dialog-context" id="openKicker"></p></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" title="Close"></button></div>
        <div class="modal-body">
            <dl class="fs-summary" id="openSummary"></dl>
            <div class="fs-section-title">Checks</div>
            <ul class="fs-checks" id="openChecks" aria-live="polite"></ul>
            <p class="fs-dialog-note mt-3 mb-0" id="openNote">Opening lets Accounting activate fees and start billing for this term. Only one term can be open at a time.</p>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" id="openCancel"><i class="ti ti-x" aria-hidden="true"></i>Cancel</button>
            <button type="button" class="btn btn-primary" id="openConfirm" data-label="Open term" data-busy="Opening…" data-icon="ti-door-enter"><i class="ti ti-door-enter me-1" aria-hidden="true"></i>Open term</button></div>
    </div></div>
</div>

<!-- ============ Close term (J5.24-J5.26, OR-07) ============ -->
<div class="modal fade fs-dialog" id="closeModal" tabindex="-1" aria-labelledby="closeModalTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable fs-w-md"><div class="modal-content">
        <div class="modal-header"><div><h2 class="modal-title" id="closeModalTitle">Close this term?</h2><p class="fs-dialog-context" id="closeKicker"></p></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" title="Close"></button></div>
        <div class="modal-body">
            <dl class="fs-summary" id="closeSummary"></dl>
            <div class="fs-section-title" id="closeChecksTitle">Checks</div>
            <ul class="fs-checks" id="closeBlockers" aria-live="polite"></ul>
            <p id="closeBlockedNote" class="fs-dialog-note mt-2 mb-0" hidden>Close term turns on when every item above is finished. Unpaid student balances do not block closing.</p>
            <div id="closeInputs" class="mt-3">
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="closeAssessed">
                    <label class="form-check-label" for="closeAssessed">I confirm every enrolled student in this term has been assessed. <span class="fs-required">*</span></label>
                    <div class="fs-lock-hint">Needed until the Registrar enrollment list is connected. Your confirmation is recorded.</div>
                </div>
                <label class="form-label" for="closeReason">Reason <span class="fs-required">*</span></label>
                <textarea class="form-control" id="closeReason" rows="3" maxlength="500" placeholder="Why is this term being closed?"></textarea>
            </div>
            <p class="fs-dialog-note mt-3 mb-0"><strong>Closing is permanent.</strong> A closed term cannot be opened again. Its fees can no longer change, and no new assessments or billing can be made for it. Payments on unpaid balances still continue.</p>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i>Cancel</button>
            <button type="button" class="btn btn-danger" id="closeConfirm" data-label="Close term" data-busy="Closing…" data-icon="ti-lock"><i class="ti ti-lock me-1" aria-hidden="true"></i>Close term</button></div>
    </div></div>
</div>

<!-- ============ Archive term (J5.28, OR-12) ============ -->
<div class="modal fade fs-dialog" id="archiveModal" tabindex="-1" aria-labelledby="archiveModalTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable fs-w-md"><div class="modal-content">
        <div class="modal-header"><div><h2 class="modal-title" id="archiveModalTitle">Archive this term?</h2><p class="fs-dialog-context" id="archiveKicker"></p></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" title="Close"></button></div>
        <div class="modal-body">
            <dl class="fs-summary" id="archiveSummary"></dl>
            <p class="fs-dialog-note mt-3 mb-0" id="archiveRetireNote" hidden><strong id="archiveRetireTitle"></strong> <span id="archiveRetireText"></span></p>
            <div class="mt-3"><label class="form-label" for="archiveReason">Reason <span class="fs-required">*</span></label>
                <textarea class="form-control" id="archiveReason" rows="3" maxlength="500" placeholder="Why is this term being archived?"></textarea></div>
            <p class="fs-dialog-note mt-3 mb-0"><strong>Archiving is permanent.</strong> An archived term cannot be restored or changed. It stays visible as history; nothing is deleted.</p>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i>Cancel</button>
            <button type="button" class="btn btn-danger" id="archiveConfirm" data-label="Archive term" data-busy="Archiving…" data-icon="ti-archive"><i class="ti ti-archive me-1" aria-hidden="true"></i>Archive term</button></div>
    </div></div>
</div>

<!-- ============ Archive academic year (J5.16, owner 2026-11-14). Same anatomy as Archive term. ============ -->
<div class="modal fade fs-dialog" id="ayArchiveModal" tabindex="-1" aria-labelledby="ayArchiveTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable fs-w-md"><div class="modal-content">
        <div class="modal-header"><div><h2 class="modal-title" id="ayArchiveTitle">Archive this academic year?</h2><p class="fs-dialog-context" id="ayArchiveKicker"></p></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" title="Close"></button></div>
        <div class="modal-body">
            <dl class="fs-summary" id="ayArchiveSummary"></dl>
            <div class="fs-section-title">Checks</div>
            <ul class="fs-checks" id="ayArchiveChecks"></ul>
            <div class="mt-3"><label class="form-label" for="ayArchiveReason">Reason <span class="fs-required">*</span></label>
                <textarea class="form-control" id="ayArchiveReason" rows="3" maxlength="500" placeholder="Why is this academic year being archived?"></textarea></div>
            <p class="fs-dialog-note mt-3 mb-0"><strong>Archiving is permanent.</strong> An archived academic year cannot be restored, changed, or given new terms. The year and its terms stay visible as history; nothing is deleted.</p>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i>Cancel</button>
            <button type="button" class="btn btn-danger" id="ayArchiveConfirm" data-label="Archive year" data-busy="Archiving…" data-icon="ti-archive"><i class="ti ti-archive me-1" aria-hidden="true"></i>Archive year</button></div>
    </div></div>
</div>

<!-- ============ Term details and status history (J5.33) ============ -->
<div class="offcanvas offcanvas-end fs-panel" tabindex="-1" id="detailsPanel" aria-labelledby="detailsTitle">
    <div class="offcanvas-header"><div><h2 class="offcanvas-title h5" id="detailsTitle"></h2><p class="fs-dialog-context" id="detailsContext"></p></div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close" title="Close"></button></div>
    <div class="offcanvas-body">
        <div class="d-flex align-items-center gap-2 mb-3" id="detailsBadges"></div>
        <dl class="fs-summary" id="detailsSummary"></dl>
        <div class="fs-section-title">Status history</div>
        <ul class="fs-history-list" id="detailsHistory"></ul>
        <p class="fs-meta mt-3 mb-0">History can't be edited or deleted.</p>
    </div>
    <div class="fs-panel-footer" id="detailsActions"></div>
</div>
<?php endif; ?>

<!-- ============ Fee Schedule: edit draft (FS-T8; FS-UI-R1 "Edit draft", 880px, no boxes inside) ============ -->
<div class="modal fade fs-dialog" id="draftModal" tabindex="-1" aria-labelledby="draftTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable fs-w-lg"><div class="modal-content">
        <div class="modal-header"><div><h2 class="modal-title" id="draftTitle">Edit draft</h2><p class="fs-dialog-context" id="draftKicker"></p></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" title="Close"></button></div>
        <div class="modal-body">
            <div class="fs-section-title">Applies to</div>
            <!-- FS-07: nothing is pre-selected on a new draft; "All" or "Choose" must be picked for each part. -->
            <div class="fs-applies">
                <div class="fs-applies-row" role="radiogroup" aria-labelledby="dProgLabel">
                    <span class="fs-applies-label" id="dProgLabel">Programs <span class="fs-required">*</span></span>
                    <div class="form-check form-check-inline m-0"><input class="form-check-input" type="radio" name="dProg" id="dProgAll"><label class="form-check-label" for="dProgAll">All</label></div>
                    <div class="form-check form-check-inline m-0"><input class="form-check-input" type="radio" name="dProg" id="dProgSome"><label class="form-check-label" for="dProgSome">Choose</label></div>
                    <div class="fs-chips" id="dProgChips"></div>
                </div>
                <div class="fs-applies-row" role="radiogroup" aria-labelledby="dYearLabel">
                    <span class="fs-applies-label" id="dYearLabel">Year levels <span class="fs-required">*</span></span>
                    <div class="form-check form-check-inline m-0"><input class="form-check-input" type="radio" name="dYear" id="dYearAll"><label class="form-check-label" for="dYearAll">All</label></div>
                    <div class="form-check form-check-inline m-0"><input class="form-check-input" type="radio" name="dYear" id="dYearSome"><label class="form-check-label" for="dYearSome">Choose</label></div>
                    <div class="fs-chips" id="dYearChips"></div>
                </div>
            </div>
            <div class="fs-section-title">Fees</div>
            <div class="fs-line-editor" id="dLines"></div>
            <div class="fs-line-foot"><div id="dAddWrap"></div>
                <div class="fs-total-row"><span>Total</span><strong id="dTotal">₱0.00</strong></div></div>
            <div class="pms-field-error mt-2" id="dValidationErr" hidden></div>
            <div class="mt-3"><label class="form-label" for="dReason">Reason <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label>
                <textarea class="form-control" id="dReason" rows="3" maxlength="500" placeholder="Why is this changing?"></textarea></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i>Cancel</button>
            <button type="button" class="btn btn-primary" id="dSave" data-busy="Saving…"><i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save draft</button></div>
    </div></div>
</div>

<!-- ============ Fee Schedule: activate (FS-UI-R1 "Activate", 640px) ============ -->
<div class="modal fade fs-dialog" id="activateModal" tabindex="-1" aria-labelledby="actTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable fs-w-md"><div class="modal-content">
        <div class="modal-header"><div><h2 class="modal-title" id="actTitle">Activate this draft?</h2><p class="fs-dialog-context" id="actKicker"></p></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" title="Close"></button></div>
        <div class="modal-body">
            <dl class="fs-summary" id="actSummary"></dl>
            <div class="fs-section-title">Checks</div>
            <ul class="fs-checks" id="actChecks" aria-live="polite"></ul>
            <p class="fs-dialog-note mt-3 mb-0" id="actNote">Activating does not bill anyone. Bills already made stay the same. <span id="actSupersede"></span></p>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" id="actCancel"><i class="ti ti-x" aria-hidden="true"></i>Cancel</button>
            <button type="button" class="btn btn-primary" id="actConfirm" data-busy="Activating…"><i class="ti ti-circle-check me-1" aria-hidden="true"></i>Activate</button></div>
    </div></div>
</div>

<!-- ============ Fee Schedule: archive a draft (permanent) ============ -->
<div class="modal fade fs-dialog" id="fsArchiveModal" tabindex="-1" aria-labelledby="fsArchiveTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered fs-w-md"><div class="modal-content">
        <div class="modal-header"><div><h2 class="modal-title" id="fsArchiveTitle">Archive this draft?</h2><p class="fs-dialog-context" id="fsArchiveKicker"></p></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" title="Close"></button></div>
        <div class="modal-body">
            <label class="form-label" for="fsArchiveReason">Reason <span class="fs-required">*</span></label>
            <textarea class="form-control" id="fsArchiveReason" rows="3" maxlength="500" placeholder="Why is this draft being archived?"></textarea>
            <p class="fs-dialog-note mt-3 mb-0"><strong>This is permanent.</strong> The draft stays in the history but can no longer be edited, activated, or restored. Make a new draft if needed.</p>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i>Cancel</button>
            <button type="button" class="btn btn-danger" id="fsArchiveConfirm" data-busy="Archiving…"><i class="ti ti-archive me-1" aria-hidden="true"></i>Archive draft</button></div>
    </div></div>
</div>

<!-- ============ Fee Schedule: version history drawer (480px, a list; no codes) ============ -->
<div class="offcanvas offcanvas-end fs-panel fs-panel-480" tabindex="-1" id="historyPanel" aria-labelledby="historyTitle">
    <div class="offcanvas-header"><div><h2 class="offcanvas-title h5" id="historyTitle">Version history</h2><p class="fs-dialog-context" id="historyContext"></p></div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close" title="Close"></button></div>
    <div class="offcanvas-body">
        <ul class="fs-history-list" id="historyRows"></ul>
        <p class="fs-meta mt-3 mb-0">History can't be edited.</p>
    </div>
</div>

<!-- ============ Copy Schedule (FS-T9; FS-UI-R1 "Copy schedule", 640px, 2 steps) ============ -->
<div class="modal fade fs-dialog" id="copyModal" tabindex="-1" aria-labelledby="copyTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable fs-w-md"><div class="modal-content">
        <div class="modal-header"><div><h2 class="modal-title" id="copyTitle">Copy schedule</h2>
            <p class="fs-dialog-context"><span class="fs-step is-current" id="copyStep1Label" aria-current="step"><span class="fs-step-no">1</span>Choose terms</span>
                <span aria-hidden="true">·</span> <span class="fs-step" id="copyStep2Label"><span class="fs-step-no">2</span>Review</span></p></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" title="Close"></button></div>
        <div class="modal-body">
            <div id="copyStep1">
                <div class="mb-3"><label class="form-label" for="cSource">Copy from <span class="fs-required">*</span></label>
                    <select class="form-select" id="cSource"></select>
                    <div class="fs-lock-hint">Closed or archived terms only. Suggested: the same semester of the previous year.</div></div>
                <div class="mb-3"><label class="form-label" for="cTarget">Copy into <span class="fs-required">*</span></label>
                    <select class="form-select" id="cTarget"></select>
                    <div class="fs-lock-hint">Upcoming or open terms only.</div></div>
                <label class="form-label" for="cReason">Reason <span class="fs-required">*</span></label>
                <textarea class="form-control" id="cReason" rows="3" maxlength="500" placeholder="Why is this schedule being copied?"></textarea>
            </div>
            <div id="copyStep2" hidden>
                <dl class="fs-summary" id="cSummary"></dl>
                <div class="fs-section-title" id="cWillTitle">Will be copied</div><ul class="fs-plain-list" id="cWill"></ul>
                <div class="fs-section-title" id="cSkipTitle">Skipped</div><ul class="fs-plain-list" id="cSkip"></ul>
                <p class="fs-dialog-note mt-3 mb-0">Nothing is activated. The copies are drafts you can edit. The source term is not changed.</p>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i>Cancel</button>
            <button type="button" class="btn btn-outline-secondary pms-btn-back" id="cBack" hidden><i class="ti ti-arrow-left" aria-hidden="true"></i>Back</button>
            <button type="button" class="btn btn-primary" id="cNext" data-busy="Checking…">Next<i class="ti ti-arrow-right" aria-hidden="true"></i></button>
            <button type="button" class="btn btn-primary" id="cCopy" data-busy="Copying…" hidden><i class="ti ti-copy me-1" aria-hidden="true"></i>Copy as drafts</button>
        </div>
    </div></div>
</div>

<!-- ============ Fee Catalogue: one form dialog for every catalogue action (FS-T7) ============ -->
<div class="modal fade fs-dialog" id="fcFormModal" tabindex="-1" aria-labelledby="fcFormTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered fs-w-sm"><div class="modal-content">
        <div class="modal-header"><div><h2 class="modal-title" id="fcFormTitle"></h2><p class="fs-dialog-context" id="fcFormKicker"></p></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" title="Close"></button></div>
        <div class="modal-body" id="fcFormBody"></div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i>Cancel</button>
            <button type="button" class="btn btn-primary" id="fcFormSubmit"><i class="ti ti-device-floppy" aria-hidden="true"></i>Save</button></div>
    </div></div>
</div>

<!-- ============ Program codes drawer (OD-2, OD-11) ============ -->
<div class="offcanvas offcanvas-end fs-panel" tabindex="-1" id="fcCodesPanel" aria-labelledby="fcCodesTitle">
    <div class="offcanvas-header"><div><h2 class="offcanvas-title h5" id="fcCodesTitle">Program codes</h2></div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close" title="Close"></button></div>
    <div class="offcanvas-body">
        <p class="fs-dialog-sub mt-0">The list of programs a fee can apply to, kept by Accounting Admin until the Registrar connection is ready. Year levels are fixed: 1, 2, 3, 4.</p>
        <div id="fcCodesList"></div>
        <?php if ($canManageFees): ?>
        <div class="fs-section-title">Add a program code</div>
        <div class="row g-2">
            <div class="col-5"><label class="form-label" for="fcCode">Code <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label><input class="form-control" id="fcCode" placeholder="BSIT" maxlength="60" autocomplete="off"></div>
            <div class="col-7"><label class="form-label" for="fcCodeName">Program name <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label><input class="form-control" id="fcCodeName" maxlength="150"></div>
            <div class="col-12"><label class="form-label" for="fcCodeReason">Reason <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label><input class="form-control" id="fcCodeReason" maxlength="500"></div>
            <div class="col-12"><div class="pms-field-error" id="fcCodeErr" hidden></div></div>
        </div>
        <div class="fs-lock-hint"><i class="ti ti-info-circle" aria-hidden="true"></i><span>Capital letters and numbers, no spaces, for example BSIT.</span></div>
        <?php endif; ?>
    </div>
    <?php if ($canManageFees): ?>
    <div class="fs-panel-footer"><button type="button" class="btn btn-sm btn-primary" id="fcCodeAdd" data-busy="Adding…"><i class="ti ti-plus me-1" aria-hidden="true"></i>Add code</button></div>
    <?php endif; ?>
</div>

<script src="<?= $e(BASE_URL . '/modules/payment/assets/js/fee-setup-common.js?v=4') ?>"></script>
<script src="<?= $e(BASE_URL . '/modules/payment/assets/js/fee-setup-tabs.js?v=6') ?>"></script>
<script src="<?= $e(BASE_URL . '/modules/payment/assets/js/fee-setup-catalogue.js?v=6') ?>"></script>
<script src="<?= $e(BASE_URL . '/modules/payment/assets/js/fee-setup-schedule.js?v=8') ?>"></script>
<script src="<?= $e(BASE_URL . '/modules/payment/assets/js/fee-setup-copy.js?v=3') ?>"></script>
<?php paymentUserGuideDrawer('accounting_admin', 'fee_setup'); ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
