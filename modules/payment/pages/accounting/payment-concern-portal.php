<?php
/**
 * SMS 2 - Collection Reporting & Analytics
 * Module: Payment Management
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once __DIR__ . '/../../../../includes/authentication.php';
require_once __DIR__ . '/../../../../includes/audit.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/PaymentConcernService.php';
require_once __DIR__ . '/../../includes/PaymentConcernVerificationService.php';
require_once __DIR__ . '/../../includes/PaymentConcernWorkflowService.php';
require_once __DIR__ . '/../../includes/PaymentSafeError.php';

requireAuth();
requirePaymentPermission('payment.concern.view');
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$reviewer_id = getCurrentUserId();
$currentRoleKey = smsNormalizeRoleKey(getCurrentUserRoleKey());
$canConcernEvidence = paymentEffectivePermission($currentRoleKey, 'payment.concern.evidence.review');
$canConcernDecision = paymentEffectivePermission($currentRoleKey, 'payment.concern.decision');
$canConcernVerify = paymentEffectivePermission($currentRoleKey, 'payment.concern.verify');
$isManagerReadOnly = ($currentRoleKey === 'accounting_manager')
    || (!$canConcernEvidence && !$canConcernDecision && !$canConcernVerify);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_concern'])) {
    requireCsrf();
    $concern_id = (int)($_POST['concern_id'] ?? 0);
    $billing_id = filter_var($_POST['billing_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
    $action     = $_POST['action_concern'];
    $remarks    = trim($_POST['remarks'] ?? '');

    try {
        if ($concern_id < 1 || !in_array($action, ['Verify', 'Hold', 'Reject'], true)) {
            throw new Exception('Invalid concern decision.');
        }
        requirePaymentPermission($action === 'Verify' ? 'payment.concern.verify' : 'payment.concern.decision');
        $concernService = new PaymentConcernService($pdo);
        $verifiedData = [
            'amount' => $_POST['verified_amount'] ?? null,
            'reference_number' => $_POST['verified_reference'] ?? '',
            'transaction_date' => $_POST['verified_date'] ?? '',
            'payment_channel' => $_POST['verified_channel'] ?? '',
            'review_confirmed' => isset($_POST['review_confirmed']),
        ];
        $concernService->verifyConcern($concern_id, $action, $reviewer_id, $remarks, $billing_id, $verifiedData);
        $activity = ['Verify' => 'verify_payment_concern', 'Hold' => 'hold_payment_concern', 'Reject' => 'reject_payment_concern'][$action];
        logActivity($activity, "$action payment concern ID #{$concern_id}" . ($remarks !== '' ? "; Reason: " . substr($remarks, 0, 500) : ''), 'payment', (int)$reviewer_id);

        header("Location: payment-concern-portal.php?success=1");
        exit();

    } catch (Throwable $e) {
        // D-1b: never show raw SQL or exception text; the detail goes to the server log with a correlation id.
        PaymentSafeError::flash('concern-portal', PaymentSafeError::forUser($e, 'concern-decision'));
        header("Location: payment-concern-portal.php");
        exit();
    }
}


try {
    $concernService = new PaymentConcernService($pdo);
    $concernsList = $concernService->getQueue();
    
    // Evaluate rules for pending concerns
    $ruleEngine = new PaymentConcernVerificationService($pdo);

    foreach ($concernsList as &$concern) {
        if ($concern['ocr_status'] === 'Completed') {
            $eval = $ruleEngine->evaluateConcern($concern['concern_id']);
            $concern['rule_status'] = $eval['status'];
            $concern['rule_remarks'] = $eval['remarks'];

        }
    }

    $billingChoices = [];
    $billingRows = $pdo->query("SELECT billing_id, student_id, academic_year, semester, remaining_balance FROM billing ORDER BY billing_id DESC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($billingRows as $billingRow) {
        $billingChoices[(int)$billingRow['student_id']][] = $billingRow;
    }

} catch (Exception $e) {
    $concernsList = [];
    $billingChoices = [];
    $dbError = $e->getMessage();
    error_log('Payment matching review load failed: ' . $dbError);
}

$concernSafeError = PaymentSafeError::takeFlash('concern-portal');
$pageTitle    = $isManagerReadOnly ? 'Payment Concerns Oversight' : 'Payment Concern Portal';
$activeModule = 'payment';
$activePage   = 'accounting/payment-concerns';
if ($isManagerReadOnly) {
    $extraHeadCss = [BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=7'];
}
$breadcrumbs  = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => $pageTitle, 'url' => null],
];

// Read-only Manager Oversight dataset (Phase 3B workflow overview + safe legacy fallback).
$mgrOverviewRows = [];
$mgrKpis = ['open' => 0, 'waiting_bank' => 0, 'manual_verification' => 0, 'overdue' => 0];
if ($isManagerReadOnly && !isset($dbError)) {
    try {
        $wfService = new PaymentConcernWorkflowService($pdo);
        $wfOverview = $wfService->getQueueOverview(null, null);
        $wfItems = is_array($wfOverview['items'] ?? null) ? $wfOverview['items'] : [];
        $staffIds = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['assigned_staff_id'] ?? 0), $wfItems))));
        $staffNames = [];
        if ($staffIds !== []) {
            try {
                $uStmt = db()->prepare('SELECT id, full_name FROM users WHERE id IN (' . implode(',', array_fill(0, count($staffIds), '?')) . ')');
                $uStmt->execute($staffIds);
                $staffNames = array_column($uStmt->fetchAll(PDO::FETCH_ASSOC), 'full_name', 'id');
            } catch (Throwable $e) {
                error_log('Payment concern oversight staff lookup: ' . $e->getMessage());
            }
        }
        $nowTs = time();
        $closedStatuses = ['Resolved', 'Rejected', 'Closed'];
        foreach ($wfItems as $item) {
            $wStatus = (string) ($item['workflow_status'] ?? 'Submitted');
            $isClosed = in_array($wStatus, $closedStatuses, true);
            $isPaused = !empty($item['sla_is_paused']);
            $dueAt = (string) ($item['sla_due_at'] ?? '');
            $isOverdue = !$isClosed && !$isPaused && $dueAt !== '' && strtotime($dueAt) !== false && strtotime($dueAt) < $nowTs;
            if (!$isClosed) {
                $mgrKpis['open']++;
            }
            if ($wStatus === 'Waiting for Bank Verification') {
                $mgrKpis['waiting_bank']++;
            }
            if ($wStatus === 'Needs Manual Verification') {
                $mgrKpis['manual_verification']++;
            }
            if ($isOverdue) {
                $mgrKpis['overdue']++;
            }
            $sid = (int) ($item['assigned_staff_id'] ?? 0);
            $mgrOverviewRows[] = [
                'concern_id' => (int) $item['concern_id'],
                'concern_code' => 'PC-' . str_pad((string) $item['concern_id'], 4, '0', STR_PAD_LEFT),
                'full_name' => (string) ($item['full_name'] ?? ''),
                'student_number' => (string) ($item['student_number_snapshot'] ?? ''),
                'category' => (string) ($item['concern_category'] ?? 'Payment Inquiry'),
                'claimed_amount' => $item['claimed_amount'],
                'hellomoney_ref' => (string) ($item['hellomoney_reference'] ?? '—'),
                'assigned_officer' => $sid > 0 ? (string) ($staffNames[$sid] ?? ('Officer #' . $sid)) : 'Unassigned Queue',
                'workflow_status' => $wStatus,
                'sla_state' => $isClosed ? 'Completed' : ($isOverdue ? 'Overdue' : ($isPaused ? 'Paused' : 'On Track')),
                'sla_due_at' => $dueAt,
                'submitted_at' => (string) ($item['submitted_at'] ?? ''),
                'ocr_status' => (string) ($item['ocr_status'] ?? 'Pending'),
                'is_workflow_row' => true,
            ];
        }
        // Append any legacy concerns not yet in payment_concern_workflows so visibility is complete.
        $seenIds = array_flip(array_column($mgrOverviewRows, 'concern_id'));
        foreach ($concernsList as $legacy) {
            $cid = (int) ($legacy['concern_id'] ?? 0);
            if ($cid <= 0 || isset($seenIds[$cid])) {
                continue;
            }
            $vStatus = (string) ($legacy['verification_status'] ?? 'Pending');
            $mapped = match ($vStatus) {
                'Verified' => 'Resolved',
                'Rejected' => 'Rejected',
                'On Hold' => 'Needs Manual Verification',
                default => 'Submitted',
            };
            if (!in_array($mapped, $closedStatuses, true)) {
                $mgrKpis['open']++;
            }
            if ($mapped === 'Needs Manual Verification') {
                $mgrKpis['manual_verification']++;
            }
            $mgrOverviewRows[] = [
                'concern_id' => $cid,
                'concern_code' => 'PC-' . str_pad((string) $cid, 4, '0', STR_PAD_LEFT),
                'full_name' => (string) ($legacy['full_name'] ?? ''),
                'student_number' => (string) ($legacy['student_number'] ?? ''),
                'category' => 'Student Payment Concern',
                'claimed_amount' => $legacy['payment_amount'] ?? $legacy['extracted_amount'] ?? null,
                'hellomoney_ref' => (string) ($legacy['ocr_ref'] ?? '—'),
                'assigned_officer' => 'Accounting Officer Queue',
                'workflow_status' => $mapped,
                'sla_state' => in_array($mapped, $closedStatuses, true) ? 'Completed' : 'On Track',
                'sla_due_at' => '',
                'submitted_at' => (string) ($legacy['submitted_at'] ?? ''),
                'ocr_status' => (string) ($legacy['ocr_status'] ?? 'Pending'),
                'is_workflow_row' => false,
            ];
        }
    } catch (Throwable $e) {
        error_log('Manager Payment Concerns oversight load: ' . $e->getMessage());
    }
}

require_once __DIR__ . '/../../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../../includes/layout-start.php';
?>

<?php renderBreadcrumbs($breadcrumbs); ?>

<?php if ($isManagerReadOnly): ?>
<main class="container-fluid payment-page pms-ui py-4 accounting-dashboard">
    <!-- 1. Compact Header + Inline Toolbar (Stitch Read-Only Oversight) -->
    <header class="mgr-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-message-report" aria-hidden="true"></i></span>
            <div>
                <div class="mgr-header__title-row">
                    <h1>Payment Concerns Oversight</h1>
                    <span class="mgr-code-pill"><i class="ti ti-eye" aria-hidden="true"></i>Read-Only Visibility</span>
                </div>
                <p class="mgr-header__sub">Monitor active student payment investigations, SLA timers, and assigned Accounting Officers.</p>
            </div>
        </div>
        <div class="mgr-header__actions">
            <div class="input-group input-group-sm" style="min-width:220px;max-width:270px">
                <span class="input-group-text"><i class="ti ti-search" aria-hidden="true"></i></span>
                <input type="search" id="mgrConcernSearch" class="form-control" placeholder="Search student, HelloMoney ref, or #…" aria-label="Search payment concerns">
            </div>
            <select id="mgrConcernStatusFilter" class="form-select form-select-sm" style="min-width:190px" aria-label="Filter concern workflow status">
                <option value="">All Statuses</option>
                <option value="Submitted">Submitted</option>
                <option value="Waiting for Bank Verification">Waiting for Bank Verification</option>
                <option value="Waiting for Student">Waiting for Student</option>
                <option value="Needs Manual Verification">Needs Manual Verification</option>
                <option value="Resolved">Resolved</option>
                <option value="Rejected">Rejected</option>
            </select>
            <a href="payment-concern-portal.php" class="accounting-dashboard__refresh-button text-decoration-none">
                <i class="ti ti-refresh" aria-hidden="true"></i>
                <span>Refresh</span>
            </a>
        </div>
    </header>

    <?php if (isset($dbError)): ?>
        <section class="accounting-panel mb-4" role="status">
            <div class="mgr-modal-empty">
                <span class="mgr-modal-empty__icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span>
                <h3>Payment Concerns Temporarily Unavailable</h3>
                <p>Unable to load concern oversight data right now. Try refreshing in a moment.</p>
            </div>
        </section>
    <?php else: ?>
        <!-- 2. 4 Compact SLA & Queue KPI Cards (3px top accent) -->
        <section class="mgr-kpi-4grid" aria-label="Payment concern SLA summary">
            <article class="accounting-kpi">
                <div class="accounting-kpi__top">
                    <span class="accounting-kpi__label">Open Concerns</span>
                    <span class="accounting-kpi__icon"><i class="ti ti-folder-open" aria-hidden="true"></i></span>
                </div>
                <p class="accounting-kpi__value mgr-tabular" id="mgrConcernKpiOpen"><?= number_format($mgrKpis['open']) ?></p>
                <div class="accounting-kpi__foot"><span>Active investigations</span></div>
            </article>
            <article class="accounting-kpi">
                <div class="accounting-kpi__top">
                    <span class="accounting-kpi__label">Waiting for Bank Verification</span>
                    <span class="accounting-kpi__icon"><i class="ti ti-clock-pause" aria-hidden="true"></i></span>
                </div>
                <p class="accounting-kpi__value mgr-tabular" id="mgrConcernKpiWaitingBank"><?= number_format($mgrKpis['waiting_bank']) ?></p>
                <div class="accounting-kpi__foot"><span>SLA Paused</span></div>
            </article>
            <article class="accounting-kpi">
                <div class="accounting-kpi__top">
                    <span class="accounting-kpi__label">Needs Manual Verification</span>
                    <span class="accounting-kpi__icon"><i class="ti ti-checklist" aria-hidden="true"></i></span>
                </div>
                <p class="accounting-kpi__value mgr-tabular" id="mgrConcernKpiManual"><?= number_format($mgrKpis['manual_verification']) ?></p>
                <div class="accounting-kpi__foot"><span>Attention</span></div>
            </article>
            <article class="accounting-kpi is-danger">
                <div class="accounting-kpi__top">
                    <span class="accounting-kpi__label">Overdue (&gt; 3 Business Days SLA)</span>
                    <span class="accounting-kpi__icon"><i class="ti ti-clock-exclamation" aria-hidden="true"></i></span>
                </div>
                <p class="accounting-kpi__value mgr-tabular" id="mgrConcernKpiOverdue"><?= number_format($mgrKpis['overdue']) ?></p>
                <div class="accounting-kpi__foot"><span>Exceeds 3-day threshold</span></div>
            </article>
        </section>

        <!-- 3. Active & Recent Payment Concerns Monitoring Table + Mobile Cards -->
        <section class="accounting-panel" aria-labelledby="mgrConcernsTableTitle">
            <div class="accounting-panel__heading flex-wrap">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <h2 id="mgrConcernsTableTitle" class="mb-0">Active &amp; Recent Payment Concerns</h2>
                    <span class="mgr-status-pill is-neutral" id="mgrConcernCountPill"><?= number_format(count($mgrOverviewRows)) ?> records</span>
                </div>
                <p class="mb-0">Click "Inspect Read-Only" to view investigation summary &amp; audit trail</p>
            </div>

            <div class="table-responsive mgr-desktop-table">
                <table class="table table-hover align-middle mb-0" id="mgrConcernsTable">
                    <thead>
                        <tr>
                            <th>Concern #</th>
                            <th>Student Name &amp; ID</th>
                            <th>Category &amp; Claimed Amount</th>
                            <th>HelloMoney Ref</th>
                            <th>Assigned Officer</th>
                            <th>SLA Status</th>
                            <th>Workflow Status</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody id="mgrConcernTableBody">
                        <?php if (count($mgrOverviewRows) === 0): ?>
                            <tr>
                                <td colspan="8">
                                    <div class="mgr-modal-empty">
                                        <span class="mgr-modal-empty__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span>
                                        <h3>All caught up</h3>
                                        <p>No student payment concerns are currently recorded.</p>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($mgrOverviewRows as $item): ?>
                                <?php
                                $slaTone = match ($item['sla_state']) {
                                    'Overdue' => 'is-danger',
                                    'Paused' => 'is-info',
                                    'Completed' => 'is-neutral',
                                    default => 'is-success',
                                };
                                $wfTone = match ($item['workflow_status']) {
                                    'Resolved' => 'is-success',
                                    'Rejected' => 'is-danger',
                                    'Needs Manual Verification' => 'is-warning',
                                    'Waiting for Bank Verification', 'Waiting for Student' => 'is-info',
                                    default => 'is-neutral',
                                };
                                $searchHay = strtolower($item['concern_code'] . ' #' . $item['concern_id'] . ' ' . $item['full_name'] . ' ' . $item['student_number'] . ' ' . $item['hellomoney_ref'] . ' ' . $item['assigned_officer'] . ' ' . $item['category']);
                                ?>
                                <tr class="js-mgr-concern-row" data-status="<?= htmlspecialchars($item['workflow_status'], ENT_QUOTES, 'UTF-8') ?>" data-search="<?= htmlspecialchars($searchHay, ENT_QUOTES, 'UTF-8') ?>">
                                    <td class="fw-bold text-primary mgr-tabular"><?= htmlspecialchars($item['concern_code'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <div class="fw-semibold"><?= htmlspecialchars($item['full_name'], ENT_QUOTES, 'UTF-8') ?></div>
                                        <small class="text-muted mgr-tabular"><?= htmlspecialchars($item['student_number'], ENT_QUOTES, 'UTF-8') ?></small>
                                    </td>
                                    <td>
                                        <div class="small"><?= htmlspecialchars($item['category'], ENT_QUOTES, 'UTF-8') ?></div>
                                        <div class="fw-semibold mgr-tabular"><?= $item['claimed_amount'] !== null && $item['claimed_amount'] !== '' ? '₱ ' . number_format((float) $item['claimed_amount'], 2) : '—' ?></div>
                                    </td>
                                    <td class="small mgr-tabular"><?= htmlspecialchars($item['hellomoney_ref'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="small"><?= htmlspecialchars($item['assigned_officer'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><span class="mgr-status-pill <?= $slaTone ?>"><?= htmlspecialchars($item['sla_state'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td><span class="mgr-status-pill <?= $wfTone ?>"><?= htmlspecialchars($item['workflow_status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td class="text-end">
                                        <button type="button" class="btn btn-outline-primary btn-sm js-mgr-inspect-concern"
                                            data-concern-id="<?= (int) $item['concern_id'] ?>"
                                            data-concern-summary="<?= htmlspecialchars(json_encode($item, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="ti ti-eye me-1" aria-hidden="true"></i>Inspect Read-Only
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div id="mgrConcernMobileCards" class="mgr-mobile-cards" aria-label="Payment concerns mobile list">
                <?php if (count($mgrOverviewRows) === 0): ?>
                    <div class="mgr-modal-empty">
                        <span class="mgr-modal-empty__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span>
                        <h3>All caught up</h3>
                        <p>No student payment concerns are currently recorded.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($mgrOverviewRows as $item): ?>
                        <?php
                        $slaTone = match ($item['sla_state']) {
                            'Overdue' => 'is-danger',
                            'Paused' => 'is-info',
                            'Completed' => 'is-neutral',
                            default => 'is-success',
                        };
                        $wfTone = match ($item['workflow_status']) {
                            'Resolved' => 'is-success',
                            'Rejected' => 'is-danger',
                            'Needs Manual Verification' => 'is-warning',
                            'Waiting for Bank Verification', 'Waiting for Student' => 'is-info',
                            default => 'is-neutral',
                        };
                        $searchHay = strtolower($item['concern_code'] . ' #' . $item['concern_id'] . ' ' . $item['full_name'] . ' ' . $item['student_number'] . ' ' . $item['hellomoney_ref'] . ' ' . $item['assigned_officer'] . ' ' . $item['category']);
                        ?>
                        <div class="mgr-mobile-card js-mgr-concern-row" data-status="<?= htmlspecialchars($item['workflow_status'], ENT_QUOTES, 'UTF-8') ?>" data-search="<?= htmlspecialchars($searchHay, ENT_QUOTES, 'UTF-8') ?>">
                            <div class="mgr-mobile-card__row">
                                <strong class="text-primary mgr-tabular"><?= htmlspecialchars($item['concern_code'], ENT_QUOTES, 'UTF-8') ?></strong>
                                <span class="mgr-status-pill <?= $slaTone ?>"><?= htmlspecialchars($item['sla_state'], ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                            <div class="fw-semibold mt-1"><?= htmlspecialchars($item['full_name'], ENT_QUOTES, 'UTF-8') ?> <small class="text-muted mgr-tabular">(<?= htmlspecialchars($item['student_number'], ENT_QUOTES, 'UTF-8') ?>)</small></div>
                            <div class="mgr-mobile-card__meta"><?= htmlspecialchars($item['category'], ENT_QUOTES, 'UTF-8') ?> · Ref: <?= htmlspecialchars($item['hellomoney_ref'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($item['assigned_officer'], ENT_QUOTES, 'UTF-8') ?></div>
                            <div class="mgr-mobile-card__row mt-2">
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <strong class="mgr-tabular"><?= $item['claimed_amount'] !== null && $item['claimed_amount'] !== '' ? '₱ ' . number_format((float) $item['claimed_amount'], 2) : '—' ?></strong>
                                    <span class="mgr-status-pill <?= $wfTone ?>"><?= htmlspecialchars($item['workflow_status'], ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                                <button type="button" class="btn btn-outline-primary btn-sm js-mgr-inspect-concern"
                                    data-concern-id="<?= (int) $item['concern_id'] ?>"
                                    data-concern-summary="<?= htmlspecialchars(json_encode($item, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>">
                                    Inspect
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>

    <!-- 4. Right-Side Read-Only Investigation Summary Drawer -->
    <div class="offcanvas offcanvas-end" tabindex="-1" id="mgrConcernReadOnlyDrawer" aria-labelledby="mgrConcernDrawerTitle" style="width:min(480px, 100vw)">
        <div class="offcanvas-header border-bottom">
            <div>
                <div class="d-flex align-items-center gap-2">
                    <h2 class="offcanvas-title h6 fw-bold mb-0" id="mgrConcernDrawerTitle">Concern Investigation Summary</h2>
                    <span class="mgr-status-pill is-neutral">Read-Only</span>
                </div>
                <p class="small text-muted mb-0 mgr-tabular" id="mgrConcernDrawerSub">Select a concern to inspect</p>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
        </div>
        <div class="offcanvas-body" id="mgrConcernDrawerBody">
            <div class="mgr-modal-empty">
                <span class="mgr-modal-empty__icon"><i class="ti ti-eye" aria-hidden="true"></i></span>
                <h3>Select a concern</h3>
                <p>Choose Inspect Read-Only on any row to view evidence, bank links, and SLA history.</p>
            </div>
        </div>
        <div class="mgr-modal-footer">
            <p class="mgr-modal-footer__note"><i class="ti ti-lock me-1" aria-hidden="true"></i>Read-only oversight mode (payment_concern.view)</p>
            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="offcanvas">Close</button>
        </div>
    </div>
</main>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<script>
(() => {
    'use strict';
    const apiUrl = <?= json_encode(BASE_URL . '/modules/payment/api/accounting/payment-concern-workspace.php', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const searchInput = document.getElementById('mgrConcernSearch');
    const statusFilter = document.getElementById('mgrConcernStatusFilter');
    const countPill = document.getElementById('mgrConcernCountPill');
    const drawerEl = document.getElementById('mgrConcernReadOnlyDrawer');
    const drawerSub = document.getElementById('mgrConcernDrawerSub');
    const drawerBody = document.getElementById('mgrConcernDrawerBody');
    const moneyFmt = window.SMS2MoneyFormat || null;

    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const fmt = (v) => (v === null || v === undefined || v === '' ? 'Not recorded' : '₱ ' + (moneyFmt && typeof moneyFmt.formatDecimal === 'function' ? moneyFmt.formatDecimal(String(v)) : String(v)));

    function applyFilter() {
        const q = (searchInput?.value || '').trim().toLowerCase();
        const st = (statusFilter?.value || '').trim();
        let visibleDesktop = 0;
        document.querySelectorAll('.js-mgr-concern-row').forEach((node) => {
            const matchText = !q || (node.dataset.search || '').includes(q);
            const matchStatus = !st || node.dataset.status === st;
            const show = matchText && matchStatus;
            node.classList.toggle('d-none', !show);
            if (show && node.tagName === 'TR') visibleDesktop++;
        });
        if (countPill) countPill.textContent = `${visibleDesktop} ${visibleDesktop === 1 ? 'record' : 'records'}`;
    }
    searchInput?.addEventListener('input', applyFilter);
    statusFilter?.addEventListener('change', applyFilter);

    async function inspectConcern(summary) {
        if (!drawerEl || !drawerBody) return;
        drawerSub.textContent = `${summary.concern_code} · ${summary.full_name} (${summary.student_number})`;
        drawerBody.innerHTML = '<p class="small text-muted py-3">Loading read-only investigation summary…</p>';
        if (window.bootstrap && window.bootstrap.Offcanvas) {
            window.bootstrap.Offcanvas.getOrCreateInstance(drawerEl).show();
        }
        try {
            const res = await fetch(`${apiUrl}?action=detail&concern_id=${encodeURIComponent(String(summary.concern_id))}`, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            const payload = await res.json();
            if (!res.ok || !payload.success || !payload.data) {
                throw new Error(payload.message || 'Extended workflow details unavailable.');
            }
            const d = payload.data;
            const claimed = d.student_submitted || {};
            const ocr = d.ocr_evidence || {};
            const bank = d.accounting_verified?.linked_bank_transaction || null;
            const corr = d.financial_outcome || {};
            const sla = d.sla || {};
            const timeline = Array.isArray(d.timeline) ? d.timeline : [];

            drawerBody.innerHTML = `
                <div class="mgr-drawer-section">
                    <h3 class="mgr-drawer-section__title">Student Claimed Information (Immutable)</h3>
                    <div class="small mb-1"><strong>Student:</strong> ${esc(summary.full_name)} (${esc(summary.student_number)})</div>
                    <div class="small mb-1"><strong>Category:</strong> ${esc(claimed.concern_category || summary.category)}</div>
                    <div class="small mb-1"><strong>Claimed Amount:</strong> <span class="fw-semibold mgr-tabular">${fmt(claimed.claimed_amount ?? summary.claimed_amount)}</span></div>
                    <div class="small mb-1"><strong>Claimed Date:</strong> ${esc(claimed.claimed_payment_date || 'Not recorded')}</div>
                    <div class="small mb-0"><strong>HelloMoney Ref:</strong> <code class="small">${esc(claimed.hellomoney_reference || summary.hellomoney_ref)}</code></div>
                </div>
                <div class="mgr-drawer-section">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h3 class="mgr-drawer-section__title mb-0">OCR Evidence</h3>
                        <span class="mgr-status-pill is-neutral">Supporting Evidence Only</span>
                    </div>
                    <div class="small mb-1"><strong>Status:</strong> ${esc(ocr.status || summary.ocr_status || 'Pending')}</div>
                    <div class="small mb-1"><strong>Extracted Ref:</strong> ${esc(ocr.reference_number || 'Not extracted')}</div>
                    <div class="small mb-1"><strong>Extracted Amount:</strong> <span class="mgr-tabular">${fmt(ocr.extracted_amount)}</span></div>
                    <div class="small mb-0"><strong>Confidence:</strong> ${ocr.confidence_score !== null && ocr.confidence_score !== undefined ? esc(ocr.confidence_score) + '%' : 'Not available'}</div>
                </div>
                <div class="mgr-drawer-section">
                    <h3 class="mgr-drawer-section__title">Linked AUB Bank Transaction &amp; OR-03 Link</h3>
                    ${bank
                        ? `<div class="small mb-1 text-success fw-semibold">Linked Bank Row #${Number(bank.bank_row_id)} · Ref: ${esc(bank.reference_number)}</div>
                           <div class="small mb-0 mgr-tabular">Amount: ${fmt(bank.amount)} · Date: ${esc(bank.transaction_date || '—')}</div>`
                        : '<div class="small text-muted">No AUB bank transaction linked yet.</div>'}
                    ${corr.correction_request_id
                        ? `<div class="small mt-2 pt-2 border-top"><strong>OR-03 Correction #${Number(corr.correction_request_id)}:</strong> <span class="mgr-status-pill is-info">${esc(corr.correction_status || 'PendingManagerReview')}</span> · Requested ${fmt(corr.correction_requested_amount)}</div>`
                        : ''}
                </div>
                <div class="mgr-drawer-section">
                    <h3 class="mgr-drawer-section__title">SLA &amp; Audit Timeline (${timeline.length})</h3>
                    <div class="small mb-2"><strong>Workflow Status:</strong> <span class="mgr-status-pill is-info">${esc(d.workflow_status || summary.workflow_status)}</span> · <strong>Assigned:</strong> ${esc(summary.assigned_officer)}</div>
                    <div class="small text-muted mb-2"><strong>SLA:</strong> ${sla.is_paused ? 'Paused (' + esc(sla.pause_reason || 'Waiting') + ')' : (sla.is_overdue ? 'Overdue' : 'On Track')} ${sla.sla_due_at ? '· Due ' + esc(sla.sla_due_at) : ''}</div>
                    ${timeline.length
                        ? '<ul class="list-unstyled small mb-0">' + timeline.map((ev) => `<li class="border-top py-2"><div class="fw-semibold text-primary">${esc(ev.event_type)}</div><div class="text-muted">${esc(ev.created_at || '')}</div><div>${esc(ev.summary || '')}</div></li>`).join('') + '</ul>'
                        : '<p class="small text-muted mb-0">No timeline events recorded yet.</p>'}
                </div>
            `;
        } catch (_) {
            drawerBody.innerHTML = `
                <div class="mgr-drawer-section">
                    <h3 class="mgr-drawer-section__title">Concern Summary (Legacy Record)</h3>
                    <div class="small mb-1"><strong>Concern #:</strong> ${esc(summary.concern_code)}</div>
                    <div class="small mb-1"><strong>Student:</strong> ${esc(summary.full_name)} (${esc(summary.student_number)})</div>
                    <div class="small mb-1"><strong>Claimed Amount:</strong> ${fmt(summary.claimed_amount)}</div>
                    <div class="small mb-1"><strong>Workflow Status:</strong> ${esc(summary.workflow_status)}</div>
                    <div class="small mb-1"><strong>Assigned Officer:</strong> ${esc(summary.assigned_officer)}</div>
                    <div class="small mb-0"><strong>Submitted:</strong> ${esc(summary.submitted_at || 'Not recorded')}</div>
                </div>
            `;
        }
    }

    document.querySelectorAll('.js-mgr-inspect-concern').forEach((btn) => {
        btn.addEventListener('click', () => {
            try {
                inspectConcern(JSON.parse(btn.dataset.concernSummary || '{}'));
            } catch (_) {}
        });
    });
})();
</script>
<?php else: ?>
<link rel="stylesheet" href="<?= BASE_URL ?>/modules/payment/assets/css/payment-operational-tables.css">

<div class="container-fluid payment-page py-4">
    <!-- Header -->
    <header class="payment-page-header">
        <div class="payment-page-header-text">
            <h1 class="h3 payment-page-title"><i class="fas fa-headset me-2" aria-hidden="true"></i>Payment Concern Portal</h1>
            <p>Review student-submitted receipts and use Google OCR as supporting evidence.</p>
        </div>
        <div class="payment-page-actions">
            <div class="d-inline-flex align-items-center gap-2 me-2">
                <span class="badge rounded-pill bg-secondary px-3 py-2" id="pcwStaffAvailabilityBadge">Status: Active</span>
                <button type="button" class="btn btn-sm btn-outline-success" onclick="pcwSetAvailability('Available')">Set Available</button>
                <button type="button" class="btn btn-sm btn-outline-warning" onclick="pcwSetAvailability('Busy')">Set Busy</button>
            </div>
            <a href="payment-concern-portal.php" class="btn btn-outline-secondary" title="Refresh review queue">Refresh</a>
            <a href="bank-reconciliation.php" class="btn btn-outline-primary" title="Bank Reconciliation" aria-label="Bank Reconciliation">
                <i class="fas fa-university" aria-hidden="true"></i>
            </a>
            <div class="input-group w-auto shadow-sm">
                <span class="input-group-text bg-white border-end-0"><i class="ti ti-search text-muted"></i></span>
                <input type="text" class="form-control border-start-0 ps-0 table-live-search-input" data-table-target="#concernsTable" placeholder="Search concerns" aria-label="Search payment concerns">
            </div>
        </div>
    </header>

    <?php if (isset($_GET['success'])): ?>
        <p class="small text-success mb-3" role="status"><i class="ti ti-circle-check me-2"></i> Payment concern successfully updated.</p>
    <?php endif; ?>
    <?= PaymentSafeError::popupScript($concernSafeError) /* D-1b: pop-up only; ?error= text is never shown */ ?>
    <?php if (isset($dbError)): ?>
        <div class="alert alert-danger">The payment concern review queue is temporarily unavailable.</div>
    <?php endif; ?>

    <!-- Table of Concerns -->
    <div class="card shadow-sm border-0 rounded-4 overflow-hidden payment-operational-table">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 text-nowrap" id="concernsTable">
                    <thead class="bg-light text-uppercase text-secondary" style="font-size: 0.75rem; letter-spacing: 0.5px;">
                        <tr>
                            <th class="ps-4 py-3">ID #</th>
                            <th class="py-3">Student Details</th>
                            <th class="py-3">Payment Info</th>
                            <th class="py-3">Google OCR Extracted Data</th>
                            <th class="py-3 text-center">OCR Status</th>
                            <th class="py-3 text-center">Verification</th>
                            <th class="text-end pe-4 py-3">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="border-top-0">
                        <?php if (count($concernsList) > 0): ?>
                            <?php foreach ($concernsList as $row): ?>
                                <tr>
                                    <td class="ps-4 fw-bold text-primary">#<?= $row['concern_id'] ?></td>
                                    <td>
                                        <div class="payment-table-primary"><?= htmlspecialchars($row['full_name']) ?></div>
                                        <small class="payment-table-secondary"><?= htmlspecialchars($row['student_number']) ?></small>
                                    </td>
                                    <td>
                                        <div class="payment-table-money text-start"><?= $row['payment_amount'] !== null ? '₱ ' . number_format((float)$row['payment_amount'], 2) : 'Not linked' ?></div>
                                        <small class="payment-table-secondary"><?= htmlspecialchars((string)($row['payment_channel'] ?? 'N/A')) ?></small>
                                    </td>
                                    <td>
                                        <?php if ($canConcernEvidence): ?><div class="payment-table-primary small"><strong>Bank:</strong> <?= htmlspecialchars($row['bank_name'] ?? 'N/A') ?></div>
                                        <div class="payment-table-secondary"><strong>OCR Ref:</strong> <?= htmlspecialchars($row['ocr_ref'] ?? 'N/A') ?></div>
                                        <div class="payment-table-secondary">Confidence: <?= $row['confidence_score'] ? $row['confidence_score'] . '%' : 'N/A' ?></div>
                                    <?php else: ?><span class="text-muted small">Evidence review permission required</span><?php endif; ?></td>
                                    <td class="text-center">
                                        <?php if ($canConcernEvidence): ?><span class="badge bg-info-subtle text-info-emphasis border border-info-subtle px-2 py-1 mb-1"><?= htmlspecialchars($row['ocr_status']) ?></span>
                                        <?php if (isset($row['rule_status'])): ?>
                                            <div class="small fw-bold <?= $row['rule_status'] === 'READY_FOR_REVIEW' ? 'text-success' : 'text-danger' ?>">
                                                <i class="fas <?= $row['rule_status'] === 'READY_FOR_REVIEW' ? 'fa-check-circle' : 'fa-exclamation-triangle' ?>"></i>
                                                <?= htmlspecialchars($row['rule_status']) ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php else: ?><span class="text-muted small">Restricted</span><?php endif; ?></td>
                                    <td class="text-center">
                                        <?php 
                                        $vStatus = match($row['verification_status']) {
                                            'Verified' => 'bg-success',
                                            'Rejected' => 'bg-danger',
                                            'On Hold' => 'bg-info text-dark',
                                            default => 'bg-warning text-dark'
                                        };
                                        ?>
                                        <span class="badge rounded-pill <?= $vStatus ?> px-3 py-1">
                                            <?= htmlspecialchars($row['verification_status']) ?>
                                        </span>
                                    </td>
                                    <td class="text-end pe-4">
                                        <button type="button" class="btn btn-sm btn-outline-primary" title="Review payment concern #<?= (int)$row['concern_id'] ?>" aria-label="Review payment concern #<?= (int)$row['concern_id'] ?>" data-bs-toggle="modal" data-bs-target="#reviewModal<?= $row['concern_id'] ?>" onclick="pcwLoadWorkspaceDetail(<?= (int)$row['concern_id'] ?>)">
                                            <i class="ti ti-clipboard-check" aria-hidden="true"></i>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="7" class="payment-table-empty">
                                    <i class="ti ti-circle-check fs-3 mb-2 text-success opacity-50 d-block"></i>
                                    No pending payment concerns to review.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Render Modals Outside Table -->
<?php if (count($concernsList) > 0): ?>
    <?php foreach ($concernsList as $row): ?>
        <div class="modal fade" id="reviewModal<?= $row['concern_id'] ?>" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl">
                <div class="modal-content border-0 shadow-lg">
                    <div class="modal-header bg-primary text-white border-0">
                        <h5 class="modal-title fw-bold"><i class="ti ti-receipt me-2"></i>Review Payment Concern #<?= $row['concern_id'] ?></h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    
                    <div class="modal-body bg-light text-start p-0">
                        <div class="row g-0">
                            <!-- LEFT COLUMN: Image & OCR Scan -->
                            <div class="col-lg-4 border-end p-4 bg-white d-flex flex-column">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h6 class="fw-bold text-muted mb-0"><i class="fas fa-image me-2"></i>Receipt Image</h6>
                                    <div class="btn-group btn-group-sm" role="group" aria-label="Receipt zoom controls">
                                        <button type="button" class="btn btn-outline-secondary" onclick="pcwZoomReceipt(<?= (int)$row['concern_id'] ?>, 0.25)" title="Zoom in">+</button>
                                        <button type="button" class="btn btn-outline-secondary" onclick="pcwZoomReceipt(<?= (int)$row['concern_id'] ?>, -0.25)" title="Zoom out">-</button>
                                        <button type="button" class="btn btn-outline-secondary" onclick="pcwZoomReceipt(<?= (int)$row['concern_id'] ?>, 0)" title="Reset zoom">100%</button>
                                        <?php if ($canConcernEvidence && !empty($row['receipt_path'])): ?>
                                            <a class="btn btn-outline-primary" href="<?= BASE_URL ?>/modules/payment/api/accounting/view-receipt.php?concern_id=<?= (int)$row['concern_id'] ?>&amp;download=1" download title="Download receipt"><i class="ti ti-download" aria-hidden="true"></i></a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="text-center bg-light rounded border flex-grow-1 d-flex align-items-center justify-content-center overflow-auto position-relative" style="min-height: 400px; max-height: 600px;">
                                    <?php if ($canConcernEvidence && !empty($row['receipt_path'])): ?>
                                        <img id="receipt_img_<?= (int)$row['concern_id'] ?>" src="<?= BASE_URL ?>/modules/payment/api/accounting/view-receipt.php?concern_id=<?= (int)$row['concern_id'] ?>" alt="Receipt" class="img-fluid" style="object-fit: contain; max-height: 600px; transition: transform 0.15s ease;" onerror="this.hidden=true;this.nextElementSibling.hidden=false">
                                        <span class="text-muted p-3" hidden><i class="ti ti-photo-off fs-3 d-block mb-2" aria-hidden="true"></i>The receipt file is no longer available. Ask the student to send it again.</span>
                                    <?php else: ?>
                                        <span class="text-muted"><i class="ti ti-ban fs-3 d-block mb-2"></i>No image attached</span>
                                    <?php endif; ?>
                                </div>
                                <div class="small text-muted mt-3">
                                    <div><strong>Student:</strong> <?= htmlspecialchars($row['full_name']) ?> (<?= htmlspecialchars($row['student_number']) ?>)</div>
                                    <div><strong>Concern submitted:</strong> <?= htmlspecialchars($row['submitted_at']) ?></div>
                                    <div><strong>Linked payment:</strong> <?= $row['payment_id'] ? '#' . (int)$row['payment_id'] . ' · ₱' . number_format((float)$row['payment_amount'], 2) : 'None yet' ?></div>
                                </div>
                                <?php if ($canConcernEvidence): ?>
                                    <div class="mt-3">
                                        <button class="btn btn-outline-primary w-100 fw-bold" onclick="scanConcernOCR(<?= $row['concern_id'] ?>, this, <?= $row['ocr_status'] === 'Failed' ? 'true' : 'false' ?>)" <?= in_array($row['verification_status'], ['Pending', 'On Hold'], true) ? '' : 'disabled' ?>>
                                            <i class="fas fa-robot me-2"></i><?= $row['ocr_status'] === 'Failed' ? 'Retry Google Vision OCR' : 'Run Google Vision OCR Scan' ?>
                                        </button>
                                    </div>
                                <?php endif; ?>
                            </div>
                            
                            <!-- RIGHT COLUMN: Data & Verification -->
                            <div class="col-lg-8 p-4 d-flex flex-column">
                                <?php $canDecide = in_array($row['verification_status'], ['Pending', 'On Hold'], true) && ($canConcernDecision || $canConcernVerify); ?>
                                <form action="" method="POST" class="d-flex flex-column h-100">
                                    <?= csrfField(); ?>
                                    <input type="hidden" name="concern_id" value="<?= $row['concern_id'] ?>">
                                    <?php if ($row['payment_id']): ?><input type="hidden" name="billing_id" value="<?= (int)$row['billing_id'] ?>"><?php endif; ?>

                                    <h6 class="fw-bold text-muted mb-3"><i class="fas fa-clipboard-check me-2"></i>Extracted Data & Verification</h6>
                                    <div id="pcw_detail_panel_<?= (int)$row['concern_id'] ?>" class="mb-3"></div>
                                    
                                    <div class="bg-white p-3 rounded shadow-sm border mb-4">
                                        <div class="row mb-2">
                                            <div class="col-6 text-muted small fw-bold">Student</div>
                                            <div class="col-6 text-dark fw-bold"><?= htmlspecialchars($row['full_name']) ?> <small class="text-muted fw-normal">(<?= htmlspecialchars($row['student_number']) ?>)</small></div>
                                        </div>
                                        <div class="row mb-2">
                                            <div class="col-6 text-muted small fw-bold">Linked Payment Amount</div>
                                            <div class="col-6 text-primary fw-bold"><?= $row['payment_amount'] !== null ? '₱' . number_format((float)$row['payment_amount'], 2) : 'No linked payment' ?></div>
                                        </div>
                                        <hr class="my-2">
                                        
                                        <?php if ($canConcernEvidence): ?><!-- OCR Result placeholders -->
                                        <div class="row mb-2">
                                            <div class="col-6 text-muted small fw-bold">OCR Status</div>
                                            <div class="col-6"><span class="badge bg-secondary" id="ocr_status_badge_<?= $row['concern_id'] ?>"><?= htmlspecialchars($row['ocr_status']) ?></span></div>
                                        </div>
                                        <div class="row mb-2">
                                            <div class="col-6 text-muted small fw-bold">OCR Extracted Amount</div>
                                            <div class="col-6 text-success fw-bold" id="ocr_amount_<?= $row['concern_id'] ?>"><?= $row['extracted_amount'] !== null ? '₱' . number_format((float)$row['extracted_amount'], 2) : 'Not extracted' ?></div>
                                        </div>
                                        <div class="row mb-3">
                                            <div class="col-6 text-muted small fw-bold">OCR Reference No.</div>
                                            <div class="col-6 text-dark fw-bold" id="ocr_ref_<?= (int)$row['concern_id'] ?>"><?= htmlspecialchars($row['ocr_ref'] ?? 'Pending Scan') ?></div>
                                        </div>
                                        <div class="row mb-0"><div class="col-6 text-muted small fw-bold">Automated assessment</div><div class="col-6"><span class="badge bg-light text-dark border" id="ocr_assessment_<?= (int)$row['concern_id'] ?>"><?= htmlspecialchars($row['rule_status'] ?? 'OCR pending') ?></span></div></div>
                                    </div>

                                    <?php endif; ?><?php if ($canConcernEvidence): ?><div class="row g-3 mb-3">
                                        <div class="col-md-6">
                                            <div class="bg-white border rounded-3 p-3 h-100">
                                                <h6 class="fw-bold">Google OCR evidence</h6>
                                                <div class="small"><strong>Status:</strong> <span id="ocr_evidence_status_<?= (int)$row['concern_id'] ?>"><?= htmlspecialchars($row['extraction_status'] ?? $row['ocr_status']) ?></span></div>
                                                <div class="small"><strong>Reference:</strong> <span id="ocr_evidence_ref_<?= (int)$row['concern_id'] ?>"><?= htmlspecialchars($row['ocr_ref'] ?? 'Not extracted') ?></span></div>
                                                <div class="small"><strong>Amount:</strong> <span id="ocr_evidence_amount_<?= (int)$row['concern_id'] ?>"><?= $row['extracted_amount'] !== null ? '₱' . number_format((float)$row['extracted_amount'], 2) : 'Not extracted' ?></span></div>
                                                <div class="small"><strong>Date:</strong> <span id="ocr_evidence_date_<?= (int)$row['concern_id'] ?>"><?= htmlspecialchars($row['transaction_date'] ?? 'Not extracted') ?></span></div>
                                                <div class="small"><strong>Time:</strong> <span id="ocr_evidence_time_<?= (int)$row['concern_id'] ?>"><?= htmlspecialchars($row['transaction_time'] ?? 'Not extracted') ?></span></div>
                                                <div class="small"><strong>Receipt channel:</strong> <span id="ocr_evidence_channel_<?= (int)$row['concern_id'] ?>"><?= htmlspecialchars($row['bank_name'] ?? 'Not extracted') ?></span></div>
                                                <div class="small"><strong>Confidence:</strong> <span id="ocr_evidence_confidence_<?= (int)$row['concern_id'] ?>"><?= $row['confidence_score'] !== null ? htmlspecialchars((string)$row['confidence_score']) . '%' : 'Not available' ?></span></div>
                                                <div class="small"><strong>Review indicators:</strong> <span id="ocr_evidence_indicators_<?= (int)$row['concern_id'] ?>">Run OCR or review the receipt manually.</span></div>
                                                <div class="small mt-2 text-muted">OCR values are evidence only. Compare them with the original receipt before deciding.</div>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="bg-white border rounded-3 p-3 h-100">
                                                <h6 class="fw-bold">Review indicators</h6>
                                                <div class="small"><strong>Assessment:</strong> <span id="ocr_review_assessment_<?= (int)$row['concern_id'] ?>"><?= htmlspecialchars($row['rule_status'] ?? 'Pending OCR') ?></span></div>
                                                <div class="small text-muted mt-2" id="ocr_review_indicators_<?= (int)$row['concern_id'] ?>"><?= htmlspecialchars($row['rule_remarks'] ?? 'Run OCR or review the receipt manually.') ?></div>
                                            </div>
                                        </div>
                                    </div>
                                    <?php endif; ?><?php if ($row['verification_status'] === 'On Hold'): ?>
                                        <p class="small text-warning-emphasis mb-2"><strong>On hold:</strong> <?= htmlspecialchars($row['hold_reason'] ?? '') ?></p>
                                    <?php endif; ?>
                                    <?php if ($canConcernEvidence): ?><div class="small text-muted py-2 d-none" id="ocr_scan_notice_<?= (int)$row['concern_id'] ?>" role="status" aria-live="polite"></div><?php endif; ?>

                                    <hr class="my-3">
                                    <h6 class="fw-bold text-primary mb-2"><i class="ti ti-edit me-2"></i>Accounting verified values</h6>
                                    <p class="small text-muted">Confirm these values against the receipt image. OCR does not approve or reject a payment.</p>
                                    <div class="row g-2 mb-3">
                                        <div class="col-md-6">
                                            <label class="form-label small fw-bold text-muted">Verified Amount</label>
                                            <div class="input-group input-group-sm">
                                                <span class="input-group-text">₱</span>
                                                <input type="number" step="0.01" min="0.01" name="verified_amount" class="form-control" value="<?= htmlspecialchars((string)($canConcernEvidence ? ($row['extracted_amount'] ?? $row['payment_amount'] ?? '') : ($row['payment_amount'] ?? ''))) ?>">
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small fw-bold text-muted">Reference No.</label>
                                            <input type="text" name="verified_reference" class="form-control form-control-sm" value="<?= htmlspecialchars((string)($canConcernEvidence ? ($row['ocr_ref'] ?? '') : '')) ?>" maxlength="100">
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small fw-bold text-muted">Payment Channel</label>
                                            <select name="verified_channel" class="form-select form-select-sm"><option value="">Select channel</option><?php foreach(['Bank Transfer'] as $channel): ?><option value="<?= $channel ?>" <?= $canConcernEvidence && strcasecmp((string)($row['bank_name'] ?? ''), $channel) === 0 ? 'selected' : '' ?>><?= $channel ?></option><?php endforeach; ?></select>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small fw-bold text-muted">Transaction Date</label>
                                            <input type="date" name="verified_date" class="form-control form-control-sm" value="<?= htmlspecialchars((string)($canConcernEvidence ? ($row['transaction_date'] ?? '') : '')) ?>">
                                        </div>
                                    </div>

                                    <?php if (!$row['payment_id'] && $canDecide): ?>
                                        <div class="mb-3">
                                            <label class="form-label fw-bold small">Apply to Billing — Select Student Billing Record</label>
                                            <select name="billing_id" class="form-select">
                                                <option value="">Select the student's billing</option>
                                                <?php foreach ($billingChoices[(int)$row['student_id']] ?? [] as $bill): ?>
                                                    <option value="<?= (int)$bill['billing_id'] ?>">#<?= (int)$bill['billing_id'] ?> · <?= htmlspecialchars($bill['academic_year']) ?> <?= htmlspecialchars($bill['semester']) ?> · Balance ₱<?= number_format((float)$bill['remaining_balance'], 2) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    <?php endif; ?>

                                    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="review_confirmed" value="1" id="reviewConfirmed<?= (int)$row['concern_id'] ?>"><label class="form-check-label fw-bold" for="reviewConfirmed<?= (int)$row['concern_id'] ?>">I reviewed the original receipt, entered the verified values, and considered any available OCR evidence.</label></div>

                                    <div class="mb-3">
                                        <label class="form-label fw-bold small text-muted">Review reason / notes (required for Hold or Reject)</label>
                                        <textarea class="form-control" name="remarks" rows="3" placeholder="Describe your investigation or rejection reason"></textarea>
                                    </div>

                                    <div class="mb-4">
                                        <label class="form-label fw-bold small text-muted">Decision <span class="text-danger">*</span></label>
                                        <select class="form-select fw-bold" name="action_concern" required <?= $canDecide ? '' : 'disabled' ?>>
                                            <option value="">Select decision</option>
                                            <?php if ($canConcernVerify): ?><option value="Verify">Approve &amp; Verify (Update Ledger)</option><?php endif; ?>
                                            <?php if ($canConcernDecision): ?>
                                                <option value="Hold">Hold for Investigation</option>
                                                <option value="Reject">Reject Concern</option>
                                            <?php endif; ?>
                                        </select>
                                    </div>

                                    <div class="mt-auto pt-3 border-top d-flex gap-2 justify-content-end">
                                        <button type="button" class="btn btn-light border shadow-sm" data-bs-dismiss="modal">Cancel</button>
                                        <button type="submit" class="btn btn-primary px-4 fw-bold shadow-sm" <?= $canDecide ? '' : 'disabled' ?>>Submit Decision</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<script>
const CSRF_TOKEN = '<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>';

function scanConcernOCR(concernId, btnElement, retry = false) {
    const originalText = btnElement.innerHTML;
    const notice = document.getElementById('ocr_scan_notice_' + concernId);
    if (notice) {
        notice.className = 'small text-muted py-2';
        notice.textContent = 'Scanning the receipt. Extracted values will appear here for review.';
    }
    btnElement.innerHTML = '<i class="ti ti-loader me-2"></i> Scanning...';
    btnElement.disabled = true;

    fetch("<?= BASE_URL ?>/modules/payment/api/accounting/ocr-scan-concern.php", {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ concern_id: concernId, csrf_token: CSRF_TOKEN, retry: retry === true })
    })
    .then(async res => {
        const payload = await res.json();
        if (!res.ok) {
            throw new Error(payload.message || payload.error || 'OCR request failed.');
        }
        return payload;
    })
    .then(data => {
        if (data.success) {
            const evidence = data.evidence || {};
            const indicators = Array.isArray(data.review_indicators) ? data.review_indicators : [];
            const setText = (suffix, value, fallback = 'Not extracted') => {
                const element = document.getElementById(suffix + concernId);
                if (element) element.textContent = value === null || value === undefined || value === '' ? fallback : String(value);
            };
            const amount = evidence.amount === null || evidence.amount === undefined || evidence.amount === ''
                ? 'Not extracted'
                : '\u20B1' + Number(evidence.amount).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            const reviewSummary = indicators.length ? indicators.join(', ') : 'No OCR quality indicators flagged. Accounting review is still required.';
            const assessment = indicators.length ? 'Manual review required' : 'Evidence extracted - Accounting review required';
            setText('ocr_amount_', amount);
            setText('ocr_ref_', evidence.reference_number);
            setText('ocr_assessment_', assessment);
            setText('ocr_evidence_status_', 'Completed');
            setText('ocr_evidence_ref_', evidence.reference_number);
            setText('ocr_evidence_amount_', amount);
            setText('ocr_evidence_date_', evidence.transaction_date);
            setText('ocr_evidence_time_', evidence.transaction_time);
            setText('ocr_evidence_channel_', evidence.channel);
            setText('ocr_evidence_confidence_', evidence.confidence_score === null || evidence.confidence_score === undefined ? null : evidence.confidence_score + '%', 'Not available');
            setText('ocr_evidence_indicators_', reviewSummary);
            setText('ocr_review_assessment_', assessment);
            setText('ocr_review_indicators_', reviewSummary);
            const badge = document.getElementById('ocr_status_badge_' + concernId);
            if (badge) {
                badge.textContent = 'Completed';
                badge.className = 'badge bg-success';
            }
            btnElement.innerHTML = '<i class="ti ti-circle-check me-2"></i> OCR Scan Complete';
            if (notice) {
                notice.className = 'small text-success py-2';
                notice.textContent = 'OCR evidence loaded. Compare every extracted value with the original receipt; OCR does not approve or reject payment.';
            }
        } else {
            if (notice) {
                notice.className = 'alert alert-warning py-2';
                notice.textContent = data.message || data.error || 'OCR could not complete. Manual receipt review remains available.';
            }
            btnElement.innerHTML = originalText;
            btnElement.disabled = false;
        }
    })
    .catch(err => {
        console.error(err);
        if (notice) {
            notice.className = 'alert alert-warning py-2';
            notice.textContent = err.message || 'Network error during OCR scan.';
        }
        btnElement.innerHTML = originalText;
        btnElement.disabled = false;
    });
}
</script>

<!-- Dedicated OR-03 Financial Correction Modal (Owner-Approved Option A) -->
<div class="modal fade" id="pcwOr03CorrectionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-dark text-white border-0">
                <h5 class="modal-title fw-bold"><i class="ti ti-scale me-2"></i>Record Financial Correction (OR-03 Manager Approval)</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form onsubmit="pcwSubmitOr03Correction(event)">
                <div class="modal-body bg-light">
                    <p class="small text-muted mb-3">Corrections affecting already-posted financial records preserve original transactions and require independent Accounting Manager approval before posting.</p>
                    <input type="hidden" name="concern_id" id="or03ConcernId" value="">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Target Billing Item ID <span class="text-danger">*</span></label>
                            <input type="number" min="1" name="billing_item_id" class="form-control form-control-sm" required placeholder="Billing item ID">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Corrected Effective Amount (₱) <span class="text-danger">*</span></label>
                            <input type="text" name="requested_amount" class="form-control form-control-sm" required placeholder="0.00">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Supporting Reference No. <span class="text-danger">*</span></label>
                            <input type="text" name="evidence_reference" class="form-control form-control-sm" maxlength="120" required placeholder="Bank or voucher reference">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Evidence Document Reference <span class="text-danger">*</span></label>
                            <input type="text" name="evidence_file_ref" class="form-control form-control-sm" maxlength="255" required placeholder="Private evidence path or receipt ID">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-bold">Mandatory Correction Reason <span class="text-danger">*</span></label>
                            <textarea name="reason" class="form-control form-control-sm" rows="3" maxlength="500" required placeholder="Explain why this posted financial record requires a compensating adjustment"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-top">
                    <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-dark fw-bold">Submit for Accounting Manager Approval</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
window.SMS2_CONCERN_WORKSPACE = {
    apiUrl: '<?= BASE_URL ?>/modules/payment/api/accounting/payment-concern-workspace.php',
    csrfToken: CSRF_TOKEN
};
</script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/payment-concern-workspace.js"></script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/payment-search.js"></script>
<?php endif; ?>
<?php require_once __DIR__ . '/../../../../includes/layout-end.php'; ?>
