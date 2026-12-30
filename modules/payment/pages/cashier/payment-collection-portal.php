<?php
/**
 * SMS 2 - Collection Reporting & Analytics
 * Module: Payment Management
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once __DIR__ . '/../../../../includes/authentication.php';
require_once __DIR__ . '/../../../../includes/audit.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/PaymentAllocationService.php';
require_once __DIR__ . '/../../includes/PaymentSecurityService.php';
require_once __DIR__ . '/../../includes/PaymentNotificationService.php';
require_once __DIR__ . '/../../includes/OfficialReceiptService.php';
require_once __DIR__ . '/../../includes/CashierWalkInPaymentService.php';
require_once __DIR__ . '/../../includes/PaymentSafeError.php';
require_once __DIR__ . '/../../includes/PaymentMoney.php';

requireAuth();
requirePaymentPermission('payment.collection');

// Tinanggal ko ang session_start() dito dahil karaniwang nasa authentication.php o config.php na ito.
// Kung mag-throw ng error na walang session, ibalik mo lang sa baba ng requireModuleAccess.
$cashier_id = (int) getCurrentUserId();
if ($cashier_id <= 0) {
    http_response_code(403);
    exit('Cashier account required.');
}
$schoolSalesEnabled = paymentSchoolSalesSellingEnabled();
$canSellSchoolItems = $schoolSalesEnabled
    && paymentRoleAllowsPermission(getCurrentUserRoleKey(), 'payment.school_sales')
    && userCanAccessModule('payment.school_sales');
$requestedView = $_GET['view'] ?? 'academic';
$cashierView = 'academic';
if ($requestedView === 'school-items') {
    if (!$schoolSalesEnabled) {
        http_response_code(404);
        exit('School item sales are unavailable.');
    }
    if (!$canSellSchoolItems) {
        http_response_code(403);
        exit('You do not have permission to sell school items.');
    }
    $cashierView = 'school-items';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['complete_sale'])) {
    if (!$schoolSalesEnabled) {
        http_response_code(404);
        exit('School item sales are unavailable.');
    }
    if (!$canSellSchoolItems) {
        http_response_code(403);
        exit('You do not have permission to sell school items.');
    }
    try {
        if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) throw new RuntimeException('Invalid CSRF token.');
        $items = json_decode((string) ($_POST['items_json'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        require_once __DIR__ . '/../../includes/CashSaleService.php';
        $sale = (new CashSaleService($pdo))->create((int) ($_POST['student_id'] ?? 0), $cashier_id, $items, trim((string) ($_POST['cash_received'] ?? '0.00')), trim((string) ($_POST['remarks'] ?? '')), trim((string) ($_POST['idempotency_key'] ?? '')));
        if (!($sale['duplicate'] ?? false)) {
            (new PaymentNotificationService($pdo))->notifySchoolSale((int) $_POST['student_id'], $sale['cash_sale_id'], (string) $sale['total'], $sale['receipt_number']);
            logActivity('process_cash_school_sale', 'Processed school sale of PHP ' . LedgerMoney::formatCentavos(LedgerMoney::storedToCentavos((string) $sale['total'])) . ' with OR ' . $sale['receipt_number'], 'payment', $cashier_id);
        }
        header('Location: print-receipt.php?cash_sale_id=' . (int) $sale['cash_sale_id'] . '&autoprint=1'); exit();
    } catch (Throwable $e) {
        // D-1b: never show raw SQL or exception text; the detail goes to the server log with a correlation id.
        PaymentSafeError::flash('cashier-collection', PaymentSafeError::forUser($e, 'cashier-school-sale'));
        header('Location: payment-collection-portal.php?view=school-items'); exit();
    }
}

$recentSales = [];
$salesHistoryUnavailable = false;
if ($cashierView === 'school-items') {
    try {
        $hasVoidTables = false;
        try {
            $vtStmt = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('cashier_sale_voids','cash_sale_line_reversals')");
            $hasVoidTables = (int) ($vtStmt ? $vtStmt->fetchColumn() : 0) === 2;
        } catch (Throwable) {
            $hasVoidTables = false;
        }
        $voidJoin = $hasVoidTables
            ? "LEFT JOIN (
                    SELECT r.original_cash_sale_id, SUM(r.refunded_line_total) AS refunded_total
                    FROM cash_sale_line_reversals r
                    JOIN cashier_sale_voids v ON v.cashier_sale_void_id = r.cashier_sale_void_id
                    WHERE v.status = 'Completed'
                    GROUP BY r.original_cash_sale_id
               ) sale_voids ON sale_voids.original_cash_sale_id = cs.cash_sale_id"
            : '';
        $refundedExpr = $hasVoidTables ? 'COALESCE(sale_voids.refunded_total, 0.00)' : '0.00';
        $netExpr = $hasVoidTables ? 'GREATEST(cs.total_amount - COALESCE(sale_voids.refunded_total, 0.00), 0.00)' : 'cs.total_amount';
        $statusExpr = $hasVoidTables
            ? "CASE
                    WHEN COALESCE(sale_voids.refunded_total, 0.00) <= 0 THEN 'Completed'
                    WHEN GREATEST(cs.total_amount - COALESCE(sale_voids.refunded_total, 0.00), 0.00) <= 0 THEN 'Voided / Refunded'
                    ELSE 'Partially Refunded'
               END"
            : "'Completed'";
        $recentSalesStmt = $pdo->prepare("SELECT cs.cash_sale_id, cs.receipt_number, cs.sold_at, cs.total_amount,
                {$refundedExpr} AS refunded_total, {$netExpr} AS net_total, {$statusExpr} AS net_status,
                s.full_name, s.student_number, COALESCE(items.item_names, '') AS items
            FROM cash_sales cs
            JOIN students s ON s.student_id = cs.student_id
            LEFT JOIN (
                SELECT cash_sale_id, GROUP_CONCAT(item_name_snapshot ORDER BY cash_sale_line_id SEPARATOR ', ') AS item_names
                FROM cash_sale_items GROUP BY cash_sale_id
            ) items ON items.cash_sale_id = cs.cash_sale_id
            {$voidJoin}
            WHERE cs.cashier_id = ? AND cs.sale_status = 'Completed'
            ORDER BY cs.sold_at DESC, cs.cash_sale_id DESC LIMIT 10");
        $recentSalesStmt->execute([$cashier_id]);
        $recentSales = $recentSalesStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('Cashier recent school sales: ' . $e->getMessage());
        $salesHistoryUnavailable = true;
    }
}

// ==========================================
// BACKEND: PROCESS WALK-IN PAYMENT
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['process_payment'])) {

    // CSRF Protection Check
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Invalid CSRF token.');
    }

    try {
        // D-1b: one service posts the payment in one transaction with the documented lock order
        // (OR sequence -> idempotency claim -> billing -> billing items -> payment / allocations).
        $posted = (new CashierWalkInPaymentService($pdo))->post($_POST, $cashier_id);
        $payment_id = $posted['payment_id'];

        if (!$posted['replay']) {
            // These side effects run after the payment is durable. Their failure must
            // not make the cashier believe the payment failed and submit a new charge.
            try {
                (new PaymentNotificationService($pdo))->notifyVerifiedPayment(
                    $posted['student_id'],
                    $payment_id,
                    $posted['amount'],   // S0-2b: DECIMAL string, no float
                    'Cashier walk-in',
                    $posted['receipt_number']
                );

                // Payment is now durable in Payment DB. Audit is authoritative in SMS2 Core.
                logActivity(
                    'process_walk_in_payment',
                    "Processed walk-in payment of ₱" . LedgerMoney::formatCentavos(LedgerMoney::storedToCentavos($posted['amount'])) . " (Context: {$posted['payment_context']}) for Billing ID #{$posted['billing_id']} with OR No: {$posted['receipt_number']}",
                    'payment',
                    (int) $cashier_id
                );
            } catch (Throwable $postCommitError) {
                error_log('Cashier payment post-commit notification/audit failed for payment ' . (int) $payment_id . ': ' . $postCommitError->getMessage());
            }
        }

        header("Location: print-receipt.php?payment_id=" . (int) $payment_id . "&autoprint=1");
        exit();

    } catch (Throwable $e) {
        // D-1b: never show raw SQL or exception text; the detail goes to the server log with a correlation id.
        PaymentSafeError::flash('cashier-collection', PaymentSafeError::forUser($e, 'cashier-walk-in'));
        header("Location: payment-collection-portal.php");
        exit();
    }
}

$cashierSafeError = PaymentSafeError::takeFlash('cashier-collection');
$pageTitle    = $cashierView === 'school-items' ? 'School Sales Portal' : 'Payment Collection Portal';
$activeModule = 'payment';
$activePage   = $cashierView === 'school-items' ? 'cashier/school-sales' : 'cashier/payment-collection-portal';
$extraHeadCss = [BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=9'];
$breadcrumbs  = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => $pageTitle, 'url' => null],
];

require_once __DIR__ . '/../../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
$cashierGuidePage = $cashierView === 'school-items' ? 'school_items_pos' : 'cashier_counter';
require_once __DIR__ . '/../../../../includes/layout-start.php';
?>

<?php renderBreadcrumbs($breadcrumbs); ?>

<main class="container-fluid payment-page pms-ui accounting-dashboard py-4">
    <!-- Compact MIS/Stitch Header -->
    <header class="mgr-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti <?= $cashierView === 'school-items' ? 'ti-shopping-bag' : 'ti-cash-register' ?>" aria-hidden="true"></i></span>
            <div>
                <div class="mgr-header__title-row">
                    <h1><?= $cashierView === 'school-items' ? 'School Sales Portal' : 'Cashier Collection Portal' ?></h1>
                    <span class="mgr-code-pill"><?= $cashierView === 'school-items' ? 'Cash-Only POS' : 'Walk-in Counter' ?></span>
                </div>
                <p class="mgr-header__sub">
                    <?= $cashierView === 'school-items'
                        ? 'Process Cash-Only School Item sales, issue Official Receipts (OR), log damaged stock / return inspections, and submit Daily Cash Closing.'
                        : 'Collect academic fees or approved school items over the counter and issue Official Receipts (OR).' ?>
                </p>
            </div>
        </div>
        <div class="mgr-header__actions">
            <?php paymentUserGuideButton('cashier', $cashierGuidePage); ?>
            <a href="walk-in-transaction-history.php" class="btn btn-outline-secondary btn-sm">
                <i class="ti ti-history me-1" aria-hidden="true"></i>My Transactions
            </a>
        </div>
    </header>

    <!-- Underlined Mode Switcher Tabs (Academic Payments | School Items) -->
    <nav class="nav nav-tabs mb-4" role="navigation" aria-label="Cashier collection type">
        <a class="nav-link fw-semibold <?= $cashierView === 'academic' ? 'active' : '' ?>" <?= $cashierView === 'academic' ? 'aria-current="page"' : '' ?> href="payment-collection-portal.php">
            <i class="ti ti-school me-1" aria-hidden="true"></i>Academic Payments
        </a>
        <?php if ($canSellSchoolItems): ?>
            <a class="nav-link fw-semibold <?= $cashierView === 'school-items' ? 'active' : '' ?>" <?= $cashierView === 'school-items' ? 'aria-current="page"' : '' ?> href="payment-collection-portal.php?view=school-items">
                <i class="ti ti-shopping-bag me-1" aria-hidden="true"></i>School Items
            </a>
        <?php endif; ?>
    </nav>

    <?php if ($cashierView === 'school-items'): ?>
        <?= PaymentSafeError::popupScript($cashierSafeError) /* D-1b: pop-up only; ?error= text is never shown */ ?>
        <?php require __DIR__ . '/school-items-panel.php'; ?>
    <?php else: ?>
    <?php if (isset($_GET['success'])): ?>
        <section class="accounting-panel mb-4 py-3" role="status">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div class="small text-success fw-semibold">
                    <i class="ti ti-circle-check me-2" aria-hidden="true"></i>Payment successfully processed! Receipt <strong class="mgr-tabular">#<?= htmlspecialchars($_GET['or'] ?? '', ENT_QUOTES, 'UTF-8') ?></strong> generated.
                </div>
                <?php if ((int) ($_GET['payment_id'] ?? 0) > 0): ?>
                    <a class="btn btn-sm btn-success" target="_blank" rel="noopener" href="print-receipt.php?payment_id=<?= (int) $_GET['payment_id'] ?>">
                        <i class="ti ti-printer me-1" aria-hidden="true"></i>Print Student Copy
                    </a>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>
    <?= PaymentSafeError::popupScript($cashierSafeError) /* D-1b: pop-up only; ?error= text is never shown */ ?>

    <div class="row g-4">
        <!-- LEFT COLUMN: Search Student & Billing Information -->
        <div class="col-lg-5">
            <section class="accounting-panel h-100" aria-labelledby="cashierStep1Title">
                <div class="accounting-panel__heading">
                    <div>
                        <h2 id="cashierStep1Title" class="mb-0"><i class="ti ti-search text-primary me-1" aria-hidden="true"></i>1. Search Student Record</h2>
                        <p class="mb-0">Look up student balance and unpaid fee categories.</p>
                    </div>
                </div>

                <div class="position-relative mb-2">
                    <div class="input-group">
                        <span class="input-group-text"><i class="ti ti-school" aria-hidden="true"></i></span>
                        <input type="text" class="form-control" id="searchStudentNumber" placeholder="Search by Student Number or Full Name..." aria-label="Search by Student Number or Full Name" autocomplete="off">
                        <button class="btn btn-primary px-4 fw-semibold" type="button" id="btnSearchStudent"><i class="ti ti-search" aria-hidden="true"></i><span>Find</span></button>
                    </div>
                    <div id="studentSearchDropdown" class="list-group position-absolute w-100 shadow-sm d-none mt-1" style="z-index: 1050; max-height: 260px; overflow-y: auto;" role="listbox" aria-label="Student search suggestions"></div>
                </div>
                <p id="studentLookupError" class="small text-danger mb-2 d-none" role="status" aria-live="polite"></p>

                <!-- Billing Details Box (Dynamic) -->
                <div id="studentBillingInfo" class="d-none mt-3">
                    <div class="mgr-drawer-section mb-3">
                        <h3 class="h6 fw-bold mb-1" id="lblStudentName">---</h3>
                        <div class="text-muted small mb-1">Student No: <span class="fw-semibold mgr-tabular" id="lblStudentNo">---</span></div>
                        <div class="text-muted small mb-0">Course / Year: <span class="fw-semibold" id="lblCourseYear">---</span></div>
                    </div>

                    <!-- Multi-Term Billing Selector (shown when student has >1 unpaid term billing) -->
                    <div id="billingTermSelectorWrap" class="mb-3 d-none">
                        <label class="form-label fw-bold small text-muted mb-1" for="billingTermSelect">
                            <i class="ti ti-calendar-event me-1" aria-hidden="true"></i>Select Unpaid Term Billing
                        </label>
                        <select class="form-select form-select-sm" id="billingTermSelect" aria-label="Select Unpaid Term Billing"></select>
                    </div>

                    <div class="d-flex justify-content-between small mb-2">
                        <span class="text-muted">Billing Reference:</span>
                        <span class="fw-bold text-primary mgr-tabular" id="lblBillingId">---</span>
                    </div>
                    <div class="d-flex justify-content-between small mb-2">
                        <span class="text-muted">Billing Type:</span>
                        <span class="fw-semibold" id="lblBillingTerm">---</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center small mb-2">
                        <span class="text-muted">Academic Year / Semester:</span>
                        <span class="d-flex align-items-center gap-1 text-end">
                            <span class="fw-semibold" id="lblAcademicTerm">---</span>
                            <span class="mgr-status-pill is-neutral d-none" id="studentTermStatusBadge"></span>
                        </span>
                    </div>
                    <div class="d-flex justify-content-between small mb-2">
                        <span class="text-muted">Total Assessment:</span>
                        <span class="fw-semibold mgr-tabular" id="lblTotalAmount">₱ 0.00</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center mb-3 border-bottom pb-3">
                        <span class="text-muted small fw-semibold">Current Balance Due:</span>
                        <span class="fw-bold text-danger fs-5 mgr-tabular" id="lblRemainingBalance">₱ 0.00</span>
                    </div>

                    <!-- Authoritative OR-03 Adjustments & G-3 Student Credits Strip -->
                    <div id="billingAdjustmentStrip" class="mgr-drawer-section py-2 px-3 mb-3 small d-none">
                        <div class="fw-semibold mb-1"><i class="ti ti-adjustments-alt me-1 text-primary" aria-hidden="true"></i>Authoritative Adjustments &amp; Credits</div>
                        <div class="d-flex flex-wrap gap-2 justify-content-between text-muted">
                            <span>Original: <strong class="mgr-tabular" id="lblAdjOriginal">₱ 0.00</strong></span>
                            <span id="lblAdjDebitWrap" class="d-none">OR-03 Debit: <strong class="text-warning mgr-tabular" id="lblAdjDebit">+₱ 0.00</strong></span>
                            <span id="lblAdjCreditWrap" class="d-none">OR-03 Credit: <strong class="text-success mgr-tabular" id="lblAdjCredit">-₱ 0.00</strong></span>
                            <span id="lblAdjStudentCreditWrap" class="d-none">Credit Applied: <strong class="text-info mgr-tabular" id="lblAdjStudentCredit">-₱ 0.00</strong></span>
                        </div>
                    </div>

                    <!-- Unpaid Fees Breakdown Container -->
                    <div id="unpaidFeesContainer" class="d-none mt-2">
                        <h3 class="mgr-drawer-section__title mb-2"><i class="ti ti-list-details me-1" aria-hidden="true"></i>Unpaid Fees by Category</h3>
                        <div id="unpaidFeesList" class="small"></div>
                    </div>
                </div>
            </section>
        </div>

        <!-- RIGHT COLUMN: Payment Encoding & OR Issuance -->
        <div class="col-lg-7">
            <section class="accounting-panel h-100 opacity-50" id="paymentPanel" style="pointer-events: none;" aria-labelledby="cashierStep2Title">
                <div class="accounting-panel__heading">
                    <div>
                        <h2 id="cashierStep2Title" class="mb-0"><i class="ti ti-cash text-success me-1" aria-hidden="true"></i>2. Receive Payment &amp; Issue OR</h2>
                        <p class="mb-0">Cash walk-in collection with server-authoritative centavo allocation.</p>
                    </div>
                </div>

                <form action="" method="POST" id="paymentForm" data-cashier-name="<?= htmlspecialchars(getCurrentUserName(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="process_payment" value="1">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="billing_id" id="inputBillingId">
                    <input type="hidden" name="student_id" id="inputStudentId">
                    <input type="hidden" name="idempotency_key" value="<?= htmlspecialchars(bin2hex(random_bytes(32)), ENT_QUOTES, 'UTF-8') ?>">

                    <div class="row g-3">
                        <div class="col-md-12">
                            <label class="form-label fw-bold small text-muted" for="inputPaymentContext">Payment Context <span class="text-danger">*</span></label>
                            <select class="form-select" name="payment_context" id="inputPaymentContext" required>
                                <option value="GENERAL_PRIORITY" selected>General / Full Payment (Covers All Fees Including Tuition)</option>
                                <option value="ENROLLMENT_PRIORITY">Enrollment Priority (RFID &rarr; Misc &rarr; Lab)</option>
                                <option value="CATEGORY_PRIORITY">Designated Category (Specific Fee Only)</option>
                            </select>
                        </div>

                        <div class="col-md-12 d-none" id="categorySelectionWrapper">
                            <label class="form-label fw-bold small text-muted" for="inputCategoryId">Select Specific Category <span class="text-danger">*</span></label>
                            <select class="form-select" name="category_id" id="inputCategoryId">
                                <option value="">Search a student first</option>
                            </select>
                            <small class="text-muted d-block mt-1">Payment will strictly be allocated only to items under this category.</small>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-bold small text-muted" for="inputAmountPaid">Amount Applied to Balance (₱) <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text text-success fw-bold">₱</span>
                                <input type="number" step="0.01" class="form-control fw-bold fs-5 text-success mgr-tabular" name="amount_paid" id="inputAmountPaid" placeholder="0.00" required>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-bold small text-muted" for="inputCashReceived">Cash Received (₱)</label>
                            <div class="input-group">
                                <span class="input-group-text fw-bold">₱</span>
                                <input type="number" step="0.01" class="form-control fw-bold fs-5 mgr-tabular" name="cash_received" id="inputCashReceived" placeholder="Amount tendered">
                            </div>
                            <div class="d-flex flex-wrap gap-1 mt-1" id="quickCashTenderBar" aria-label="Quick cash received buttons">
                                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" data-quick-cash="exact"><i class="ti ti-cash" aria-hidden="true"></i><span>Exact Cash</span></button>
                                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" data-quick-cash-add="10000">+₱100</button>
                                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" data-quick-cash-add="50000">+₱500</button>
                                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" data-quick-cash-add="100000">+₱1,000</button>
                            </div>
                        </div>

                        <!-- Quick-Denomination Amount Bar (A2) -->
                        <div class="col-12">
                            <div class="d-flex flex-wrap align-items-center gap-1" id="quickTenderBar" role="group" aria-label="Quick payment amount buttons">
                                <span class="small text-muted fw-semibold me-1"><i class="ti ti-bolt me-1" aria-hidden="true"></i>Quick Amount:</span>
                                <button type="button" class="btn btn-outline-success btn-sm" data-quick-tender="exact" title="Pay Full Scope Balance"><i class="ti ti-checks" aria-hidden="true"></i><span>Exact</span></button>
                                <button type="button" class="btn btn-outline-primary btn-sm d-none" id="btnQuickEnrollmentMin" data-quick-tender="enrollment_min" title="Apply Enrollment Minimum"><i class="ti ti-school" aria-hidden="true"></i><span>Enrollment Min</span></button>
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-quick-tender-add="10000">+₱100</button>
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-quick-tender-add="20000">+₱200</button>
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-quick-tender-add="50000">+₱500</button>
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-quick-tender-add="100000">+₱1,000</button>
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-quick-tender="clear"><i class="ti ti-eraser" aria-hidden="true"></i><span>Clear</span></button>
                            </div>
                        </div>

                        <!-- Live Allocation Waterfall Preview (A3) -->
                        <div class="col-12">
                            <div id="allocationWaterfallPreview" class="mgr-drawer-section py-2 px-3 mb-0 d-none" aria-live="polite">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="fw-semibold small"><i class="ti ti-list-check me-1 text-primary" aria-hidden="true"></i>Live Allocation Waterfall Preview</span>
                                    <span class="small text-muted mgr-tabular" id="allocationWaterfallScopeMeta"></span>
                                </div>
                                <div id="allocationWaterfallWarning" class="small text-danger fw-semibold mb-2 d-none" role="status"></div>
                                <div id="allocationWaterfallList" class="small"></div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-bold small text-muted">Payment Channel</label>
                            <div class="input-group">
                                <span class="input-group-text text-success fw-bold"><i class="ti ti-cash" aria-hidden="true"></i></span>
                                <input type="text" class="form-control fw-semibold" value="Cash (Walk-in)" readonly>
                            </div>
                            <input type="hidden" name="payment_channel" value="Cash">
                            <small class="text-muted"><i class="ti ti-lock me-1" aria-hidden="true"></i>Dedicated channel for walk-in counter payments.</small>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-bold small text-muted">Official Receipt (OR) / Ref No.</label>
                            <input type="text" class="form-control text-muted" placeholder="System Auto-Generated" readonly>
                            <small class="text-primary fw-semibold"><i class="ti ti-sparkles me-1" aria-hidden="true"></i>Automatically generated upon save.</small>
                        </div>

                        <div class="col-12">
                            <div class="mgr-drawer-section py-2 px-3 mb-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <div>
                                    <div class="form-label fw-bold small text-muted mb-0"><i class="ti ti-coins text-primary me-1" aria-hidden="true"></i>Change / Excess Calculation</div>
                                    <div class="small text-muted" id="cashChangePreview">Enter cash received to auto-compute change.</div>
                                </div>
                                <span class="fw-bolder fs-4 text-primary mgr-tabular" id="lblChangeAmount">₱ 0.00</span>
                            </div>
                        </div>

                        <div class="col-12">
                            <label class="form-label fw-bold small text-muted">Cashier Remarks / Notes</label>
                            <textarea class="form-control" name="remarks" rows="2" placeholder="Optional payment notes…"></textarea>
                        </div>
                    </div>

                    <div class="text-end mt-4">
                        <button type="submit" name="process_payment" class="btn btn-success fw-semibold px-4 py-2" id="btnProcessPayment" disabled>
                            <i class="ti ti-printer me-1" aria-hidden="true"></i>Complete Payment &amp; Print OR
                        </button>
                    </div>
                </form>
            </section>
        </div>
    </div>

<div class="modal fade mgr-modal" id="paymentReviewModal" tabindex="-1" aria-labelledby="paymentReviewTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header mgr-modal-header">
        <div class="d-flex align-items-center gap-2">
          <span class="mgr-header__icon" style="width:36px;height:36px;font-size:1.1rem"><i class="ti ti-receipt" aria-hidden="true"></i></span>
          <div>
            <h5 class="modal-title fw-bold mb-0" id="paymentReviewTitle">Review Cash Payment</h5>
            <small class="text-muted">Confirm figures before ledger posting</small>
          </div>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body mgr-modal-body">
        <p class="text-muted small mb-3">Confirm the cash payment before it is posted. The server performs the final validation and allocation.</p>
        <dl class="row mb-0 small">
          <dt class="col-5 text-muted">Student</dt><dd class="col-7 fw-semibold" id="reviewStudent">—</dd>
          <dt class="col-5 text-muted">Billing / Category</dt><dd class="col-7" id="reviewContext">—</dd>
          <dt class="col-5 text-muted">Current balance</dt><dd class="col-7 mgr-tabular" id="reviewBalance">—</dd>
          <dt class="col-5 text-muted">Amount applied</dt><dd class="col-7 fw-bold text-success mgr-tabular" id="reviewAmount">—</dd>
          <dt class="col-5 text-muted">Cash received</dt><dd class="col-7 mgr-tabular" id="reviewCash">—</dd>
          <dt class="col-5 text-muted">Change</dt><dd class="col-7 mgr-tabular" id="reviewChange">—</dd>
          <dt class="col-5 text-muted">Processed by</dt><dd class="col-7" id="reviewCashier">—</dd>
        </dl>
      </div>
      <div class="mgr-modal-footer">
        <p class="mgr-modal-footer__note mb-0"><i class="ti ti-shield-check me-1" aria-hidden="true"></i>Server-authoritative OR sequence</p>
        <div class="d-flex gap-2">
          <button type="button" class="btn btn-outline-secondary btn-sm pms-btn-back" data-bs-dismiss="modal"><i class="ti ti-arrow-left" aria-hidden="true"></i><span>Back</span></button>
          <button type="button" class="btn btn-success btn-sm fw-semibold" id="btnConfirmPayment"><i class="ti ti-check me-1" aria-hidden="true"></i>Confirm &amp; Process Payment</button>
        </div>
      </div>
    </div>
  </div>
</div>
<!-- Cache-busted scripts for Cashier walk-in exact-centavo collection -->
<script src="../../assets/js/money-format.js?v=20261228-b2"></script>
<script src="../../assets/js/payment-collection.js?v=20261228-b2"></script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/payment-search.js?v=20261228-b2"></script>
    <?php endif; ?>
</main>
<?php paymentUserGuideDrawer('cashier', $cashierGuidePage); ?>
<?php require_once __DIR__ . '/../../../../includes/layout-end.php'; ?>
