<?php
declare(strict_types=1);
require_once __DIR__.'/../../../../config/config.php';
require_once ROOT_PATH.'/includes/authentication.php';
requireAuth();requirePaymentPermission('billing.bulk.view');
$canIndividual=paymentEffectivePermission(getCurrentUserRoleKey(),'billing.individual.process');
$canPreview=paymentEffectivePermission(getCurrentUserRoleKey(),'billing.bulk.preview');
$canCreate=paymentEffectivePermission(getCurrentUserRoleKey(),'billing.bulk.create');
$canProcess=paymentEffectivePermission(getCurrentUserRoleKey(),'billing.bulk.process')&&$canCreate;
$canRetry=$canProcess&&paymentEffectivePermission(getCurrentUserRoleKey(),'billing.bulk.retry');
$canApprove=paymentEffectivePermission(getCurrentUserRoleKey(),'billing.bulk.approve');
$activeModule='payment';$activePage='accounting/student-billing-invoicing';$pageTitle='Ready to bill';
$breadcrumbs=[['label'=>'Payment Management','url'=>BASE_URL.'/modules/payment/index.php'],['label'=>'Student Billing','url'=>null]];
require_once ROOT_PATH.'/includes/breadcrumbs.php';require_once ROOT_PATH.'/includes/layout-start.php';renderBreadcrumbs($breadcrumbs);
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/modules/payment/assets/css/ready-to-bill.css">
<section class="ready-billing pms-ui" id="readyBilling" aria-label="Student billing workspace"
    data-api="<?= htmlspecialchars(BASE_URL.'/modules/payment/api/accounting/ready-to-bill.php',ENT_QUOTES,'UTF-8') ?>"
    data-csrf="<?= htmlspecialchars(csrfToken(),ENT_QUOTES,'UTF-8') ?>"
    data-preview="<?= $canPreview?'1':'0' ?>"
    data-process="<?= $canProcess?'1':'0' ?>"
    data-retry="<?= $canRetry?'1':'0' ?>"
    data-approve="<?= $canApprove?'1':'0' ?>">
 <header class="rb-heading">
  <div>
   <h1>Ready to bill</h1>
   <p>Preview published fees, submit Bulk Billing runs for Accounting Manager approval, and monitor posting status.</p>
  </div>
  <div class="rb-term" id="rbTerm">Loading open academic term…</div>
 </header>
 <div class="rb-counters" aria-label="Term billing totals">
  <section class="rb-card"><p>Waiting to be billed</p><strong id="rbWaiting">—</strong><small>Active open term</small></section>
  <section class="rb-card"><p>Needs attention</p><strong id="rbNeeds">—</strong><small>Requires Registrar correction</small></section>
  <section class="rb-card"><p>Already billed this term</p><strong id="rbBilled">—</strong><small>Posted billing runs</small></section>
 </div>
 <section class="rb-card rb-workspace" aria-labelledby="rbSectionTitle">
  <div class="rb-section-heading">
   <div><h2 id="rbSectionTitle">Waiting to be billed</h2><small>Select course/year groups to preview before submitting for Accounting Manager approval.</small></div>
   <?php if($canPreview&&$canProcess): ?><button type="button" class="btn btn-outline-primary rb-write" id="rbAll" disabled>Preview all</button><?php else: ?><span class="rb-tag">View only</span><?php endif; ?>
  </div>
  <div class="rb-tabs" role="tablist" aria-label="Student type">
   <?php foreach(['New','Transferee','Returning','Continuing','All'] as $type): ?><button class="rb-tab" type="button" role="tab" id="rbTab<?= $type ?>" aria-controls="rbGroups" aria-selected="<?= $type==='All'?'true':'false' ?>" tabindex="<?= $type==='All'?'0':'-1' ?>" data-tab="<?= $type ?>"><?= $type ?> <span data-count="<?= $type ?>">—</span></button><?php endforeach; ?>
  </div>
  <form id="rbFilters" class="rb-filters" role="search">
   <div><label for="rbSearch">Find course or student</label><input class="form-control" id="rbSearch" name="search" maxlength="120" placeholder="Search course, name, or student number" autocomplete="off"></div>
   <div><label for="rbSince">Joined since</label><input class="form-control" type="datetime-local" id="rbSince" name="joined_since"></div>
   <button class="btn btn-outline-primary" type="submit">Filter</button>
  </form>
  <div id="rbGroups" role="tabpanel" aria-labelledby="rbTabAll" aria-busy="true"><p class="rb-muted" role="status">Loading students and published fee schedule…</p></div>
  <div id="rbPagination" class="rb-pagination"></div>
  <?php if($canPreview&&$canProcess): ?>
  <div class="rb-selection">
   <div><strong id="rbSelected">No groups selected</strong><small>No billing is posted until Accounting Manager approves the submitted snapshot.</small></div>
   <button class="btn btn-primary rb-write" id="rbSelectedPreview" type="button" disabled>Preview selected groups</button>
  </div>
  <?php endif; ?>
  <p class="rb-footnote">Totals may vary based on prior One-Time fees. Full breakdown, exclusions, and duplicate checks appear in the preview.</p>
 </section>
 <div class="rb-secondary-actions">
  <button type="button" class="btn btn-outline-primary" id="rbAttention">View Needs attention</button>
  <button type="button" class="btn btn-outline-primary" id="rbMissing">Supplemental / Add new fees</button>
  <button type="button" class="btn btn-outline-primary" id="rbWaitingView" hidden>Waiting to be billed</button>
  <button type="button" class="btn btn-outline-primary" id="rbReload">Refresh</button>
 </div>
 <section class="rb-card rb-history mt-4" aria-labelledby="rbRunsHeading">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
   <div>
    <h2 id="rbRunsHeading">Bulk Billing Runs &amp; Approval Status</h2>
    <p class="rb-muted mb-0">Submitted runs require Accounting Manager approval within 7 calendar days before posting.</p>
   </div>
   <div class="d-flex gap-2">
    <select class="form-select form-select-sm" id="rbRunStatusFilter" aria-label="Filter runs by status">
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
    <button type="button" class="btn btn-outline-primary btn-sm" id="rbRefreshRuns">Refresh runs</button>
   </div>
  </div>
  <div id="rbRunsList" aria-live="polite"><p class="rb-muted">Loading Bulk Billing runs…</p></div>
 </section>
 <section class="rb-card rb-history mt-3" aria-label="Billing history">
  <h2>Payment &amp; Billing History</h2>
  <p class="rb-muted">Open a course group to inspect individual Statements of Account or view the full payment ledger.</p>
  <a href="<?= BASE_URL ?>/modules/payment/pages/accounting/payment-history-ledger-system.php" class="btn btn-outline-primary">Payment history</a>
  <?php if($canApprove): ?>
  <a href="<?= BASE_URL ?>/modules/payment/pages/accounting_manager/bulk-billing-approvals.php" class="btn btn-primary ms-2">Manager Approval Queue</a>
  <?php endif; ?>
 </section>
 <div id="rbConfirmedRequests"></div>
 <dialog id="rbDialog" class="rb-dialog" aria-labelledby="rbDialogTitle"><div class="rb-dialog-content"><div class="rb-dialog-heading"><h2 id="rbDialogTitle" tabindex="-1"></h2><button type="button" class="rb-close" aria-label="Close dialog">×</button></div><div id="rbDialogBody"></div><div id="rbDialogActions" class="rb-dialog-actions"></div></div></dialog>
 <noscript><p class="rb-muted">JavaScript is required for the billing preview and approval workflow.</p></noscript>
</section>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/billing-invoicing.js?v=2c"></script>
<?php require_once ROOT_PATH.'/includes/layout-end.php'; ?>
