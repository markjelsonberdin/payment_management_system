<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();
requirePaymentPermission('payment.security.view');
$pageTitle = 'Security Monitoring';
$activeModule = 'payment';
$activePage = 'mis_admin/security-monitoring';
$breadcrumbs = [
    ['label' => 'MIS Admin', 'url' => BASE_URL . '/modules/payment/pages/mis_admin/overview.php'],
    ['label' => 'Security Monitoring', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/modules/payment/assets/css/payment-mis-admin.css?v=4">
<link rel="stylesheet" href="<?= BASE_URL ?>/modules/payment/assets/css/mis/security-monitoring.css?v=7">
<main class="container-fluid payment-page security-monitoring-page py-4" id="paymentSecurityApp"
 data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/mis_admin/security-monitoring.php', ENT_QUOTES, 'UTF-8') ?>"
 data-personnel-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/mis_admin/payment-users.php', ENT_QUOTES, 'UTF-8') ?>"
 data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>"
 data-can-unlock="<?= paymentEffectivePermission(getCurrentUserRoleKey(), 'payment_users.unlock') ? '1' : '0' ?>">

  <header class="security-page-header">
    <div>
      <span class="security-scope-badge"><i class="ti ti-shield-lock" aria-hidden="true"></i>RBAC scoped: payment.security.view · Read-only monitoring</span>
      <h1>Security Monitoring</h1>
      <p>Failed sign-in attempts, completed sign-ins, and attributable Payment personnel security events.</p>
    </div>
  </header>

  <section class="security-summary-grid" id="securitySummaryCards" aria-label="Security summary" aria-live="polite"></section>
  <p class="security-data-note">Failed-attempt counters show current account state. Unknown account attempts are counted separately from staff activity. Session revocations are persisted events from the last 30 days. Active-session counts are unavailable by design. IP addresses are partly hidden.</p>

  <section class="security-panel security-behavior-panel" aria-labelledby="behaviorTitle">
    <div class="security-panel-heading">
      <div><span class="security-panel-icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span><div><h2 id="behaviorTitle">Behavior to Review</h2><p>From the last 24 hours. These are prompts to check, not proof of wrongdoing.</p></div></div>
    </div>
    <div id="behaviorNotes" aria-live="polite"></div>
    <div id="behaviorAlerts" class="security-recent-list" aria-live="polite"></div>
  </section>

  <div class="security-overview-grid">
    <section class="security-panel" aria-labelledby="accountSnapshotTitle">
      <div class="security-panel-heading">
        <div><span class="security-panel-icon"><i class="ti ti-users" aria-hidden="true"></i></span><div><h2 id="accountSnapshotTitle">Account Security Status</h2><p>Current managed Payment personnel state.</p></div></div>
      </div>
      <div id="accountSecuritySnapshot" class="security-snapshot" aria-live="polite"></div>
    </section>

    <section class="security-panel" aria-labelledby="recentActivityTitle">
      <div class="security-panel-heading">
        <div><span class="security-panel-icon"><i class="ti ti-shield-check" aria-hidden="true"></i></span><div><h2 id="recentActivityTitle">Recent Security Activity</h2><p>Latest attributable Payment personnel events.</p></div></div>
      </div>
      <div id="recentSecurityActivity" class="security-recent-list" aria-live="polite"></div>
    </section>
  </div>

  <section class="security-panel" aria-labelledby="globalLoginAttemptsTitle">
    <div class="security-panel-heading">
      <div><span class="security-panel-icon"><i class="ti ti-world-exclamation" aria-hidden="true"></i></span><div><h2 id="globalLoginAttemptsTitle">Unknown account login attempts</h2><p>Failed sign-ins that did not match any account. Not included in staff alerts.</p></div></div>
    </div>
    <div id="globalAnonymousAttempts" class="security-recent-list" aria-live="polite"></div>
  </section>

  <section class="security-panel security-table-panel" aria-labelledby="attentionTitle">
    <div class="security-panel-heading">
      <div><span class="security-panel-icon"><i class="ti ti-user-exclamation" aria-hidden="true"></i></span><div><h2 id="attentionTitle">Accounts Requiring Attention</h2><p>Administrative state and authentication lock state remain separate.</p></div></div>
    </div>
    <form id="personnelFilters" class="security-filter-grid">
      <div class="security-filter-search"><label class="form-label" for="personnelSearch">Search personnel</label><div class="security-input-icon"><i class="ti ti-search" aria-hidden="true"></i><input class="form-control" id="personnelSearch" name="search" maxlength="100" placeholder="Name, username, or email"></div></div>
      <div><label class="form-label" for="personnelRole">Payment role</label><select class="form-select" id="personnelRole" name="role"><option value="">All roles</option><option value="accounting_admin">Accounting Admin</option><option value="accounting_manager">Accounting Manager</option><option value="accounting_officer">Accounting Officer</option><option value="cashier">Cashier</option></select></div>
      <div><label class="form-label" for="adminState">Administrative</label><select class="form-select" id="adminState" name="administrative_status"><option value="">All states</option><option value="active">Active</option><option value="inactive">Inactive / Disabled</option></select></div>
      <div><label class="form-label" for="lockState">Security</label><select class="form-select" id="lockState" name="lock_state"><option value="">All states</option><option value="locked">Locked</option><option value="unlocked">Unlocked</option><option value="lock_expired">Lock expired</option></select></div>
      <div><label class="form-label" for="failedAttempts">Failed counters</label><select class="form-select" id="failedAttempts" name="failed_attempts"><option value="">All counters</option><option value="present">Current attempts &gt; 0</option></select></div>
      <div class="security-filter-actions"><button class="btn btn-primary" type="submit">Apply</button><button class="btn btn-light" id="personnelReset" type="button">Reset</button></div>
    </form>
    <div class="table-responsive security-table-wrap"><table class="table align-middle mb-0"><thead><tr><th scope="col">Personnel</th><th scope="col">Payment Role</th><th scope="col">Administrative</th><th scope="col">Security</th><th scope="col">Failed Counters</th><th scope="col">Locked Until</th><th scope="col">Last Activity</th><th scope="col" class="text-end">Action</th></tr></thead><tbody id="personnelSecurityRows"></tbody></table></div>
    <div class="mis-pagination security-pagination"><small id="personnelCount"></small><nav class="payment-pagination" aria-label="Payment account pages"><ul class="pagination pagination-sm mb-0" id="personnelPagination"></ul></nav></div>
  </section>

  <section class="security-panel security-table-panel" aria-labelledby="repositoryTitle">
    <div class="security-panel-heading">
      <div><span class="security-panel-icon"><i class="ti ti-database-search" aria-hidden="true"></i></span><div><h2 id="repositoryTitle">Security Events Repository</h2><p>Filtered and paginated activity records with reliable staff attribution.</p></div></div>
      <span class="security-live-badge"><span></span>Persisted data</span>
    </div>
    <form id="eventFilters" class="security-filter-grid security-event-filters">
      <div><label class="form-label" for="eventFrom">From</label><input class="form-control" type="date" id="eventFrom" name="date_from"></div>
      <div><label class="form-label" for="eventTo">To</label><input class="form-control" type="date" id="eventTo" name="date_to"></div>
      <div><label class="form-label" for="eventPersonnel">Personnel</label><select class="form-select" id="eventPersonnel" name="target_user"><option value="">All personnel</option></select></div>
      <div><label class="form-label" for="eventType">Event type</label><select class="form-select" id="eventType" name="event_type"><option value="">All events</option><option value="LOGIN_FAILED">Login failed</option><option value="LOGIN_2FA_FAILED">Second-factor failed</option><option value="LOGIN_SUCCESS">Successful sign-in</option><option value="ACCOUNT_LOCKED">Account locked</option><option value="SESSION_REVOKED">Session ended by the system</option><option value="LOGOUT">Signed out</option><option value="PASSWORD_CHANGED">Password changed</option><option value="PASSWORD_RESET">Password reset</option><option value="PASSWORD_RESET_REQUESTED">Password reset requested</option><option value="AUTHENTICATOR_ENABLED">Authenticator enabled</option><option value="AUTHENTICATOR_DISABLED">Authenticator disabled</option><option value="PASSKEY_ADDED">Passkey added</option><option value="PASSKEY_REMOVED">Passkey removed</option><option value="PAYMENT_USER_CREATED">Account created</option><option value="PAYMENT_USER_UPDATED">Account updated</option><option value="PAYMENT_USER_UNLOCKED">Account unlocked</option><option value="PAYMENT_USER_PASSWORD_RESET">Admin password reset</option><option value="PAYMENT_USER_DEACTIVATED">Account disabled</option><option value="PAYMENT_USER_ACTIVATED">Account activated</option><option value="PAYMENT_USER_ROLE_CHANGED">Role changed</option><option value="PAYMENT_USER_STATUS_CHANGED">Status changed</option><option value="STUDENT_RECORD_VIEWED">Student record opened</option><option value="ACCESS_DENIED">Access denied</option><option value="REQUEST_REJECTED">Request rejected</option><option value="DATA_EXPORT">Data exported</option><option value="RECEIPT_VIEWED">Receipt evidence opened</option><option value="PASSWORD_CONFIRMATION_FAILED">Password confirmation failed</option><option value="STAFF_ACTION">Other staff actions</option></select></div>
      <div><label class="form-label" for="eventResult">Outcome</label><select class="form-select" id="eventResult" name="result"><option value="">All outcomes</option><option value="success">Success</option><option value="denied">Denied</option><option value="locked">Locked</option></select></div>
      <div><label class="form-label" for="pageSize">Rows</label><select class="form-select" id="pageSize" name="page_size"><option>25</option><option>50</option><option>100</option></select></div>
      <div class="security-filter-actions"><button class="btn btn-primary" type="submit">Apply</button><button class="btn btn-light" id="eventReset" type="button">Reset</button></div>
    </form>
    <div class="table-responsive security-table-wrap"><table class="table align-middle mb-0"><thead><tr><th scope="col">Date &amp; Time (UTC+8)</th><th scope="col">Event Type</th><th scope="col">Personnel Account</th><th scope="col">Role</th><th scope="col">Severity</th><th scope="col">Outcome</th><th scope="col" class="text-end">Details</th></tr></thead><tbody id="securityEventRows"></tbody></table></div>
    <div class="mis-pagination security-pagination"><small id="eventCount"></small><nav class="payment-pagination" aria-label="Security event pages"><ul class="pagination pagination-sm mb-0" id="eventPagination"></ul></nav></div>
  </section>

  <div class="modal fade" id="securityEventModal" tabindex="-1" aria-labelledby="securityEventModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered security-event-dialog"><div class="modal-content security-event-modal">
      <div class="modal-header"><div class="security-record-heading"><span class="security-modal-eyebrow"><i class="ti ti-shield" aria-hidden="true"></i>Activity Log <span aria-hidden="true">·</span> Safe attribution</span><h2 class="modal-title" id="securityEventModalTitle">Security Event</h2><div class="security-modal-status" id="securityEventModalStatus"></div></div><button type="button" class="security-record-close" data-bs-dismiss="modal" aria-label="Close event details"><i class="ti ti-x" aria-hidden="true"></i></button></div>
      <div class="modal-body" id="securityEventModalBody"></div>
      <div class="modal-footer"><span><i class="ti ti-shield-check" aria-hidden="true"></i>Sensitive credentials are never displayed.</span><button type="button" class="security-record-button" data-bs-dismiss="modal">Close Record</button></div>
    </div></div>
  </div>
</main>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/payment-security-monitoring.js?v=11"></script>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
