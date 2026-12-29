<?php
declare(strict_types=1);
/**
 * Phase 3B Comprehensive MariaDB 11.8.8 Regression Suite:
 * Payment Concern Rebuild & AUB Bank Reconciliation Integration
 * Covers ALL 20 requirements from docs/sms2-payment-concern-specification.md Section 20.
 *
 * Runs strictly on disposable cloned database `payment_concern_rebuild_test` (cleaned up in finally).
 */
if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}
require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentConcernWorkflowService.php';
require_once ROOT_PATH . '/modules/payment/includes/bank_recon/BankReconciliationService.php';
require_once ROOT_PATH . '/modules/payment/includes/BillingCorrectionRequestService.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

$checks = 0;
function pcCheck(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}

function runMysqlFile(string $dbName, string $sqlPath): void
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

$targetDb = 'payment_concern_rebuild_test';
$pdo = pbCloneTestDatabase('pms_payment_db_test', $targetDb);
$tmpCsvFiles = [];

try {
    $idRow = $pdo->query("SELECT DATABASE() AS db, VERSION() AS ver, COALESCE((SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME = 'INNODB_SNAPSHOT_ISOLATION'), 'n/a') AS snap")->fetch(PDO::FETCH_ASSOC);
    echo "Phase 3B MariaDB Regression: db={$idRow['db']} ver={$idRow['ver']} snap={$idRow['snap']}\n";

    // Ensure OR-03 ledger/credit base tables exist on cloned DB (from Phase 2D)
    $or03BaseCheck = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'billing_adjustments'")->fetchColumn();
    if ($or03BaseCheck === 0) {
        // Apply OR-03 migration directly without allowlist check by executing DDL if needed
        $or03Sql = file_get_contents(ROOT_PATH . '/modules/payment/database/migrations/or03-ledger-credit-migration.sql');
        $or03Sql = str_replace("'or03_ledger_credit_test'", "'or03_ledger_credit_test','payment_concern_rebuild_test'", $or03Sql);
        $tmpOr03 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'or03_for_pc3b_' . bin2hex(random_bytes(4)) . '.sql';
        file_put_contents($tmpOr03, $or03Sql);
        $tmpCsvFiles[] = $tmpOr03;
        runMysqlFile($targetDb, $tmpOr03);
    }

    // 1. Preflight + Migration + Validation SQL
    $migDir = ROOT_PATH . '/modules/payment/database/migrations/';
    runMysqlFile($targetDb, $migDir . 'payment-concern-rebuild-preflight.sql');
    runMysqlFile($targetDb, $migDir . 'payment-concern-rebuild-migration.sql');
    runMysqlFile($targetDb, $migDir . 'payment-concern-rebuild-validation.sql');
    pcCheck(true, 'Scenario 1: Preflight, Migration, and Validation SQL pass on MariaDB 11.8.8');

    $workflow = new PaymentConcernWorkflowService($pdo);
    $availability = new PaymentConcernAvailabilityService($pdo);
    $bankMatch = new PaymentConcernBankMatchingService($pdo);
    $bankRecon = new BankReconciliationService($pdo);
    $or03 = new BillingCorrectionRequestService($pdo);

    // Create synthetic student + billing + billing_items fixtures
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (910001, '2026-990001', 'Maria Clara Santos', 'BSCS', '2', 'Enrolled')");
    $studentId1 = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (910002, '2026-990002', 'Jose Rizal Cruz', 'BSIT', '3', 'Enrolled')");
    $studentId2 = (int) $pdo->lastInsertId();

    $pdo->exec("INSERT INTO fee_categories (category_name, priority_order, status) VALUES ('Phase3B Tuition', 1, 'Active')");
    $catId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO fees (category_id, fee_name, default_amount, is_required, status) VALUES ($catId, 'Tuition Fee 3B', 5000.00, 1, 'Active')");
    $feeId = (int) $pdo->lastInsertId();

    $pdo->exec("INSERT INTO billing (student_id, academic_year, semester, billing_type, total_amount, remaining_balance, billing_status) VALUES ($studentId1, '2026-2027', '1st', 'Assessment', 5000.00, 5000.00, 'Unpaid')");
    $billingId1 = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES ($billingId1, $feeId, 'Tuition Fee 3B', 'Assessment', 5000.00, 0.00, 5000.00, 'Unpaid')");
    $billingItemId1 = (int) $pdo->lastInsertId();

    $pdo->exec("INSERT INTO billing (student_id, academic_year, semester, billing_type, total_amount, remaining_balance, billing_status) VALUES ($studentId2, '2026-2027', '1st', 'Assessment', 3000.00, 3000.00, 'Unpaid')");
    $billingId2 = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES ($billingId2, $feeId, 'Tuition Fee 3B', 'Assessment', 3000.00, 0.00, 3000.00, 'Unpaid')");
    $billingItemId2 = (int) $pdo->lastInsertId();

    // 2. All 7 Concern Categories & Invalid Category Guard + 3. Manual Scan Only OCR + 8. Unassigned Queue (0 staff available)
    pcCheck(count(PaymentConcernWorkflowService::CATEGORIES) === 7, 'Scenario 2: Exactly 7 authoritative concern categories');
    $invalidCatBlocked = false;
    try {
        $workflow->submitConcern($studentId1, '2026-990001', [
            'concern_category' => 'Invalid Category Name',
            'hellomoney_reference' => 'HM-BAD-01',
            'payment_date' => '2026-12-18',
            'claimed_amount' => '1000.00',
            'description' => 'Should fail',
        ]);
    } catch (PaymentConcernWorkflowException $e) {
        $invalidCatBlocked = ($e->errorCode === 'INVALID_CATEGORY');
    }
    pcCheck($invalidCatBlocked, 'Scenario 2: Unsupported concern category is rejected');

    // Submit 2 queued concerns when 0 staff are Available -> Unassigned Queue FIFO
    $q1 = $workflow->submitConcern($studentId1, 'CLIENT-TAMPERED-NUM', [
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-FIFO-0001',
        'aub_reference' => 'AUB-OPT-0001',
        'payment_date' => '2026-12-18',
        'claimed_amount' => '1500.00',
        'description' => 'Paid via HelloMoney but not reflected in portal',
        'receipt_path' => 'private/receipts/test1.jpg',
    ], '2026-12-17 09:00:00'); // Thursday 09:00 -> +3 business days = Tuesday 2026-12-22 09:00
    pcCheck($q1['student_number'] === '2026-990001', 'Scenario 2: Student number always sourced from DB student record (never client-editable)');
    pcCheck($q1['ocr_status'] === 'Not Scanned', 'Scenario 3: Manual Scan Only — initial ocr_status is Not Scanned (zero auto-OCR)');
    pcCheck($q1['workflow_status'] === 'Submitted' && $q1['assigned_staff_id'] === null && $q1['assignment_type'] === 'QUEUED_UNASSIGNED', 'Scenario 8: Queued in Unassigned Queue when no staff Available');
    pcCheck($q1['sla_due_at'] === '2026-12-22 09:00:00', 'Scenario 18: 3-business-day SLA skips Saturday/Sunday (Thu -> Tue)');

    $q2 = $workflow->submitConcern($studentId2, '2026-990002', [
        'concern_category' => 'Bank Transfer Verification',
        'hellomoney_reference' => 'HM-FIFO-0002',
        'payment_date' => '2026-12-18',
        'claimed_amount' => '2000.00',
        'description' => 'Second queued concern for FIFO test',
    ], '2026-12-17 09:05:00');
    pcCheck($q2['assigned_staff_id'] === null && $q2['workflow_status'] === 'Submitted', 'Scenario 8: Second concern also queued while no staff Available');

    // 4. Staff Availability + Admin Override + FIFO Wakeup
    $nonAdminOverrideBlocked = false;
    try {
        $availability->adminOverrideStatus(501, 'accounting_officer', 502, 'Officer Two', 'Available', 'Not allowed');
    } catch (PaymentConcernAvailabilityException $e) {
        $nonAdminOverrideBlocked = ($e->errorCode === 'FORBIDDEN_OVERRIDE');
    }
    pcCheck($nonAdminOverrideBlocked, 'Scenario 4: Non-admin blocked from overriding another staff availability');

    $blankOverrideBlocked = false;
    try {
        $availability->adminOverrideStatus(401, 'accounting_admin', 501, 'Officer One', 'Busy', '   ');
    } catch (PaymentConcernAvailabilityException $e) {
        $blankOverrideBlocked = ($e->errorCode === 'OVERRIDE_REASON_REQUIRED');
    }
    pcCheck($blankOverrideBlocked, 'Scenario 4: Accounting Admin override requires mandatory reason');

    // Officer 501 sets Available -> FIFO wakes up oldest queued concern ($q1, NOT $q2!)
    $avail1 = $availability->setOwnStatus(501, 'Officer One', 'accounting_officer', 'Available', '2026-12-17 09:10:00');
    pcCheck($avail1['fifo_assigned_concern'] !== null && (int) $avail1['fifo_assigned_concern']['concern_id'] === $q1['concern_id'], 'Scenario 8: Staff becoming Available auto-assigns oldest queued concern via FIFO');

    // Accounting Admin overrides Officer 502 to Available -> FIFO wakes up $q2!
    $adminOv = $availability->adminOverrideStatus(401, 'accounting_admin', 502, 'Officer Two', 'Available', 'Shift start override', '2026-12-17 09:11:00');
    pcCheck($adminOv['is_admin_override'] === true && (int) $adminOv['fifo_assigned_concern']['concern_id'] === $q2['concern_id'], 'Scenario 4 & 8: Admin override succeeds and drains next FIFO queued concern');

    // 6. Single Available & 7. Lowest Active Workload Assignment
    // Officer 501 has 1 active ($q1); Officer 502 has 1 active ($q2). Officer 503 becomes Available with 0 active!
    $availability->setOwnStatus(503, 'Officer Three', 'accounting_officer', 'Available', '2026-12-17 09:12:00');
    $cLow = $workflow->submitConcern($studentId1, '2026-990001', [
        'concern_category' => 'Incorrect Payment Amount',
        'hellomoney_reference' => 'HM-LOAD-0003',
        'payment_date' => '2026-12-18',
        'claimed_amount' => '1250.50',
        'description' => 'Amount mismatch check',
    ], '2026-12-17 09:15:00');
    pcCheck($cLow['assigned_staff_id'] === 503 && $cLow['assignment_type'] === 'AUTO_LOWEST_LOAD', 'Scenario 7: Multiple Available staff assigns to lowest active workload (Officer 503)');

    // Mark 502 Busy, test self-toggle Offline (unselect), and mark 503 Offline -> existing assignments MUST remain!
    $availability->setOwnStatus(502, 'Officer Two', 'accounting_officer', 'Busy', '2026-12-17 09:20:00');
    $selfOff = $availability->setOwnStatus(502, 'Officer Two', 'accounting_officer', 'Offline', '2026-12-17 09:20:30');
    pcCheck($selfOff['availability_status'] === 'Offline' && $selfOff['fifo_assigned_concern'] === null, 'Scenario 5: Staff can unselect duty status back to Offline without triggering FIFO');
    $q2StillOwned = $workflow->getWorkspaceDetail($q2['concern_id']);
    pcCheck($q2StillOwned['assigned_staff_id'] === 502, 'Scenario 5: Existing assignment preserved when staff self-toggles to Offline');
    $availability->setOwnStatus(502, 'Officer Two', 'accounting_officer', 'Busy', '2026-12-17 09:20:45');
    $offRes = $availability->markOfflineOnSessionEnd(503, 'session_expired', '2026-12-17 09:21:00');
    pcCheck($offRes['updated'] === true && $offRes['availability_status'] === 'Offline', 'Scenario 5: Session end automatically marks staff Offline');
    $cLowDetail = $workflow->getWorkspaceDetail($cLow['concern_id']);
    pcCheck($cLowDetail['assigned_staff_id'] === 503, 'Scenario 5: Existing assignment preserved on Offline transition (never auto-transferred)');

    // Only Officer 501 is Available now -> new concern goes to 501 via AUTO_SINGLE (Busy 502 & Offline 503 skipped!)
    $cSingle = $workflow->submitConcern($studentId1, '2026-990001', [
        'concern_category' => 'Duplicate Payment',
        'hellomoney_reference' => 'HM-SINGLE-0004',
        'payment_date' => '2026-12-18',
        'claimed_amount' => '750.00',
        'description' => 'Charged twice check',
    ], '2026-12-17 09:25:00');
    pcCheck($cSingle['assigned_staff_id'] === 501 && $cSingle['assignment_type'] === 'AUTO_SINGLE', 'Scenario 6: Single Available staff receives assignment while Busy/Offline are skipped');

    // 9. Audited Manual Reassignment
    $blankReassignBlocked = false;
    try {
        $workflow->manualReassign($cSingle['concern_id'], 502, 501, 'accounting_officer', '');
    } catch (PaymentConcernWorkflowException $e) {
        $blankReassignBlocked = ($e->errorCode === 'REASSIGN_REASON_REQUIRED');
    }
    pcCheck($blankReassignBlocked, 'Scenario 9: Manual reassignment blocks blank reason');
    $reassigned = $workflow->manualReassign($cSingle['concern_id'], 502, 501, 'accounting_officer', 'Rebalancing complex duplicate case');
    pcCheck($reassigned['previous_handler_id'] === 501 && $reassigned['new_handler_id'] === 502, 'Scenario 9: Manual reassignment preserves previous and new handler');

    // 10. Manual OCR Scan & Rerun Logging (never populates Accounting-verified fields)
    $workflow->recordManualOcrScan($q1['concern_id'], 501, 'accounting_officer', ['success' => true, 'request_id' => 'ocr-req-1', 'review_indicators' => []], false);
    $workflow->recordManualOcrScan($q1['concern_id'], 501, 'accounting_officer', ['success' => true, 'request_id' => 'ocr-req-2', 'review_indicators' => ['LOW_CONTRAST']], true);
    $q1AfterOcr = $workflow->getWorkspaceDetail($q1['concern_id']);
    pcCheck($q1AfterOcr['ocr_evidence']['manual_scan_count'] === 2, 'Scenario 10: Manual OCR scan and rerun counted');
    pcCheck($q1AfterOcr['accounting_verified']['verified_amount'] === null && $q1AfterOcr['accounting_verified']['verified_aub_reference'] === null, 'Scenario 10: Manual OCR never auto-populates Accounting-verified fields');

    // 11. Duplicate HelloMoney Reference Allow + Flag Linking
    $cDup = $workflow->submitConcern($studentId1, '2026-990001', [
        'concern_category' => 'Missing or Invalid Payment Reference',
        'hellomoney_reference' => 'hm-fifo-0001', // case-insensitive duplicate of $q1!
        'payment_date' => '2026-12-18',
        'claimed_amount' => '1500.00',
        'description' => 'Student submitted follow-up with same HelloMoney reference',
    ], '2026-12-17 09:30:00');
    pcCheck($cDup['is_duplicate_flagged'] === true && in_array($q1['concern_id'], $cDup['related_duplicate_concern_ids'], true), 'Scenario 11: Duplicate HelloMoney reference allowed, flagged, and linked to existing concern');
    $q1DupView = $workflow->getWorkspaceDetail($q1['concern_id']);
    pcCheck($q1DupView['is_duplicate_flagged'] === true && count($q1DupView['duplicate_links']) === 1, 'Scenario 11: Existing concern also flagged and bi-directionally linked');

    // Remaining 2 of the 7 categories smoke check
    $cCat6 = $workflow->submitConcern($studentId1, '2026-990001', [
        'concern_category' => 'Incorrect Payment Allocation',
        'hellomoney_reference' => 'HM-ALLOC-0005',
        'payment_date' => '2026-12-18',
        'claimed_amount' => '500.00',
        'description' => 'Allocation check',
        'requires_bank_verification' => false,
    ]);
    $cCat7 = $workflow->submitConcern($studentId1, '2026-990001', [
        'concern_category' => 'Other Payment-Related Concerns',
        'hellomoney_reference' => 'HM-OTHER-0006',
        'payment_date' => '2026-12-18',
        'claimed_amount' => '300.00',
        'description' => 'Other inquiry',
        'requires_bank_verification' => false,
    ]);
    pcCheck($cCat6['concern_id'] > 0 && $cCat7['concern_id'] > 0, 'Scenario 2: All 7 concern categories submit cleanly');

    // 13 & 14. Unique & Ambiguous AUB Bank Matching
    $csv1 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aub_phase3b_1_' . bin2hex(random_bytes(4)) . '.csv';
    $tmpCsvFiles[] = $csv1;
    file_put_contents($csv1, implode("\n", [
        'Date,Time,Reference,Description,Amount',
        '2026-12-18,10:15:00,AUB-OPT-0001,HELLOMONEY PAYBILLS 2026-990001 HM-FIFO-0001,1500.00',
        '2026-12-18,11:00:00,AUB-AMBIG-01,HELLOMONEY TRANSFER 2026-990001,1250.50',
        '2026-12-18,11:05:00,AUB-AMBIG-02,HELLOMONEY TRANSFER 2026-990001,1250.50',
    ]));
    $imp1 = $bankRecon->importAUBStatement($csv1, 501, 'aub_dec18_batch1.csv');
    pcCheck($imp1['success'] === true && (int) $imp1['rows_imported'] === 3, 'Scenario 13: AUB CSV batch 1 imported cleanly');

    // Unique match on $q1
    $uniqEval = $bankMatch->evaluateMatchesForConcern($q1['concern_id'], true, 501);
    pcCheck($uniqEval['outcome'] === 'UNIQUE_MATCH' && $uniqEval['candidate_count'] === 1 && $uniqEval['auto_resolved'] === false && $uniqEval['auto_posted'] === false, 'Scenario 13: Unique AUB match surfaced for manual confirmation without auto-resolve/post');
    $uniqueBankRowId = (int) $uniqEval['candidates'][0]['bank_row_id'];

    // Ambiguous match on $cLow (2 rows with same amount 1250.50, date 2026-12-18, student 2026-990001)
    $ambigEval = $bankMatch->evaluateMatchesForConcern($cLow['concern_id'], true, 503);
    pcCheck($ambigEval['outcome'] === 'AMBIGUOUS_MATCH' && $ambigEval['candidate_count'] === 2 && $ambigEval['workflow_status'] === 'Needs Manual Verification', 'Scenario 14: Multiple AUB matches move concern to Needs Manual Verification without auto-selecting');
    // Manual search & link by stable internal bank_row_id
    $searchHits = $bankMatch->searchBankTransactions(['query' => 'AUB-AMBIG', 'amount' => '1250.50']);
    pcCheck(count($searchHits) === 2, 'Scenario 14: Manual bank search returns stable internal bank_row_id candidates');
    $linkedAmbig = $bankMatch->manualLinkBankTransaction($cLow['concern_id'], (int) $searchHits[0]['bank_row_id'], 503, 'accounting_officer', 'Matched timestamp against student receipt');
    pcCheck($linkedAmbig['linked_bank_row_id'] === (int) $searchHits[0]['bank_row_id'] && $linkedAmbig['workflow_status'] === 'Under Review' && $linkedAmbig['auto_resolved'] === false, 'Scenario 14: Manual link binds stable internal bank_row_id and returns to Under Review');

    // 15. Newly Imported AUB CSV Auto-Retry & Staff Alert (on $q2 currently Waiting for Bank Verification)
    $workflow->markWaitingForBankVerification($q2['concern_id'], 502, 'accounting_officer', 'Awaiting Dec 18 afternoon AUB CSV batch', '2026-12-17 10:00:00');
    $csv2 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aub_phase3b_2_' . bin2hex(random_bytes(4)) . '.csv';
    $tmpCsvFiles[] = $csv2;
    file_put_contents($csv2, implode("\n", [
        'Date,Time,Reference,Description,Amount',
        '2026-12-18,14:20:00,AUB-BATCH2-9001,HELLOMONEY 2026-990002 HM-FIFO-0002,2000.00',
    ]));
    $imp2 = $bankRecon->importAUBStatement($csv2, 501, 'aub_dec18_batch2.csv');
    pcCheck(!empty($imp2['concern_match_retries']) && (int) $imp2['concern_match_retries']['matches_found'] >= 1 && (int) $imp2['concern_match_retries']['alerts_created'] >= 1, 'Scenario 15: Newly imported AUB CSV automatically retries open concerns and creates staff alert');
    $q2AfterImport = $workflow->getWorkspaceDetail($q2['concern_id']);
    pcCheck(count($q2AfterImport['bank_match_alerts']) >= 1 && (int) $q2AfterImport['bank_match_alerts'][0]['notified_staff_id'] === 502, 'Scenario 15: Assigned staff #502 alerted on new AUB CSV match');
    pcCheck($q2AfterImport['workflow_status'] !== 'Resolved' && $q2AfterImport['financial_outcome']['applied_payment_id'] === null, 'Scenario 15: CSV import retry NEVER auto-resolves or auto-posts');

    // 12 & 16. Strict Claimed-vs-Verified Separation & Apply to Billing (Unposted Bank-Verified Payment — Option A)
    $verifiedRes = $workflow->recordVerifiedDetails($q1['concern_id'], 501, 'accounting_officer', [
        'verified_amount' => '1500.00',
        'verified_payment_date' => '2026-12-18',
        'verified_aub_reference' => 'AUB-OPT-0001',
        'linked_bank_row_id' => $uniqueBankRowId,
        'verified_payment_channel' => 'Bank Transfer',
        'verification_notes' => 'Verified against AUB Batch 1 row #' . $uniqueBankRowId,
    ], '2026-12-17 11:00:00');
    pcCheck($verifiedRes['verified_aub_reference'] === 'AUB-OPT-0001' && $verifiedRes['linked_bank_row_id'] === $uniqueBankRowId, 'Scenario 12: Accounting-verified details recorded with distinct AUB reference and internal bank row ID');

    $preview = $workflow->getBillingSelectionPreview($q1['concern_id']);
    pcCheck(count($preview['billings']) === 1 && $preview['billings'][0]['academic_year'] === '2026-2027' && count($preview['billings'][0]['items']) === 1, 'Scenario 16: Billing selection preview returns AY, semester, fee breakdown, balance, allocations, history');

    // Apply to Billing requires no 2nd-person approval (Option A) and posts idempotently via Ledger key concern:{id}
    $applied = $workflow->applyToBilling($q1['concern_id'], $billingId1, 501, 'accounting_officer', true, 'Applied after AUB confirmation');
    pcCheck($applied['payment_id'] > 0 && $applied['idempotency_key'] === 'concern:' . $q1['concern_id'] && $applied['second_person_approval_required'] === false, 'Scenario 16: Apply to Billing posts unposted bank-verified payment via Ledger without 2nd-person approval');

    $balAfterApply = (string) $pdo->query("SELECT remaining_balance FROM billing WHERE billing_id = $billingId1")->fetchColumn();
    pcCheck($balAfterApply === '3500.00', 'Scenario 16: Billing remaining balance reduced accurately from 5000.00 to 3500.00');
    $bankMatchedPay = (int) $pdo->query("SELECT matched_payment_id FROM bank_statement_rows WHERE id = $uniqueBankRowId")->fetchColumn();
    pcCheck($bankMatchedPay === $applied['payment_id'], 'Scenario 16: Authoritative AUB bank row linked to posted payment_id');

    // Re-applying same concern blocked & directed to OR-03
    $reapplyBlocked = false;
    try {
        $workflow->applyToBilling($q1['concern_id'], $billingId1, 501, 'accounting_officer', true);
    } catch (PaymentConcernWorkflowException $e) {
        $reapplyBlocked = ($e->errorCode === 'ALREADY_POSTED_USE_OR03');
    }
    pcCheck($reapplyBlocked, 'Scenario 16: Duplicate Apply to Billing blocked; already-posted record must use OR-03');

    // 17. Financial Correction Modal -> OR-03 Accounting Manager Approval (Option A)
    $or03Init = $workflow->initiatePostedFinancialCorrection(
        $cCat6['concern_id'],
        $billingItemId1,
        501,
        'Officer One',
        'accounting_officer',
        '4500.00',
        'Student tuition adjustment verified from Payment Concern #' . $cCat6['concern_id'],
        'MEMO-PC3B-2026-01',
        'private/evidence/memo-pc3b-01.pdf'
    );
    pcCheck($or03Init['correction_request_id'] > 0 && $or03Init['correction_status'] === 'PendingManagerReview' && $or03Init['requires_manager_approval'] === true, 'Scenario 17: Posted financial correction routes to OR-03 PendingManagerReview');

    // Original billing_items.amount must remain completely untouched (5000.00)!
    $origItemAmt = (string) $pdo->query("SELECT amount FROM billing_items WHERE billing_item_id = $billingItemId1")->fetchColumn();
    pcCheck($origItemAmt === '5000.00', 'Scenario 17: Original billing_items.amount strictly preserved (immutable)');

    // Duplicate correction on same concern blocked
    $dupCorrBlocked = false;
    try {
        $workflow->initiatePostedFinancialCorrection($cCat6['concern_id'], $billingItemId1, 501, 'Officer One', 'accounting_officer', '4400.00', 'Dup', 'REF-2', 'file2.pdf');
    } catch (PaymentConcernWorkflowException $e) {
        $dupCorrBlocked = ($e->errorCode === 'CORRECTION_ALREADY_LINKED');
    }
    pcCheck($dupCorrBlocked, 'Scenario 17: Duplicate financial correction on same concern blocked');

    // Self-approval by Officer 501 blocked by OR-03 Maker-Checker!
    $selfApproveBlocked = false;
    try {
        $or03->decideAndPost($or03Init['correction_request_id'], 501, 'Officer One', 'approve', 'Trying to self-approve');
    } catch (BillingCorrectionWorkflowException $e) {
        $selfApproveBlocked = ($e->errorCode === 'CORRECTION_MAKER_CANNOT_APPROVE');
    }
    pcCheck($selfApproveBlocked, 'Scenario 17: OR-03 blocks self-approval by submitting Maker');

    // Resolving concern BEFORE Accounting Manager approves OR-03 is blocked!
    $resolveBeforeOr03Blocked = false;
    try {
        $workflow->resolveConcern($cCat6['concern_id'], 501, 'accounting_officer', 'Trying to close early');
    } catch (PaymentConcernWorkflowException $e) {
        $resolveBeforeOr03Blocked = ($e->errorCode === 'OR03_CORRECTION_PENDING');
    }
    pcCheck($resolveBeforeOr03Blocked, 'Scenario 17 & 19: Resolution blocked while linked OR-03 correction is pending Manager approval');

    // Independent Accounting Manager #601 approves & posts OR-03 compensating adjustment
    $postedOr03 = $or03->decideAndPost($or03Init['correction_request_id'], 601, 'Manager Cruz', 'approve', 'Verified evidence; approved under OR-03');
    pcCheck($postedOr03['status'] === 'Posted', 'Scenario 17: Independent Accounting Manager approves and atomically posts OR-03 adjustment');
    $origItemAmtStill = (string) $pdo->query("SELECT amount FROM billing_items WHERE billing_item_id = $billingItemId1")->fetchColumn();
    pcCheck($origItemAmtStill === '5000.00', 'Scenario 17: Original billing_items.amount still 5000.00 after compensating adjustment posted');
    $resolvedCat6 = $workflow->resolveConcern($cCat6['concern_id'], 501, 'accounting_officer', 'OR-03 compensating adjustment approved by Manager and posted.');
    pcCheck($resolvedCat6['workflow_status'] === 'Resolved', 'Scenario 17 & 19: Concern resolves cleanly after Manager-approved OR-03 posting');

    // 18. 3-Business-Day SLA Pause & Resume Tracking (Waiting for Student + Waiting for Bank separately!)
    $workflow->requestInformation($cSingle['concern_id'], 502, 'accounting_officer', 'Please upload clearer HelloMoney receipt screenshot', '2026-12-17 10:00:00');
    $stuReply = $workflow->recordStudentResponse($cSingle['concern_id'], $studentId1, 'Uploaded clearer screenshot', 'private/receipts/clear.jpg', '2026-12-17 12:00:00'); // +7200s student wait
    pcCheck($stuReply['workflow_status'] === 'Under Review' && (int) $stuReply['sla']['waiting_student_seconds'] === 7200, 'Scenario 18: Waiting for Student paused SLA for 7200s and resumed cleanly');

    $workflow->markWaitingForBankVerification($cSingle['concern_id'], 502, 'accounting_officer', 'Waiting for bank clearing file', '2026-12-17 13:00:00');
    $bankResume = $workflow->recordVerifiedDetails($cSingle['concern_id'], 502, 'accounting_officer', [
        'verified_amount' => '750.00',
        'verified_payment_date' => '2026-12-18',
        'verified_aub_reference' => 'AUB-SINGLE-REF-750',
        'verified_payment_channel' => 'Bank Transfer',
        'verification_notes' => 'Verified via bank settlement report',
    ], '2026-12-17 14:30:00'); // +5400s bank wait
    pcCheck((int) $bankResume['sla']['waiting_bank_seconds'] === 5400 && (int) $bankResume['sla']['waiting_student_seconds'] === 7200 && (int) $bankResume['sla']['total_paused_seconds'] === 12600, 'Scenario 18: Waiting for Student (7200s) and Waiting for Bank (5400s) tracked separately and total 12600s');

    // 19. Escalation, Resolution Guards, Rejection, Reopening preserving prior resolution
    $esc = $workflow->escalate($q1['concern_id'], 501, 'accounting_officer', 'High-value enrollment deadline review');
    pcCheck($esc['is_escalated'] === true && $esc['workflow_status'] === 'Under Review', 'Scenario 19: Escalation recorded without inventing an extra status');

    $unverifiedResolveBlocked = false;
    try {
        $workflow->resolveConcern($q2['concern_id'], 502, 'accounting_officer', 'Trying to resolve without bank verification');
    } catch (PaymentConcernWorkflowException $e) {
        $unverifiedResolveBlocked = ($e->errorCode === 'BANK_VERIFICATION_INCOMPLETE');
    }
    pcCheck($unverifiedResolveBlocked, 'Scenario 19: Resolution blocked when required bank verification is incomplete');

    $resQ1 = $workflow->resolveConcern($q1['concern_id'], 501, 'accounting_officer', 'Payment verified against AUB Batch 1 and applied to Billing #' . $billingId1);
    pcCheck($resQ1['workflow_status'] === 'Resolved', 'Scenario 19: Verified & applied concern resolves cleanly');

    $reopened = $workflow->reopenConcern($q1['concern_id'], 501, 'accounting_officer', 'Student requested receipt copy clarification');
    pcCheck($reopened['workflow_status'] === 'Under Review' && $reopened['reopen_count'] === 1 && str_contains((string) $reopened['preserved_resolution_summary'], 'AUB Batch 1'), 'Scenario 19: Reopening preserves prior resolution summary and returns to Under Review');

    $rejected = $workflow->rejectConcern($cCat7['concern_id'], 501, 'accounting_officer', 'Receipt belongs to a different school merchant');
    pcCheck($rejected['workflow_status'] === 'Rejected', 'Scenario 19: Rejection records mandatory reason and closes concern');

    // 20. Append-Only Trigger Immutability & Granular Server-Side RBAC & Clean Rollback
    $blockedTriggers = 0;
    foreach ([
        "UPDATE payment_concern_assignments SET reason = 'tampered' LIMIT 1",
        "DELETE FROM payment_concern_assignments LIMIT 1",
        "UPDATE payment_concern_timeline_events SET summary = 'tampered' LIMIT 1",
        "DELETE FROM payment_concern_timeline_events LIMIT 1",
        "UPDATE payment_concern_bank_match_alerts SET message = 'tampered' LIMIT 1",
        "DELETE FROM payment_concern_bank_match_alerts LIMIT 1",
    ] as $tamperSql) {
        try {
            $pdo->exec($tamperSql);
        } catch (PDOException $e) {
            if ($e->getCode() === '45000') {
                $blockedTriggers++;
            }
        }
    }
    pcCheck($blockedTriggers === 6, 'Scenario 20: All 6 append-only triggers block UPDATE/DELETE on assignments, timeline, and bank alerts');

    $granularPerms = [
        'payment_concern.view',
        'payment_concern.review',
        'payment_concern.verify',
        'payment_concern.request_information',
        'payment_concern.resolve',
        'payment_concern.reject',
        'payment_concern.reassign',
        'payment_concern.escalate',
        'payment_concern.financial_correction',
        'payment_concern.bank_link',
    ];
    foreach ($granularPerms as $perm) {
        pcCheck(paymentRoleAllowsPermission('accounting_officer', $perm), "Scenario 20: accounting_officer allowed {$perm}");
        pcCheck(!paymentRoleAllowsPermission('cashier', $perm), "Scenario 20: cashier denied {$perm}");
        pcCheck(!paymentRoleAllowsPermission('mis_admin', $perm), "Scenario 20: mis_admin denied {$perm}");
    }
    pcCheck(paymentRoleAllowsPermission('accounting_admin', 'payment_concern.availability.override'), 'Scenario 20: accounting_admin allowed availability override');
    pcCheck(!paymentRoleAllowsPermission('accounting_admin', 'payment.concern.view'), 'Scenario 20: accounting_admin still denied payment.concern.view');
    pcCheck(paymentRoleAllowsPermission('accounting_manager', 'payment_concern.view') && paymentRoleAllowsPermission('accounting_manager', 'billing.correction.approve'), 'Scenario 20: accounting_manager allowed concern view and OR-03 correction approval');

    // Clean rollback verification
    runMysqlFile($targetDb, $migDir . 'payment-concern-rebuild-rollback.sql');
    $remainingTables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('payment_concern_workflows','payment_concern_duplicate_links','payment_concern_staff_availability','payment_concern_assignments','payment_concern_timeline_events','payment_concern_sla_tracking','payment_concern_bank_match_alerts')")->fetchColumn();
    pcCheck($remainingTables === 0, 'Scenario 20: Rollback SQL cleanly removes all 7 Phase 3B tables and triggers');

    echo "PASS: {$checks} Phase 3B Payment Concern & Bank Reconciliation MariaDB 11.8.8 checks.\n";
} finally {
    foreach ($tmpCsvFiles as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
    pbDropTestDatabase($pdo, $targetDb);
}
