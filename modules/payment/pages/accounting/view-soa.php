<?php
/**
 * SMS 2 - View Statement of Account (SOA)
 * Module: Payment Management
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once __DIR__ . '/../../../../includes/authentication.php'; // ETO YUNG NAWAWALA BRO!
require_once __DIR__ . '/../../../../includes/audit.php';
require_once __DIR__ . '/../../database/db_connect.php';

// I-enforce ang login at module access
requireAuth();
requirePaymentPermission('billing.individual.review');
$canRequestBillingCorrection=paymentEffectivePermission(getCurrentUserRoleKey(),'billing.correction.request');

require_once __DIR__ . '/../../includes/BillingService.php';

$billing_id = $_GET['id'] ?? null;

if (!$billing_id) {
    header("Location: student-billing-invoicing.php");
    exit();
}

try {
    $billingService = new BillingService($pdo);
    $billing = $billingService->getBillingData($billing_id);

    if (!$billing) {
        die("Billing record not found.");
    }
} catch (Exception $e) {
    error_log('Statement of account failed: ' . $e->getMessage());
    http_response_code(500);
    die('Unable to load this billing record.');
}

$pageTitle    = 'Statement of Account (SOA)';
$activeModule = 'payment';
$activePage   = 'accounting/student-billing-invoicing';
$breadcrumbs  = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Student Billing & Invoicing', 'url' => 'accounting/student-billing-invoicing.php'],
    ['label' => 'View SOA', 'url' => null],
];

require_once __DIR__ . '/../../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../../includes/layout-start.php';
?>

<?php renderBreadcrumbs($breadcrumbs); ?>

<div class="container-fluid payment-page py-4">
    <div class="row justify-content-center">
        <div class="col-lg-8">
            
            <!-- Action Toolbar (Print Button) -->
            <div class="d-flex justify-content-between align-items-center mb-3">
                <a href="student-billing-invoicing.php" class="btn btn-light border shadow-sm">
                    <i class="ti ti-arrow-left me-1"></i> Back to List
                </a>
                <button onclick="window.print()" class="btn btn-primary shadow-sm fw-bold">
                    <i class="ti ti-printer me-1"></i> Print SOA
                </button>
            </div>

            <!-- Printable SOA Card -->
            <div class="card border-0 shadow-sm rounded-4 p-4 p-md-5 bg-white">
                
                <!-- School Header -->
                <div class="text-center border-bottom pb-4 mb-4">
                    <h3 class="fw-bolder text-primary mb-1">BESTLINK COLLEGE OF THE PHILIPPINES</h3>
                    <p class="text-muted mb-0 small">M Excellency Road, Brgy. Kaligayahan, Novaliches, Quezon City</p>
                    <h5 class="fw-bold text-dark mt-3 text-uppercase">STATEMENT OF ACCOUNT (SOA)</h5>
                </div>

                <!-- Student & Billing Info -->
                <div class="row mb-4">
                    <div class="col-md-6">
                        <p class="mb-1 text-muted small uppercase fw-bold">Student Information:</p>
                        <h5 class="fw-bold text-dark mb-1"><?= htmlspecialchars($billing['full_name'] ?? 'N/A') ?></h5>
                        <p class="mb-1 text-muted">Student No: <span class="fw-bold text-dark"><?= htmlspecialchars($billing['student_number']) ?></span></p>
                    </div>
                    <div class="col-md-6 text-md-end mt-3 mt-md-0">
                        <p class="mb-1 text-muted small uppercase fw-bold">Billing Details:</p>
                        <p class="mb-1">Billing No: <span class="fw-bold text-primary">#<?= str_pad($billing['billing_id'], 5, '0', STR_PAD_LEFT) ?></span></p>
                        <p class="mb-1">Type: <span class="fw-bold text-dark"><?= htmlspecialchars($billing['billing_type']) ?></span></p>
                        <p class="mb-1">Term: <span class="fw-bold text-dark"><?= htmlspecialchars($billing['semester']) ?> Semester, A.Y. <?= htmlspecialchars($billing['academic_year']) ?></span></p>
                        <p class="mb-0">Date Generated: <span class="fw-bold text-dark"><?= date('M d, Y h:i A', strtotime($billing['created_at'])) ?></span></p>
                    </div>
                </div>

                <!-- Fee Breakdown Table -->
                <div class="table-responsive mb-4">
                    <table class="table align-middle border">
                        <thead class="table-light text-uppercase" style="font-size: 0.75rem;">
                            <tr>
                                <th class="py-3 ps-3">Fee Description</th>
                                <th class="py-3 text-end pe-3">Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($billing['breakdown'] as $category => $items): ?>
                                <tr class="bg-light">
                                    <td colspan="2" class="ps-3 fw-bolder text-secondary text-uppercase" style="font-size: 0.8rem;">
                                        <?= htmlspecialchars($category) ?>
                                    </td>
                                </tr>
                                <?php foreach ($items as $item): ?>
                                    <tr>
                                        <td class="ps-4 fw-bold text-dark"><?= htmlspecialchars($item['fee_name']) ?><small class="d-block text-muted">Billing Item #<?= (int)$item['billing_item_id'] ?></small></td>
                                        <td class="text-end pe-3 fw-bold text-success">₱ <?= number_format($item['amount'], 2) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light">
                            <tr>
                                <td class="text-end fw-bold py-3">Gross Assessment:</td>
                                <td class="text-end pe-3 fw-bolder fs-5 text-dark">₱ <?= number_format($billing['total_amount'], 2) ?></td>
                            </tr>
                            <?php if ($billing['discount_amount'] > 0): ?>
                            <tr>
                                <td class="text-end fw-bold py-2 text-primary">Less Discount:</td>
                                <td class="text-end pe-3 fw-bolder fs-5 text-primary">- ₱ <?= number_format($billing['discount_amount'], 2) ?></td>
                            </tr>
                            <?php endif; ?>
                            <tr>
                                <td class="text-end fw-bold py-2">Remaining Balance:</td>
                                <td class="text-end pe-3 fw-bolder fs-5 text-danger">₱ <?= number_format($billing['remaining_balance'], 2) ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <!-- Status Banner -->
                <div class="alert alert-<?= $billing['billing_status'] === 'Paid' ? 'success' : 'warning' ?> text-center fw-bold py-2 mb-0">
                    Status: <?= strtoupper($billing['billing_status']) ?>
                </div>

            </div>
        </div>
    </div>
</div>
<?php if ($canRequestBillingCorrection): ?>
<section class="container-fluid payment-page pb-4">
    <div class="row justify-content-center"><div class="col-lg-8">
        <div class="card border-0 shadow-sm" id="billingCorrectionRequestApp"
            data-api="<?= htmlspecialchars(BASE_URL.'/modules/payment/api/accounting/billing-corrections.php', ENT_QUOTES, 'UTF-8') ?>"
            data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <div class="card-body">
                <h2 class="h5 fw-bold mb-1">Request a Billing Correction</h2>
                <p class="small text-muted">This submits a non-mutating correction request for Manager review. Approval creates an adjustment intent only; the original billing item and balance remain unchanged until the ledger-aware posting workflow is deployed.</p>
                <form id="billingCorrectionRequestForm" class="row g-2">
                    <div class="col-md-6">
                        <label class="form-label small" for="correctionBillingItemId">Billing Item</label>
                        <select class="form-select" id="correctionBillingItemId" name="billing_item_id" required>
                            <option value="">Select billing item</option>
                            <?php foreach ($billing['breakdown'] as $items): foreach ($items as $item): ?>
                                <option value="<?= (int)$item['billing_item_id'] ?>"><?= htmlspecialchars($item['fee_name']) ?> — Item #<?= (int)$item['billing_item_id'] ?> (₱<?= number_format((float)$item['amount'],2) ?>)</option>
                            <?php endforeach; endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small" for="correctionRequestedAmount">Proposed Amount (₱)</label>
                        <input class="form-control" id="correctionRequestedAmount" name="requested_amount" type="number" min="0.01" step="0.01" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label small" for="correctionReason">Reason</label>
                        <textarea class="form-control" id="correctionReason" name="reason" maxlength="500" rows="2" required></textarea>
                    </div>
                    <div class="col-12"><button class="btn btn-outline-primary" type="submit">Submit Correction Request</button></div>
                </form>
                <div id="billingCorrectionRequestNotice" class="small mt-2" aria-live="polite"></div>
            </div>
        </div>
    </div></div>
</section>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/billing-correction-request.js?v=1"></script>
<?php endif; ?>
<?php require_once __DIR__ . '/../../../../includes/layout-end.php'; ?>
