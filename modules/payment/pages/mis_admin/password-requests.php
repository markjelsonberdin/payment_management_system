<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/security.php';
require_once ROOT_PATH . '/includes/security-workflow.php';
requireAuth();
requirePaymentPermission('payment_users.password.reset');

$adminId = (int) getCurrentUserId();
$self = BASE_URL . '/modules/payment/pages/mis_admin/password-requests.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $requestId = (int) ($_POST['request_id'] ?? 0);
    if (!csrfVerify()) {
        $_SESSION['flash_requests_error'] = 'Security check failed. Please try again.';
    } elseif ($action === 'approve') {
        $result = smsApprovePasswordRequest($requestId, $adminId);
        if (!empty($result['ok'])) {
            $_SESSION['flash_requests_success'] = 'Approved. The password the user chose is now active.';
        } else {
            $_SESSION['flash_requests_error'] = (string) ($result['error'] ?? 'Approval failed.');
        }
    } elseif ($action === 'reject') {
        $note = trim((string) ($_POST['admin_note'] ?? ''));
        if (smsRejectPasswordRequest($requestId, $adminId, $note)) {
            $_SESSION['flash_requests_success'] = 'Request rejected.';
        } else {
            $_SESSION['flash_requests_error'] = 'This request was already resolved.';
        }
    }
    header('Location: ' . $self, true, 303);
    exit;
}

$flashSuccess = (string) ($_SESSION['flash_requests_success'] ?? '');
$flashError = (string) ($_SESSION['flash_requests_error'] ?? '');
unset($_SESSION['flash_requests_success'], $_SESSION['flash_requests_error']);

$requests = array_values(array_filter(
    smsPendingPasswordRequests(),
    static fn(array $r): bool => smsIsPaymentStaffRole((string) $r['role_key'])
));

$pageTitle = 'Password Requests';
$activeModule = 'payment';
$activePage = 'mis_admin/password-requests';
$breadcrumbs = [
    ['label' => 'MIS Admin', 'url' => BASE_URL . '/modules/payment/pages/mis_admin/overview.php'],
    ['label' => 'Password Requests', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/modules/payment/assets/css/payment-mis-admin.css?v=4">
<main class="container-fluid payment-page py-4">
  <header class="mb-4">
    <h1 class="h3 mb-1">Password Requests</h1>
    <p class="text-muted mb-0">Staff who forgot their password choose a new one and ask for approval here. Approving signs them out of any open session.</p>
  </header>

  <?php if ($flashSuccess !== ''): ?><div class="alert alert-success" role="status"><?= e($flashSuccess) ?></div><?php endif; ?>
  <?php if ($flashError !== ''): ?><div class="alert alert-danger" role="alert"><?= e($flashError) ?></div><?php endif; ?>

  <section class="card border-0 shadow-sm">
    <div class="card-body p-0">
      <div class="table-responsive">
        <table class="table align-middle mb-0">
          <thead><tr><th>Staff</th><th>Role</th><th>Reason</th><th>Requested</th><th class="text-end">Decision</th></tr></thead>
          <tbody>
          <?php if ($requests === []): ?>
            <tr><td colspan="5" class="text-center text-muted py-4">No pending password requests.</td></tr>
          <?php endif; ?>
          <?php foreach ($requests as $req): ?>
            <?php $isOwn = (int) $req['user_id'] === $adminId; ?>
            <tr>
              <td>
                <div class="fw-semibold"><?= e((string) $req['full_name']) ?></div>
                <div class="small text-muted"><?= e((string) $req['email']) ?></div>
              </td>
              <td class="small text-nowrap"><?= e(str_replace(['Mis ', '_'], ['MIS ', ' '], ucwords(str_replace('_', ' ', (string) $req['role_key'])))) ?></td>
              <td class="small"><?= e((string) ($req['reason'] ?: '—')) ?></td>
              <td class="small text-nowrap"><?= e(date('M j, Y g:i A', (int) strtotime((string) $req['created_at']))) ?></td>
              <td class="text-end">
                <?php if ($isOwn): ?>
                  <span class="small text-muted">Another MIS Admin must approve your own request.</span>
                <?php else: ?>
                  <form method="post" class="d-inline-block"
                        data-sms-confirm-submit="Set the password this user chose? Any open session of theirs will end."
                        data-sms-confirm-title="Approve request?"
                        data-sms-confirm-ok="Yes, approve">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="approve">
                    <input type="hidden" name="request_id" value="<?= (int) $req['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-success">Approve</button>
                  </form>
                  <form method="post" class="d-inline-flex gap-1 ms-1 align-items-center">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="reject">
                    <input type="hidden" name="request_id" value="<?= (int) $req['id'] ?>">
                    <input type="text" name="admin_note" class="form-control form-control-sm" style="max-width:12rem" maxlength="500" placeholder="Note to user (optional)" aria-label="Note to <?= e((string) $req['full_name']) ?>">
                    <button type="submit" class="btn btn-sm btn-outline-danger">Reject</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</main>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
