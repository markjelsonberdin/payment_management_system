<?php
declare(strict_types=1);
/**
 * Phase 2C (OR-05): Native MariaDB 11.8.8 regression verifying the complete SMS2 Bulk Billing Lifecycle
 * (docs/sms2-billing-process.md v1.1) on canonical ReadyBillingService + PublishedScheduleBillingWriter:
 * - Additive OR-05 migration preflight, forward, validation, empty rollback, and re-apply
 * - Append-only triggers on ready_billing_run_revisions
 * - Configurable Registrar data freshness check (default 24h; REGISTRAR_DATA_STALE hold)
 * - Automatic duplicate student exclusion report (Section 6.5 / 7.4)
 * - Draft -> Submit -> Freeze -> Maker-Checker Enforcement (MAKER_CANNOT_APPROVE / RUN_APPROVAL_REQUIRED)
 * - Return Entire Run -> Officer Resubmit (revision_no increment + immutable revision snapshots)
 * - Return Individual Assessment (Section 10: holds entire run until resolved & re-approved)
 * - 7-Calendar-Day Approval Expiration (Section 11: EXPIRED blocks approval & posting; fresh resubmit allowed)
 * - Draft & Submitted Cancellation (Section 13: mandatory reason; approved/posted cannot cancel)
 * - Single-action Manager Approval (APPROVED_PENDING_POSTING) & Automatic Posting (POSTED)
 * - Supplemental Bulk Billing linked to parent_run_id (Section 14) with independent Manager approval
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
if (getenv('ACADEMIC_TERM_TEST_USER') === false) { echo "SKIP: ACADEMIC_TERM_TEST settings missing.\n"; exit(77); }

require_once __DIR__ . '/helpers/ready-billing-test-kit.php';
require_once ROOT_PATH . '/modules/payment/includes/billing/ready/ReadyBillingFactory.php';
require_once ROOT_PATH . '/modules/payment/includes/billing/ready/ReadyBillingApiController.php';

putenv('APP_ENV=test');
putenv('PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED=true');
putenv('PAYMENT_READY_BILLING_FIXTURES_ENABLED=true');
putenv('PAYMENT_REGISTRAR_FRESHNESS_HOURS=24');

$db = 'ready_billing_workflow_test';
$pdo = pbCloneTestDatabase('pms_payment_db_test', $db);
$path = tempnam(sys_get_temp_dir(), 'ready-or05-');

try {
    // 1. Ensure base FS-T13b tables exist, then test OR-05 preflight -> migration -> validation -> rollback -> re-apply!
    $baseExists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='ready_billing_runs'")->fetchColumn();
    if ($baseExists === 0) {
        foreach (['preflight', 'migration', 'validation'] as $s) {
            $r = rbSql($s, $db);
            rbCheck($r['code'] === 0, "Base ready-billing {$s} passes: " . $r['err']);
        }
    }
    foreach (['preflight', 'migration', 'validation', 'rollback', 'preflight', 'migration', 'validation'] as $s) {
        $r = rbOr05Sql($s, $db);
        rbCheck($r['code'] === 0, "OR-05 {$s} passes: " . $r['err']);
    }

    $f = pbCommittedFixture($pdo);
    $term = $f['term'];
    $s1 = rbStudent($pdo, 1, 'PBA', '1', 'freshman');
    $s2 = rbStudent($pdo, 2, 'PBA', '1', 'freshman');
    $s3 = rbStudent($pdo, 3, 'PBB', '2', 'transferee');
    $freshNow = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
    $staleOld = (new DateTimeImmutable('-30 hours', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
    $cutoff = (new DateTimeImmutable('-1 hour', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');

    // 2. Configurable Registrar freshness check (Section 6.3): > 24h holds Bulk Billing preview & confirm.
    rbFixtureWrite($path, $term, [$s1, $s2], ['source_retrieved_at' => $staleOld, 'eligibility_cutoff_at' => $cutoff]);
    putenv('PAYMENT_READY_BILLING_FIXTURE_FILE=' . $path);
    $session = [];
    $service = ReadyBillingFactory::service($pdo, $session, 'or05-session-1');
    $officer = 990801;
    $manager = 990802;
    $cid = ScheduleKit::cid();

    $wsStale = $service->workspace($term);
    rbCheck($wsStale['source_metadata']['is_fresh'] === false, 'Workspace reports stale Registrar data (>24h)');
    rbCheck(rbRefuses(fn() => $service->preview($term, ['tab' => 'All', 'all' => true], $officer), 'REGISTRAR_DATA_STALE'), 'Stale Registrar data (>24h) holds preview');

    // Configurable freshness threshold override (e.g. 48 hours allows 30h-old source)
    putenv('PAYMENT_REGISTRAR_FRESHNESS_HOURS=48');
    $pAllowed = $service->preview($term, ['tab' => 'All', 'all' => true], $officer);
    rbCheck($pAllowed['source_metadata']['freshness_hours'] === 48, 'Configurable freshness window respected');
    putenv('PAYMENT_REGISTRAR_FRESHNESS_HOURS=24');

    // 3. Automatic duplicate student exclusion report (Section 6.5 & 7.4): 3 rows (1 duplicate) -> 2 valid students + 1 duplicate entry.
    rbFixtureWrite($path, $term, [$s1, $s2, $s1], ['source_retrieved_at' => $freshNow, 'eligibility_cutoff_at' => $cutoff]);
    $preview = $service->preview($term, ['tab' => 'All', 'all' => true], $officer);
    rbCheck($preview['total'] === 2, 'Duplicate student auto-excluded; remaining 2 valid students kept');
    rbCheck(count($preview['duplicate_report']) === 1 && $preview['duplicate_report'][0]['student_id'] === $s1['student_id'], 'Duplicate Report captures excluded duplicate student');
    rbCheck($preview['summary']['total_amount'] === '31.10' && $preview['summary']['total_amount_centavos'] === 3110, 'Exact integer-centavo summary (2 x 15.55 = 31.10)');

    // 4. Draft -> Submit -> Frozen Snapshot -> Cannot process before Manager approval.
    $draft = $service->confirm($preview['ticket'], [], $officer, $cid, 'Officer Maria', null, true);
    rbCheck($draft['status'] === 'DRAFT' && $draft['submitted_at'] === null, 'Save as Draft stores DRAFT status');
    rbCheck(rbRefuses(fn() => $service->process($draft['run_id'], $officer, $draft['intent'], $cid), 'RUN_APPROVAL_REQUIRED'), 'Draft run cannot be posted');
    rbCheck(rbRefuses(fn() => $service->approve($draft['run_id'], $manager, 'Manager Ana', $cid), 'RUN_NOT_SUBMITTED'), 'Manager cannot approve unsubmitted Draft');

    $submitted = $service->submitDraft($draft['run_id'], $officer, 'Officer Maria', $cid);
    rbCheck($submitted['status'] === 'SUBMITTED' && $submitted['submitted_at'] !== null && $submitted['expires_at'] !== null, 'Submit transitions DRAFT -> SUBMITTED with 7-day expiry');
    rbCheck(count($submitted['revisions']) === 1 && $submitted['revisions'][0]['revision_no'] === 1, 'Revision 1 snapshot recorded');

    // Append-only trigger check on ready_billing_run_revisions
    rbCheck(rbRefuses(fn() => $pdo->exec("UPDATE ready_billing_run_revisions SET remarks='tamper' WHERE run_id=" . $draft['run_id'])), 'ready_billing_run_revisions blocks UPDATE');
    rbCheck(rbRefuses(fn() => $pdo->exec("DELETE FROM ready_billing_run_revisions WHERE run_id=" . $draft['run_id'])), 'ready_billing_run_revisions blocks DELETE');

    // Frozen snapshot check: Officer cannot hold/mutate submitted run, cannot process unapproved run, Maker cannot self-approve!
    $aid1 = $submitted['assignments'][0]['assignment_id'];
    rbCheck(rbRefuses(fn() => $service->hold($draft['run_id'], $aid1, 'late edit', $officer, $draft['intent'], $cid), 'SNAPSHOT_FROZEN'), 'Submitted snapshot is read-only');
    rbCheck(rbRefuses(fn() => $service->process($draft['run_id'], $officer, $draft['intent'], $cid), 'RUN_APPROVAL_REQUIRED'), 'Submitted run cannot be posted before Manager approval');
    rbCheck(rbRefuses(fn() => $service->approve($draft['run_id'], $officer, 'Officer Maria', $cid), 'MAKER_CANNOT_APPROVE'), 'Maker cannot approve own submitted run');
    rbCheck(rbRefuses(fn() => $service->returnRun($draft['run_id'], $officer, 'self return', $cid), 'MAKER_CANNOT_APPROVE'), 'Maker cannot return own submitted run');

    // 5. Return Entire Run (Section 9.3) -> mandatory remarks -> Officer Resubmit (revision_no = 2).
    rbCheck(rbRefuses(fn() => $service->returnRun($draft['run_id'], $manager, '   ', $cid), 'RETURN_REMARKS_REQUIRED'), 'Return run requires mandatory remarks');
    $returned = $service->returnRun($draft['run_id'], $manager, 'Verify student #2 applicability before approval.', $cid);
    rbCheck($returned['status'] === 'RETURNED_FOR_CORRECTION' && $returned['return_remarks'] === 'Verify student #2 applicability before approval.', 'Manager returns entire run with remarks');
    rbCheck(rbRefuses(fn() => $service->approve($draft['run_id'], $manager, 'Manager Ana', $cid), 'RUN_NOT_SUBMITTED'), 'Returned run cannot be approved before resubmission');

    $pRev2 = $service->preview($term, ['tab' => 'All', 'all' => true], $officer);
    $resub2 = $service->resubmit($draft['run_id'], $pRev2['ticket'], [], $officer, 'Officer Maria', 'Verified student #2 eligibility', $cid);
    rbCheck($resub2['status'] === 'RESUBMITTED' && $resub2['revision_no'] === 2 && count($resub2['revisions']) === 2, 'Officer resubmits as RESUBMITTED revision 2');

    // 6. Return Individual Assessment (Section 10): marks ONLY that assessment Returned & holds entire run!
    $aidTarget = $resub2['assignments'][1]['assignment_id'];
    rbCheck(rbRefuses(fn() => $service->returnAssessment($draft['run_id'], $aidTarget, $manager, '', $cid), 'RETURN_REMARKS_REQUIRED'), 'Return assessment requires remarks');
    $retAssess = $service->returnAssessment($draft['run_id'], $aidTarget, $manager, 'Confirm program code for student #2', $cid);
    rbCheck($retAssess['status'] === 'RETURNED_FOR_CORRECTION' && $retAssess['counts']['Returned'] === 1 && $retAssess['counts']['Pending'] === 1, 'Returning one assessment holds entire run while marking only that student Returned');
    rbCheck(rbRefuses(fn() => $service->process($draft['run_id'], $officer, $resub2['intent'], $cid), 'RUN_APPROVAL_REQUIRED'), 'Run with returned assessment cannot post');

    // Even if status were manually forced to RESUBMITTED while Returned assignment exists, approve() refuses!
    $pdo->prepare("UPDATE ready_billing_runs SET status='RESUBMITTED' WHERE run_id=?")->execute([$draft['run_id']]);
    rbCheck(rbRefuses(fn() => $service->approve($draft['run_id'], $manager, 'Manager Ana', $cid), 'RETURNED_ASSESSMENTS_PENDING'), 'Unresolved returned assessment blocks Manager approval');
    $pdo->prepare("UPDATE ready_billing_runs SET status='RETURNED_FOR_CORRECTION' WHERE run_id=?")->execute([$draft['run_id']]);

    // Officer corrects and resubmits (revision 3) — clears Returned status!
    $pRev3 = $service->preview($term, ['tab' => 'All', 'all' => true], $officer);
    $resub3 = $service->resubmit($draft['run_id'], $pRev3['ticket'], [], $officer, 'Officer Maria', 'Confirmed program code', $cid);
    rbCheck($resub3['status'] === 'RESUBMITTED' && $resub3['revision_no'] === 3 && $resub3['counts']['Returned'] === 0 && $resub3['counts']['Pending'] === 2, 'Resubmission clears returned assessment and increments to revision 3');

    // 7. 7-Calendar-Day Approval Expiration (Section 11)
    $pdo->prepare("UPDATE ready_billing_runs SET expires_at=DATE_SUB(CURRENT_TIMESTAMP(6), INTERVAL 1 MINUTE) WHERE run_id=?")->execute([$draft['run_id']]);
    rbCheck(rbRefuses(fn() => $service->approve($draft['run_id'], $manager, 'Manager Ana', $cid), 'RUN_EXPIRED'), 'Expired run (>7 calendar days) cannot be approved');
    $expiredState = $service->runDetail($draft['run_id'], $manager, $cid);
    rbCheck($expiredState['status'] === 'EXPIRED', 'Expired run persisted as EXPIRED with audit trail');
    rbCheck(rbRefuses(fn() => $service->process($draft['run_id'], $officer, $resub3['intent'], $cid), 'RUN_APPROVAL_REQUIRED'), 'Expired run cannot be posted');

    // Officer verifies fresh data and resubmits from EXPIRED (revision 4)!
    $pRev4 = $service->preview($term, ['tab' => 'All', 'all' => true], $officer);
    $resub4 = $service->resubmit($draft['run_id'], $pRev4['ticket'], [], $officer, 'Officer Maria', 'Reverified after 7-day expiry', $cid);
    rbCheck($resub4['status'] === 'RESUBMITTED' && $resub4['revision_no'] === 4, 'Officer can resubmit fresh revision from EXPIRED');

    // 8. Single-action Manager Approval -> APPROVED_PENDING_POSTING -> Automatic Posting -> POSTED!
    $approved = $service->approve($draft['run_id'], $manager, 'Manager Ana', $cid);
    rbCheck($approved['status'] === 'APPROVED_PENDING_POSTING' && $approved['approved_by'] === $manager && $approved['approved_by_name_snapshot'] === 'Manager Ana', 'Manager approval transitions to APPROVED_PENDING_POSTING before posting');
    rbCheck(rbRefuses(fn() => $service->approve($draft['run_id'], 990803, 'Manager Two', $cid), 'RUN_ALREADY_APPROVED'), 'Duplicate approval refused');
    rbCheck(rbRefuses(fn() => $service->cancelRun($draft['run_id'], $officer, 'Too late', $cid), 'RUN_CANNOT_CANCEL'), 'Approved run cannot be cancelled');

    $posted = $service->process($draft['run_id'], $officer, $resub4['intent'], $cid);
    rbCheck($posted['status'] === 'POSTED' && $posted['counts']['Billed'] === 2 && $posted['complete'] === true, 'Posting completes cleanly and marks run POSTED');
    rbCheck(rbRefuses(fn() => $service->cancelRun($draft['run_id'], $officer, 'Cancel posted', $cid), 'RUN_CANNOT_CANCEL'), 'Posted run cannot be cancelled (OR-03 required)');

    // 9. Supplemental / Additional Bulk Billing (Section 14) + approveAndPost + Cancellation (Section 13)
    rbFixtureWrite($path, $term, [$s1, $s2, $s3], ['source_retrieved_at' => $freshNow, 'eligibility_cutoff_at' => $cutoff]);
    $pSuppCancel = $service->preview($term, ['tab' => 'All', 'all' => true], $officer);
    rbCheck($pSuppCancel['total'] === 1 && $pSuppCancel['students'][0]['student']['student_id'] === $s3['student_id'], 'Supplemental preview picks only newly eligible student #3');
    $suppToCancel = $service->confirm($pSuppCancel['ticket'], [], $officer, $cid, 'Officer Maria', $draft['run_id']);
    rbCheck($suppToCancel['parent_run_id'] === $draft['run_id'] && $suppToCancel['status'] === 'SUBMITTED', 'Supplemental run links parent_run_id while keeping parent immutable');
    rbCheck(rbRefuses(fn() => $service->cancelRun($suppToCancel['run_id'], $officer, '  ', $cid), 'CANCEL_REASON_REQUIRED'), 'Cancellation requires mandatory reason');
    $cancelled = $service->cancelRun($suppToCancel['run_id'], $officer, 'Wrong cohort timing', $cid);
    rbCheck($cancelled['status'] === 'CANCELLED' && $cancelled['cancellation_reason'] === 'Wrong cohort timing', 'Officer cancels submitted run before approval with audit history');

    // Create a second supplemental run and use approveAndPost (Section 12 automatic posting after Manager approval)!
    $pSupp = $service->preview($term, ['tab' => 'All', 'all' => true], $officer);
    $supp = $service->confirm($pSupp['ticket'], [], $officer, $cid, 'Officer Maria', $draft['run_id']);
    $suppPosted = $service->approveAndPost($supp['run_id'], $manager, 'Manager Ana', $cid);
    rbCheck($suppPosted['status'] === 'POSTED' && $suppPosted['counts']['Billed'] === 1 && $suppPosted['parent_run_id'] === $draft['run_id'], 'Supplemental run approved separately and auto-posted to POSTED');

    // 10. Controller RBAC verification: only accounting_manager (billing.bulk.approve) can approve/return; Officer cannot approve; Manager cannot process/confirm!
    $api = new ReadyBillingApiController($service, fn(): int => $term);
    $officerCtx = ['authenticated' => true, 'actor_id' => $officer, 'actor_name' => 'Officer Maria', 'permissions' => ['billing.bulk.view', 'billing.bulk.preview', 'billing.bulk.create', 'billing.bulk.process', 'billing.bulk.retry'], 'csrf_valid' => true];
    $adminCtx = ['authenticated' => true, 'actor_id' => 990804, 'actor_name' => 'Admin Ben', 'permissions' => ['billing.bulk.view'], 'csrf_valid' => true];
    $managerCtx = ['authenticated' => true, 'actor_id' => $manager, 'actor_name' => 'Manager Ana', 'permissions' => ['billing.bulk.view', 'billing.bulk.approve'], 'csrf_valid' => true];
    foreach (['approve', 'return-run', 'return-assessment'] as $mgrAction) {
        rbCheck($api->handle('POST', ['action' => $mgrAction, 'run_id' => $draft['run_id']], $officerCtx)['status'] === 403, "Officer denied {$mgrAction}");
        rbCheck($api->handle('POST', ['action' => $mgrAction, 'run_id' => $draft['run_id']], $adminCtx)['status'] === 403, "Accounting Admin denied {$mgrAction}");
    }
    foreach (['confirm', 'process', 'cancel', 'submit'] as $opAction) {
        rbCheck($api->handle('POST', ['action' => $opAction, 'run_id' => $draft['run_id']], $managerCtx)['status'] === 403, "Accounting Manager denied operator action {$opAction}");
    }
    rbCheck($api->handle('GET', ['action' => 'runs', 'status' => 'POSTED'], $managerCtx)['status'] === 200, 'Manager can list runs via GET action=runs');
    rbCheck($api->handle('GET', ['action' => 'run-detail', 'run_id' => $draft['run_id']], $managerCtx)['status'] === 200, 'Manager can inspect full run-detail');

    echo "PASS: {$GLOBALS['rb_checks']} Ready billing OR-05 lifecycle MariaDB checks.\n";
} finally {
    if (is_file($path)) unlink($path);
    pbDropTestDatabase($pdo, $db);
}
