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
$canUnlinkMatch = paymentEffectivePermission($roleKey, 'payment.reconciliation.unlink');
$canMarkNotApplicable = paymentEffectivePermission($roleKey, 'payment.reconciliation.not_applicable');
$canCompleteStmt = paymentEffectivePermission($roleKey, 'payment.reconciliation.complete');
$canReopenStmt = paymentEffectivePermission($roleKey, 'payment.reconciliation.reopen');

$brKpis = ['statements' => 0, 'matched' => 0, 'exceptions' => 0, 'near_dups' => 0];
try {
    $stmt = $pdo->query("
        SELECT s.*, CONCAT('User #', s.uploaded_by) AS uploaded_by_name
        FROM bank_statements s
        ORDER BY s.uploaded_at DESC
    ");
    $statements = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $brKpis['statements'] = count($statements);

    $recentRows = $pdo->query("
        SELECT r.id, r.statement_id, r.reference_number, r.description, r.amount, r.transaction_date, r.status,
               r.matched_concern_id, r.matched_payment_id, s.filename
        FROM bank_statement_rows r
        JOIN bank_statements s ON s.id = r.statement_id
        WHERE s.source_bank = 'AUB'
        ORDER BY r.id DESC LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);

    try {
        $kpiRow = $pdo->query("
            SELECT
                SUM(CASE WHEN r.status = 'Matched' THEN 1 ELSE 0 END) AS matched_cnt,
                SUM(CASE WHEN r.status IN ('Exception', 'Discrepancy', 'Unmatched') THEN 1 ELSE 0 END) AS exc_cnt,
                SUM(CASE WHEN r.is_near_duplicate = 1 THEN 1 ELSE 0 END) AS near_dup_cnt
            FROM bank_statement_rows r
            JOIN bank_statements s ON s.id = r.statement_id
            WHERE s.source_bank = 'AUB'
        ")->fetch(PDO::FETCH_ASSOC);
        if (is_array($kpiRow)) {
            $brKpis['matched'] = (int) ($kpiRow['matched_cnt'] ?? 0);
            $brKpis['exceptions'] = (int) ($kpiRow['exc_cnt'] ?? 0);
            $brKpis['near_dups'] = (int) ($kpiRow['near_dup_cnt'] ?? 0);
        }
    } catch (Throwable $kpiEx) {
        // Fallback when extended near-duplicate columns are not present in a minimal schema
        foreach ($recentRows as $r) {
            $st = (string) ($r['status'] ?? '');
            if ($st === 'Matched') {
                $brKpis['matched']++;
            } elseif (in_array($st, ['Exception', 'Discrepancy', 'Unmatched'], true)) {
                $brKpis['exceptions']++;
            }
        }
    }
} catch (Exception $e) {
    $statements = [];
    $recentRows = [];
    $dbError = $e->getMessage();
    error_log('AUB reconciliation page load failed: ' . $dbError);
}

$pageTitle    = 'Bank Reconciliation';
$activeModule = 'payment';
$activePage   = 'accounting/bank-reconciliation';
$extraHeadCss = [BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=9'];
$breadcrumbs  = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Bank Reconciliation', 'url' => null],
];

require_once __DIR__ . '/../../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
$brGuidePortal = paymentUserGuideResolvePortalKey('accounting_officer') === 'accounting_manager' ? 'accounting_manager' : 'accounting_officer';
require_once __DIR__ . '/../../../../includes/layout-start.php';
?>

<?php renderBreadcrumbs($breadcrumbs); ?>
<link rel="stylesheet" href="<?= BASE_URL ?>/modules/payment/assets/css/payment-operational-tables.css">

<main class="container-fluid payment-page pms-ui accounting-dashboard py-4">
    <!-- Compact MIS/Stitch Header -->
    <header class="mgr-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-building-bank" aria-hidden="true"></i></span>
            <div>
                <div class="mgr-header__title-row">
                    <h1>AUB Bank Reconciliation</h1>
                    <span class="mgr-code-pill">Phase 3C · AUB CSV</span>
                </div>
                <p class="mgr-header__sub">Import AUB CSV statements, review official and pending payment match candidates, investigate exceptions, and complete statements.</p>
            </div>
        </div>
        <div class="mgr-header__actions">
            <?php paymentUserGuideButton($brGuidePortal, 'bank_reconciliation'); ?>
            <a href="payment-concern-portal.php" class="btn btn-outline-secondary btn-sm pms-btn-back">
                <i class="ti ti-arrow-left" aria-hidden="true"></i><span>Back to Concerns</span>
            </a>
        </div>
    </header>

    <?php if (isset($dbError)): ?>
        <section class="accounting-panel mb-4" role="status">
            <div class="mgr-modal-empty">
                <span class="mgr-modal-empty__icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span>
                <h3>Bank Reconciliation Records Temporarily Unavailable</h3>
                <p>AUB transaction records could not be loaded. Confirm the reconciliation migration was applied, then try refreshing.</p>
            </div>
        </section>
    <?php endif; ?>

    <!-- 4 Live Reconciliation KPI Cards -->
    <section class="mgr-kpi-4grid" aria-label="Bank reconciliation summary">
        <article class="accounting-kpi">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Imported Statements</span>
                <span class="accounting-kpi__icon"><i class="ti ti-file-spreadsheet" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="brKpiStatements"><?= number_format($brKpis['statements']) ?></p>
            <div class="accounting-kpi__foot"><span>AUB CSV uploads on record</span></div>
        </article>
        <article class="accounting-kpi">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Confirmed Matches</span>
                <span class="accounting-kpi__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="brKpiMatched"><?= number_format($brKpis['matched']) ?></p>
            <div class="accounting-kpi__foot"><span>Verified by Accounting Staff</span></div>
        </article>
        <article class="accounting-kpi <?= $brKpis['exceptions'] > 0 ? 'is-danger' : '' ?>">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Open Exceptions &amp; Discrepancies</span>
                <span class="accounting-kpi__icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="brKpiExceptions"><?= number_format($brKpis['exceptions']) ?></p>
            <div class="accounting-kpi__foot"><span>Blocks statement completion until resolved</span></div>
        </article>
        <article class="accounting-kpi">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Near-Duplicate Flags</span>
                <span class="accounting-kpi__icon"><i class="ti ti-copy-check" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="brKpiNearDups"><?= number_format($brKpis['near_dups']) ?></p>
            <div class="accounting-kpi__foot"><span>Retained for manual review</span></div>
        </article>
    </section>

    <!-- Upload + Statement History Row -->
    <div class="row g-4">
        <?php if ($canImportStatements): ?>
        <div class="col-lg-4">
            <section class="accounting-panel h-100" aria-labelledby="brUploadHeading">
                <div class="accounting-panel__heading">
                    <div>
                        <h2 id="brUploadHeading" class="mb-0"><i class="ti ti-cloud-upload me-1 text-primary" aria-hidden="true"></i>Upload AUB Statement</h2>
                        <p class="mb-0">SHA-256 duplicate file rejection · atomic import</p>
                    </div>
                </div>
                <form id="uploadCsvForm" enctype="multipart/form-data">
                    <?= csrfField(); ?>
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">Source Bank</label>
                        <input type="text" class="form-control form-control-sm" value="AUB (Asia United Bank)" readonly aria-label="Bank: AUB (Asia United Bank)">
                        <small class="text-muted">Only official AUB CSV statement files are supported.</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted" for="brStatementFileInput">CSV Statement File</label>
                        <input type="file" id="brStatementFileInput" class="form-control form-control-sm" name="statement_file" accept=".csv" required>
                        <small class="text-muted">Columns (in order): Date, Time, Reference, Description, Amount. Exact duplicate rows are skipped; near-duplicates are flagged for review.</small>
                    </div>
                    <button type="submit" class="btn btn-primary w-100 fw-semibold" id="btnUpload">
                        <i class="ti ti-upload me-1" aria-hidden="true"></i>Import AUB Records
                    </button>
                </form>
            </section>
        </div>
        <?php endif; ?>

        <div class="<?= $canImportStatements ? 'col-lg-8' : 'col-12' ?>">
            <section class="accounting-panel h-100 payment-operational-table" aria-labelledby="brHistoryHeading">
                <div class="accounting-panel__heading flex-wrap">
                    <div>
                        <h2 id="brHistoryHeading" class="mb-0"><i class="ti ti-history me-1 text-primary" aria-hidden="true"></i>Statement Upload History</h2>
                        <p class="mb-0">Select any statement to inspect progress, complete, or reopen with a documented reason.</p>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="brSelectStatement(null)"><i class="ti ti-list" aria-hidden="true"></i><span>Show All Statements</span></button>
                </div>

                <div class="table-responsive mgr-desktop-table">
                    <table class="table table-hover align-middle mb-0 text-nowrap">
                        <thead>
                            <tr>
                                <th>File Name</th>
                                <th>Uploaded By</th>
                                <th>Date Uploaded</th>
                                <th class="text-center">Rows</th>
                                <th class="text-center">Status</th>
                                <th class="text-end">Inspect</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($statements) > 0): ?>
                                <?php foreach ($statements as $stmt): ?>
                                    <?php
                                    $sTone = match ($stmt['status']) {
                                        'Completed' => 'is-success',
                                        'Reopened' => 'is-warning',
                                        'In Progress', 'Processed' => 'is-info',
                                        'Failed' => 'is-danger',
                                        default => 'is-neutral',
                                    };
                                    ?>
                                    <tr>
                                        <td class="payment-table-primary">
                                            <i class="ti ti-file-spreadsheet text-success me-2" aria-hidden="true"></i><?= htmlspecialchars($stmt['filename']) ?>
                                        </td>
                                        <td class="payment-table-secondary"><?= htmlspecialchars($stmt['uploaded_by_name'] ?? 'System') ?></td>
                                        <td>
                                            <span class="payment-table-primary"><?= date('M d, Y', strtotime($stmt['uploaded_at'])) ?></span>
                                            <small class="payment-table-secondary d-block"><?= date('h:i A', strtotime($stmt['uploaded_at'])) ?></small>
                                        </td>
                                        <td class="text-center fw-bold text-primary mgr-tabular"><?= number_format((int) $stmt['row_count']) ?></td>
                                        <td class="text-center">
                                            <span class="mgr-status-pill <?= $sTone ?>"><?= htmlspecialchars($stmt['status']) ?></span>
                                        </td>
                                        <td class="text-end">
                                            <button type="button" class="btn btn-sm btn-outline-primary" onclick="brSelectStatement(<?= (int) $stmt['id'] ?>)"><i class="ti ti-check" aria-hidden="true"></i><span>Select</span></button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="6">
                                        <div class="mgr-modal-empty">
                                            <span class="mgr-modal-empty__icon"><i class="ti ti-folder-open" aria-hidden="true"></i></span>
                                            <h3>No Statements Imported</h3>
                                            <p>Upload an AUB CSV statement file to start matching transactions.</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div id="brStatementsMobile" class="mgr-mobile-cards" aria-label="Imported statements mobile list">
                    <?php if (count($statements) > 0): ?>
                        <?php foreach ($statements as $stmt): ?>
                            <?php
                            $sTone = match ($stmt['status']) {
                                'Completed' => 'is-success',
                                'Reopened' => 'is-warning',
                                'In Progress', 'Processed' => 'is-info',
                                'Failed' => 'is-danger',
                                default => 'is-neutral',
                            };
                            ?>
                            <div class="mgr-mobile-card">
                                <div class="mgr-mobile-card__row">
                                    <strong class="text-truncate" style="max-width:210px"><?= htmlspecialchars($stmt['filename']) ?></strong>
                                    <span class="mgr-status-pill <?= $sTone ?>"><?= htmlspecialchars($stmt['status']) ?></span>
                                </div>
                                <div class="mgr-mobile-card__meta">
                                    <?= htmlspecialchars($stmt['uploaded_by_name'] ?? 'System') ?> · <?= date('M d, Y h:i A', strtotime($stmt['uploaded_at'])) ?> · <?= number_format((int) $stmt['row_count']) ?> rows
                                </div>
                                <div class="mgr-mobile-card__row mt-2">
                                    <small class="text-muted">Statement #<?= (int) $stmt['id'] ?></small>
                                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="brSelectStatement(<?= (int) $stmt['id'] ?>)"><i class="ti ti-check" aria-hidden="true"></i><span>Select</span></button>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="mgr-modal-empty">
                            <span class="mgr-modal-empty__icon"><i class="ti ti-folder-open" aria-hidden="true"></i></span>
                            <h3>No Statements Imported</h3>
                            <p>Upload an AUB CSV statement file to start matching transactions.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        </div>
    </div>

    <!-- Statement Overview Strip (Shown when a statement is selected) -->
    <section id="brStatementOverview" class="accounting-panel mt-4 d-none" aria-label="Selected statement overview">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h3 class="h6 fw-bold mb-1" id="brOvTitle">Statement</h3>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="mgr-status-pill is-info" id="brOvStatus">In Progress</span>
                    <span id="brOvCounts" class="d-inline-flex flex-wrap gap-1"></span>
                </div>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <?php if ($canCompleteStmt): ?>
                    <button type="button" id="brBtnComplete" class="btn btn-success btn-sm fw-semibold" onclick="brCompleteStatement()" disabled>
                        <i class="ti ti-circle-check me-1" aria-hidden="true"></i>Complete Statement
                    </button>
                <?php endif; ?>
                <?php if ($canReopenStmt): ?>
                    <button type="button" id="brBtnReopen" class="btn btn-warning btn-sm fw-semibold d-none" onclick="brPromptReopenStatement()">
                        <i class="ti ti-lock-open me-1" aria-hidden="true"></i>Reopen Statement
                    </button>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- Transactions Table with Search & Filters -->
    <section class="accounting-panel mt-4 payment-operational-table" aria-labelledby="brTxHeading">
        <div class="accounting-panel__heading flex-wrap">
            <div>
                <h2 id="brTxHeading" class="mb-0">Imported AUB Transactions</h2>
                <p class="mb-0">Manual staff confirmation required; matching never auto-posts or allocates payments.</p>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <input type="search" id="brFilterSearch" class="form-control form-control-sm" style="width: 220px;" placeholder="Search reference or description" aria-label="Search bank transactions">
                <select id="brFilterStatus" class="form-select form-select-sm w-auto" style="min-width: 165px;" onchange="brLoadTransactions(1)" aria-label="Filter transaction status">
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
                <button type="button" class="btn btn-sm btn-outline-primary" onclick="brLoadTransactions(1)">
                    <i class="ti ti-filter me-1" aria-hidden="true"></i>Filter
                </button>
                <button type="button" id="brExportExceptionsBtn" class="btn btn-sm btn-outline-secondary" title="Download currently filtered Unmatched and Exception rows as CSV (read-only)">
                    <i class="ti ti-download me-1" aria-hidden="true"></i>Export Exceptions CSV
                </button>
            </div>
        </div>

        <div class="table-responsive mgr-desktop-table">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Row</th>
                        <th>Statement</th>
                        <th>Reference &amp; Description</th>
                        <th class="text-end">Amount</th>
                        <th>Transaction Date</th>
                        <th>Status</th>
                        <th>Linked Payment / Concerns</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody id="brTxTableBody">
                    <?php if (!$recentRows): ?>
                        <tr>
                            <td colspan="8">
                                <div class="mgr-modal-empty">
                                    <span class="mgr-modal-empty__icon"><i class="ti ti-building-bank" aria-hidden="true"></i></span>
                                    <h3>No AUB Transactions Found</h3>
                                    <p>Import a statement or adjust your status filter to review bank rows.</p>
                                </div>
                            </td>
                        </tr>
                    <?php else: foreach ($recentRows as $bankRow): ?>
                        <?php
                        $moneyFmt = '₱ ' . PaymentMoney::fromDecimalString((string) $bankRow['amount'])->toDecimalString();
                        $rowTone = match ((string) $bankRow['status']) {
                            'Matched' => 'is-success',
                            'Suggested' => 'is-info',
                            'Exception', 'Discrepancy' => 'is-danger',
                            'Not Applicable' => 'is-neutral',
                            default => 'is-warning',
                        };
                        ?>
                        <tr>
                            <td class="payment-table-primary mgr-tabular">#<?= (int) $bankRow['id'] ?></td>
                            <td><span class="payment-table-primary"><?= htmlspecialchars($bankRow['filename']) ?></span></td>
                            <td>
                                <span class="payment-table-primary mgr-tabular"><?= htmlspecialchars($bankRow['reference_number'] ?? '') ?></span>
                                <small class="payment-table-secondary d-block text-truncate" style="max-width:220px;"><?= htmlspecialchars((string) ($bankRow['description'] ?? '')) ?></small>
                            </td>
                            <td class="payment-table-money text-end mgr-tabular"><?= htmlspecialchars($moneyFmt) ?></td>
                            <td><span class="payment-table-primary mgr-tabular"><?= htmlspecialchars($bankRow['transaction_date']) ?></span></td>
                            <td><span class="mgr-status-pill <?= $rowTone ?>"><?= htmlspecialchars($bankRow['status']) ?></span></td>
                            <td><?= $bankRow['matched_payment_id'] ? '<span class="payment-table-primary mgr-tabular">Payment #' . (int) $bankRow['matched_payment_id'] . '</span>' : '<span class="mgr-status-pill is-neutral">Unlinked</span>' ?></td>
                            <td class="text-end">
                                <button type="button" class="btn btn-sm btn-outline-primary" onclick="brOpenRowModal(<?= (int) $bankRow['id'] ?>)"><i class="ti ti-eye" aria-hidden="true"></i><span>Review</span></button>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

        <div id="brTxMobile" class="mgr-mobile-cards" aria-label="Imported AUB transactions mobile list">
            <?php if (!$recentRows): ?>
                <div class="mgr-modal-empty">
                    <span class="mgr-modal-empty__icon"><i class="ti ti-building-bank" aria-hidden="true"></i></span>
                    <h3>No AUB Transactions Found</h3>
                    <p>Import a statement or adjust your status filter to review bank rows.</p>
                </div>
            <?php else: foreach ($recentRows as $bankRow): ?>
                <?php
                $moneyFmt = '₱ ' . PaymentMoney::fromDecimalString((string) $bankRow['amount'])->toDecimalString();
                $rowTone = match ((string) $bankRow['status']) {
                    'Matched' => 'is-success',
                    'Suggested' => 'is-info',
                    'Exception', 'Discrepancy' => 'is-danger',
                    'Not Applicable' => 'is-neutral',
                    default => 'is-warning',
                };
                ?>
                <div class="mgr-mobile-card">
                    <div class="mgr-mobile-card__row">
                        <strong class="text-primary mgr-tabular">Row #<?= (int) $bankRow['id'] ?> · <?= htmlspecialchars($bankRow['reference_number'] ?? '') ?></strong>
                        <span class="mgr-status-pill <?= $rowTone ?>"><?= htmlspecialchars($bankRow['status']) ?></span>
                    </div>
                    <div class="mgr-mobile-card__meta">
                        <?= htmlspecialchars($bankRow['filename']) ?> · <?= htmlspecialchars($bankRow['transaction_date']) ?>
                    </div>
                    <div class="mgr-mobile-card__row mt-2">
                        <strong class="mgr-tabular"><?= htmlspecialchars($moneyFmt) ?></strong>
                        <button type="button" class="btn btn-sm btn-outline-primary" onclick="brOpenRowModal(<?= (int) $bankRow['id'] ?>)"><i class="ti ti-eye" aria-hidden="true"></i><span>Review</span></button>
                    </div>
                </div>
            <?php endforeach; endif; ?>
        </div>

        <div id="brPaginationBar" class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-3 mt-3 border-top">
            <div id="brPageInfo" class="small text-muted mgr-tabular" aria-live="polite">Loading pagination…</div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" id="brPagePrev" class="btn btn-sm btn-outline-secondary" disabled>
                    <i class="ti ti-chevron-left me-1" aria-hidden="true"></i>Previous
                </button>
                <button type="button" id="brPageNext" class="btn btn-sm btn-outline-secondary" disabled>
                    Next<i class="ti ti-chevron-right ms-1" aria-hidden="true"></i>
                </button>
            </div>
        </div>
    </section>
</main>

<!-- Single Reusable Bank Transaction Review Modal -->
<div class="modal fade mgr-modal" id="brRowReviewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header mgr-modal-header">
                <div class="d-flex align-items-center gap-2">
                    <span class="mgr-header__icon" style="width:36px;height:36px;font-size:1.1rem"><i class="ti ti-building-bank" aria-hidden="true"></i></span>
                    <div>
                        <h5 class="modal-title fw-bold mb-0">Bank Transaction Review</h5>
                        <small class="text-muted">Verify candidates, investigate exceptions, or link Payment Concerns</small>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body mgr-modal-body" id="brRowModalBody"></div>
            <div class="mgr-modal-footer">
                <p class="mgr-modal-footer__note mb-0"><i class="ti ti-lock me-1" aria-hidden="true"></i>Manual confirmation only · append-only audit trail</p>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i><span>Close</span></button>
            </div>
        </div>
    </div>
</div>

<!-- Mandatory Reason Modal (Unlink / Not Applicable / Reopen Statement) -->
<div class="modal fade mgr-modal" id="brReasonModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header mgr-modal-header">
                <div class="d-flex align-items-center gap-2">
                    <span class="mgr-header__icon" style="width:36px;height:36px;font-size:1.1rem"><i class="ti ti-clipboard-text" aria-hidden="true"></i></span>
                    <h6 class="modal-title fw-bold mb-0" id="brReasonModalTitle">Mandatory Reason Required</h6>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form onsubmit="brSubmitReasonForm(event)">
                <div class="modal-body mgr-modal-body">
                    <input type="hidden" id="brReasonAction" value="">
                    <input type="hidden" id="brReasonTargetId" value="">
                    <label class="form-label small fw-bold" for="brReasonInput">Documented Reason <span class="text-danger">*</span></label>
                    <textarea id="brReasonInput" class="form-control form-control-sm" rows="3" maxlength="500" required placeholder="Enter a clear audit reason"></textarea>
                </div>
                <div class="mgr-modal-footer">
                    <p class="mgr-modal-footer__note mb-0">Recorded permanently in reconciliation audit history.</p>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i><span>Cancel</span></button>
                        <button type="submit" class="btn btn-primary btn-sm fw-semibold"><i class="ti ti-check" aria-hidden="true"></i><span>Confirm</span></button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<script>
window.SMS2_BANK_RECON = {
    apiUrl: '<?= BASE_URL ?>/modules/payment/api/accounting/bank-reconciliation.php',
    importUrl: '<?= BASE_URL ?>/modules/payment/api/accounting/import-bank-statement.php',
    csrfToken: '<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>',
    capabilities: {
        canImport: <?= $canImportStatements ? 'true' : 'false' ?>,
        canProcess: <?= $canProcessRecon ? 'true' : 'false' ?>,
        canUnlink: <?= $canUnlinkMatch ? 'true' : 'false' ?>,
        canMarkNotApplicable: <?= $canMarkNotApplicable ? 'true' : 'false' ?>,
        canComplete: <?= $canCompleteStmt ? 'true' : 'false' ?>,
        canReopen: <?= $canReopenStmt ? 'true' : 'false' ?>
    }
};
</script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/bank-reconciliation-workspace.js?v=6"></script>
<?php paymentUserGuideDrawer($brGuidePortal, 'bank_reconciliation'); ?>
<?php require_once __DIR__ . '/../../../../includes/layout-end.php'; ?>
