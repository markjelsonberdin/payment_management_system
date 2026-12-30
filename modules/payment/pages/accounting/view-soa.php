<?php
/**
 * SMS 2 - View Statement of Account (SOA)
 * Module: Payment Management
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once __DIR__ . '/../../../../includes/authentication.php';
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
$extraHeadCss = [BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=9'];
$breadcrumbs  = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Student Billing & Invoicing', 'url' => BASE_URL . '/modules/payment/pages/accounting/student-billing-invoicing.php'],
    ['label' => 'View SOA', 'url' => null],
];

require_once __DIR__ . '/../../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
require_once __DIR__ . '/../../../../includes/layout-start.php';
?>

<style>
.soa-sheet {
    background: var(--sms-surface-solid, var(--bs-body-bg));
    color: var(--sms-text, inherit);
    border: 1px solid var(--sms-border, var(--bs-border-color));
}
.soa-sheet h3,
.soa-sheet h5,
.soa-sheet .soa-strong {
    color: var(--sms-text-strong, inherit);
}
.soa-table {
    border-color: var(--sms-border, var(--bs-border-color));
}
.soa-table-head th,
.soa-table-foot td {
    background-color: var(--sms-surface-muted, rgba(148, 163, 184, 0.12)) !important;
    color: var(--sms-text-strong, inherit);
}
.soa-category-row td {
    background-color: var(--sms-surface-muted, rgba(148, 163, 184, 0.08)) !important;
    color: var(--sms-text-muted, inherit);
}
@media print {
    @page {
        size: portrait;
        margin: 12mm;
    }
    .no-print,
    #or03CorrectionSection,
    #billingCorrectionRequestApp,
    nav[aria-label="breadcrumb"],
    .breadcrumb,
    .sidebar,
    .sms-sidebar,
    .app-sidebar,
    .topbar,
    .sms-topbar,
    .sms-header,
    .app-header,
    .navbar,
    footer,
    .sms-footer {
        display: none !important;
    }
    body,
    html,
    .sms-content,
    .sms-main,
    .payment-page {
        background: #ffffff !important;
        color: #111827 !important;
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
        max-width: 100% !important;
    }
    .soa-print-col {
        flex: 0 0 100% !important;
        max-width: 100% !important;
        width: 100% !important;
        padding: 0 !important;
    }
    .soa-sheet {
        background: #ffffff !important;
        color: #111827 !important;
        border: 0 !important;
        border-radius: 0 !important;
        box-shadow: none !important;
        padding: 0 !important;
    }
    .soa-sheet .table-responsive {
        overflow: visible !important;
    }
    .soa-table {
        width: 100% !important;
        border-color: #cbd5e1 !important;
        font-size: 11px !important;
    }
    .soa-table-head th,
    .soa-table-foot td,
    .soa-category-row td {
        background-color: #f8fafc !important;
        color: #111827 !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    .soa-sheet .text-muted {
        color: #475569 !important;
    }
    .soa-sheet h3,
    .soa-sheet h5,
    .soa-sheet .soa-strong,
    .soa-sheet td,
    .soa-sheet th {
        color: #111827 !important;
    }
}
</style>

<?php renderBreadcrumbs($breadcrumbs); ?>

<div class="container-fluid payment-page accounting-dashboard py-4">
    <div class="row justify-content-center">
        <div class="col-lg-10 col-xl-9 soa-print-col">
            
            <!-- Action Toolbar (Print Button) -->
            <div class="d-flex justify-content-between align-items-center mb-3 no-print">
                <a href="student-billing-invoicing.php" class="btn btn-outline-secondary btn-sm pms-btn-back shadow-sm">
                    <i class="ti ti-arrow-left" aria-hidden="true"></i><span>Back to List</span>
                </a>
                <div class="d-flex align-items-center gap-2">
                    <?php paymentUserGuideButton('accounting_officer', 'view_soa'); ?>
                    <button type="button" onclick="window.print()" class="btn btn-primary btn-sm shadow-sm fw-bold">
                        <i class="ti ti-printer me-1" aria-hidden="true"></i> Print SOA
                    </button>
                </div>
            </div>

            <!-- Printable SOA Card -->
            <div class="accounting-panel soa-sheet rounded-4 p-4 p-md-5">
                
                <!-- School Header -->
                <div class="text-center border-bottom pb-4 mb-4">
                    <h3 class="fw-bolder text-primary mb-1">BESTLINK COLLEGE OF THE PHILIPPINES</h3>
                    <p class="text-muted mb-0 small">M Excellency Road, Brgy. Kaligayahan, Novaliches, Quezon City</p>
                    <h5 class="fw-bold soa-strong mt-3 text-uppercase">STATEMENT OF ACCOUNT (SOA)</h5>
                </div>

                <!-- Student & Billing Info -->
                <?php
                    $soaSemesterText = ((string) ($billing['semester'] ?? '')) === 'Summer'
                        ? 'Summer Term'
                        : ((string) ($billing['semester'] ?? '') . ' Semester');
                ?>
                <div class="row mb-4">
                    <div class="col-md-6">
                        <p class="mb-1 text-muted small text-uppercase fw-bold">Student Information:</p>
                        <h5 class="fw-bold soa-strong mb-1"><?= htmlspecialchars((string) ($billing['full_name'] ?? 'N/A')) ?></h5>
                        <p class="mb-1 text-muted">Student No: <span class="fw-bold soa-strong"><?= htmlspecialchars((string) ($billing['student_number'] ?? '')) ?></span></p>
                    </div>
                    <div class="col-md-6 text-md-end mt-3 mt-md-0">
                        <p class="mb-1 text-muted small text-uppercase fw-bold">Billing Details:</p>
                        <p class="mb-1">Billing No: <span class="fw-bold text-primary">#<?= str_pad((string) $billing['billing_id'], 5, '0', STR_PAD_LEFT) ?></span></p>
                        <p class="mb-1">Type: <span class="fw-bold soa-strong"><?= htmlspecialchars((string) $billing['billing_type']) ?></span></p>
                        <p class="mb-1">Term: <span class="fw-bold soa-strong"><?= htmlspecialchars($soaSemesterText) ?>, A.Y. <?= htmlspecialchars((string) $billing['academic_year']) ?></span></p>
                        <p class="mb-0">Date Generated: <span class="fw-bold soa-strong"><?= date('M d, Y h:i A', strtotime((string) $billing['created_at'])) ?></span></p>
                    </div>
                </div>

                <!-- Authoritative Fee Breakdown Table (StudentBalanceReadModelService) -->
                <div class="table-responsive mb-4">
                    <table class="table align-middle border soa-table">
                        <thead class="soa-table-head text-uppercase" style="font-size: 0.75rem;">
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
                                <tr class="soa-category-row">
                                    <td colspan="6" class="ps-3 fw-bolder text-uppercase" style="font-size: 0.8rem;">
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
                                        <td class="ps-4 fw-bold soa-strong">
                                            <?= htmlspecialchars((string) $item['fee_name']) ?>
                                            <small class="d-block text-muted">Billing Item #<?= (int) $item['billing_item_id'] ?></small>
                                        </td>
                                        <td class="text-end text-muted mgr-tabular"><?= htmlspecialchars($itemOrigFmt) ?></td>
                                        <td class="text-end mgr-tabular <?= $itemNetAdj !== 0 ? ($itemNetAdj < 0 ? 'text-primary fw-semibold' : 'text-warning fw-semibold') : 'text-muted' ?>">
                                            <?= htmlspecialchars($formatSignedAdjustment($itemNetAdj)) ?>
                                        </td>
                                        <td class="text-end fw-bold soa-strong mgr-tabular"><?= htmlspecialchars($itemEffFmt) ?></td>
                                        <td class="text-end text-success fw-semibold mgr-tabular"><?= htmlspecialchars($itemPaidFmt) ?></td>
                                        <td class="text-end pe-3 fw-bold mgr-tabular <?= (int) $item['outstanding_centavos'] > 0 ? 'text-danger' : 'text-success' ?>">
                                            <?= htmlspecialchars($itemOutFmt) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="soa-table-foot">
                            <tr>
                                <td colspan="5" class="text-end fw-semibold py-2">Original Assessed Total:</td>
                                <td class="text-end pe-3 fw-bold soa-strong mgr-tabular"><?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $summary['original_total_centavos']))) ?></td>
                            </tr>
                            <?php if ((int) $summary['net_adjustments_centavos'] !== 0): ?>
                            <tr>
                                <td colspan="5" class="text-end fw-semibold py-2 text-primary">Posted OR-03 Adjustments:</td>
                                <td class="text-end pe-3 fw-bold text-primary mgr-tabular"><?= htmlspecialchars($formatSignedAdjustment((int) $summary['net_adjustments_centavos'])) ?></td>
                            </tr>
                            <?php endif; ?>
                            <tr>
                                <td colspan="5" class="text-end fw-bold py-2">Effective Total Due:</td>
                                <td class="text-end pe-3 fw-bolder fs-6 soa-strong mgr-tabular"><?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $summary['effective_total_centavos']))) ?></td>
                            </tr>
                            <tr>
                                <td colspan="5" class="text-end fw-semibold py-2 text-success">Less: Verified Payments Applied (Net of Reversals):</td>
                                <td class="text-end pe-3 fw-bold text-success mgr-tabular">
                                    <?= (int) $summary['net_allocated_centavos'] > 0 ? '-' : '' ?><?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $summary['net_allocated_centavos']))) ?>
                                </td>
                            </tr>
                            <?php if ((int) $summary['credit_applications_centavos'] > 0): ?>
                            <tr>
                                <td colspan="5" class="text-end fw-semibold py-2 text-success">Less: Student Credit Applied (G-3):</td>
                                <td class="text-end pe-3 fw-bold text-success mgr-tabular">-<?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $summary['credit_applications_centavos']))) ?></td>
                            </tr>
                            <?php endif; ?>
                            <tr>
                                <td colspan="5" class="text-end fw-bold py-3">Outstanding Balance Due:</td>
                                <td class="text-end pe-3 fw-bolder fs-5 mgr-tabular <?= (int) $summary['outstanding_balance_centavos'] > 0 ? 'text-danger' : 'text-success' ?>">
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
                    <span class="fs-5 fw-bolder mgr-tabular"><?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $studentCredit['available_credit_centavos']))) ?></span>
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
<section class="container-fluid payment-page pb-4 no-print" id="or03CorrectionSection">
    <div class="row justify-content-center"><div class="col-lg-10 col-xl-9">
        <div class="accounting-panel" id="billingCorrectionRequestApp"
            data-api="<?= htmlspecialchars(BASE_URL.'/modules/payment/api/accounting/billing-corrections.php', ENT_QUOTES, 'UTF-8') ?>"
            data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <div class="p-2">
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
<?php paymentUserGuideDrawer('accounting_officer', 'view_soa'); ?>
<?php require_once __DIR__ . '/../../../../includes/layout-end.php'; ?>
