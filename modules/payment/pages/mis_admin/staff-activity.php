<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();
requirePaymentPermission('payment.security.view');
$pageTitle = 'Staff Activity';
$activeModule = 'payment';
$activePage = 'mis_admin/staff-activity';
$breadcrumbs = [
    ['label' => 'MIS Admin', 'url' => BASE_URL . '/modules/payment/pages/mis_admin/overview.php'],
    ['label' => 'Staff Activity', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/modules/payment/assets/css/payment-mis-admin.css?v=4">
<link rel="stylesheet" href="<?= BASE_URL ?>/modules/payment/assets/css/mis/security-monitoring.css?v=5">
<link rel="stylesheet" href="<?= BASE_URL ?>/modules/payment/assets/css/mis/staff-activity.css?v=1">
<main class="container-fluid payment-page security-monitoring-page staff-activity-page py-4" id="staffActivityApp"
 data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/mis_admin/staff-activity.php', ENT_QUOTES, 'UTF-8') ?>">

  <header class="security-page-header">
    <div>
      <span class="security-scope-badge"><i class="ti ti-shield-lock" aria-hidden="true"></i>Read-only view · Visible to MIS Admin only</span>
      <h1>Staff Activity</h1>
      <p>What each person did in the Payment system, and the behavior that needs a closer look.</p>
    </div>
  </header>

  <div id="activityNotice" class="d-none" role="alert" aria-live="assertive"></div>
  <section class="security-summary-grid" id="activitySummary" aria-label="Activity summary" aria-live="polite"></section>
  <div id="activityHealth" class="staff-activity-health" aria-live="polite"></div>

  <section class="security-panel" aria-labelledby="alertsTitle">
    <div class="security-panel-heading">
      <div><span class="security-panel-icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span><div><h2 id="alertsTitle">Behavior to Review</h2><p>From the last 24 hours. These are prompts to check, not proof of wrongdoing.</p></div></div>
    </div>
    <div id="behaviorAlerts" class="security-recent-list" aria-live="polite"></div>
  </section>

  <section class="security-panel security-table-panel" aria-labelledby="staffTitle">
    <div class="security-panel-heading">
      <div><span class="security-panel-icon"><i class="ti ti-users" aria-hidden="true"></i></span><div><h2 id="staffTitle">Staff Overview</h2><p>Counts for the selected dates. Select a person to see only their activity.</p></div></div>
    </div>
    <div class="table-responsive security-table-wrap"><table class="table align-middle mb-0"><thead><tr><th scope="col">Person</th><th scope="col">Role</th><th scope="col" class="text-end">Sign-ins</th><th scope="col" class="text-end">Failed</th><th scope="col" class="text-end">Financial</th><th scope="col" class="text-end">Exports</th><th scope="col" class="text-end">Denied</th><th scope="col">Last Activity</th></tr></thead><tbody id="staffRows"></tbody></table></div>
  </section>

  <section class="security-panel security-table-panel" aria-labelledby="logTitle">
    <div class="security-panel-heading">
      <div><span class="security-panel-icon"><i class="ti ti-history" aria-hidden="true"></i></span><div><h2 id="logTitle">Activity Log</h2><p>Every recorded action, newest first.</p></div></div>
      <button class="btn btn-sm btn-outline-primary" id="activityExport" type="button"><i class="ti ti-download me-1" aria-hidden="true"></i>Export CSV</button>
    </div>
    <form id="activityFilters" class="security-filter-grid staff-activity-filters">
      <div><label class="form-label" for="activityFrom">From</label><input class="form-control" type="date" id="activityFrom" name="date_from"></div>
      <div><label class="form-label" for="activityTo">To</label><input class="form-control" type="date" id="activityTo" name="date_to"></div>
      <div><label class="form-label" for="activityActor">Person</label><select class="form-select" id="activityActor" name="actor"><option value="">Everyone</option></select></div>
      <div><label class="form-label" for="activityRole">Role</label><select class="form-select" id="activityRole" name="role"><option value="">All roles</option><option value="mis_admin">MIS Admin</option><option value="accounting_admin">Accounting Admin</option><option value="accounting_officer">Accounting Officer</option><option value="cashier">Cashier</option><option value="student">Student</option></select></div>
      <div><label class="form-label" for="activityCategory">Category</label><select class="form-select" id="activityCategory" name="category"><option value="">All categories</option><option value="sign_in">Sign-in and password</option><option value="financial">Financial</option><option value="personnel">Accounts and permissions</option><option value="integration">Integrations</option><option value="export">Exports</option><option value="access">Access denied</option><option value="other">Other</option></select></div>
      <div><label class="form-label" for="activityAction">Action</label><select class="form-select" id="activityAction" name="action"><option value="">All actions</option></select></div>
      <div><label class="form-label" for="activityIp">IP address</label><input class="form-control" id="activityIp" name="ip" maxlength="45" placeholder="Exact address"></div>
      <div><label class="form-label" for="activitySearch">Search</label><input class="form-control" id="activitySearch" name="search" maxlength="100" placeholder="Name or detail"></div>
      <div><label class="form-label" for="activityPageSize">Rows</label><select class="form-select" id="activityPageSize" name="page_size"><option>25</option><option>50</option><option>100</option></select></div>
      <div class="security-filter-actions"><button class="btn btn-primary" type="submit">Apply</button><button class="btn btn-light" id="activityReset" type="button">Reset</button></div>
    </form>
    <div class="table-responsive security-table-wrap"><table class="table align-middle mb-0"><thead><tr><th scope="col">Date &amp; Time (UTC+8)</th><th scope="col">Person</th><th scope="col">Event</th><th scope="col">Detail</th><th scope="col">IP Address</th><th scope="col">Outcome</th><th scope="col" class="text-end">Record</th></tr></thead><tbody id="activityRows"></tbody></table></div>
    <div class="mis-pagination security-pagination"><small id="activityCount"></small><nav class="payment-pagination" aria-label="Activity pages"><ul class="pagination pagination-sm mb-0" id="activityPagination"></ul></nav></div>
  </section>

  <div class="modal fade" id="activityModal" tabindex="-1" aria-labelledby="activityModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content security-event-modal">
      <div class="modal-header"><div><span class="security-modal-eyebrow">Audit record</span><h2 class="modal-title" id="activityModalTitle">Activity</h2></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close record"></button></div>
      <div class="modal-body" id="activityModalBody"></div>
      <div class="modal-footer"><span><i class="ti ti-shield-lock me-1" aria-hidden="true"></i>Passwords, tokens, and keys are hidden.</span><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Close</button></div>
    </div></div>
  </div>
</main>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/payment-staff-activity.js?v=1"></script>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
