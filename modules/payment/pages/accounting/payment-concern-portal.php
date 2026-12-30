<?php
/**
 * SMS 2 - Payment Concern Review Portal
 * Module: Payment Management
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once __DIR__ . '/../../../../includes/authentication.php';
require_once __DIR__ . '/../../../../includes/audit.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/PaymentMoney.php';
require_once __DIR__ . '/../../includes/PaymentConcernService.php';
require_once __DIR__ . '/../../includes/PaymentConcernVerificationService.php';
require_once __DIR__ . '/../../includes/PaymentConcernWorkflowService.php';
require_once __DIR__ . '/../../includes/PaymentSafeError.php';

requireAuth();
requirePaymentPermission('payment.concern.view');
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$reviewer_id = (int) (getCurrentUserId() ?? 0);
$currentRoleKey = smsNormalizeRoleKey(getCurrentUserRoleKey());
$canConcernEvidence = paymentEffectivePermission($currentRoleKey, 'payment.concern.evidence.review');
$canConcernDecision = paymentEffectivePermission($currentRoleKey, 'payment.concern.decision');
$canConcernVerify = paymentEffectivePermission($currentRoleKey, 'payment.concern.verify');
$isManagerReadOnly = ($currentRoleKey === 'accounting_manager')
    || (!$canConcernEvidence && !$canConcernDecision && !$canConcernVerify);

// Granular Phase 3B Officer capability flags (never granted in Manager read-only mode)
$canPcwReview = !$isManagerReadOnly && (paymentEffectivePermission($currentRoleKey, 'payment_concern.review') || $canConcernDecision);
$canPcwRequestInfo = !$isManagerReadOnly && (paymentEffectivePermission($currentRoleKey, 'payment_concern.request_information') || $canConcernDecision);
$canPcwBankLink = !$isManagerReadOnly && (paymentEffectivePermission($currentRoleKey, 'payment_concern.bank_link') || $canConcernVerify);
$canPcwVerify = !$isManagerReadOnly && (paymentEffectivePermission($currentRoleKey, 'payment_concern.verify') || $canConcernVerify);
$canPcwFinancialCorrection = !$isManagerReadOnly && (
    paymentEffectivePermission($currentRoleKey, 'payment_concern.financial_correction')
    || paymentEffectivePermission($currentRoleKey, 'billing.correction.request')
);
$canPcwReassign = !$isManagerReadOnly && (paymentEffectivePermission($currentRoleKey, 'payment_concern.reassign') || $canConcernDecision);
$canPcwEscalate = !$isManagerReadOnly && (paymentEffectivePermission($currentRoleKey, 'payment_concern.escalate') || $canConcernDecision);
$canPcwResolve = !$isManagerReadOnly && (paymentEffectivePermission($currentRoleKey, 'payment_concern.resolve') || $canConcernVerify);
$canPcwReject = !$isManagerReadOnly && (paymentEffectivePermission($currentRoleKey, 'payment_concern.reject') || $canConcernDecision);

// Legacy page POST verification is retired; all Officer mutations execute via api/accounting/payment-concern-workspace.php.
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    header('Location: payment-concern-portal.php');
    exit();
}

$formatConcernPeso = static function (mixed $raw, string $empty = '—', bool $spaceAfterSymbol = true): string {
    if ($raw === null || $raw === '') {
        return $empty;
    }
    try {
        return PaymentMoney::formatPeso((string) $raw, $spaceAfterSymbol);
    } catch (Throwable) {
        return $empty;
    }
};

try {
    $concernService = new PaymentConcernService($pdo);
    $concernsList = $concernService->getQueue();

    // Evaluate rules for pending concerns
    $ruleEngine = new PaymentConcernVerificationService($pdo);

    $workflowByConcernId = [];
    if (count($concernsList) > 0) {
        try {
            $wfRows = $pdo->query(
                "SELECT pcw.concern_id, pcw.workflow_status, pcw.assigned_staff_id, pcw.is_escalated,
                        pcw.is_duplicate_flagged, pcw.hellomoney_reference, pcw.claimed_amount,
                        pcw.verified_amount, pcw.verified_payment_date, pcw.verified_aub_reference,
                        pcw.verified_payment_channel, pcw.verification_notes, pcw.linked_bank_row_id,
                        pcw.applied_payment_id, pcw.correction_request_id,
                        sla.sla_due_at, sla.is_paused AS sla_is_paused, sla.completed_at AS sla_completed_at
                 FROM payment_concern_workflows pcw
                 LEFT JOIN payment_concern_sla_tracking sla ON sla.concern_id = pcw.concern_id"
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($wfRows as $wfRow) {
                $workflowByConcernId[(int) $wfRow['concern_id']] = $wfRow;
            }
        } catch (Throwable $wfErr) {
            error_log('Officer concern workflow metadata load: ' . $wfErr->getMessage());
        }
    }

    $nowTs = time();
    $closedWfStatuses = ['Resolved', 'Rejected'];
    foreach ($concernsList as &$concern) {
        if (($concern['ocr_status'] ?? '') === 'Completed') {
            $eval = $ruleEngine->evaluateConcern($concern['concern_id']);
            $concern['rule_status'] = $eval['status'];
            $concern['rule_remarks'] = $eval['remarks'];
        }
        $wf = $workflowByConcernId[(int) $concern['concern_id']] ?? null;
        if ($wf !== null) {
            $wStatus = (string) ($wf['workflow_status'] ?? 'Submitted');
            $isClosed = in_array($wStatus, $closedWfStatuses, true);
            $isPaused = !empty($wf['sla_is_paused']);
            $dueAt = (string) ($wf['sla_due_at'] ?? '');
            $isSlaRisk = !$isClosed
                && !$isPaused
                && empty($wf['sla_completed_at'])
                && $dueAt !== ''
                && strtotime($dueAt) !== false
                && strtotime($dueAt) <= $nowTs;

            $concern['workflow_status'] = $wStatus;
            $concern['assigned_staff_id'] = $wf['assigned_staff_id'] !== null ? (int) $wf['assigned_staff_id'] : 0;
            $concern['is_escalated'] = (int) ($wf['is_escalated'] ?? 0) === 1;
            $concern['hellomoney_reference'] = (string) ($wf['hellomoney_reference'] ?? '');
            $concern['claimed_amount'] = $wf['claimed_amount'];
            $concern['verified_amount'] = $wf['verified_amount'];
            $concern['verified_payment_date'] = $wf['verified_payment_date'];
            $concern['verified_aub_reference'] = $wf['verified_aub_reference'];
            $concern['verified_payment_channel'] = $wf['verified_payment_channel'];
            $concern['verification_notes'] = $wf['verification_notes'];
            $concern['applied_payment_id'] = $wf['applied_payment_id'] !== null ? (int) $wf['applied_payment_id'] : null;
            $concern['correction_request_id'] = $wf['correction_request_id'] !== null ? (int) $wf['correction_request_id'] : null;
            $concern['is_sla_at_risk'] = $isSlaRisk;
        } else {
            $concern['workflow_status'] = '';
            $concern['assigned_staff_id'] = 0;
            $concern['is_escalated'] = false;
            $concern['hellomoney_reference'] = '';
            $concern['claimed_amount'] = null;
            $concern['verified_amount'] = null;
            $concern['verified_payment_date'] = null;
            $concern['verified_aub_reference'] = null;
            $concern['verified_payment_channel'] = null;
            $concern['verification_notes'] = null;
            $concern['applied_payment_id'] = null;
            $concern['correction_request_id'] = null;
            $concern['is_sla_at_risk'] = false;
        }
    }
    unset($concern);

} catch (Exception $e) {
    $concernsList = [];
    $dbError = $e->getMessage();
    error_log('Payment matching review load failed: ' . $dbError);
}

$concernSafeError = PaymentSafeError::takeFlash('concern-portal');
$pageTitle    = $isManagerReadOnly ? 'Payment Concerns Oversight' : 'Payment Concern Portal';
$activeModule = 'payment';
$activePage   = 'accounting/payment-concern-portal';
$extraHeadCss = [BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=9'];
$breadcrumbs  = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => $pageTitle, 'url' => null],
];

// Officer operational KPI counts (disjoint buckets: Waiting for Bank Verification is never double-counted in On Hold).
$offKpis = ['pending' => 0, 'waiting_bank' => 0, 'on_hold' => 0, 'verified' => 0];
if (!$isManagerReadOnly && !isset($dbError)) {
    foreach ($concernsList as $cRow) {
        $wfStatus = (string) ($cRow['workflow_status'] ?? '');
        $vs = (string) ($cRow['verification_status'] ?? 'Pending');
        if ($wfStatus === 'Resolved' || ($wfStatus === '' && $vs === 'Verified')) {
            $offKpis['verified']++;
        } elseif ($wfStatus === 'Waiting for Bank Verification') {
            $offKpis['waiting_bank']++;
        } elseif (in_array($wfStatus, ['Waiting for Student', 'Needs Manual Verification'], true) || ($wfStatus === '' && $vs === 'On Hold')) {
            $offKpis['on_hold']++;
        } elseif (in_array($wfStatus, ['Submitted', 'Under Review'], true) || ($wfStatus === '' && $vs === 'Pending')) {
            $offKpis['pending']++;
        }
    }
}

// Read-only Manager Oversight dataset (Phase 3B workflow overview + safe legacy fallback).
$mgrOverviewRows = [];
$mgrKpis = ['open' => 0, 'waiting_bank' => 0, 'manual_verification' => 0, 'overdue' => 0];
$mgrOversight = ['sla_at_risk_count' => 0, 'on_duty_officers_available' => 0];
if ($isManagerReadOnly && !isset($dbError)) {
    try {
        $mgrTblCheck = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
        $mgrTblCheck->execute(['payment_concern_sla_tracking']);
        $hasSlaTbl = (bool) $mgrTblCheck->fetchColumn();
        $mgrTblCheck->execute(['payment_concern_workflows']);
        $hasWfTbl = (bool) $mgrTblCheck->fetchColumn();
        if ($hasSlaTbl && $hasWfTbl) {
            $mgrOversight['sla_at_risk_count'] = (int) $pdo->query(
                "SELECT COUNT(*) FROM payment_concern_sla_tracking s INNER JOIN payment_concern_workflows w ON w.concern_id = s.concern_id WHERE w.workflow_status NOT IN ('Resolved','Rejected') AND s.completed_at IS NULL AND s.is_paused = 0 AND s.sla_due_at <= NOW()"
            )->fetchColumn();
        }
        $mgrTblCheck->execute(['payment_concern_staff_availability']);
        if ((bool) $mgrTblCheck->fetchColumn()) {
            $mgrOversight['on_duty_officers_available'] = (int) $pdo->query(
                "SELECT COUNT(*) FROM payment_concern_staff_availability WHERE role_key = 'accounting_officer' AND availability_status = 'Available'"
            )->fetchColumn();
        }
    } catch (Throwable $e) {
        error_log('Manager Payment Concerns read-only SLA/availability counters: ' . $e->getMessage());
    }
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
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
$pcGuidePortal = $isManagerReadOnly ? 'accounting_manager' : 'accounting_officer';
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
        <div class="mgr-header__actions pms-filter-bar">
            <div class="input-group input-group-sm" style="width:240px;max-width:100%">
                <span class="input-group-text"><i class="ti ti-search" aria-hidden="true"></i></span>
                <input type="search" id="mgrConcernSearch" class="form-control" placeholder="Search student, ref, or #…" aria-label="Search payment concerns">
            </div>
            <select id="mgrConcernStatusFilter" class="form-select form-select-sm w-auto" style="min-width:175px;max-width:215px" aria-label="Filter concern workflow status">
                <option value="">All Statuses</option>
                <option value="Submitted">Submitted</option>
                <option value="Waiting for Bank Verification">Waiting for Bank Verification</option>
                <option value="Waiting for Student">Waiting for Student</option>
                <option value="Needs Manual Verification">Needs Manual Verification</option>
                <option value="Resolved">Resolved</option>
                <option value="Rejected">Rejected</option>
            </select>
            <a href="payment-concern-portal.php" class="btn btn-outline-secondary btn-sm text-decoration-none">
                <i class="ti ti-refresh" aria-hidden="true"></i>
                <span>Refresh</span>
            </a>
            <?php paymentUserGuideButton($pcGuidePortal, 'payment_concerns'); ?>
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
        <!-- Read-Only Oversight Summary Strip (SLA & On-Duty Officers) -->
        <div class="mgr-reminders-meta mb-3" aria-label="Read-only SLA and officer availability oversight">
            <span class="mgr-oversight-chip" id="mgrConcernSlaAtRiskChip">
                <i class="ti ti-clock-exclamation text-danger" aria-hidden="true"></i>
                <span>SLA At-Risk / Breached (&gt; 3 days): <strong class="mgr-tabular"><?= number_format($mgrOversight['sla_at_risk_count']) ?></strong></span>
            </span>
            <span class="mgr-oversight-chip" id="mgrConcernOnDutyOfficersChip">
                <i class="ti ti-user-check text-success" aria-hidden="true"></i>
                <span>On-Duty Officers Available: <strong class="mgr-tabular"><?= number_format($mgrOversight['on_duty_officers_available']) ?></strong></span>
            </span>
        </div>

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
                                        <div class="fw-semibold mgr-tabular"><?= htmlspecialchars($formatConcernPeso($item['claimed_amount'], '—', true), ENT_QUOTES, 'UTF-8') ?></div>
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
                                    <strong class="mgr-tabular"><?= htmlspecialchars($formatConcernPeso($item['claimed_amount'], '—', true), ENT_QUOTES, 'UTF-8') ?></strong>
                                    <span class="mgr-status-pill <?= $wfTone ?>"><?= htmlspecialchars($item['workflow_status'], ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                                <button type="button" class="btn btn-outline-primary btn-sm js-mgr-inspect-concern"
                                    data-concern-id="<?= (int) $item['concern_id'] ?>"
                                    data-concern-summary="<?= htmlspecialchars(json_encode($item, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="ti ti-eye" aria-hidden="true"></i><span>Inspect</span>
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>

    <!-- 4. Right-Side Read-Only Investigation Summary Drawer -->
    <div class="offcanvas offcanvas-end mgr-offcanvas" tabindex="-1" id="mgrConcernReadOnlyDrawer" aria-labelledby="mgrConcernDrawerTitle" style="width:min(500px, 100vw)">
        <div class="offcanvas-header">
            <div>
                <div class="d-flex align-items-center gap-2">
                    <h2 class="offcanvas-title h6 fw-bold mb-0" id="mgrConcernDrawerTitle">Concern Investigation Summary</h2>
                    <span class="mgr-status-pill is-neutral"><i class="ti ti-eye" aria-hidden="true"></i>Read-Only</span>
                </div>
                <p class="small text-muted mb-0 mgr-tabular mt-1" id="mgrConcernDrawerSub">Select a concern to inspect</p>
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
            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="offcanvas"><i class="ti ti-x" aria-hidden="true"></i><span>Close</span></button>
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
                    <div class="mgr-drawer-section__head">
                        <h3 class="mgr-drawer-section__title"><i class="ti ti-user-check" aria-hidden="true"></i>Student Claimed Information</h3>
                        <span class="mgr-status-pill is-neutral">Immutable</span>
                    </div>
                    <div class="mgr-kv-grid">
                        <span class="mgr-kv-label">Student</span><span class="mgr-kv-value fw-semibold">${esc(summary.full_name)} <span class="text-muted mgr-tabular">(${esc(summary.student_number)})</span></span>
                        <span class="mgr-kv-label">Category</span><span class="mgr-kv-value">${esc(claimed.concern_category || summary.category)}</span>
                        <span class="mgr-kv-label">Claimed Amount</span><span class="mgr-kv-value fw-bold mgr-tabular">${fmt(claimed.claimed_amount ?? summary.claimed_amount)}</span>
                        <span class="mgr-kv-label">Claimed Date</span><span class="mgr-kv-value mgr-tabular">${esc(claimed.claimed_payment_date || 'Not recorded')}</span>
                        <span class="mgr-kv-label">HelloMoney Ref</span><span class="mgr-kv-value"><code class="small">${esc(claimed.hellomoney_reference || summary.hellomoney_ref)}</code></span>
                    </div>
                </div>
                <div class="mgr-drawer-section">
                    <div class="mgr-drawer-section__head">
                        <h3 class="mgr-drawer-section__title"><i class="ti ti-scan" aria-hidden="true"></i>OCR Evidence</h3>
                        <span class="mgr-status-pill is-neutral">Supporting Only</span>
                    </div>
                    <div class="mgr-kv-grid">
                        <span class="mgr-kv-label">OCR Status</span><span class="mgr-kv-value">${esc(ocr.status || summary.ocr_status || 'Pending')}</span>
                        <span class="mgr-kv-label">Extracted Ref</span><span class="mgr-kv-value mgr-tabular">${esc(ocr.reference_number || 'Not extracted')}</span>
                        <span class="mgr-kv-label">Extracted Amount</span><span class="mgr-kv-value mgr-tabular">${fmt(ocr.extracted_amount)}</span>
                        <span class="mgr-kv-label">Confidence</span><span class="mgr-kv-value mgr-tabular">${ocr.confidence_score !== null && ocr.confidence_score !== undefined ? esc(ocr.confidence_score) + '%' : 'Not available'}</span>
                    </div>
                </div>
                <div class="mgr-drawer-section">
                    <div class="mgr-drawer-section__head">
                        <h3 class="mgr-drawer-section__title"><i class="ti ti-building-bank" aria-hidden="true"></i>Bank Match &amp; Adjustment Link</h3>
                    </div>
                    ${bank
                        ? `<div class="mgr-kv-grid">
                             <span class="mgr-kv-label">Linked Bank Row</span><span class="mgr-kv-value text-success fw-semibold mgr-tabular">#${Number(bank.bank_row_id)} · ${esc(bank.reference_number)}</span>
                             <span class="mgr-kv-label">Bank Amount</span><span class="mgr-kv-value fw-bold mgr-tabular">${fmt(bank.amount)}</span>
                             <span class="mgr-kv-label">Transaction Date</span><span class="mgr-kv-value mgr-tabular">${esc(bank.transaction_date || '—')}</span>
                           </div>`
                        : '<div class="small text-muted">No AUB bank transaction linked yet.</div>'}
                    ${corr.correction_request_id
                        ? `<div class="small mt-2 pt-2 border-top d-flex flex-wrap align-items-center gap-2"><strong>Billing Adjustment #${Number(corr.correction_request_id)}:</strong> <span class="mgr-status-pill is-info">${esc(corr.correction_status || 'PendingManagerReview')}</span> <span class="mgr-tabular">Requested ${fmt(corr.correction_requested_amount)}</span></div>`
                        : ''}
                </div>
                <div class="mgr-drawer-section">
                    <div class="mgr-drawer-section__head">
                        <h3 class="mgr-drawer-section__title"><i class="ti ti-timeline" aria-hidden="true"></i>SLA &amp; Audit Timeline</h3>
                        <span class="mgr-status-pill is-neutral">${timeline.length} ${timeline.length === 1 ? 'event' : 'events'}</span>
                    </div>
                    <div class="mgr-kv-grid mb-2">
                        <span class="mgr-kv-label">Workflow Status</span><span class="mgr-kv-value"><span class="mgr-status-pill is-info">${esc(d.workflow_status || summary.workflow_status)}</span></span>
                        <span class="mgr-kv-label">Assigned Officer</span><span class="mgr-kv-value">${esc(summary.assigned_officer)}</span>
                        <span class="mgr-kv-label">SLA Timer</span><span class="mgr-kv-value">${sla.is_paused ? 'Paused (' + esc(sla.pause_reason || 'Waiting') + ')' : (sla.is_overdue ? 'Overdue' : 'On Track')}${sla.sla_due_at ? ' · Due ' + esc(sla.sla_due_at) : ''}</span>
                    </div>
                    ${timeline.length
                        ? '<ul class="mgr-timeline-list">' + timeline.map((ev) => `<li class="mgr-timeline-item"><div class="fw-semibold text-primary">${esc(ev.event_type)}</div><div class="small text-muted mgr-tabular">${esc(ev.created_at || '')}</div><div class="mt-1">${esc(ev.summary || '')}</div></li>`).join('') + '</ul>'
                        : '<p class="mgr-drawer-note">No audit timeline events have been logged for this concern yet.</p>'}
                </div>
            `;
        } catch (_) {
            drawerBody.innerHTML = `
                <div class="mgr-drawer-section">
                    <div class="mgr-drawer-section__head">
                        <h3 class="mgr-drawer-section__title"><i class="ti ti-file-description" aria-hidden="true"></i>Concern Summary</h3>
                        <span class="mgr-status-pill is-neutral">Legacy Record</span>
                    </div>
                    <div class="mgr-kv-grid">
                        <span class="mgr-kv-label">Concern #</span><span class="mgr-kv-value fw-bold text-primary mgr-tabular">${esc(summary.concern_code)}</span>
                        <span class="mgr-kv-label">Student</span><span class="mgr-kv-value fw-semibold">${esc(summary.full_name)} <span class="text-muted mgr-tabular">(${esc(summary.student_number)})</span></span>
                        <span class="mgr-kv-label">Claimed Amount</span><span class="mgr-kv-value fw-bold mgr-tabular">${fmt(summary.claimed_amount)}</span>
                        <span class="mgr-kv-label">Workflow Status</span><span class="mgr-kv-value"><span class="mgr-status-pill is-info">${esc(summary.workflow_status)}</span></span>
                        <span class="mgr-kv-label">Assigned Officer</span><span class="mgr-kv-value">${esc(summary.assigned_officer)}</span>
                        <span class="mgr-kv-label">Submitted At</span><span class="mgr-kv-value mgr-tabular">${esc(summary.submitted_at || 'Not recorded')}</span>
                    </div>
                    <p class="mgr-drawer-note"><i class="ti ti-info-circle me-1" aria-hidden="true"></i>This concern was filed under the legacy intake flow and has no extended OCR or SLA audit timeline yet.</p>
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

<main class="container-fluid payment-page pms-ui accounting-dashboard py-4">
    <!-- Compact MIS/Stitch Header -->
    <header class="mgr-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-message-check" aria-hidden="true"></i></span>
            <div>
                <div class="mgr-header__title-row">
                    <h1>Payment Concern Review</h1>
                    <span class="mgr-code-pill">Officer Workspace</span>
                </div>
                <p class="mgr-header__sub">Review student-submitted receipts, verify AUB bank matches, and run manual Google OCR evidence checks.</p>
            </div>
        </div>
        <div class="mgr-header__actions">
            <div class="d-inline-flex align-items-center gap-1 flex-wrap" role="group" aria-label="Officer duty status">
                <span class="mgr-status-pill is-neutral" id="pcwStaffAvailabilityBadge">Status: Loading…</span>
                <?php if ($canPcwReview): ?>
                <button type="button" id="pcwBtnAvailable" class="btn btn-sm btn-outline-success" aria-pressed="false" title="Click to set Available (click again to unselect and go Offline)" onclick="pcwSetAvailability('Available')">
                    <i class="ti ti-circle-check" aria-hidden="true"></i><span>Available</span>
                </button>
                <button type="button" id="pcwBtnBusy" class="btn btn-sm btn-outline-warning" aria-pressed="false" title="Click to set Busy (click again to unselect and go Offline)" onclick="pcwSetAvailability('Busy')">
                    <i class="ti ti-clock-pause" aria-hidden="true"></i><span>Busy</span>
                </button>
                <?php endif; ?>
            </div>
            <a href="bank-reconciliation.php" class="btn btn-sm btn-outline-primary" title="Open AUB Bank Reconciliation">
                <i class="ti ti-building-bank" aria-hidden="true"></i><span>Bank Recon</span>
            </a>
            <a href="payment-concern-portal.php" class="btn btn-sm btn-outline-secondary text-decoration-none" title="Refresh review queue">
                <i class="ti ti-refresh" aria-hidden="true"></i><span>Refresh</span>
            </a>
            <?php paymentUserGuideButton($pcGuidePortal, 'payment_concerns'); ?>
        </div>
    </header>

    <?php if (isset($_GET['success'])): ?>
        <script>
        document.addEventListener('DOMContentLoaded', function () {
            if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
                window.smsPopup.notify({ type: 'success', title: 'Payment Concern Updated', message: 'Your verification decision has been saved and logged.' });
            }
        });
        </script>
    <?php endif; ?>
    <?= PaymentSafeError::popupScript($concernSafeError) /* D-1b: pop-up only; ?error= text is never shown */ ?>

    <?php if (isset($dbError)): ?>
        <section class="accounting-panel mb-4" role="status">
            <div class="mgr-modal-empty">
                <span class="mgr-modal-empty__icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span>
                <h3>Payment Concern Queue Temporarily Unavailable</h3>
                <p>The payment concern review queue could not be loaded right now. Try refreshing in a moment.</p>
            </div>
        </section>
    <?php else: ?>
        <!-- 4 Operational KPI Cards -->
        <section class="mgr-kpi-4grid" aria-label="Officer payment concern queue summary">
            <article class="accounting-kpi">
                <div class="accounting-kpi__top">
                    <span class="accounting-kpi__label">Pending Review</span>
                    <span class="accounting-kpi__icon"><i class="ti ti-inbox" aria-hidden="true"></i></span>
                </div>
                <p class="accounting-kpi__value mgr-tabular" id="offConcernKpiPending"><?= number_format($offKpis['pending']) ?></p>
                <div class="accounting-kpi__foot"><span>Awaiting officer decision</span></div>
            </article>
            <article class="accounting-kpi">
                <div class="accounting-kpi__top">
                    <span class="accounting-kpi__label">Waiting for Bank Verification</span>
                    <span class="accounting-kpi__icon"><i class="ti ti-clock-pause" aria-hidden="true"></i></span>
                </div>
                <p class="accounting-kpi__value mgr-tabular" id="offConcernKpiWaitingBank"><?= number_format($offKpis['waiting_bank']) ?></p>
                <div class="accounting-kpi__foot"><span>SLA paused pending AUB CSV</span></div>
            </article>
            <article class="accounting-kpi">
                <div class="accounting-kpi__top">
                    <span class="accounting-kpi__label">On Hold / Investigating</span>
                    <span class="accounting-kpi__icon"><i class="ti ti-hourglass-high" aria-hidden="true"></i></span>
                </div>
                <p class="accounting-kpi__value mgr-tabular" id="offConcernKpiHold"><?= number_format($offKpis['on_hold']) ?></p>
                <div class="accounting-kpi__foot"><span>Follow-up or manual verification</span></div>
            </article>
            <article class="accounting-kpi">
                <div class="accounting-kpi__top">
                    <span class="accounting-kpi__label">Verified Concerns</span>
                    <span class="accounting-kpi__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span>
                </div>
                <p class="accounting-kpi__value mgr-tabular" id="offConcernKpiVerified"><?= number_format($offKpis['verified']) ?></p>
                <div class="accounting-kpi__foot"><span>Confirmed against bank proof</span></div>
            </article>
        </section>

        <!-- Table & Responsive Mobile Cards of Concerns -->
        <section class="accounting-panel payment-operational-table" aria-labelledby="offConcernsTitle">
            <div class="accounting-panel__heading flex-wrap gap-2">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <h2 id="offConcernsTitle" class="mb-0">Assigned &amp; Active Payment Concerns</h2>
                    <span class="mgr-status-pill is-neutral" id="offConcernCountPill"><?= number_format(count($concernsList)) ?> records</span>
                </div>
                <div class="pms-filter-bar mb-0">
                    <div class="pms-filter-bar__search">
                        <div class="input-group input-group-sm">
                            <span class="input-group-text"><i class="ti ti-search" aria-hidden="true"></i></span>
                            <input type="search" id="offConcernSearch" class="form-control" placeholder="Search student, concern #, or ref…" aria-label="Search payment concerns">
                        </div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-1" role="group" aria-label="Queue quick filters" id="pcwQuickFilterBar">
                        <button type="button" class="btn btn-sm btn-primary pcw-quick-filter-pill" data-pcw-filter="all" aria-pressed="true"><i class="ti ti-list" aria-hidden="true"></i><span>All Queue</span></button>
                        <button type="button" class="btn btn-sm btn-outline-secondary pcw-quick-filter-pill" data-pcw-filter="mine" aria-pressed="false"><i class="ti ti-user-check" aria-hidden="true"></i><span>Assigned to Me</span></button>
                        <button type="button" class="btn btn-sm btn-outline-secondary pcw-quick-filter-pill" data-pcw-filter="unassigned" aria-pressed="false"><i class="ti ti-inbox" aria-hidden="true"></i><span>Unassigned Queue</span></button>
                        <button type="button" class="btn btn-sm btn-outline-secondary pcw-quick-filter-pill" data-pcw-filter="sla_risk" aria-pressed="false"><i class="ti ti-clock-exclamation" aria-hidden="true"></i><span>SLA At-Risk</span></button>
                    </div>
                </div>
            </div>

            <div class="table-responsive mgr-desktop-table">
                <table class="table table-hover align-middle mb-0 text-nowrap" id="concernsTable">
                    <thead>
                        <tr>
                            <th>ID #</th>
                            <th>Student Details</th>
                            <th>Payment Info</th>
                            <th>Google OCR Extracted Data</th>
                            <th class="text-center">OCR Status</th>
                            <th class="text-center">Workflow / Status</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($concernsList) > 0): ?>
                            <?php foreach ($concernsList as $row): ?>
                                <?php
                                $rowWfStatus = (string) ($row['workflow_status'] ?? '');
                                $displayStatus = $rowWfStatus !== '' ? $rowWfStatus : (string) ($row['verification_status'] ?? 'Pending');
                                $vTone = match ($displayStatus) {
                                    'Resolved', 'Verified' => 'is-success',
                                    'Rejected' => 'is-danger',
                                    'Waiting for Bank Verification', 'Waiting for Student', 'On Hold' => 'is-info',
                                    'Needs Manual Verification' => 'is-warning',
                                    default => 'is-warning',
                                };
                                $ocrTone = match ((string) ($row['ocr_status'] ?? 'Pending')) {
                                    'Completed' => 'is-success',
                                    'Failed' => 'is-danger',
                                    default => 'is-neutral',
                                };
                                $rowSearchHay = strtolower(
                                    '#' . $row['concern_id'] . ' ' . $row['full_name'] . ' ' . $row['student_number']
                                    . ' ' . ($row['hellomoney_reference'] ?? '')
                                    . ' ' . ($canConcernEvidence ? ($row['ocr_ref'] ?? '') : '')
                                    . ' ' . $displayStatus
                                );
                                $rowAmountDisplay = $formatConcernPeso($row['payment_amount'] ?? $row['claimed_amount'] ?? null, 'Not linked', true);
                                ?>
                                <tr class="js-off-concern-row"
                                    data-assigned-id="<?= (int) ($row['assigned_staff_id'] ?? 0) ?>"
                                    data-workflow-status="<?= htmlspecialchars($displayStatus, ENT_QUOTES, 'UTF-8') ?>"
                                    data-sla-risk="<?= !empty($row['is_sla_at_risk']) ? '1' : '0' ?>"
                                    data-search="<?= htmlspecialchars($rowSearchHay, ENT_QUOTES, 'UTF-8') ?>">
                                    <td class="fw-bold text-primary mgr-tabular">
                                        #<?= (int) $row['concern_id'] ?>
                                        <?php if (!empty($row['is_sla_at_risk'])): ?>
                                            <span class="mgr-status-pill is-danger ms-1">SLA</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="payment-table-primary"><?= htmlspecialchars($row['full_name']) ?></div>
                                        <small class="payment-table-secondary mgr-tabular"><?= htmlspecialchars($row['student_number']) ?></small>
                                    </td>
                                    <td>
                                        <div class="payment-table-money text-start mgr-tabular"><?= htmlspecialchars($rowAmountDisplay, ENT_QUOTES, 'UTF-8') ?></div>
                                        <small class="payment-table-secondary"><?= htmlspecialchars((string) ($row['payment_channel'] ?? 'Bank Transfer')) ?></small>
                                    </td>
                                    <td>
                                        <?php if ($canConcernEvidence): ?>
                                            <div class="payment-table-primary small"><strong>Bank:</strong> <?= htmlspecialchars($row['bank_name'] ?? 'N/A') ?></div>
                                            <div class="payment-table-secondary mgr-tabular"><strong>OCR Ref:</strong> <?= htmlspecialchars($row['ocr_ref'] ?? 'N/A') ?></div>
                                            <div class="payment-table-secondary">Confidence: <?= $row['confidence_score'] ? htmlspecialchars((string) $row['confidence_score'], ENT_QUOTES, 'UTF-8') . '%' : 'N/A' ?></div>
                                        <?php else: ?>
                                            <span class="text-muted small">Evidence review permission required</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($canConcernEvidence): ?>
                                            <span class="mgr-status-pill <?= $ocrTone ?> mb-1"><?= htmlspecialchars($row['ocr_status']) ?></span>
                                            <?php if (isset($row['rule_status'])): ?>
                                                <div class="small fw-semibold <?= $row['rule_status'] === 'READY_FOR_REVIEW' ? 'text-success' : 'text-danger' ?>">
                                                    <i class="ti <?= $row['rule_status'] === 'READY_FOR_REVIEW' ? 'ti-circle-check' : 'ti-alert-triangle' ?> me-1" aria-hidden="true"></i><?= htmlspecialchars($row['rule_status']) ?>
                                                </div>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="text-muted small">Restricted</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <span class="mgr-status-pill <?= $vTone ?>"><?= htmlspecialchars($displayStatus, ENT_QUOTES, 'UTF-8') ?></span>
                                    </td>
                                    <td class="text-end">
                                        <button type="button" class="btn btn-sm btn-outline-primary" title="Review payment concern #<?= (int) $row['concern_id'] ?>" aria-label="Review payment concern #<?= (int) $row['concern_id'] ?>" data-bs-toggle="modal" data-bs-target="#reviewModal<?= (int) $row['concern_id'] ?>" onclick="pcwLoadWorkspaceDetail(<?= (int) $row['concern_id'] ?>)">
                                            <i class="ti ti-clipboard-check me-1" aria-hidden="true"></i>Review
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="7">
                                    <div class="mgr-modal-empty">
                                        <span class="mgr-modal-empty__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span>
                                        <h3>All caught up</h3>
                                        <p>No pending payment concerns to review right now.</p>
                                    </div>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div id="offConcernMobileCards" class="mgr-mobile-cards" aria-label="Officer payment concerns mobile list">
                <?php if (count($concernsList) > 0): ?>
                    <?php foreach ($concernsList as $row): ?>
                        <?php
                        $rowWfStatus = (string) ($row['workflow_status'] ?? '');
                        $displayStatus = $rowWfStatus !== '' ? $rowWfStatus : (string) ($row['verification_status'] ?? 'Pending');
                        $vTone = match ($displayStatus) {
                            'Resolved', 'Verified' => 'is-success',
                            'Rejected' => 'is-danger',
                            'Waiting for Bank Verification', 'Waiting for Student', 'On Hold' => 'is-info',
                            default => 'is-warning',
                        };
                        $rowSearchHay = strtolower(
                            '#' . $row['concern_id'] . ' ' . $row['full_name'] . ' ' . $row['student_number']
                            . ' ' . ($row['hellomoney_reference'] ?? '')
                            . ' ' . ($canConcernEvidence ? ($row['ocr_ref'] ?? '') : '')
                            . ' ' . $displayStatus
                        );
                        $rowAmountDisplay = $formatConcernPeso($row['payment_amount'] ?? $row['claimed_amount'] ?? null, 'Not linked', true);
                        ?>
                        <div class="mgr-mobile-card js-off-concern-row"
                             data-assigned-id="<?= (int) ($row['assigned_staff_id'] ?? 0) ?>"
                             data-workflow-status="<?= htmlspecialchars($displayStatus, ENT_QUOTES, 'UTF-8') ?>"
                             data-sla-risk="<?= !empty($row['is_sla_at_risk']) ? '1' : '0' ?>"
                             data-search="<?= htmlspecialchars($rowSearchHay, ENT_QUOTES, 'UTF-8') ?>">
                            <div class="mgr-mobile-card__row">
                                <strong class="text-primary mgr-tabular">Concern #<?= (int) $row['concern_id'] ?></strong>
                                <span class="mgr-status-pill <?= $vTone ?>"><?= htmlspecialchars($displayStatus, ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                            <div class="fw-semibold mt-1"><?= htmlspecialchars($row['full_name']) ?> <small class="text-muted mgr-tabular">(<?= htmlspecialchars($row['student_number']) ?>)</small></div>
                            <div class="mgr-mobile-card__meta">
                                <?= htmlspecialchars($rowAmountDisplay, ENT_QUOTES, 'UTF-8') ?>
                                · <?= htmlspecialchars((string) ($row['payment_channel'] ?? 'Bank Transfer')) ?>
                                <?php if ($canConcernEvidence): ?>· OCR: <?= htmlspecialchars($row['ocr_status']) ?><?php endif; ?>
                            </div>
                            <div class="mgr-mobile-card__row mt-2">
                                <small class="text-muted mgr-tabular"><?= $canConcernEvidence ? 'Ref: ' . htmlspecialchars($row['ocr_ref'] ?? 'Pending') : 'Evidence restricted' ?></small>
                                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#reviewModal<?= (int) $row['concern_id'] ?>" onclick="pcwLoadWorkspaceDetail(<?= (int) $row['concern_id'] ?>)">
                                    <i class="ti ti-clipboard-check me-1" aria-hidden="true"></i>Review
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="mgr-modal-empty">
                        <span class="mgr-modal-empty__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span>
                        <h3>All caught up</h3>
                        <p>No pending payment concerns to review right now.</p>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>
</main>

<!-- Render Modals Outside Table -->
<?php if (count($concernsList) > 0): ?>
    <?php foreach ($concernsList as $row): ?>
        <?php
        $cid = (int) $row['concern_id'];
        $hasReceiptAttachment = !empty($row['receipt_path']);
        $linkedPaymentSummary = $row['payment_id']
            ? '#' . (int) $row['payment_id'] . ' · ' . $formatConcernPeso($row['payment_amount'], '₱0.00', false)
            : 'None yet';
        ?>
        <div class="modal fade mgr-modal" id="reviewModal<?= $cid ?>" tabindex="-1" aria-hidden="true" data-has-receipt="<?= $hasReceiptAttachment ? '1' : '0' ?>">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl">
                <div class="modal-content">
                    <div class="modal-header mgr-modal-header">
                        <div class="d-flex align-items-center gap-2">
                            <span class="mgr-header__icon" style="width:36px;height:36px;font-size:1.1rem"><i class="ti ti-receipt" aria-hidden="true"></i></span>
                            <div>
                                <h5 class="modal-title fw-bold mb-0">Review Payment Concern #<?= $cid ?></h5>
                                <small class="text-muted"><?= htmlspecialchars($row['full_name']) ?> · <?= htmlspecialchars($row['student_number']) ?></small>
                            </div>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>

                    <div class="modal-body mgr-modal-body text-start p-0">
                        <div class="row g-0">
                            <!-- LEFT COLUMN: Image & OCR Scan -->
                            <div class="col-lg-4 border-end p-4 d-flex flex-column">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h6 class="fw-bold text-muted mb-0"><i class="ti ti-photo me-2" aria-hidden="true"></i>Receipt Image</h6>
                                    <div class="btn-group btn-group-sm" role="group" aria-label="Receipt zoom controls">
                                        <button type="button" class="btn btn-outline-secondary" onclick="pcwZoomReceipt(<?= $cid ?>, 0.25)" title="Zoom in" aria-label="Zoom in"><i class="ti ti-zoom-in" aria-hidden="true"></i></button>
                                        <button type="button" class="btn btn-outline-secondary" onclick="pcwZoomReceipt(<?= $cid ?>, -0.25)" title="Zoom out" aria-label="Zoom out"><i class="ti ti-zoom-out" aria-hidden="true"></i></button>
                                        <button type="button" class="btn btn-outline-secondary" onclick="pcwZoomReceipt(<?= $cid ?>, 0)" title="Reset zoom" aria-label="Reset zoom"><i class="ti ti-zoom-reset" aria-hidden="true"></i><span>100%</span></button>
                                        <?php if ($canConcernEvidence && $hasReceiptAttachment): ?>
                                            <a class="btn btn-outline-primary" href="<?= BASE_URL ?>/modules/payment/api/accounting/view-receipt.php?concern_id=<?= $cid ?>&amp;download=1" download title="Download receipt" aria-label="Download receipt"><i class="ti ti-download" aria-hidden="true"></i></a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="mgr-drawer-section text-center flex-grow-1 d-flex align-items-center justify-content-center overflow-auto position-relative mb-0" style="min-height: 380px; max-height: 580px;">
                                    <?php if ($canConcernEvidence && $hasReceiptAttachment): ?>
                                        <img id="receipt_img_<?= $cid ?>" src="<?= BASE_URL ?>/modules/payment/api/accounting/view-receipt.php?concern_id=<?= $cid ?>" alt="Receipt" class="img-fluid" style="object-fit: contain; max-height: 560px; transition: transform 0.15s ease;" onerror="this.hidden=true;this.nextElementSibling.hidden=false">
                                        <span class="text-muted p-3" hidden><i class="ti ti-photo-off fs-3 d-block mb-2" aria-hidden="true"></i>The receipt file is no longer available. Ask the student to send it again.</span>
                                    <?php else: ?>
                                        <span class="text-muted"><i class="ti ti-ban fs-3 d-block mb-2" aria-hidden="true"></i>No image attached</span>
                                    <?php endif; ?>
                                </div>
                                <div class="small text-muted mt-3">
                                    <div><strong>Student:</strong> <?= htmlspecialchars($row['full_name']) ?> (<?= htmlspecialchars($row['student_number']) ?>)</div>
                                    <div><strong>Concern submitted:</strong> <?= htmlspecialchars($row['submitted_at']) ?></div>
                                    <div><strong>Linked payment:</strong> <?= htmlspecialchars($linkedPaymentSummary, ENT_QUOTES, 'UTF-8') ?></div>
                                </div>
                                <?php if ($canConcernEvidence): ?>
                                    <div class="mt-3">
                                        <button type="button" class="btn btn-outline-primary w-100 fw-semibold" onclick="scanConcernOCR(<?= $cid ?>, this, <?= $row['ocr_status'] === 'Failed' ? 'true' : 'false' ?>)" <?= in_array($row['verification_status'], ['Pending', 'On Hold'], true) ? '' : 'disabled' ?>>
                                            <i class="ti ti-scan me-2" aria-hidden="true"></i><?= $row['ocr_status'] === 'Failed' ? 'Retry Google Vision OCR' : 'Run Google Vision OCR Scan' ?>
                                        </button>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <!-- RIGHT COLUMN: Phase 3B Unified Workspace -->
                            <div class="col-lg-8 p-4 d-flex flex-column">
                                <h6 class="fw-bold text-muted mb-3"><i class="ti ti-clipboard-check me-2" aria-hidden="true"></i>Phase 3B Investigation &amp; Verification Workspace</h6>
                                <div id="pcw_detail_panel_<?= $cid ?>" class="mb-3"></div>

                                <div class="mgr-drawer-section mb-3">
                                    <div class="row mb-2">
                                        <div class="col-6 text-muted small fw-bold">Student</div>
                                        <div class="col-6 fw-bold"><?= htmlspecialchars($row['full_name']) ?> <small class="text-muted fw-normal mgr-tabular">(<?= htmlspecialchars($row['student_number']) ?>)</small></div>
                                    </div>
                                    <div class="row mb-2">
                                        <div class="col-6 text-muted small fw-bold">Linked Payment Amount</div>
                                        <div class="col-6 text-primary fw-bold mgr-tabular"><?= htmlspecialchars($formatConcernPeso($row['payment_amount'], 'No linked payment', true), ENT_QUOTES, 'UTF-8') ?></div>
                                    </div>
                                    <?php if ($canConcernEvidence): ?>
                                        <hr class="my-2">
                                        <div class="row mb-2">
                                            <div class="col-6 text-muted small fw-bold">OCR Status</div>
                                            <div class="col-6"><span class="mgr-status-pill is-neutral" id="ocr_status_badge_<?= $cid ?>"><?= htmlspecialchars($row['ocr_status']) ?></span></div>
                                        </div>
                                        <div class="row mb-2">
                                            <div class="col-6 text-muted small fw-bold">OCR Extracted Amount</div>
                                            <div class="col-6 text-success fw-bold mgr-tabular" id="ocr_amount_<?= $cid ?>"><?= htmlspecialchars($formatConcernPeso($row['extracted_amount'], 'Not extracted', true), ENT_QUOTES, 'UTF-8') ?></div>
                                        </div>
                                        <div class="row mb-2">
                                            <div class="col-6 text-muted small fw-bold">OCR Reference No.</div>
                                            <div class="col-6 fw-bold mgr-tabular" id="ocr_ref_<?= $cid ?>"><?= htmlspecialchars($row['ocr_ref'] ?? 'Pending Scan') ?></div>
                                        </div>
                                        <div class="row mb-0">
                                            <div class="col-6 text-muted small fw-bold">Automated assessment</div>
                                            <div class="col-6"><span class="mgr-status-pill is-neutral" id="ocr_assessment_<?= $cid ?>"><?= htmlspecialchars($row['rule_status'] ?? 'OCR pending') ?></span></div>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <?php if ($canConcernEvidence): ?>
                                    <div class="row g-3 mb-3">
                                        <div class="col-md-6">
                                            <div class="mgr-drawer-section h-100 mb-0">
                                                <h6 class="mgr-drawer-section__title">OCR Scan Suggestion (Manual Confirmation Required)</h6>
                                                <div class="small"><strong>Status:</strong> <span id="ocr_evidence_status_<?= $cid ?>"><?= htmlspecialchars($row['extraction_status'] ?? $row['ocr_status']) ?></span></div>
                                                <div class="small"><strong>Reference:</strong> <span class="mgr-tabular" id="ocr_evidence_ref_<?= $cid ?>"><?= htmlspecialchars($row['ocr_ref'] ?? 'Not extracted') ?></span></div>
                                                <div class="small"><strong>Amount:</strong> <span class="mgr-tabular" id="ocr_evidence_amount_<?= $cid ?>"><?= htmlspecialchars($formatConcernPeso($row['extracted_amount'], 'Not extracted', true), ENT_QUOTES, 'UTF-8') ?></span></div>
                                                <div class="small"><strong>Date:</strong> <span id="ocr_evidence_date_<?= $cid ?>"><?= htmlspecialchars($row['transaction_date'] ?? 'Not extracted') ?></span></div>
                                                <div class="small"><strong>Time:</strong> <span id="ocr_evidence_time_<?= $cid ?>"><?= htmlspecialchars($row['transaction_time'] ?? 'Not extracted') ?></span></div>
                                                <div class="small"><strong>Receipt channel:</strong> <span id="ocr_evidence_channel_<?= $cid ?>"><?= htmlspecialchars($row['bank_name'] ?? 'Not extracted') ?></span></div>
                                                <div class="small"><strong>Confidence:</strong> <span id="ocr_evidence_confidence_<?= $cid ?>"><?= $row['confidence_score'] !== null ? htmlspecialchars((string) $row['confidence_score']) . '%' : 'Not available' ?></span></div>
                                                <div class="small"><strong>Review indicators:</strong> <span id="ocr_evidence_indicators_<?= $cid ?>">Run OCR or review the receipt manually.</span></div>
                                                <div class="small mt-2 text-muted">OCR values are read-only evidence and never auto-populate Accounting-verified fields.</div>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mgr-drawer-section h-100 mb-0">
                                                <h6 class="mgr-drawer-section__title">Review Indicators</h6>
                                                <div class="small"><strong>Assessment:</strong> <span id="ocr_review_assessment_<?= $cid ?>"><?= htmlspecialchars($row['rule_status'] ?? 'Pending OCR') ?></span></div>
                                                <div class="small text-muted mt-2" id="ocr_review_indicators_<?= $cid ?>"><?= htmlspecialchars($row['rule_remarks'] ?? 'Run OCR or review the receipt manually.') ?></div>
                                            </div>
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <?php if ($row['verification_status'] === 'On Hold' && !empty($row['hold_reason'])): ?>
                                    <p class="small text-warning-emphasis mb-2"><strong>On hold:</strong> <?= htmlspecialchars($row['hold_reason']) ?></p>
                                <?php endif; ?>
                                <?php if ($canConcernEvidence): ?>
                                    <div class="small text-muted py-2 d-none" id="ocr_scan_notice_<?= $cid ?>" role="status" aria-live="polite"></div>
                                <?php endif; ?>

                                <?php if ($canPcwVerify): ?>
                                    <div class="mgr-drawer-section mb-3" id="pcw_verified_section_<?= $cid ?>">
                                        <h6 class="mgr-drawer-section__title text-primary"><i class="ti ti-edit me-1" aria-hidden="true"></i>Accounting-Verified Details (Manual Entry Only)</h6>
                                        <p class="small text-muted mb-2">Enter figures confirmed directly against the receipt image and authoritative AUB bank record. OCR output is never pre-filled.</p>
                                        <div class="row g-2 mb-2">
                                            <div class="col-md-6">
                                                <label class="form-label small fw-bold text-muted" for="pcw_verified_amount_<?= $cid ?>">Verified Amount</label>
                                                <div class="input-group input-group-sm">
                                                    <span class="input-group-text">₱</span>
                                                    <input type="number" step="0.01" min="0.01" id="pcw_verified_amount_<?= $cid ?>" name="verified_amount" class="form-control" value="<?= htmlspecialchars((string) ($row['verified_amount'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="0.00">
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label small fw-bold text-muted" for="pcw_verified_ref_<?= $cid ?>">Authoritative AUB Reference No.</label>
                                                <input type="text" id="pcw_verified_ref_<?= $cid ?>" name="verified_reference" class="form-control form-control-sm" value="<?= htmlspecialchars((string) ($row['verified_aub_reference'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" maxlength="120" placeholder="Enter confirmed AUB ref">
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label small fw-bold text-muted" for="pcw_verified_channel_<?= $cid ?>">Payment Channel</label>
                                                <select id="pcw_verified_channel_<?= $cid ?>" name="verified_channel" class="form-select form-select-sm">
                                                    <option value="">Select channel</option>
                                                    <option value="Bank Transfer" <?= strcasecmp((string) ($row['verified_payment_channel'] ?? ''), 'Bank Transfer') === 0 ? 'selected' : '' ?>>Bank Transfer</option>
                                                </select>
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label small fw-bold text-muted" for="pcw_verified_date_<?= $cid ?>">Verified Payment Date</label>
                                                <input type="date" id="pcw_verified_date_<?= $cid ?>" name="verified_date" class="form-control form-control-sm" value="<?= htmlspecialchars((string) ($row['verified_payment_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                            </div>
                                            <div class="col-12">
                                                <label class="form-label small fw-bold text-muted" for="pcw_verification_notes_<?= $cid ?>">Bank Verification Notes <span class="text-danger">*</span></label>
                                                <textarea id="pcw_verification_notes_<?= $cid ?>" name="verification_notes" class="form-control form-control-sm" rows="2" maxlength="1000" placeholder="Document how the bank transaction was verified"><?= htmlspecialchars((string) ($row['verification_notes'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                                            </div>
                                        </div>
                                        <div class="d-flex justify-content-end">
                                            <button type="button" class="btn btn-outline-primary btn-sm fw-semibold" onclick="pcwRecordVerifiedDetails(<?= $cid ?>, this)">
                                                <i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save Verified Details
                                            </button>
                                        </div>
                                    </div>

                                    <?php if (!$row['payment_id'] && empty($row['applied_payment_id'])): ?>
                                        <div class="mgr-drawer-section mb-3" id="pcw_apply_billing_section_<?= $cid ?>">
                                            <h6 class="mgr-drawer-section__title"><i class="ti ti-cash-banknote me-1" aria-hidden="true"></i>Apply Unposted Bank-Verified Payment to Billing</h6>
                                            <div class="mb-2">
                                                <label class="form-label fw-bold small text-muted" for="pcw_billing_select_<?= $cid ?>">Student Billing Record (lazy-loaded)</label>
                                                <select id="pcw_billing_select_<?= $cid ?>" name="billing_id" class="form-select form-select-sm">
                                                    <option value="">Loading eligible student billings…</option>
                                                </select>
                                            </div>
                                            <div class="mb-2">
                                                <label class="form-label fw-bold small text-muted" for="pcw_apply_notes_<?= $cid ?>">Posting Notes (optional)</label>
                                                <input type="text" id="pcw_apply_notes_<?= $cid ?>" class="form-control form-control-sm" maxlength="300" placeholder="Optional posting remarks">
                                            </div>
                                            <div class="form-check mb-2">
                                                <input class="form-check-input" type="checkbox" name="review_confirmed" value="1" id="reviewConfirmed<?= $cid ?>">
                                                <label class="form-check-label fw-semibold small" for="reviewConfirmed<?= $cid ?>">I reviewed the original receipt, entered the verified values, and confirmed the authoritative AUB bank record.</label>
                                            </div>
                                            <div class="d-flex justify-content-end">
                                                <button type="button" class="btn btn-primary btn-sm fw-semibold" onclick="pcwApplyToBilling(<?= $cid ?>, this)">
                                                    <i class="ti ti-check me-1" aria-hidden="true"></i>Apply to Billing
                                                </button>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <!-- Phase 3B Bank Search, Workflow Transitions, Assignment, Escalation & Resolution Controls -->
                                <div id="pcw_actions_panel_<?= $cid ?>" class="mb-3"></div>

                                <div class="mt-auto pt-3 border-top d-flex gap-2 justify-content-end">
                                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i><span>Close</span></button>
                                </div>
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
            const fmtMoney = (val) => {
                if (val === null || val === undefined || val === '') return 'Not extracted';
                if (window.SMS2MoneyFormat && typeof window.SMS2MoneyFormat.formatDecimal === 'function') {
                    return '\u20B1 ' + window.SMS2MoneyFormat.formatDecimal(String(val));
                }
                return '\u20B1 ' + String(val);
            };
            const amount = fmtMoney(evidence.amount);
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
                badge.className = 'mgr-status-pill is-success';
            }
            btnElement.innerHTML = '<i class="ti ti-circle-check me-2"></i> OCR Scan Complete';
            if (notice) {
                notice.className = 'small text-success py-2';
                notice.textContent = 'OCR evidence loaded. Compare every extracted value with the original receipt; OCR does not approve or reject payment.';
            }
            if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
                window.smsPopup.notify({ type: 'success', title: 'OCR Evidence Extracted', message: 'Compare extracted values against the receipt image before deciding.' });
            }
        } else {
            const msg = data.message || data.error || 'OCR could not complete. Manual receipt review remains available.';
            if (notice) {
                notice.className = 'small text-warning py-2';
                notice.textContent = msg;
            }
            if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
                window.smsPopup.notify({ type: 'warning', title: 'OCR Scan Incomplete', message: msg });
            }
            btnElement.innerHTML = originalText;
            btnElement.disabled = false;
        }
    })
    .catch(err => {
        console.error(err);
        const msg = err.message || 'Network error during OCR scan.';
        if (notice) {
            notice.className = 'small text-warning py-2';
            notice.textContent = msg;
        }
        if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
            window.smsPopup.notify({ type: 'warning', title: 'OCR Scan Unavailable', message: msg });
        }
        btnElement.innerHTML = originalText;
        btnElement.disabled = false;
    });
}
</script>

<!-- Dedicated OR-03 Financial Correction Modal (Owner-Approved Option A) -->
<div class="modal fade mgr-modal" id="pcwOr03CorrectionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header mgr-modal-header">
                <div class="d-flex align-items-center gap-2">
                    <span class="mgr-header__icon" style="width:36px;height:36px;font-size:1.1rem"><i class="ti ti-scale" aria-hidden="true"></i></span>
                    <div>
                        <h5 class="modal-title fw-bold mb-0">Record Financial Correction</h5>
                        <small class="text-muted">OR-03 · Independent Accounting Manager approval required</small>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="pcwOr03Form" onsubmit="pcwSubmitOr03Correction(event)">
                <div class="modal-body mgr-modal-body">
                    <p class="small text-muted mb-3">Corrections affecting already-posted financial records preserve original transactions and require independent Accounting Manager approval before posting.</p>
                    <input type="hidden" name="concern_id" id="or03ConcernId" value="">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold" for="or03BillingItemSelect">Target Billing Item <span class="text-danger">*</span></label>
                            <select name="billing_item_id" id="or03BillingItemSelect" class="form-select form-select-sm" required>
                                <option value="">Loading student billing items…</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold" for="or03RequestedAmount">Corrected Effective Amount (₱) <span class="text-danger">*</span></label>
                            <input type="text" id="or03RequestedAmount" name="requested_amount" class="form-control form-control-sm" required placeholder="0.00">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold" for="or03EvidenceReference">Supporting Reference No. <span class="text-danger">*</span></label>
                            <input type="text" id="or03EvidenceReference" name="evidence_reference" class="form-control form-control-sm" maxlength="120" required placeholder="Bank or voucher reference">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold" for="or03EvidenceFileRef">Evidence Document Reference <span class="text-danger">*</span></label>
                            <input type="text" id="or03EvidenceFileRef" name="evidence_file_ref" class="form-control form-control-sm" maxlength="255" required placeholder="Private evidence path or receipt ID">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-bold" for="or03Reason">Mandatory Correction Reason <span class="text-danger">*</span></label>
                            <textarea id="or03Reason" name="reason" class="form-control form-control-sm" rows="3" maxlength="500" required placeholder="Explain why this posted financial record requires a compensating adjustment"></textarea>
                        </div>
                    </div>
                </div>
                <div class="mgr-modal-footer">
                    <p class="mgr-modal-footer__note mb-0"><i class="ti ti-shield-lock me-1" aria-hidden="true"></i>Original posted records remain immutable.</p>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i><span>Cancel</span></button>
                        <button type="submit" class="btn btn-primary btn-sm fw-semibold" id="or03SubmitBtn"><i class="ti ti-send" aria-hidden="true"></i><span>Submit for Accounting Manager Approval</span></button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<script>
window.SMS2_CONCERN_WORKSPACE = {
    apiUrl: '<?= BASE_URL ?>/modules/payment/api/accounting/payment-concern-workspace.php',
    csrfToken: CSRF_TOKEN,
    actorId: <?= (int) $reviewer_id ?>,
    isManagerReadOnly: false,
    capabilities: {
        canReview: <?= json_encode($canPcwReview) ?>,
        canRequestInfo: <?= json_encode($canPcwRequestInfo) ?>,
        canBankLink: <?= json_encode($canPcwBankLink) ?>,
        canVerify: <?= json_encode($canPcwVerify) ?>,
        canFinancialCorrection: <?= json_encode($canPcwFinancialCorrection) ?>,
        canReassign: <?= json_encode($canPcwReassign) ?>,
        canEscalate: <?= json_encode($canPcwEscalate) ?>,
        canResolve: <?= json_encode($canPcwResolve) ?>,
        canReject: <?= json_encode($canPcwReject) ?>
    }
};
</script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/payment-concern-workspace.js?v=6"></script>
<?php endif; ?>
<?php paymentUserGuideDrawer($pcGuidePortal, 'payment_concerns'); ?>
<?php require_once __DIR__ . '/../../../../includes/layout-end.php'; ?>
