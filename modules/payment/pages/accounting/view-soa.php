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
$canRequestBillingCorrection = paymentEffectivePermission(getCurrentUserRoleKey(), 'billing.correction.request');

require_once __DIR__ . '/../../includes/PaymentMoney.php';
require_once __DIR__ . '/../../includes/BillingService.php';

$billing_id = (int) ($_GET['id'] ?? 0);

if ($billing_id <= 0) {
    header("Location: student-billing-invoicing.php");
    exit();
}

try {
    $billingService = new BillingService($pdo);
    $soaData = $billingService->getBillingData($billing_id);

    if (!$soaData) {
        die("Billing record not found.");
    }
    $billing = $soaData['billing'];
    $summary = $soaData['summary'];
    $studentCredit = $soaData['student_credit'];
    $breakdown = $soaData['breakdown'];
} catch (Exception $e) {
    error_log('Statement of account failed: ' . $e->getMessage());
    http_response_code(500);
    die('Unable to load this billing record.');
}

$formatSignedAdjustment = static function (int $centavos): string {
    if ($centavos === 0) {
        return '—';
    }
    $formatted = PaymentMoney::formatPeso(PaymentMoney::signedCentavosToDecimalString($centavos));
    return $centavos > 0 ? ('+' . $formatted) : $formatted;
};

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
        <div class="col-lg-10 col-xl-9">
            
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
                        <h5 class="fw-bold text-dark mb-1"><?= htmlspecialchars((string) ($billing['full_name'] ?? 'N/A')) ?></h5>
                        <p class="mb-1 text-muted">Student No: <span class="fw-bold text-dark"><?= htmlspecialchars((string) ($billing['student_number'] ?? '')) ?></span></p>
                    </div>
                    <div class="col-md-6 text-md-end mt-3 mt-md-0">
                        <p class="mb-1 text-muted small uppercase fw-bold">Billing Details:</p>
                        <p class="mb-1">Billing No: <span class="fw-bold text-primary">#<?= str_pad((string) $billing['billing_id'], 5, '0', STR_PAD_LEFT) ?></span></p>
                        <p class="mb-1">Type: <span class="fw-bold text-dark"><?= htmlspecialchars((string) $billing['billing_type']) ?></span></p>
                        <p class="mb-1">Term: <span class="fw-bold text-dark"><?= htmlspecialchars((string) $billing['semester']) ?> Semester, A.Y. <?= htmlspecialchars((string) $billing['academic_year']) ?></span></p>
                        <p class="mb-0">Date Generated: <span class="fw-bold text-dark"><?= date('M d, Y h:i A', strtotime((string) $billing['created_at'])) ?></span></p>
                    </div>
                </div>

                <!-- Authoritative Fee Breakdown Table (StudentBalanceReadModelService) -->
                <div class="table-responsive mb-4">
                    <table class="table align-middle border">
                        <thead class="table-light text-uppercase" style="font-size: 0.75rem;">
                            <tr>
                                <th class="py-3 ps-3">Fee Description</th>
                                <th class="py-3 text-end">Original</th>
                                <th class="py-3 text-end">Posted Adjustments</th>
                                <th class="py-3 text-end">Effective</th>
                                <th class="py-3 text-end">Net Paid / Credited</th>
                                <th class="py-3 text-end pe-3">Outstanding</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($breakdown as $category => $items): ?>
                                <tr class="bg-light">
                                    <td colspan="6" class="ps-3 fw-bolder text-secondary text-uppercase" style="font-size: 0.8rem;">
                                        <?= htmlspecialchars((string) $category) ?>
                                    </td>
                                </tr>
                                <?php foreach ($items as $item): ?>
                                    <?php
                                        $itemNetAdj = (int) $item['net_adjustments_centavos'];
                                        $itemOrigFmt = PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $item['original_amount_centavos']));
                                        $itemEffFmt = PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $item['effective_amount_centavos']));
                                        $itemPaidFmt = PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $item['net_paid_and_credited_centavos']));
                                        $itemOutFmt = PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $item['outstanding_centavos']));
                                    ?>
                                    <tr>
                                        <td class="ps-4 fw-bold text-dark">
                                            <?= htmlspecialchars((string) $item['fee_name']) ?>
                                            <small class="d-block text-muted">Billing Item #<?= (int) $item['billing_item_id'] ?></small>
                                        </td>
                                        <td class="text-end text-muted"><?= htmlspecialchars($itemOrigFmt) ?></td>
                                        <td class="text-end <?= $itemNetAdj !== 0 ? ($itemNetAdj < 0 ? 'text-primary fw-semibold' : 'text-warning fw-semibold') : 'text-muted' ?>">
                                            <?= htmlspecialchars($formatSignedAdjustment($itemNetAdj)) ?>
                                        </td>
                                        <td class="text-end fw-bold text-dark"><?= htmlspecialchars($itemEffFmt) ?></td>
                                        <td class="text-end text-success fw-semibold"><?= htmlspecialchars($itemPaidFmt) ?></td>
                                        <td class="text-end pe-3 fw-bold <?= (int) $item['outstanding_centavos'] > 0 ? 'text-danger' : 'text-success' ?>">
                                            <?= htmlspecialchars($itemOutFmt) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light">
                            <tr>
                                <td colspan="5" class="text-end fw-semibold py-2">Original Assessed Total:</td>
                                <td class="text-end pe-3 fw-bold text-dark"><?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $summary['original_total_centavos']))) ?></td>
                            </tr>
                            <?php if ((int) $summary['net_adjustments_centavos'] !== 0): ?>
                            <tr>
                                <td colspan="5" class="text-end fw-semibold py-2 text-primary">Posted OR-03 Adjustments:</td>
                                <td class="text-end pe-3 fw-bold text-primary"><?= htmlspecialchars($formatSignedAdjustment((int) $summary['net_adjustments_centavos'])) ?></td>
                            </tr>
                            <?php endif; ?>
                            <tr>
                                <td colspan="5" class="text-end fw-bold py-2">Effective Total Due:</td>
                                <td class="text-end pe-3 fw-bolder fs-6 text-dark"><?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $summary['effective_total_centavos']))) ?></td>
                            </tr>
                            <tr>
                                <td colspan="5" class="text-end fw-semibold py-2 text-success">Less: Verified Payments Applied (Net of Reversals):</td>
                                <td class="text-end pe-3 fw-bold text-success">
                                    <?= (int) $summary['net_allocated_centavos'] > 0 ? '-' : '' ?><?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $summary['net_allocated_centavos']))) ?>
                                </td>
                            </tr>
                            <?php if ((int) $summary['credit_applications_centavos'] > 0): ?>
                            <tr>
                                <td colspan="5" class="text-end fw-semibold py-2 text-success">Less: Student Credit Applied (G-3):</td>
                                <td class="text-end pe-3 fw-bold text-success">-<?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $summary['credit_applications_centavos']))) ?></td>
                            </tr>
                            <?php endif; ?>
                            <tr>
                                <td colspan="5" class="text-end fw-bold py-3">Outstanding Balance Due:</td>
                                <td class="text-end pe-3 fw-bolder fs-5 <?= (int) $summary['outstanding_balance_centavos'] > 0 ? 'text-danger' : 'text-success' ?>">
                                    <?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $summary['outstanding_balance_centavos']))) ?>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <?php if ((int) ($studentCredit['available_credit_centavos'] ?? 0) > 0): ?>
                <!-- Separate Non-Netted Student Credit Callout (G-3) -->
                <div class="alert alert-info d-flex justify-content-between align-items-center flex-wrap gap-2 py-2 px-3 mb-3">
                    <div>
                        <strong>Available Student Credit Balance (G-3):</strong>
                        <span class="small d-block">Held separately from billed assessments; never netted as a negative invoice or auto-applied without Accounting Manager approval.</span>
                    </div>
                    <span class="fs-5 fw-bolder"><?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $studentCredit['available_credit_centavos']))) ?></span>
                </div>
                <?php endif; ?>

                <!-- Status Banner -->
                <div class="alert alert-<?= $summary['billing_status'] === 'Paid' ? 'success' : 'warning' ?> text-center fw-bold py-2 mb-0">
                    Status: <?= htmlspecialchars(strtoupper((string) $summary['billing_status'])) ?>
                </div>

            </div>
        </div>
    </div>
</div>
<?php if ($canRequestBillingCorrection): ?>
<section class="container-fluid payment-page pb-4">
    <div class="row justify-content-center"><div class="col-lg-10 col-xl-9">
        <div class="card border-0 shadow-sm" id="billingCorrectionRequestApp"
            data-api="<?= htmlspecialchars(BASE_URL.'/modules/payment/api/accounting/billing-corrections.php', ENT_QUOTES, 'UTF-8') ?>"
            data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <div class="card-body">
                <h2 class="h5 fw-bold mb-1">Request a Billing Correction (OR-03)</h2>
                <p class="small text-muted">Submits a controlled OR-03 correction request with supporting evidence for independent Accounting Manager review. Pending requests never alter balances; once approved and posted, an immutable compensating ledger adjustment is recorded (and any excess verified payment transfers to Student Credit).</p>
                <form id="billingCorrectionRequestForm" class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold" for="correctionBillingItemId">Billing Item</label>
                        <select class="form-select" id="correctionBillingItemId" name="billing_item_id" required>
                            <option value="">Select billing item</option>
                            <?php foreach ($breakdown as $items): foreach ($items as $item): ?>
                                <option value="<?= (int) $item['billing_item_id'] ?>"><?= htmlspecialchars((string) $item['fee_name']) ?> — Item #<?= (int) $item['billing_item_id'] ?> (Effective: <?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $item['effective_amount_centavos']))) ?>)</option>
                            <?php endforeach; endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold" for="or03RequestedAmount">Proposed Amount (₱)</label>
                        <input class="form-control" id="or03RequestedAmount" name="requested_amount" type="number" min="0.00" step="0.01" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold" for="or03EvidenceReference">Evidence Reference (Memo / Receipt / Ticket #)</label>
                        <input class="form-control" id="or03EvidenceReference" name="evidence_reference" type="text" maxlength="120" placeholder="e.g. MEMO-REG-2026-042" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold" for="or03EvidenceFileRef">Evidence Document / File Reference</label>
                        <input class="form-control" id="or03EvidenceFileRef" name="evidence_file_ref" type="text" maxlength="255" placeholder="e.g. uploads/or03/memo-2026-042.pdf" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold" for="correctionReason">Reason</label>
                        <textarea class="form-control" id="correctionReason" name="reason" maxlength="500" rows="2" required></textarea>
                    </div>
                    <div class="col-12"><button class="btn btn-outline-primary" type="submit">Submit Correction Request</button></div>
                </form>
                <div id="billingCorrectionRequestNotice" class="small mt-2" aria-live="polite"></div>
            </div>
        </div>
    </div></div>
</section>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/billing-correction-request.js?v=2"></script>
<?php endif; ?>
<?php require_once __DIR__ . '/../../../../includes/layout-end.php'; ?>
