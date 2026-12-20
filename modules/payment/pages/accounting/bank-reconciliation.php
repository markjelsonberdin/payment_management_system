<?php
/**
 * SMS 2 - Bank Reconciliation Portal (Phase 3C)
 * Module: Payment Management
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once __DIR__ . '/../../../../includes/authentication.php';
require_once __DIR__ . '/../../../../includes/audit.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/PaymentMoney.php';

requireAuth();
requirePaymentPermission('payment.reconciliation.view');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$roleKey = getCurrentUserRoleKey();
$canImportStatements = paymentEffectivePermission($roleKey, 'payment.reconciliation.import');
$canProcessRecon = paymentEffectivePermission($roleKey, 'payment.reconciliation.process');
$canCompleteStmt = paymentEffectivePermission($roleKey, 'payment.reconciliation.complete');
$canReopenStmt = paymentEffectivePermission($roleKey, 'payment.reconciliation.reopen');

try {
    $stmt = $pdo->query("
        SELECT s.*, CONCAT('User #', s.uploaded_by) AS uploaded_by_name
        FROM bank_statements s
        ORDER BY s.uploaded_at DESC
    ");
    $statements = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $recentRows = $pdo->query("
        SELECT r.id, r.statement_id, r.reference_number, r.description, r.amount, r.transaction_date, r.status,
               r.matched_concern_id, r.matched_payment_id, s.filename
        FROM bank_statement_rows r
        JOIN bank_statements s ON s.id = r.statement_id
        WHERE s.source_bank = 'AUB'
        ORDER BY r.id DESC LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $statements = [];
    $recentRows = [];
    $dbError = $e->getMessage();
    error_log('AUB reconciliation page load failed: ' . $dbError);
}

$pageTitle    = 'Bank Reconciliation';
$activeModule = 'payment';
$activePage   = 'accounting/bank-reconciliation';
$breadcrumbs  = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Bank Reconciliation', 'url' => null],
];

require_once __DIR__ . '/../../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../../includes/layout-start.php';
?>

<?php renderBreadcrumbs($breadcrumbs); ?>
<link rel="stylesheet" href="<?= BASE_URL ?>/modules/payment/assets/css/payment-operational-tables.css">

<div class="container-fluid payment-page py-4">
    <!-- Header -->
    <header class="payment-page-header">
        <div class="payment-page-header-text">
            <h1 class="h3 payment-page-title"><i class="fas fa-university me-2" aria-hidden="true"></i>Bank Reconciliation</h1>
            <p>Import AUB CSV statements, review official and pending payment match candidates, investigate exceptions, and complete statements.</p>
        </div>
        <div class="payment-page-actions">
            <a href="payment-concern-portal.php" class="btn btn-outline-secondary">
                <i class="ti ti-arrow-left me-1"></i> Back to Concerns
            </a>
        </div>
    </header>

    <?php if (isset($dbError)): ?>
        <p class="small text-danger mb-3" role="status">AUB transaction records could not be loaded. Confirm the reconciliation migration was applied, then check the server log.</p>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Upload Card -->
        <?php if ($canImportStatements): ?>
        <div class="col-lg-4">
            <div class="card shadow-sm border-0 rounded-4 payment-table-toolbar">
                <div class="card-header bg-white border-0 pt-4 pb-0">
                    <h6 class="fw-bold mb-0"><i class="fas fa-cloud-upload-alt text-primary me-2"></i>Upload Statement</h6>
                </div>
                <div class="card-body">
                    <form id="uploadCsvForm" enctype="multipart/form-data">
                        <?= csrfField(); ?>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-muted">Bank Name</label>
                            <div class="form-control bg-light" aria-label="Bank: AUB (Asia United Bank)">AUB (Asia United Bank)</div>
                            <small class="text-muted" style="font-size: 0.7rem;">Currently only AUB CSV format is supported.</small>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-muted">CSV File</label>
                            <input type="file" class="form-control" name="statement_file" accept=".csv" required>
                            <small class="text-muted">Columns (in order): Date, Time, Reference, Description, Amount. Exact duplicate rows are skipped; near-duplicates are flagged for review.</small>
                        </div>
                        <button type="submit" class="btn btn-primary w-100 fw-bold shadow-sm" id="btnUpload">
                            <i class="ti ti-upload me-1"></i> Import Records
                        </button>
                    </form>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Upload History Card -->
        <div class="<?= $canImportStatements ? 'col-lg-8' : 'col-12' ?>">
            <div class="card shadow-sm border-0 rounded-4 overflow-hidden h-100 payment-operational-table">
                <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0"><i class="fas fa-history text-secondary me-2"></i>Statement Upload History</h6>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="brSelectStatement(null)">Show All Statements</button>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 text-nowrap">
                            <thead class="bg-light text-uppercase text-secondary" style="font-size: 0.75rem; letter-spacing: 0.5px;">
                                <tr>
                                    <th class="ps-4 py-3">File Name</th>
                                    <th class="py-3">Uploaded By</th>
                                    <th class="py-3">Date Uploaded</th>
                                    <th class="py-3 text-center">Rows</th>
                                    <th class="py-3 text-center">Status</th>
                                    <th class="text-end pe-4 py-3">Inspect</th>
                                </tr>
                            </thead>
                            <tbody class="border-top-0">
                                <?php if (count($statements) > 0): ?>
                                    <?php foreach ($statements as $stmt): ?>
                                        <tr>
                                            <td class="ps-4 payment-table-primary">
                                                <i class="fas fa-file-csv text-success me-2"></i><?= htmlspecialchars($stmt['filename']) ?>
                                            </td>
                                            <td class="payment-table-secondary"><?= htmlspecialchars($stmt['uploaded_by_name'] ?? 'System') ?></td>
                                            <td><span class="payment-table-primary"><?= date('M d, Y', strtotime($stmt['uploaded_at'])) ?></span><small class="payment-table-secondary"><?= date('h:i A', strtotime($stmt['uploaded_at'])) ?></small></td>
                                            <td class="text-center fw-bold text-primary"><?= number_format((int) $stmt['row_count']) ?></td>
                                            <td class="text-center">
                                                <?php
                                                $sBadge = match ($stmt['status']) {
                                                    'Completed' => 'bg-success',
                                                    'Reopened' => 'bg-warning text-dark',
                                                    'In Progress', 'Processed' => 'bg-info text-dark',
                                                    'Failed' => 'bg-danger',
                                                    default => 'bg-secondary',
                                                };
                                                ?>
                                                <span class="badge <?= $sBadge ?> rounded-pill px-3"><?= htmlspecialchars($stmt['status']) ?></span>
                                            </td>
                                            <td class="text-end pe-4">
                                                <button type="button" class="btn btn-sm btn-outline-primary" onclick="brSelectStatement(<?= (int) $stmt['id'] ?>)">Select</button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="6" class="py-5 text-center text-muted">
                                            <i class="ti ti-folder-open fs-3 mb-2 text-secondary opacity-50 d-block"></i>
                                            No bank statements uploaded yet.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Statement Overview Strip (Shown when a statement is selected) -->
    <div id="brStatementOverview" class="card shadow-sm border-0 rounded-4 mt-4 d-none">
        <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h6 class="fw-bold mb-1" id="brOvTitle">Statement</h6>
                <div class="d-flex flex-wrap align-items-center gap-1">
                    <span class="badge bg-primary me-2" id="brOvStatus">In Progress</span>
                    <span id="brOvCounts"></span>
                </div>
            </div>
            <div class="d-flex gap-2">
                <?php if ($canCompleteStmt): ?>
                    <button type="button" id="brBtnComplete" class="btn btn-success btn-sm fw-bold" onclick="brCompleteStatement()" disabled>Complete Statement</button>
                <?php endif; ?>
                <?php if ($canReopenStmt): ?>
                    <button type="button" id="brBtnReopen" class="btn btn-warning btn-sm fw-bold d-none" onclick="brPromptReopenStatement()">Reopen Statement</button>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Transactions Table with Search & Filters -->
    <div class="card shadow-sm border-0 rounded-4 mt-4 payment-operational-table">
        <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h6 class="fw-bold mb-0">Imported AUB Transactions <small class="text-muted fw-normal">(manual confirmation required; never auto-posts payments)</small></h6>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <input type="text" id="brFilterSearch" class="form-control form-control-sm" style="width: 220px;" placeholder="Search reference or description">
                <select id="brFilterStatus" class="form-select form-select-sm" style="width: 170px;" onchange="brLoadTransactions(1)">
                    <option value="">All Statuses</option>
                    <option value="Suggested">Suggested</option>
                    <option value="Matched">Matched</option>
                    <option value="Exception">Exception</option>
                    <option value="Discrepancy">Discrepancy</option>
                    <option value="Not Applicable">Not Applicable</option>
                    <option value="Unmatched">Unmatched</option>
                </select>
                <div class="form-check form-check-inline mb-0 small">
                    <input class="form-check-input" type="checkbox" id="brFilterNearDup" onchange="brLoadTransactions(1)">
                    <label class="form-check-label" for="brFilterNearDup">Near-Duplicates</label>
                </div>
                <button type="button" class="btn btn-sm btn-outline-primary" onclick="brLoadTransactions(1)">Filter</button>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="bg-light">
                    <tr>
                        <th class="ps-4">Row</th>
                        <th>Statement</th>
                        <th>Reference &amp; Description</th>
                        <th>Amount</th>
                        <th>Transaction Date</th>
                        <th>Status</th>
                        <th>Linked Payment / Concerns</th>
                        <th class="text-end pe-4">Action</th>
                    </tr>
                </thead>
                <tbody id="brTxTableBody">
                    <?php if (!$recentRows): ?>
                        <tr><td colspan="8" class="payment-table-empty">No bank reconciliation records found.</td></tr>
                    <?php else: foreach ($recentRows as $bankRow): ?>
                        <?php $moneyFmt = '₱ ' . PaymentMoney::fromDecimalString((string) $bankRow['amount'])->toDecimalString(); ?>
                        <tr>
                            <td class="ps-4 payment-table-primary">#<?= (int) $bankRow['id'] ?></td>
                            <td><span class="payment-table-primary"><?= htmlspecialchars($bankRow['filename']) ?></span></td>
                            <td>
                                <span class="payment-table-primary"><?= htmlspecialchars($bankRow['reference_number'] ?? '') ?></span>
                                <small class="payment-table-secondary d-block text-truncate" style="max-width:220px;"><?= htmlspecialchars((string) ($bankRow['description'] ?? '')) ?></small>
                            </td>
                            <td class="payment-table-money"><?= htmlspecialchars($moneyFmt) ?></td>
                            <td><span class="payment-table-primary"><?= htmlspecialchars($bankRow['transaction_date']) ?></span></td>
                            <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($bankRow['status']) ?></span></td>
                            <td><?= $bankRow['matched_payment_id'] ? '<span class="payment-table-primary">Payment #' . (int) $bankRow['matched_payment_id'] . '</span>' : '<span class="badge bg-light text-muted border">Unlinked</span>' ?></td>
                            <td class="text-end pe-4">
                                <button type="button" class="btn btn-sm btn-outline-primary" onclick="brOpenRowModal(<?= (int) $bankRow['id'] ?>)">Review</button>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Single Reusable Bank Transaction Review Modal -->
<div class="modal fade" id="brRowReviewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-primary text-white border-0">
                <h5 class="modal-title fw-bold"><i class="fas fa-university me-2"></i>Bank Transaction Review</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body bg-light" id="brRowModalBody"></div>
            <div class="modal-footer border-top">
                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Mandatory Reason Modal (Unlink / Not Applicable / Reopen Statement) -->
<div class="modal fade" id="brReasonModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-dark text-white border-0">
                <h6 class="modal-title fw-bold" id="brReasonModalTitle">Mandatory Reason Required</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form onsubmit="brSubmitReasonForm(event)">
                <div class="modal-body bg-light">
                    <input type="hidden" id="brReasonAction" value="">
                    <input type="hidden" id="brReasonTargetId" value="">
                    <label class="form-label small fw-bold">Documented Reason <span class="text-danger">*</span></label>
                    <textarea id="brReasonInput" class="form-control" rows="3" maxlength="500" required placeholder="Enter a clear audit reason"></textarea>
                </div>
                <div class="modal-footer border-top">
                    <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-dark fw-bold">Confirm</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
window.SMS2_BANK_RECON = {
    apiUrl: '<?= BASE_URL ?>/modules/payment/api/accounting/bank-reconciliation.php',
    importUrl: '<?= BASE_URL ?>/modules/payment/api/accounting/import-bank-statement.php',
    csrfToken: '<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>'
};
</script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/bank-reconciliation-workspace.js"></script>
<?php require_once __DIR__ . '/../../../../includes/layout-end.php'; ?>
