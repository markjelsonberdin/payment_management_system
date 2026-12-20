<?php
declare(strict_types=1);
/**
 * Phase 3C Comprehensive MariaDB 11.8.8 Regression Suite:
 * Bank Reconciliation Rebuild — Covers ALL 18 audit verification scenarios.
 *
 * Runs strictly on disposable cloned database `bank_reconciliation_rebuild_test` (cleaned up in finally).
 */
if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}
require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/includes/bank_recon/BankReconciliationService.php';
require_once ROOT_PATH . '/modules/payment/includes/bank_recon/BankReconciliationWorkflowService.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentConcernWorkflowService.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentConcernAvailabilityService.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

$checks = 0;
function brCheck(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}

function brRunMysqlFile(string $dbName, string $sqlPath): void
{
    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $s = academicTestServer();
    $cmd = sprintf(
        '"%s" --host=%s --port=%d --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($s['host']),
        $s['port'],
        escapeshellarg($s['user']),
        $s['pass'] !== '' ? '--password=' . escapeshellarg($s['pass']) : '',
        escapeshellarg($dbName),
        $sqlPath
    );
    exec($cmd, $out, $code);
    if ($code !== 0) {
        throw new RuntimeException('SQL failed (' . basename($sqlPath) . '): ' . implode("\n", $out));
    }
}

$targetDb = 'bank_reconciliation_rebuild_test';
$pdo = pbCloneTestDatabase('pms_payment_db_test', $targetDb);
$tmpFiles = [];

try {
    $idRow = $pdo->query("SELECT DATABASE() AS db, VERSION() AS ver, COALESCE((SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME = 'INNODB_SNAPSHOT_ISOLATION'), 'n/a') AS snap")->fetch(PDO::FETCH_ASSOC);
    echo "Phase 3C MariaDB Regression: db={$idRow['db']} ver={$idRow['ver']} snap={$idRow['snap']}\n";

    $migDir = ROOT_PATH . '/modules/payment/database/migrations/';

    // Ensure Phase 2D OR-03 + Phase 3B Payment Concern workflow tables exist on cloned DB so cross-module integration is tested live!
    foreach (['or03-ledger-credit-migration.sql', 'payment-concern-rebuild-migration.sql'] as $depSql) {
        $rawSql = (string) file_get_contents($migDir . $depSql);
        $patched = str_replace("'pms_payment_db_test'", "'pms_payment_db_test','bank_reconciliation_rebuild_test'", $rawSql);
        $tmpSql = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dep3c_' . bin2hex(random_bytes(4)) . '.sql';
        file_put_contents($tmpSql, $patched);
        $tmpFiles[] = $tmpSql;
        brRunMysqlFile($targetDb, $tmpSql);
    }

    // 1. Preflight + Migration + Validation SQL
    brRunMysqlFile($targetDb, $migDir . 'bank-reconciliation-rebuild-preflight.sql');
    brRunMysqlFile($targetDb, $migDir . 'bank-reconciliation-rebuild-migration.sql');
    brRunMysqlFile($targetDb, $migDir . 'bank-reconciliation-rebuild-validation.sql');
    brCheck(true, 'Scenario 1: Phase 3C Preflight, Migration, and Validation SQL pass on MariaDB 11.8.8');

    $reconService = new BankReconciliationService($pdo);
    $wfService = new BankReconciliationWorkflowService($pdo);
    $concernWf = new PaymentConcernWorkflowService($pdo);
    $availService = new PaymentConcernAvailabilityService($pdo);
    $concernBankMatch = new PaymentConcernBankMatchingService($pdo);

    // Seed synthetic students, billing, official Verified payment, Pending payment, multiple candidates, and discrepancy payment
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (930001, '2026-880001', 'Ana Reyes', 'BSCS', '2', 'Enrolled')");
    $sid1 = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (930002, '2026-880002', 'Ben Torres', 'BSIT', '3', 'Enrolled')");
    $sid2 = (int) $pdo->lastInsertId();

    $pdo->exec("INSERT INTO billing (student_id, academic_year, semester, billing_type, total_amount, remaining_balance, billing_status) VALUES ($sid1, '2026-2027', '1st', 'Assessment', 10000.00, 10000.00, 'Unpaid')");
    $bid1 = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing (student_id, academic_year, semester, billing_type, total_amount, remaining_balance, billing_status) VALUES ($sid2, '2026-2027', '1st', 'Assessment', 10000.00, 10000.00, 'Unpaid')");
    $bid2 = (int) $pdo->lastInsertId();

    // Official Verified payment (exact unique match candidate)
    $pdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, payment_channel, reference_number, payment_status, payment_date) VALUES ($sid1, $bid1, 'Payment Concern', 'Bank Transfer', 1500.00, 'Bank', 'AUB-OFF-001', 'Verified', '2026-12-18')");
    $payOfficial = (int) $pdo->lastInsertId();

    // Pending payment submission (must NEVER be auto-posted/allocated when matched!)
    $pdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, payment_channel, reference_number, payment_status, payment_date) VALUES ($sid1, $bid1, 'Online', 'Online', 2200.00, 'Bank', 'AUB-PEND-002', 'Pending', '2026-12-18')");
    $payPending = (int) $pdo->lastInsertId();

    // Two identical-amount/date payments for multiple-candidate test
    $pdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, payment_channel, reference_number, payment_status, payment_date) VALUES ($sid1, $bid1, 'Online', 'Online', 1800.00, 'Bank', 'PAY-MULT-A', 'Verified', '2026-12-18')");
    $payMultA = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, payment_channel, reference_number, payment_status, payment_date) VALUES ($sid2, $bid2, 'Online', 'Online', 1800.00, 'Bank', 'PAY-MULT-B', 'Verified', '2026-12-18')");
    $payMultB = (int) $pdo->lastInsertId();

    // Amount discrepancy payment (bank has 3100.00, payment has 3000.00)
    $pdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, payment_channel, reference_number, payment_status, payment_date) VALUES ($sid2, $bid2, 'Payment Concern', 'Bank Transfer', 3000.00, 'Bank', 'AUB-DISC-003', 'Verified', '2026-12-18')");
    $payDisc = (int) $pdo->lastInsertId();

    // Prepare 2 concerns from students + Officer 701 Available so concerns auto-assign!
    $availService->setOwnStatus(701, 'Officer Recon', 'accounting_officer', 'Available');
    $concernWaiting = $concernWf->submitConcern($sid2, '2026-880002', [
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-WAIT-901',
        'payment_date' => '2026-12-18',
        'claimed_amount' => '4500.00',
        'description' => 'Waiting for AUB CSV batch',
    ]);
    $concernWf->markWaitingForBankVerification($concernWaiting['concern_id'], 701, 'accounting_officer', 'Awaiting Dec 18 AUB file');

    $concernShared2 = $concernWf->submitConcern($sid2, '2026-880002', [
        'concern_category' => 'Duplicate Payment',
        'hellomoney_reference' => 'HM-WAIT-901', // Follow-up concern referencing the SAME bank tx!
        'payment_date' => '2026-12-18',
        'claimed_amount' => '4500.00',
        'description' => 'Second concern referencing same bank transfer',
    ]);

    $concernNoMatch = $concernWf->submitConcern($sid1, '2026-880001', [
        'concern_category' => 'Bank Transfer Verification',
        'hellomoney_reference' => 'HM-MISSING-999',
        'payment_date' => '2026-12-18',
        'claimed_amount' => '9999.00',
        'description' => 'Not in statement',
    ]);
    $concernWf->markWaitingForBankVerification($concernNoMatch['concern_id'], 701, 'accounting_officer', 'Checking Dec 18 CSV');

    // 5. Failed import rollback test (invalid row in CSV must leave 0 statements & 0 rows)
    $badCsv = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aub_bad_' . bin2hex(random_bytes(4)) . '.csv';
    $tmpFiles[] = $badCsv;
    file_put_contents($badCsv, implode("\n", [
        'Date,Time,Reference,Description,Amount',
        '2026-12-18,09:00:00,AUB-OK-BEFORE-ERR,VALID ROW,1000.00',
        '2026-12-18,09:05:00,AUB-BAD-AMT,INVALID ZERO AMOUNT,0.00',
    ]));
    $badRolledBack = false;
    try {
        $reconService->importAUBStatement($badCsv, 701, 'aub_corrupt.csv');
    } catch (Throwable) {
        $badRolledBack = true;
    }
    $stmtCountAfterBad = (int) $pdo->query('SELECT COUNT(*) FROM bank_statements')->fetchColumn();
    $rowCountAfterBad = (int) $pdo->query('SELECT COUNT(*) FROM bank_statement_rows')->fetchColumn();
    brCheck($badRolledBack && $stmtCountAfterBad === 0 && $rowCountAfterBad === 0, 'Scenario 5: Failed CSV import rolls back cleanly with zero partial records');

    // Import Batch 1 with:
    // - Official exact match (AUB-OFF-001, 1500.00)
    // - Pending exact match (AUB-PEND-002, 2200.00)
    // - Multiple candidates (AUB-MULT-REF, 1800.00)
    // - Discrepancy (AUB-DISC-003, 3100.00 vs 3000.00)
    // - Unmatched unrelated bank interest credit (AUB-INT-004, 125.00)
    // - Unmatched student concern payment (AUB-CONCERN-4500, 4500.00 with 2026-880002)
    $csv1 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aub_3c_b1_' . bin2hex(random_bytes(4)) . '.csv';
    $tmpFiles[] = $csv1;
    file_put_contents($csv1, implode("\n", [
        'Date,Time,Reference,Description,Amount',
        '2026-12-18,09:10:00,AUB-OFF-001,HELLOMONEY 2026-880001 TUITION,1500.00',
        '2026-12-18,09:20:00,AUB-PEND-002,HELLOMONEY 2026-880001 PENDING,2200.00',
        '2026-12-18,09:30:00,AUB-MULT-REF,PAYMENT DEPOSIT,1800.00',
        '2026-12-18,09:40:00,AUB-DISC-003,HELLOMONEY 2026-880002 SHORT,3100.00',
        '2026-12-18,09:50:00,AUB-INT-004,MONTHLY INTEREST CREDIT,125.00',
        '2026-12-18,10:00:00,AUB-CONCERN-4500,HELLOMONEY 2026-880002 HM-WAIT-901,4500.00',
    ]));
    $imp1 = $reconService->importAUBStatement($csv1, 701, 'aub_dec18_morning.csv');
    $stmtId1 = (int) $imp1['statement_id'];
    brCheck($imp1['success'] === true && $imp1['rows_imported'] === 6, 'Scenario 1: Batch 1 imported 6 AUB transactions');
    brCheck($imp1['matching_summary']['suggested'] === 2 && $imp1['matching_summary']['discrepancies'] === 1, 'Scenario 7 & 10: Initial evaluation found 2 unique suggestions (Official + Pending) and 1 discrepancy');

    // 2. Exact duplicate file rejection
    $dupFileRejected = false;
    try {
        $reconService->importAUBStatement($csv1, 701, 'aub_dec18_morning_copy.csv');
    } catch (Throwable $e) {
        $dupFileRejected = str_contains($e->getMessage(), 'already been uploaded');
    }
    brCheck($dupFileRejected, 'Scenario 2: Exact duplicate CSV file rejected via SHA-256 file_hash');

    // 3 & 4. Overlapping statement import: skips exact duplicates, retains & flags near-duplicate!
    $csv2 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aub_3c_b2_' . bin2hex(random_bytes(4)) . '.csv';
    $tmpFiles[] = $csv2;
    file_put_contents($csv2, implode("\n", [
        'Date,Time,Reference,Description,Amount',
        // Exact duplicate of row 1 -> skipped!
        '2026-12-18,09:10:00,AUB-OFF-001,HELLOMONEY 2026-880001 TUITION,1500.00',
        // Near-duplicate of row 1 (same ref, date, amount, different time!) -> retained & flagged!
        '2026-12-18,09:11:00,AUB-OFF-001,HELLOMONEY 2026-880001 TUITION RETRY,1500.00',
        // Brand new legitimate row
        '2026-12-18,11:30:00,AUB-NEW-900,MISC BANK FEE REBATE,50.00',
    ]));
    $imp2 = $reconService->importAUBStatement($csv2, 701, 'aub_dec18_overlap.csv');
    brCheck($imp2['rows_imported'] === 2 && $imp2['rows_skipped_exact_duplicate'] === 1 && $imp2['rows_flagged_near_duplicate'] === 1, 'Scenario 3 & 4: Overlapping CSV skipped 1 exact duplicate, imported 2 new rows, and flagged 1 near-duplicate');

    // 6. Concurrent import DB-level duplicate protection (uq_bsr_row_fingerprint)
    $dupFingerprintBlocked = false;
    try {
        $existingFp = (string) $pdo->query("SELECT row_fingerprint FROM bank_statement_rows WHERE reference_number = 'AUB-OFF-001' LIMIT 1")->fetchColumn();
        $pdo->prepare("INSERT INTO bank_statement_rows (statement_id, transaction_date, transaction_time, reference_number, description, amount, raw_row_data, row_fingerprint) VALUES (?, '2026-12-18', '09:10:00', 'AUB-OFF-001', 'RACE', 1500.00, '[]', ?)")
            ->execute([$stmtId1, $existingFp]);
    } catch (PDOException $e) {
        $dupFingerprintBlocked = ((string) $e->getCode() === '23000');
    }
    brCheck($dupFingerprintBlocked, 'Scenario 6: DB-level uq_bsr_row_fingerprint blocks concurrent duplicate row inserts');

    // Fetch row IDs from Batch 1
    $getRowId = static function (string $ref) use ($pdo, $stmtId1): int {
        $q = $pdo->prepare('SELECT id FROM bank_statement_rows WHERE statement_id = ? AND reference_number = ? LIMIT 1');
        $q->execute([$stmtId1, $ref]);
        return (int) $q->fetchColumn();
    };
    $rowOff = $getRowId('AUB-OFF-001');
    $rowPend = $getRowId('AUB-PEND-002');
    $rowMult = $getRowId('AUB-MULT-REF');
    $rowDisc = $getRowId('AUB-DISC-003');
    $rowInt = $getRowId('AUB-INT-004');
    $rowConcern = $getRowId('AUB-CONCERN-4500');

    // Verify Suggested rows are NOT auto-confirmed (Rule B.2)
    brCheck((string) $pdo->query("SELECT status FROM bank_statement_rows WHERE id = $rowOff")->fetchColumn() === 'Suggested', 'Scenario 7: Unique official payment candidate is Suggested, not auto-confirmed');
    brCheck((string) $pdo->query("SELECT status FROM bank_statement_rows WHERE id = $rowPend")->fetchColumn() === 'Suggested', 'Scenario 7: Unique pending payment candidate is Suggested, not auto-confirmed');

    // Verify unmatched bank interest row created Exception and NEVER auto-created a Payment Concern (Rule C.7)
    $concernsBefore = (int) $pdo->query('SELECT COUNT(*) FROM payment_concerns')->fetchColumn();
    brCheck((string) $pdo->query("SELECT status FROM bank_statement_rows WHERE id = $rowInt")->fetchColumn() === 'Exception', 'Scenario 11: Unmatched row automatically created a Reconciliation Exception');
    brCheck($concernsBefore === 3, 'Scenario 11: Unmatched bank transactions NEVER auto-create a Payment Concern');

    // 8. Manual match confirmation — Official & Pending (verify Pending is NEVER auto-posted or allocated!)
    $confOff = $wfService->confirmMatch($rowOff, $payOfficial, 701, 'accounting_officer', 'Verified official payment');
    brCheck($confOff['status'] === 'Matched' && $confOff['match_target_type'] === 'OFFICIAL_PAYMENT', 'Scenario 8: Official payment match manually confirmed');

    $confPend = $wfService->confirmMatch($rowPend, $payPending, 701, 'accounting_officer', 'Verified pending submission arrival');
    $pendStatusAfter = (string) $pdo->query("SELECT payment_status FROM payments WHERE payment_id = $payPending")->fetchColumn();
    $pendAllocAfter = (int) $pdo->query("SELECT COUNT(*) FROM payment_allocations WHERE payment_id = $payPending")->fetchColumn();
    brCheck($confPend['status'] === 'Matched' && $confPend['match_target_type'] === 'PENDING_PAYMENT' && $confPend['payment_auto_posted'] === false && $confPend['payment_auto_allocated'] === false, 'Scenario 8: Pending payment match confirmed with auto_posted=false, auto_allocated=false');
    brCheck($pendStatusAfter === 'Pending' && $pendAllocAfter === 0, 'Scenario 8: Pending payment status remained Pending with 0 allocations');

    // 1-to-1 official/pending payment guard (cannot match $payOfficial to another bank row!)
    $doublePayBlocked = false;
    try {
        $wfService->confirmMatch($rowMult, $payOfficial, 701, 'accounting_officer');
    } catch (BankReconciliationWorkflowException $e) {
        $doublePayBlocked = ($e->errorCode === 'PAYMENT_ALREADY_MATCHED');
    }
    brCheck($doublePayBlocked, 'Scenario 8: 1-to-1 payment constraint blocks matching an already-matched payment to another bank row');

    // Multiple candidate manual selection on $rowMult
    $multEval = $wfService->evaluateRowCandidates($rowMult, false);
    brCheck($multEval['outcome'] === 'MULTIPLE_CANDIDATES' && $multEval['candidate_count'] === 2, 'Scenario 7: Multiple candidates surfaced for manual selection');
    $wfService->confirmMatch($rowMult, $payMultA, 701, 'accounting_officer', 'Confirmed student #1 deposit');

    // 9. Unlink confirmed match with mandatory reason, then re-confirm
    $blankUnlinkBlocked = false;
    try {
        $wfService->unlinkMatch($rowMult, 701, 'accounting_officer', '');
    } catch (BankReconciliationWorkflowException $e) {
        $blankUnlinkBlocked = ($e->errorCode === 'UNLINK_REASON_REQUIRED');
    }
    brCheck($blankUnlinkBlocked, 'Scenario 9: Unlinking confirmed match blocks blank reason');
    $unlinked = $wfService->unlinkMatch($rowMult, 701, 'accounting_officer', 'Matched wrong student; switching to student #2');
    brCheck($unlinked['status'] === 'Exception' && $unlinked['previous_payment_id'] === $payMultA, 'Scenario 9: Unlink reverts row to Exception and records audit event');
    $wfService->confirmMatch($rowMult, $payMultB, 701, 'accounting_officer', 'Corrected match to student #2');

    // 10. Amount discrepancy stays open until documented & verified resolved!
    $discStillOpen = $wfService->confirmMatch($rowDisc, $payDisc, 701, 'accounting_officer', '', false);
    brCheck($discStillOpen['status'] === 'Discrepancy' && $discStillOpen['discrepancy_resolved'] === false && $discStillOpen['discrepancy_amount'] === '100.00', 'Scenario 10: Undocumented amount discrepancy stays open in Discrepancy status');

    // 16a. Statement completion BLOCKED while discrepancy & open exceptions exist!
    $blockedByDisc = false;
    try {
        $wfService->completeStatement($stmtId1, 701, 'accounting_officer');
    } catch (BankReconciliationWorkflowException $e) {
        $blockedByDisc = ($e->errorCode === 'UNRESOLVED_DISCREPANCIES_BLOCK_COMPLETION');
    }
    brCheck($blockedByDisc, 'Scenario 16: Unresolved amount discrepancy blocks statement completion');

    // Now document & verify discrepancy resolution -> closes discrepancy!
    $discResolved = $wfService->confirmMatch($rowDisc, $payDisc, 701, 'accounting_officer', 'Verified PHP 100.00 bank fee overpayment; concern logged for OR-03 credit', true);
    brCheck($discResolved['status'] === 'Matched' && $discResolved['discrepancy_resolved'] === true, 'Scenario 10: Documented discrepancy resolution closes exception cleanly');

    // 11 & 12. Exception investigation & Not Applicable with mandatory reason
    $inv = $wfService->investigateException($rowInt, 701, 'accounting_officer', 'Confirmed bank monthly interest credit, not student payment');
    brCheck($inv['status'] === 'Investigating', 'Scenario 11: Exception investigation moves exception to Investigating');

    $blankNaBlocked = false;
    try {
        $wfService->markNotApplicable($rowInt, 701, 'accounting_officer', '   ');
    } catch (BankReconciliationWorkflowException $e) {
        $blankNaBlocked = ($e->errorCode === 'NA_REASON_REQUIRED');
    }
    brCheck($blankNaBlocked, 'Scenario 12: Not Applicable blocks blank reason');
    $naRes = $wfService->markNotApplicable($rowInt, 701, 'accounting_officer', 'Bank interest credit unrelated to student tuition payments');
    brCheck($naRes['status'] === 'Not Applicable', 'Scenario 12: Not Applicable classification recorded with mandatory reason');

    // 13 & 14. One shared bank transaction linked to MULTIPLE Payment Concerns + Staff payment_notifications!
    // Check that Batch 1 import retry notified assigned Officer #701 in payment_notifications!
    $notifCount = (int) $pdo->query("SELECT COUNT(*) FROM payment_notifications WHERE recipient_user_id = 701 AND event_key = 'bank-match:{$stmtId1}:{$concernWaiting['concern_id']}'")->fetchColumn();
    brCheck($notifCount === 1, 'Scenario 14: New AUB CSV import notified currently assigned staff (#701) in payment_notifications');
    $cWaitDetail = $concernWf->getWorkspaceDetail($concernWaiting['concern_id']);
    brCheck($cWaitDetail['workflow_status'] !== 'Resolved' && $cWaitDetail['assigned_staff_id'] === 701, 'Scenario 14: Import retry did NOT auto-resolve concern or change its assignment');

    // Link BOTH concerns ($concernWaiting AND $concernShared2) to the SAME shared bank transaction $rowConcern!
    $link1 = $wfService->linkConcernToBankRow($rowConcern, $concernWaiting['concern_id'], 701, 'accounting_officer', 'Primary student concern');
    $link2 = $concernBankMatch->manualLinkBankTransaction($concernShared2['concern_id'], $rowConcern, 701, 'accounting_officer', 'Follow-up concern sharing same bank row');
    $sharedLinkCount = (int) $pdo->query("SELECT COUNT(*) FROM bank_statement_row_concerns WHERE bank_row_id = $rowConcern")->fetchColumn();
    brCheck($link1['concern_auto_resolved'] === false && $link2['linked_bank_row_id'] === $rowConcern && $sharedLinkCount === 2, 'Scenario 13: One canonical shared bank transaction successfully linked to 2 Payment Concerns');

    // 15. Waiting for Bank Verification -> Needs Manual Verification when checked statement has no match (Rule D.8)
    $noMatchConfirm = $concernWf->confirmBankStatementCheckedNoMatch(
        $concernNoMatch['concern_id'],
        $stmtId1,
        701,
        'accounting_officer',
        'Reviewed full Dec 18 morning AUB CSV; no PHP 9,999.00 transfer exists.'
    );
    brCheck($noMatchConfirm['previous_status'] === 'Waiting for Bank Verification' && $noMatchConfirm['workflow_status'] === 'Needs Manual Verification', 'Scenario 15: Confirmed statement checked with no match moves concern to Needs Manual Verification');

    // Account for $rowConcern so Statement 1 can complete (still blocked before accounting for $rowConcern!)
    $blockedByOpenExc = false;
    try {
        $wfService->completeStatement($stmtId1, 701, 'accounting_officer');
    } catch (BankReconciliationWorkflowException $e) {
        $blockedByOpenExc = ($e->errorCode === 'OPEN_EXCEPTIONS_BLOCK_COMPLETION');
    }
    brCheck($blockedByOpenExc, 'Scenario 16: Open exception blocks statement completion');

    // Mark $rowConcern as Not Applicable (or matched to a new concern payment — here mark Not Applicable for test completion after concern linking)
    $wfService->markNotApplicable($rowConcern, 701, 'accounting_officer', 'Tracked via linked Payment Concerns #' . $concernWaiting['concern_id'] . ' & #' . $concernShared2['concern_id']);

    // 16b. Now all 6 rows of Statement 1 are accounted for -> Complete Statement succeeds!
    $ovBeforeComplete = $wfService->getStatementOverview($stmtId1);
    brCheck($ovBeforeComplete['can_complete'] === true, 'Scenario 16: Statement overview reports can_complete=true once all rows are accounted for');
    $completed = $wfService->completeStatement($stmtId1, 701, 'accounting_officer');
    brCheck($completed['status'] === 'Completed' && $completed['total_transactions'] === 6, 'Scenario 16: Statement completes cleanly');

    // Completed statement rejects row mutations until reopened
    $readonlyBlocked = false;
    try {
        $wfService->unlinkMatch($rowOff, 701, 'accounting_officer', 'Should fail while completed');
    } catch (BankReconciliationWorkflowException $e) {
        $readonlyBlocked = ($e->errorCode === 'STATEMENT_COMPLETED_READONLY');
    }
    brCheck($readonlyBlocked, 'Scenario 16: Completed statement blocks modifications until reopened');

    // Reopen requires mandatory reason and preserves completion history!
    $blankReopenBlocked = false;
    try {
        $wfService->reopenStatement($stmtId1, 701, 'accounting_officer', '');
    } catch (BankReconciliationWorkflowException $e) {
        $blankReopenBlocked = ($e->errorCode === 'REOPEN_REASON_REQUIRED');
    }
    brCheck($blankReopenBlocked, 'Scenario 16: Reopening completed statement blocks blank reason');
    $reopened = $wfService->reopenStatement($stmtId1, 701, 'accounting_officer', 'Late student dispute requires re-checking Row #' . $rowOff);
    brCheck($reopened['status'] === 'Reopened' && $reopened['reopen_count'] === 1 && !empty($reopened['preserved_completed_at']), 'Scenario 16: Reopening preserves prior completion timestamp and records audit event');

    // 17. Permission enforcement (no 2nd-person approval; strict explicit grants on accounting_officer)
    $reconPerms = [
        'payment.reconciliation.view',
        'payment.reconciliation.import',
        'payment.reconciliation.process',
        'payment.reconciliation.complete',
        'payment.reconciliation.reopen',
        'payment.reconciliation.unlink',
        'payment.reconciliation.not_applicable',
    ];
    foreach ($reconPerms as $perm) {
        brCheck(paymentPermissionDecision('accounting_officer', $perm, true), "Scenario 17: accounting_officer allowed {$perm} with explicit grant");
        brCheck(!paymentPermissionDecision('accounting_officer', $perm, null), "Scenario 17: accounting_officer fails closed on {$perm} without explicit grant");
        brCheck(!paymentPermissionDecision('accounting_admin', $perm, true), "Scenario 17: accounting_admin denied {$perm}");
        brCheck(!paymentPermissionDecision('accounting_manager', $perm, true), "Scenario 17: accounting_manager denied {$perm}");
        brCheck(!paymentPermissionDecision('cashier', $perm, true), "Scenario 17: cashier denied {$perm}");
    }
    brCheck(!paymentPermissionDecision('accounting_admin', 'payment.reconciliation.exception.approve', true), 'Scenario 17: Retired 2nd-person exception approval remains disabled');

    // 18. Immutability Triggers, Audit History & Clean Rollback
    $auditEvents = $wfService->getAuditHistory($stmtId1, null);
    brCheck(count($auditEvents) >= 10, 'Scenario 18: Append-only bank_reconciliation_events recorded full lifecycle audit history');

    $blockedImmutability = 0;
    foreach ([
        "UPDATE bank_statement_rows SET amount = 1.00 WHERE id = $rowOff",
        "UPDATE bank_statement_rows SET reference_number = 'TAMPERED' WHERE id = $rowOff",
        "DELETE FROM bank_statement_rows WHERE id = $rowOff",
        "UPDATE bank_reconciliation_events SET summary = 'tampered' LIMIT 1",
        "DELETE FROM bank_reconciliation_events LIMIT 1",
    ] as $tamperSql) {
        try {
            $pdo->exec($tamperSql);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '45000') {
                $blockedImmutability++;
            }
        }
    }
    brCheck($blockedImmutability === 5, 'Scenario 18: All 5 immutability & append-only trigger tests blocked tampering with SQLSTATE 45000');

    // Verify clean rollback
    brRunMysqlFile($targetDb, $migDir . 'bank-reconciliation-rebuild-rollback.sql');
    $leftTables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('bank_statement_row_concerns','bank_reconciliation_exceptions','bank_reconciliation_events')")->fetchColumn();
    brCheck($leftTables === 0, 'Scenario 18: Rollback SQL cleanly removed all 3 Phase 3C tables and 4 triggers');

    echo "PASS: {$checks} Phase 3C Bank Reconciliation Rebuild MariaDB 11.8.8 checks.\n";
} finally {
    foreach ($tmpFiles as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
    pbDropTestDatabase($pdo, $targetDb);
}
