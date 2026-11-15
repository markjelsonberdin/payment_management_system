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

$pageTitle = 'Fee Setup';
$activeModule = 'payment';
$activePage = 'accounting/fee-setup';
$breadcrumbs = [
    ['label' => 'Accounting Admin', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Fee Setup', 'url' => null],
];
require_once ROOT_PATH . '/modules/payment/includes/payment-ui-assets.php';
paymentUiUseSharedCss(['css/fee-setup-tabs.css?v=2']);
require_once ROOT_PATH . '/includes/layout-start.php';
$e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>
<?php renderBreadcrumbs($breadcrumbs); ?>

<div class="container-fluid payment-page py-4" id="feeSetupPage"
     data-terms-api="<?= $e(BASE_URL . '/modules/payment/api/accounting/academic-terms.php') ?>"
     data-can-manage-terms="<?= $canManageTerms ? '1' : '0' ?>"
     data-catalogue-api="<?= $e(BASE_URL . '/modules/payment/api/accounting/fee-catalog.php') ?>"
     data-can-manage-fees="<?= $canManageFees ? '1' : '0' ?>">
    <header class="payment-page-header">
        <div class="payment-page-header-text">
            <h1 class="h3 payment-page-title"><i class="ti ti-adjustments-dollar me-2" aria-hidden="true"></i>Fee Setup</h1>
            <p class="payment-page-lede">Set up academic years, terms, and the fee schedule for each term.</p>
        </div>
        <div class="payment-page-actions" id="termsPageActions" hidden>
            <button type="button" class="btn btn-outline-primary" data-action="create-term"><i class="ti ti-calendar-plus me-1" aria-hidden="true"></i>Add Term</button>
            <button type="button" class="btn btn-primary" data-action="create-ay"><i class="ti ti-plus me-1" aria-hidden="true"></i>Add Academic Year</button>
        </div>
        <div class="payment-page-actions" id="cataloguePageActions" hidden>
            <button type="button" class="btn btn-outline-secondary" data-cat-action="codes"><i class="ti ti-list me-1" aria-hidden="true"></i>Program codes</button>
            <button type="button" class="btn btn-outline-secondary" data-cat-action="priority"><i class="ti ti-sort-ascending-numbers me-1" aria-hidden="true"></i>Set payment priority</button>
            <button type="button" class="btn btn-primary" data-cat-action="add-group"><i class="ti ti-plus me-1" aria-hidden="true"></i>Add group</button>
        </div>
    </header>

    <ul class="nav fs-tabs" role="tablist">
        <li class="nav-item" role="presentation"><button class="nav-link" type="button" role="tab" id="tabbtn-schedule" data-tab="schedule" aria-controls="tab-schedule" aria-selected="false"><i class="ti ti-list-details" aria-hidden="true"></i>Fee Schedule</button></li>
        <li class="nav-item" role="presentation"><button class="nav-link" type="button" role="tab" id="tabbtn-catalogue" data-tab="catalogue" aria-controls="tab-catalogue" aria-selected="false"><i class="ti ti-category" aria-hidden="true"></i>Fee Catalogue</button></li>
        <li class="nav-item" role="presentation"><button class="nav-link active" type="button" role="tab" id="tabbtn-terms" data-tab="terms" aria-controls="tab-terms" aria-selected="true"><i class="ti ti-calendar-event" aria-hidden="true"></i>Academic Terms</button></li>
    </ul>

    <!-- Built in FS-T8. Until then the tab shows an empty state, not a banner. -->
    <section id="tab-schedule" class="fs-card" role="tabpanel" aria-labelledby="tabbtn-schedule" hidden>
        <div class="payment-empty-state"><i class="ti ti-list-details" aria-hidden="true"></i>
            <p class="fw-semibold mb-1">Fee Schedule</p>
            <p class="mb-0">Not available yet.</p></div>
    </section>
    <!-- Fee Catalogue (FS-T7): groups, breakdowns, priority, order, program codes. -->
    <section id="tab-catalogue" role="tabpanel" aria-labelledby="tabbtn-catalogue" hidden>
        <div class="fs-card fs-toolbar-row">
            <div class="form-check form-switch m-0">
                <input class="form-check-input" type="checkbox" id="showArchived">
                <label class="form-check-label" for="showArchived">Show archived groups and breakdowns</label>
            </div>
            <span class="fs-termbar-hint">Changes here apply to new drafts only. Active schedules and bills keep their names and amounts.</span>
        </div>
        <div id="catalogueLoading" class="fs-card"><div class="payment-empty-state"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span><p class="mb-0 mt-2">Loading the fee catalogue…</p></div></div>
        <div id="catalogueFailed" class="fs-card" hidden><div class="payment-empty-state"><i class="ti ti-cloud-off" aria-hidden="true"></i>
            <p class="fw-semibold mb-1">The fee catalogue could not be loaded</p><p class="mb-3">Nothing was changed. Check your connection, then try again.</p>
            <button type="button" class="btn btn-outline-primary" data-cat-action="reload"><i class="ti ti-refresh me-1" aria-hidden="true"></i>Try again</button></div></div>
        <div id="catalogueBody" aria-live="polite"></div>
    </section>

    <section id="tab-terms" role="tabpanel" aria-labelledby="tabbtn-terms">
        <?php if (!$canManageTerms): ?>
            <div class="fs-card"><div class="payment-empty-state">
                <i class="ti ti-lock" aria-hidden="true"></i>
                <p class="fw-semibold mb-1">You cannot manage academic terms</p>
                <p class="mb-0">Ask the MIS Admin to grant the Academic Terms permission to Accounting Admin.</p>
            </div></div>
        <?php else: ?>
            <div class="fs-card fs-toolbar" id="termsToolbar" hidden>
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
            <div id="ayLoading" class="fs-card"><div class="payment-empty-state">
                <span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
                <p class="mb-0 mt-2">Loading academic years…</p></div></div>
            <div id="ayList" aria-live="polite"></div>
            <div id="ayEmpty" class="fs-card" hidden>
                <div class="payment-empty-state">
                    <i class="ti ti-calendar-off" aria-hidden="true"></i>
                    <p class="fw-semibold mb-1">No academic years yet</p>
                    <p class="mb-3">Add an academic year first. Then add its terms.</p>
                    <button type="button" class="btn btn-primary" data-action="create-ay"><i class="ti ti-plus me-1" aria-hidden="true"></i>Add Academic Year</button>
                </div>
            </div>
            <div id="ayLoadFailed" class="fs-card" hidden>
                <div class="payment-empty-state">
                    <i class="ti ti-cloud-off" aria-hidden="true"></i>
                    <p class="fw-semibold mb-1">Academic years could not be loaded</p>
                    <p class="mb-3">Check your connection, then try again.</p>
                    <button type="button" class="btn btn-outline-primary" data-action="reload"><i class="ti ti-refresh me-1" aria-hidden="true"></i>Try again</button>
                </div>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php if ($canManageTerms): ?>
<!-- ============ Academic Year form ============ -->
<div class="modal fade fs-dialog" id="ayModal" tabindex="-1" aria-labelledby="ayModalTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><div><span class="fs-dialog-kicker">Academic Year</span><h2 class="modal-title" id="ayModalTitle">Add Academic Year</h2></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
            <div class="mb-3">
                <label class="form-label" for="ayLabel">Academic Year <span class="fs-required">*</span></label>
                <input class="form-control" id="ayLabel" placeholder="2027-2028" maxlength="9" autocomplete="off">
                <div class="fs-lock-hint" id="ayLabelLock" hidden><i class="ti ti-lock" aria-hidden="true"></i><span></span></div>
            </div>
            <div class="row g-3 mb-3">
                <div class="col-sm-6"><label class="form-label" for="ayStart">Start date <span class="fs-required">*</span></label><input class="form-control" id="ayStart" type="date"></div>
                <div class="col-sm-6"><label class="form-label" for="ayEnd">End date <span class="fs-required">*</span></label><input class="form-control" id="ayEnd" type="date"></div>
                <div class="col-12"><div class="fs-lock-hint" id="ayDatesHint" hidden><i class="ti ti-info-circle" aria-hidden="true"></i><span>Dates can change only if every term stays inside the new range.</span></div></div>
            </div>
            <div class="mb-3"><label class="form-label" for="ayDesc">Description</label><textarea class="form-control" id="ayDesc" rows="2" maxlength="500"></textarea></div>
            <div id="ayReasonWrap" hidden><label class="form-label" for="ayReason">Reason for change <span class="fs-required">*</span></label><textarea class="form-control" id="ayReason" rows="2" maxlength="500" placeholder="Why is this changing?"></textarea></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="button" class="btn btn-primary" id="aySave" data-label="Save" data-busy="Saving…" data-icon="ti-device-floppy"><i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save</button></div>
    </div></div>
</div>

<!-- ============ Term form ============ -->
<div class="modal fade fs-dialog" id="termModal" tabindex="-1" aria-labelledby="termModalTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
        <div class="modal-header"><div><span class="fs-dialog-kicker">Academic Term</span><h2 class="modal-title" id="termModalTitle">Add Term</h2></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="tAy">Academic Year <span class="fs-required">*</span></label>
                    <select class="form-select" id="tAy"></select>
                    <div class="fs-lock-hint" data-lock="ay" hidden><i class="ti ti-lock" aria-hidden="true"></i><span></span></div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="tSem">Semester <span class="fs-required">*</span></label>
                    <select class="form-select" id="tSem"><option value="1st">1st Semester</option><option value="2nd">2nd Semester</option><option value="Summer">Summer</option></select>
                    <div class="fs-lock-hint" data-lock="sem" hidden><i class="ti ti-lock" aria-hidden="true"></i><span></span></div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="tName">Term name <span class="fs-required">*</span></label>
                    <input class="form-control" id="tName" maxlength="100" placeholder="1st Semester, AY 2027-2028" autocomplete="off">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="tStart">Start date <span class="fs-required">*</span></label>
                    <input class="form-control" id="tStart" type="date">
                    <div class="fs-lock-hint" data-lock="start" hidden><i class="ti ti-lock" aria-hidden="true"></i><span></span></div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="tEnd">End date <span class="fs-required">*</span></label>
                    <input class="form-control" id="tEnd" type="date">
                    <div class="fs-lock-hint" data-lock="end" hidden><i class="ti ti-lock" aria-hidden="true"></i><span></span></div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="tDesc">Description / remarks</label>
                    <textarea class="form-control" id="tDesc" rows="2" maxlength="500"></textarea>
                </div>
                <div class="col-12" id="tReasonWrap" hidden>
                    <label class="form-label" for="tReason">Reason for change <span class="fs-required">*</span></label>
                    <textarea class="form-control" id="tReason" rows="2" maxlength="500" placeholder="Why is this changing?"></textarea>
                </div>
            </div>
            <p class="fs-dialog-sub mb-0 mt-3" id="tHelp">Dates are calendar days in Manila time. Start and end days are included.</p>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="button" class="btn btn-primary" id="termSave" data-label="Save" data-busy="Saving…" data-icon="ti-device-floppy"><i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save</button></div>
    </div></div>
</div>

<!-- ============ Open term: confirmation summary (J5.43) ============ -->
<div class="modal fade fs-dialog" id="openModal" tabindex="-1" aria-labelledby="openModalTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
        <div class="modal-header"><div><span class="fs-dialog-kicker" id="openKicker">Confirm</span><h2 class="modal-title" id="openModalTitle">Open this term?</h2></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
            <div class="fs-dialog-hero mb-3"><span class="fs-dialog-icon is-info" id="openIcon"><i class="ti ti-door-enter" aria-hidden="true"></i></span>
                <div><p class="fs-dialog-msg" id="openMsg">Opening lets Accounting activate fees and start billing for this term.</p>
                    <p class="fs-dialog-sub" id="openSub">Only one term can be open at a time. Check the details below.</p></div></div>
            <div class="fs-section-title">Term</div>
            <dl class="fs-summary" id="openSummary"></dl>
            <div class="fs-section-title">Checks</div>
            <ul class="fs-checks" id="openChecks"></ul>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" id="openCancel">Cancel</button>
            <button type="button" class="btn btn-primary" id="openConfirm" data-label="Yes, open term" data-busy="Opening…" data-icon="ti-door-enter"><i class="ti ti-door-enter me-1" aria-hidden="true"></i>Yes, open term</button></div>
    </div></div>
</div>

<!-- ============ Close term (J5.24-J5.26, OR-07) ============ -->
<div class="modal fade fs-dialog" id="closeModal" tabindex="-1" aria-labelledby="closeModalTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header"><div><span class="fs-dialog-kicker" id="closeKicker">Confirm</span><h2 class="modal-title" id="closeModalTitle">Close this term?</h2></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
            <div class="fs-dialog-hero mb-3"><span class="fs-dialog-icon" id="closeIcon"><i class="ti ti-lock" aria-hidden="true"></i></span>
                <div><p class="fs-dialog-msg" id="closeMsg"></p><p class="fs-dialog-sub" id="closeSub"></p></div></div>
            <dl class="fs-summary mb-0" id="closeSummary"></dl>
            <div class="fs-section-title" id="closeChecksTitle">Checks before closing</div>
            <ul class="fs-checks" id="closeBlockers"></ul>
            <div id="closeBlockedNote" class="fs-dialog-sub mt-2" hidden>The <strong>Yes, close term</strong> button turns on when every item above is finished.</div>
            <div id="closeInputs">
                <div class="fs-section-title">Confirm and give a reason</div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="closeAssessed">
                    <label class="form-check-label" for="closeAssessed">I confirm that every enrolled student in this term has been assessed.</label>
                    <div class="fs-lock-hint"><i class="ti ti-info-circle" aria-hidden="true"></i><span>Needed until the Registrar enrollment list is connected. Your confirmation is recorded.</span></div>
                </div>
                <label class="form-label" for="closeReason">Reason for closing <span class="fs-required">*</span></label>
                <textarea class="form-control mb-3" id="closeReason" rows="2" maxlength="500" placeholder="Why is this term being closed?"></textarea>
            </div>
            <div class="fs-dialog-note mt-3"><i class="ti ti-alert-octagon" aria-hidden="true"></i>
                <div><strong>Closing is permanent.</strong> A closed term cannot be opened again. Its fees can no longer change, and no new assessments or billing can be made for it. Payments on unpaid balances still continue.</div></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="button" class="btn btn-danger" id="closeConfirm" data-label="Yes, close term" data-busy="Closing…" data-icon="ti-lock"><i class="ti ti-lock me-1" aria-hidden="true"></i>Yes, close term</button></div>
    </div></div>
</div>

<!-- ============ Archive term (J5.28, OR-12) ============ -->
<div class="modal fade fs-dialog" id="archiveModal" tabindex="-1" aria-labelledby="archiveModalTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><div><span class="fs-dialog-kicker">Confirm</span><h2 class="modal-title" id="archiveModalTitle">Archive this term?</h2></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
            <div class="fs-dialog-hero mb-3"><span class="fs-dialog-icon is-warning"><i class="ti ti-archive" aria-hidden="true"></i></span>
                <div><p class="fs-dialog-msg" id="archiveMsg"></p><p class="fs-dialog-sub">The term stays visible as history. Nothing is deleted.</p></div></div>
            <div class="fs-dialog-note is-warning mb-3" id="archiveRetireNote" hidden><i class="ti ti-alert-triangle" aria-hidden="true"></i>
                <div><strong id="archiveRetireTitle"></strong> <span id="archiveRetireText"></span></div></div>
            <label class="form-label" for="archiveReason">Reason for archiving <span class="fs-required">*</span></label>
            <textarea class="form-control mb-3" id="archiveReason" rows="2" maxlength="500" placeholder="Why is this term being archived?"></textarea>
            <div class="fs-dialog-note"><i class="ti ti-alert-octagon" aria-hidden="true"></i>
                <div><strong>Archiving is permanent.</strong> An archived term cannot be restored or changed.</div></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="button" class="btn btn-danger" id="archiveConfirm" data-label="Yes, archive term" data-busy="Archiving…" data-icon="ti-archive"><i class="ti ti-archive me-1" aria-hidden="true"></i>Yes, archive term</button></div>
    </div></div>
</div>

<!-- ============ Archive academic year (J5.16, owner 2026-11-14). Not drawn in the FS-T5a mockup;
     built with the same parts as the Archive term dialog. ============ -->
<div class="modal fade fs-dialog" id="ayArchiveModal" tabindex="-1" aria-labelledby="ayArchiveTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><div><span class="fs-dialog-kicker">Confirm</span><h2 class="modal-title" id="ayArchiveTitle">Archive this academic year?</h2></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
            <div class="fs-dialog-hero mb-3"><span class="fs-dialog-icon is-warning"><i class="ti ti-archive" aria-hidden="true"></i></span>
                <div><p class="fs-dialog-msg" id="ayArchiveMsg"></p><p class="fs-dialog-sub">The year and its terms stay visible as history. Nothing is deleted.</p></div></div>
            <div class="fs-section-title">Academic year</div>
            <dl class="fs-summary mb-3" id="ayArchiveSummary"></dl>
            <div class="fs-section-title">Checks</div>
            <ul class="fs-checks mb-3" id="ayArchiveChecks"></ul>
            <label class="form-label" for="ayArchiveReason">Reason for archiving <span class="fs-required">*</span></label>
            <textarea class="form-control mb-3" id="ayArchiveReason" rows="2" maxlength="500" placeholder="Why is this academic year being archived?"></textarea>
            <div class="fs-dialog-note"><i class="ti ti-alert-octagon" aria-hidden="true"></i>
                <div><strong>Archiving is permanent.</strong> An archived academic year cannot be restored, changed, or given new terms.</div></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="button" class="btn btn-danger" id="ayArchiveConfirm" data-label="Yes, archive year" data-busy="Archiving…" data-icon="ti-archive"><i class="ti ti-archive me-1" aria-hidden="true"></i>Yes, archive year</button></div>
    </div></div>
</div>

<!-- ============ Term details and status history (J5.33) ============ -->
<div class="offcanvas offcanvas-end fs-panel" tabindex="-1" id="detailsPanel" aria-labelledby="detailsTitle">
    <div class="offcanvas-header"><div><span class="fs-dialog-kicker">Term details</span><h2 class="offcanvas-title h5" id="detailsTitle"></h2></div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button></div>
    <div class="offcanvas-body">
        <div class="d-flex align-items-center gap-2 mb-3" id="detailsBadges"></div>
        <dl class="fs-summary" id="detailsSummary"></dl>
        <div class="fs-section-title">Status history</div>
        <div class="table-responsive"><table class="table fs-history mb-0">
            <thead><tr><th>When</th><th>Action</th><th>By</th><th>Reason</th></tr></thead>
            <tbody id="detailsHistory"></tbody></table></div>
        <p class="fs-dialog-sub mt-2 mb-0">History is permanent. It cannot be edited or deleted.</p>
    </div>
    <div class="fs-panel-footer" id="detailsActions"></div>
</div>
<?php endif; ?>

<!-- ============ Fee Catalogue: one form dialog for every catalogue action (FS-T7) ============ -->
<div class="modal fade fs-dialog" id="fcFormModal" tabindex="-1" aria-labelledby="fcFormTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><div><span class="fs-dialog-kicker" id="fcFormKicker"></span><h2 class="modal-title" id="fcFormTitle"></h2></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body" id="fcFormBody"></div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="button" class="btn btn-primary" id="fcFormSubmit">Save</button></div>
    </div></div>
</div>

<!-- ============ Program codes drawer (OD-2, OD-11) ============ -->
<div class="offcanvas offcanvas-end fs-panel" tabindex="-1" id="fcCodesPanel" aria-labelledby="fcCodesTitle">
    <div class="offcanvas-header"><div><span class="fs-dialog-kicker">Fee Catalogue</span><h2 class="offcanvas-title h5" id="fcCodesTitle">Program codes</h2></div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button></div>
    <div class="offcanvas-body">
        <p class="fs-dialog-sub mt-0">The list of programs a fee can apply to, kept by Accounting Admin until the Registrar connection is ready. Year levels are fixed: 1, 2, 3, 4.</p>
        <div id="fcCodesList"></div>
        <?php if ($canManageFees): ?>
        <div class="fs-section-title">Add a program code</div>
        <div class="row g-2">
            <div class="col-5"><label class="form-label" for="fcCode">Code <span class="fs-required">*</span></label><input class="form-control" id="fcCode" placeholder="BSIT" maxlength="60" autocomplete="off"></div>
            <div class="col-7"><label class="form-label" for="fcCodeName">Program name <span class="fs-required">*</span></label><input class="form-control" id="fcCodeName" maxlength="150"></div>
            <div class="col-12"><label class="form-label" for="fcCodeReason">Reason <span class="fs-required">*</span></label><input class="form-control" id="fcCodeReason" maxlength="500"></div>
        </div>
        <div class="fs-lock-hint"><i class="ti ti-info-circle" aria-hidden="true"></i><span>Capital letters and numbers, no spaces, for example BSIT.</span></div>
        <?php endif; ?>
    </div>
    <?php if ($canManageFees): ?>
    <div class="fs-panel-footer"><button type="button" class="btn btn-sm btn-primary" id="fcCodeAdd" data-busy="Adding…"><i class="ti ti-plus me-1" aria-hidden="true"></i>Add code</button></div>
    <?php endif; ?>
</div>

<script src="<?= $e(BASE_URL . '/modules/payment/assets/js/fee-setup-common.js?v=1') ?>"></script>
<script src="<?= $e(BASE_URL . '/modules/payment/assets/js/fee-setup-tabs.js?v=1') ?>"></script>
<script src="<?= $e(BASE_URL . '/modules/payment/assets/js/fee-setup-catalogue.js?v=1') ?>"></script>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
