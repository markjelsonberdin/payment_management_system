<?php
declare(strict_types=1);

/**
 * Phase 15B (Batch B) Live MariaDB 11.8.8 Regression Suite — Financial Domain Integrity:
 *  - H-3: Archived Fee Group Firewall in FeeScheduleVersionService (`updateDraft` throws `GROUP_IS_ARCHIVED`,
 *         `activationReadiness` returns `GROUP_IS_ACTIVE: false`, `activate` throws `ACTIVATION_BLOCKED`,
 *         `archiveDraft` remains permitted, historical `Active` version & `billing_items` stay intact) + UI label.
 *  - H-4 (Option B1): Separate `billing_basis` (`FIXED`/`PER_UNIT`) from `excluded_from_enrollment_priority`:
 *         - Idempotent additive SQL migration (`stage_e_fee_setup_hardening_additive.sql`) & deterministic Tuition backfill
 *         - `FeeCatalogService` & `FeeCatalogApiController` CRUD, validation (`INVALID_BILLING_BASIS`), audit outbox
 *         - `FeeScheduleVersionService` & `FeeSchedulePublishedReader` 4-arm UNION ALL parity (`V`, `L`, `GS`, `LS`)
 *         - `PublishedScheduleBillingWriter` preview & commit: `FIXED + excluded=0` billed (`snapshot=0`),
 *           `FIXED + excluded=1` billed (`snapshot=1`), `PER_UNIT + excluded=1` skipped (`UNITS_UNAVAILABLE`)
 *         - UI Billing basis controls & `Per unit` tag in `fee-setup-catalogue.js`
 *  - H-1: Read-only (`fee.view`) JS null-guards in `fee-setup-catalogue.js` & `fee-setup-common.js` + cache-busters.
 *
 * Uses disposable MariaDB 11.8.8 databases (`p15b_fresh_pay_test`, `p15b_mig_pay_test`), always dropped in `finally`.
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeCatalogApiController.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeScheduleApiController.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeSchedulePublishedReader.php';
require_once ROOT_PATH . '/modules/payment/includes/ledger/InProcessPaymentLedger.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

putenv('APP_ENV=test');
putenv('PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED=true');

final class P15bNoCloseBlockers implements TermCloseBlockerReader
{
    public function closeBlockers(array $term): array
    {
        return [];
    }
}

$root = dirname(__DIR__);
$srv = academicTestServer();
$pass = 0;
$fail = 0;

function p15bAssert(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

$runSqlFile = static function (string $dbName, string $sqlPath) use ($srv): void {
    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $cmd = sprintf(
        '"%s" --host=%s --port=%d --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($srv['host']),
        $srv['port'],
        escapeshellarg($srv['user']),
        $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
        escapeshellarg($dbName),
        $sqlPath
    );
    exec($cmd, $out, $code);
    if ($code !== 0) {
        throw new RuntimeException('SQL import failed (' . basename($sqlPath) . '): ' . implode("\n", array_slice($out, 0, 12)));
    }
};

$connectDb = static function (string $dbName) use ($srv): PDO {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $dbName),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($pdo);
    return $pdo;
};

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$freshDb = 'p15b_fresh_pay_test';
$migDb = 'p15b_mig_pay_test';

$actor = [
    'user_id' => 991520,
    'user_name' => 'P15B Accounting Admin',
    'role_key' => 'accounting_admin',
    'permissions' => ['fee.manage', 'fee.activate', 'academic_term.manage'],
    'ip_address' => '127.0.0.1',
    'user_agent' => 'P15B-Suite',
];

$apiCtx = static fn(array $perms = ['fee.view', 'fee.manage', 'fee.activate']): array => [
    'authenticated' => true,
    'csrf_valid' => true,
    'correlation_id' => CatalogCorrelationId::generate(),
    'permissions' => $perms,
    'actor' => $actor,
];

try {
    // ========================================================================
    // PART 1 (H-4 Migration Backfill & Idempotency on Pre-Migration Schema)
    // ========================================================================
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$migDb}`");
    $rootPdo->exec("CREATE DATABASE `{$migDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $runSqlFile($migDb, $root . '/modules/payment/database/staging_payment_schema.sql');
    $migPdo = $connectDb($migDb);

    // Simulate pre-migration table state (without billing_basis column)
    $migPdo->exec('ALTER TABLE `fee_catalog_groups` DROP COLUMN IF EXISTS `billing_basis`');
    $migPdo->exec("
        INSERT INTO `fee_catalog_groups`
            (`category_code`, `group_code`, `group_name`, `excluded_from_enrollment_priority`, `status`, `created_by`)
        VALUES
            ('ACADEMIC',     'GRP-MIG-TUIT', 'Tuition Fees',    1, 'Active', 991520),
            ('NON_ACADEMIC', 'GRP-MIG-RFID', 'RFID Card Fee',   1, 'Active', 991520),
            ('NON_ACADEMIC', 'GRP-MIG-LAB',  'Laboratory Fees', 0, 'Active', 991520)
    ");

    $stageESql = $root . '/database/migrations/phase14/stage_e_fee_setup_hardening_additive.sql';
    $runSqlFile($migDb, $stageESql);
    $runSqlFile($migDb, $stageESql); // Second run proves 100% idempotency

    $colExists = (int) $migPdo->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'fee_catalog_groups' AND column_name = 'billing_basis'"
    )->fetchColumn();
    p15bAssert($colExists === 1, 'H-4 Migration: stage_e_fee_setup_hardening_additive.sql adds billing_basis idempotently (2 runs)');

    if ($colExists === 1) {
        $basisMap = $migPdo->query(
            'SELECT group_name, billing_basis FROM fee_catalog_groups ORDER BY fee_catalog_group_id'
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        p15bAssert(
            ($basisMap['Tuition Fees'] ?? null) === 'PER_UNIT'
            && ($basisMap['RFID Card Fee'] ?? null) === 'FIXED'
            && ($basisMap['Laboratory Fees'] ?? null) === 'FIXED',
            'H-4 Migration: deterministic backfill sets Tuition Fees=PER_UNIT, RFID Card Fee=FIXED, Laboratory Fees=FIXED'
        );
    }

    $lockCount = (int) $migPdo->query('SELECT COUNT(*) FROM academic_calendar_lock WHERE lock_id = 1')->fetchColumn();
    p15bAssert($lockCount === 1, 'H-4 Migration: preserves academic_calendar_lock (lock_id = 1) seed');

    // ========================================================================
    // PART 2: Fresh DB Provisioning for Live H-3 & H-4 Service/Billing Tests
    // ========================================================================
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$freshDb}`");
    $rootPdo->exec("CREATE DATABASE `{$freshDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $runSqlFile($freshDb, $root . '/modules/payment/database/staging_payment_schema.sql');
    $pdo = $connectDb($freshDb);

    $freshColExists = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'fee_catalog_groups' AND column_name = 'billing_basis'"
    )->fetchColumn();
    p15bAssert($freshColExists === 1, 'H-4 Schema: staging_payment_schema.sql includes fee_catalog_groups.billing_basis');

    $outbox = new PaymentAuditOutboxService($pdo, null);
    $mutation = new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox);
    $catalogue = new FeeCatalogService($pdo, $mutation, $outbox);
    $catalogApi = new FeeCatalogApiController($catalogue);
    $schedule = new FeeScheduleVersionService($pdo, $mutation, $outbox, new AdminProgramListScopeProvider($pdo));
    $scheduleApi = new FeeScheduleApiController($schedule);
    $terms = new AcademicTermService($pdo, $mutation, $outbox, new BillingTermActivityReader($pdo), new P15bNoCloseBlockers(), $schedule);
    $reader = new FeeSchedulePublishedReader($pdo);
    $resolver = new PublishedBillingTermResolver($terms, $reader);
    $writer = new PublishedScheduleBillingWriter($pdo, $resolver);

    // Setup AY + Open Term + Programs
    $catalogue->addProgramCode(CatalogCorrelationId::generate(), ['program_code' => 'BSIT', 'program_name' => 'BS Information Technology', 'reason' => 'P15B fixture'], $actor);
    $catalogue->addProgramCode(CatalogCorrelationId::generate(), ['program_code' => 'BSCS', 'program_name' => 'BS Computer Science', 'reason' => 'P15B fixture'], $actor);

    $ayId = (int) $terms->createYear(CatalogCorrelationId::generate(), [
        'ay_code' => '2026-2027',
        'start_date' => '2026-06-01',
        'end_date' => '2027-05-31',
    ], $actor)['result']['academic_year_id'];
    $termRow = $terms->createTerm(CatalogCorrelationId::generate(), [
        'academic_year_id' => $ayId,
        'semester_type' => '1st',
        'term_name' => '1st Semester 2026-2027',
        'start_date' => '2026-08-01',
        'end_date' => '2026-12-20',
    ], $actor)['result'];
    $termId = (int) $termRow['academic_term_id'];
    $terms->openTerm($termId, CatalogCorrelationId::generate(), ['row_version' => (int) $termRow['row_version'], 'confirm' => true], $actor);

    // ------------------------------------------------------------------------
    // PART 2A (H-3): Archived Fee Group Firewall
    // ------------------------------------------------------------------------
    $h3Group = $catalogue->createGroup(CatalogCorrelationId::generate(), [
        'category_code' => 'NON_ACADEMIC',
        'group_name' => 'H3 Archived Firewall Group',
        'excluded_from_enrollment_priority' => false,
        'reason' => 'H-3 fixture',
    ], $actor)['result'];
    $h3GroupId = (int) $h3Group['fee_catalog_group_id'];
    $h3FeeId = (int) $catalogue->createBreakdown(CatalogCorrelationId::generate(), [
        'fee_catalog_group_id' => $h3GroupId,
        'fee_name' => 'H3 Lab Fee',
        'reason' => 'H-3 fixture',
    ], $actor)['result']['fee_id'];

    $h3Draft1 = $schedule->createDraft(CatalogCorrelationId::generate(), [
        'academic_term_id' => $termId,
        'fee_catalog_group_id' => $h3GroupId,
        'reason' => 'H-3 v1 draft',
        'all_programs' => true,
        'programs' => [],
        'all_year_levels' => true,
        'year_levels' => [],
        'lines' => [['fee_id' => $h3FeeId, 'amount' => '350.00', 'behavior' => 'Standard', 'programs' => null, 'year_levels' => null]],
    ], $actor)['result'];
    $h3Active1 = $schedule->activate((int) $h3Draft1['fee_group_version_id'], CatalogCorrelationId::generate(), [
        'row_version' => (int) $h3Draft1['row_version'],
        'confirm' => true,
    ], $actor)['result'];

    // Bill a student against v1 before archiving the group to verify billing_items remain intact
    $pdo->prepare("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (991521, 'P15B-H3-001', 'H3 Student', 'BSIT', '1', 'Enrolled')")->execute();
    $h3StudentId = (int) $pdo->lastInsertId();
    $h3Ctx = [
        'student_id' => $h3StudentId,
        'student_number' => 'P15B-H3-001',
        'full_name' => 'H3 Student',
        'academic_year' => '2026-2027',
        'semester' => '1st',
        'program_code' => 'BSIT',
        'year_level' => '1',
        'financially_eligible' => true,
        'eligibility_source' => 'synthetic',
        'metadata' => ['program_code_canonical' => true],
    ];
    $h3BillRes = $writer->generate($termId, $h3Ctx, 991520);
    $h3BillId = (int) $h3BillRes['billing_id'];
    $h3ItemsBefore = $pdo->query("SELECT * FROM billing_items WHERE billing_id = {$h3BillId} ORDER BY billing_item_id")->fetchAll();

    // Create v2 draft, then archive the parent group
    $h3Draft2 = $schedule->duplicateAsDraft((int) $h3Active1['fee_group_version_id'], CatalogCorrelationId::generate(), [
        'reason' => 'H-3 v2 draft before archive',
    ], $actor)['result'];
    $h3Draft2Id = (int) $h3Draft2['fee_group_version_id'];
    $catalogue->archiveGroup($h3GroupId, CatalogCorrelationId::generate(), [
        'reason' => 'Retiring H3 group',
        'confirm' => true,
    ], $actor);

    // 1. updateDraft(v2) MUST fail with GROUP_IS_ARCHIVED (422)
    $updResp = $scheduleApi->handle('POST', [], [
        'action' => 'update_draft',
        'fee_group_version_id' => $h3Draft2Id,
        'data' => [
            'row_version' => (int) $h3Draft2['row_version'],
            'reason' => 'Attempt edit after group archive',
            'all_programs' => true,
            'programs' => [],
            'all_year_levels' => true,
            'year_levels' => [],
            'lines' => [['fee_id' => $h3FeeId, 'amount' => '400.00', 'behavior' => 'Standard', 'programs' => null, 'year_levels' => null]],
        ],
    ], $apiCtx());
    p15bAssert(
        $updResp['status'] === 422 && ($updResp['body']['error'] ?? '') === 'GROUP_IS_ARCHIVED',
        'H-3: updateDraft() on archived group draft is refused with 422 GROUP_IS_ARCHIVED'
    );

    // 2. activationReadiness(v2) MUST fail GROUP_IS_ACTIVE
    $readyResp = $scheduleApi->handle('GET', [
        'action' => 'activation_readiness',
        'fee_group_version_id' => $h3Draft2Id,
    ], [], $apiCtx());
    $groupCheck = null;
    foreach ($readyResp['body']['data']['checks'] ?? [] as $chk) {
        if (($chk['check'] ?? '') === 'GROUP_IS_ACTIVE') {
            $groupCheck = $chk;
        }
    }
    p15bAssert(
        $readyResp['status'] === 200
        && ($readyResp['body']['data']['ready'] ?? true) === false
        && is_array($groupCheck)
        && $groupCheck['passed'] === false
        && ($groupCheck['details']['group_status'] ?? '') === 'Archived',
        'H-3: activationReadiness() returns ready=false with GROUP_IS_ACTIVE failed (Archived)'
    );

    // 3. activate(v2) MUST fail with 422 ACTIVATION_BLOCKED
    $actResp = $scheduleApi->handle('POST', [], [
        'action' => 'activate',
        'fee_group_version_id' => $h3Draft2Id,
        'data' => ['row_version' => (int) $h3Draft2['row_version'], 'confirm' => true],
    ], $apiCtx());
    p15bAssert(
        $actResp['status'] === 422 && ($actResp['body']['error'] ?? '') === 'ACTIVATION_BLOCKED',
        'H-3: activate() on archived group draft is refused with 422 ACTIVATION_BLOCKED'
    );

    // 4. archiveDraft(v2) MUST remain allowed so admins can retire orphaned drafts
    $archDraftResp = $scheduleApi->handle('POST', [], [
        'action' => 'archive_draft',
        'fee_group_version_id' => $h3Draft2Id,
        'data' => ['row_version' => (int) $h3Draft2['row_version'], 'reason' => 'Clean up orphaned draft', 'confirm' => true],
    ], $apiCtx());
    p15bAssert(
        $archDraftResp['status'] === 200 && ($archDraftResp['body']['data']['status'] ?? '') === 'Archived',
        'H-3: archiveDraft() remains allowed on archived group draft for cleanup'
    );

    // 5. Historical v1 stays Active, readable via FeeSchedulePublishedReader, and billing_items byte-identical
    $v1Status = $pdo->query('SELECT status FROM fee_group_versions WHERE fee_group_version_id = ' . (int) $h3Active1['fee_group_version_id'])->fetchColumn();
    $pubAfterArchive = $reader->publishedSchedule($termId);
    $h3ItemsAfter = $pdo->query("SELECT * FROM billing_items WHERE billing_id = {$h3BillId} ORDER BY billing_item_id")->fetchAll();
    p15bAssert(
        $v1Status === 'Active'
        && count($pubAfterArchive['groups']) === 1
        && $pubAfterArchive['groups'][0]['fee_group_version_id'] === (int) $h3Active1['fee_group_version_id']
        && $h3ItemsAfter === $h3ItemsBefore,
        'H-3: Historical Active v1, PublishedFeeScheduleReader, and existing billing_items remain 100% intact'
    );

    // ------------------------------------------------------------------------
    // PART 2B (H-4): FeeCatalogService CRUD, Published Reader 4-arm UNION ALL,
    //                and PublishedScheduleBillingWriter Separation
    // ------------------------------------------------------------------------
    // Invalid billing_basis rejected
    $badBasisResp = $catalogApi->handle('POST', [], [
        'action' => 'create_group',
        'data' => [
            'category_code' => 'ACADEMIC',
            'group_name' => 'Invalid Basis Group',
            'excluded_from_enrollment_priority' => false,
            'billing_basis' => 'HOURLY',
            'reason' => 'Negative validation check',
        ],
    ], $apiCtx());
    p15bAssert(
        $badBasisResp['status'] === 422
        && ($badBasisResp['body']['error'] ?? '') === 'INVALID_BILLING_BASIS'
        && trim((string) ($badBasisResp['body']['message'] ?? '')) !== '',
        'H-4 API: invalid billing_basis returns 422 INVALID_BILLING_BASIS with plain-English message'
    );

    // Create 3 canonical groups via API:
    // 1. Laboratory Fees (omitted billing_basis -> defaults to FIXED; excluded = false)
    $labResp = $catalogApi->handle('POST', [], [
        'action' => 'create_group',
        'data' => [
            'category_code' => 'NON_ACADEMIC',
            'group_name' => 'Laboratory Fees',
            'excluded_from_enrollment_priority' => false,
            'reason' => 'H-4 fixed included group',
        ],
    ], $apiCtx());
    $labGroup = $labResp['body']['data'] ?? [];
    p15bAssert(
        $labResp['status'] === 200 && ($labGroup['billing_basis'] ?? '') === 'FIXED',
        'H-4 API: omitted billing_basis defaults to FIXED (backward-compatible)'
    );

    // 2. RFID Card Fee (explicit FIXED; excluded = true)
    $rfidResp = $catalogApi->handle('POST', [], [
        'action' => 'create_group',
        'data' => [
            'category_code' => 'NON_ACADEMIC',
            'group_name' => 'RFID Card Fee',
            'excluded_from_enrollment_priority' => true,
            'billing_basis' => 'FIXED',
            'reason' => 'H-4 fixed excluded group',
        ],
    ], $apiCtx());
    $rfidGroup = $rfidResp['body']['data'] ?? [];
    p15bAssert(
        $rfidResp['status'] === 200
        && ($rfidGroup['billing_basis'] ?? '') === 'FIXED'
        && ($rfidGroup['excluded_from_enrollment_priority'] ?? false) === true,
        'H-4 API: creates FIXED group with excluded_from_enrollment_priority=true'
    );

    // 3. Tuition Fees (explicit PER_UNIT; excluded = true)
    $tuitionResp = $catalogApi->handle('POST', [], [
        'action' => 'create_group',
        'data' => [
            'category_code' => 'ACADEMIC',
            'group_name' => 'Tuition Fees',
            'excluded_from_enrollment_priority' => true,
            'billing_basis' => 'PER_UNIT',
            'reason' => 'H-4 per-unit tuition group',
        ],
    ], $apiCtx());
    $tuitionGroup = $tuitionResp['body']['data'] ?? [];
    p15bAssert(
        $tuitionResp['status'] === 200 && ($tuitionGroup['billing_basis'] ?? '') === 'PER_UNIT',
        'H-4 API: creates PER_UNIT group'
    );

    // Update billing_basis via updateGroup() + verify audit outbox before/after
    $toggleCid = CatalogCorrelationId::generate();
    $updBasis1 = $catalogApi->handle('POST', [], [
        'action' => 'update_group',
        'fee_catalog_group_id' => (int) $rfidGroup['fee_catalog_group_id'],
        'data' => ['billing_basis' => 'PER_UNIT', 'reason' => 'Test toggle to PER_UNIT'],
    ], ['correlation_id' => $toggleCid] + $apiCtx());
    $updBasis2 = $catalogApi->handle('POST', [], [
        'action' => 'update_group',
        'fee_catalog_group_id' => (int) $rfidGroup['fee_catalog_group_id'],
        'data' => ['billing_basis' => 'FIXED', 'reason' => 'Restore RFID to FIXED'],
    ], $apiCtx());
    $auditRow = $pdo->prepare('SELECT before_state, after_state FROM payment_audit_outbox WHERE correlation_id = ?');
    $auditRow->execute([$toggleCid]);
    $auditData = $auditRow->fetch(PDO::FETCH_ASSOC) ?: [];
    $beforeJson = json_decode((string) ($auditData['before_state'] ?? '{}'), true);
    $afterJson = json_decode((string) ($auditData['after_state'] ?? '{}'), true);
    p15bAssert(
        $updBasis1['status'] === 200
        && ($updBasis1['body']['data']['billing_basis'] ?? '') === 'PER_UNIT'
        && $updBasis2['status'] === 200
        && ($updBasis2['body']['data']['billing_basis'] ?? '') === 'FIXED'
        && ($beforeJson['billing_basis'] ?? '') === 'FIXED'
        && ($afterJson['billing_basis'] ?? '') === 'PER_UNIT',
        'H-4 API: updateGroup() persists billing_basis changes and records before/after audit state'
    );

    // Set priorities: Laboratory = 1, RFID = 2, Tuition = 3
    $catalogue->setGroupPriorities(CatalogCorrelationId::generate(), [
        'priorities' => [
            ['fee_catalog_group_id' => (int) $labGroup['fee_catalog_group_id'], 'allocation_priority' => 1],
            ['fee_catalog_group_id' => (int) $rfidGroup['fee_catalog_group_id'], 'allocation_priority' => 2],
            ['fee_catalog_group_id' => (int) $tuitionGroup['fee_catalog_group_id'], 'allocation_priority' => 3],
        ],
        'reason' => 'H-4 priority order',
    ], $actor);

    // Create breakdowns & activate schedules (including narrowed group scope GS and narrowed line scope LS so all 4 UNION ALL arms execute!)
    $labFeeId = (int) $catalogue->createBreakdown(CatalogCorrelationId::generate(), ['fee_catalog_group_id' => (int) $labGroup['fee_catalog_group_id'], 'fee_name' => 'Computer Lab', 'reason' => 'H-4'], $actor)['result']['fee_id'];
    $rfidFeeId = (int) $catalogue->createBreakdown(CatalogCorrelationId::generate(), ['fee_catalog_group_id' => (int) $rfidGroup['fee_catalog_group_id'], 'fee_name' => 'RFID Card Issuance', 'reason' => 'H-4'], $actor)['result']['fee_id'];
    $tuitionFeeId = (int) $catalogue->createBreakdown(CatalogCorrelationId::generate(), ['fee_catalog_group_id' => (int) $tuitionGroup['fee_catalog_group_id'], 'fee_name' => 'Tuition Per Unit', 'reason' => 'H-4'], $actor)['result']['fee_id'];

    $activateGroup = static function (int $gid, array $applies, array $lines) use ($schedule, $termId, $actor): array {
        $d = $schedule->createDraft(CatalogCorrelationId::generate(), [
            'academic_term_id' => $termId,
            'fee_catalog_group_id' => $gid,
            'reason' => 'H-4 schedule',
            'lines' => $lines,
        ] + $applies, $actor)['result'];
        return $schedule->activate((int) $d['fee_group_version_id'], CatalogCorrelationId::generate(), [
            'row_version' => (int) $d['row_version'],
            'confirm' => true,
        ], $actor)['result'];
    };

    $activateGroup(
        (int) $labGroup['fee_catalog_group_id'],
        ['all_programs' => false, 'programs' => ['BSIT', 'BSCS'], 'all_year_levels' => true, 'year_levels' => []],
        [['fee_id' => $labFeeId, 'amount' => '1200.00', 'behavior' => 'Standard', 'programs' => ['BSIT'], 'year_levels' => null]]
    );
    $activateGroup(
        (int) $rfidGroup['fee_catalog_group_id'],
        ['all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => []],
        [['fee_id' => $rfidFeeId, 'amount' => '250.00', 'behavior' => 'One-Time', 'programs' => null, 'year_levels' => null]]
    );
    $activateGroup(
        (int) $tuitionGroup['fee_catalog_group_id'],
        ['all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => []],
        [['fee_id' => $tuitionFeeId, 'amount' => '550.00', 'behavior' => 'Standard', 'programs' => null, 'year_levels' => null]]
    );

    // Check FeeScheduleVersionService::schedule() exposes billing_basis
    $schedView = $schedule->schedule($termId);
    $schedBasisByName = [];
    foreach ($schedView['groups'] as $sg) {
        $schedBasisByName[$sg['group_name']] = $sg['billing_basis'] ?? null;
    }
    p15bAssert(
        ($schedBasisByName['Laboratory Fees'] ?? null) === 'FIXED'
        && ($schedBasisByName['RFID Card Fee'] ?? null) === 'FIXED'
        && ($schedBasisByName['Tuition Fees'] ?? null) === 'PER_UNIT',
        'H-4 Schedule Read: FeeScheduleVersionService::schedule() exposes billing_basis on every group'
    );

    // Check FeeSchedulePublishedReader (all 4 UNION ALL arms V, L, GS, LS populated!)
    $published = $reader->publishedSchedule($termId);
    $pubByName = [];
    foreach ($published['groups'] as $pg) {
        $pubByName[$pg['group_name']] = $pg;
    }
    p15bAssert(
        ($pubByName['Laboratory Fees']['billing_basis'] ?? null) === 'FIXED'
        && ($pubByName['Laboratory Fees']['programs'] ?? []) === ['BSCS', 'BSIT']
        && ($pubByName['Laboratory Fees']['lines'][0]['programs'] ?? []) === ['BSIT']
        && ($pubByName['RFID Card Fee']['billing_basis'] ?? null) === 'FIXED'
        && ($pubByName['Tuition Fees']['billing_basis'] ?? null) === 'PER_UNIT',
        'H-4 Published Reader: 4-arm UNION ALL (V/L/GS/LS) succeeds and exposes exact billing_basis'
    );

    // Run PublishedScheduleBillingWriter preview + commit for a BSIT 1st-year student
    $pdo->prepare("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (991522, 'P15B-H4-001', 'H4 Billing Student', 'BSIT', '1', 'Enrolled')")->execute();
    $h4StudentId = (int) $pdo->lastInsertId();
    $h4Ctx = [
        'student_id' => $h4StudentId,
        'student_number' => 'P15B-H4-001',
        'full_name' => 'H4 Billing Student',
        'academic_year' => '2026-2027',
        'semester' => '1st',
        'program_code' => 'BSIT',
        'year_level' => '1',
        'financially_eligible' => true,
        'eligibility_source' => 'synthetic',
        'metadata' => ['program_code_canonical' => true],
    ];

    $preview = $writer->preview($termId, $h4Ctx);
    $previewBilledNames = array_column($preview['items'], 'breakdown_name');
    $previewSkipped = [];
    foreach ($preview['skipped_items'] as $sk) {
        $previewSkipped[$sk['breakdown_name']] = $sk['skipped_reason'];
    }
    p15bAssert(
        in_array('Computer Lab', $previewBilledNames, true)
        && in_array('RFID Card Issuance', $previewBilledNames, true)
        && !in_array('Tuition Per Unit', $previewBilledNames, true)
        && ($previewSkipped['Tuition Per Unit'] ?? '') === 'UNITS_UNAVAILABLE'
        && $preview['amount'] === '1800.00', // 350 (H3 active) + 1200 (Lab) + 250 (RFID)
        'H-4 Billing Preview: FIXED groups (including excluded=1 RFID) are billed; PER_UNIT Tuition skipped as UNITS_UNAVAILABLE'
    );

    $generated = $writer->generate($termId, $h4Ctx, 991520);
    $h4BillId = (int) $generated['billing_id'];
    $billedRows = $pdo->query(
        "SELECT fee_name, amount, excluded_from_enrollment_priority_snapshot
         FROM billing_items WHERE billing_id = {$h4BillId} ORDER BY billing_item_id"
    )->fetchAll(PDO::FETCH_ASSOC);
    $snapByFee = [];
    foreach ($billedRows as $br) {
        $snapByFee[$br['fee_name']] = [
            'amount' => (string) $br['amount'],
            'excluded' => (int) $br['excluded_from_enrollment_priority_snapshot'],
        ];
    }
    p15bAssert(
        $generated['outcome'] === 'ADDED'
        && ($snapByFee['Computer Lab']['amount'] ?? '') === '1200.00'
        && ($snapByFee['Computer Lab']['excluded'] ?? -1) === 0
        && ($snapByFee['RFID Card Issuance']['amount'] ?? '') === '250.00'
        && ($snapByFee['RFID Card Issuance']['excluded'] ?? -1) === 1
        && !isset($snapByFee['Tuition Per Unit']),
        'H-4 Billing Commit: Lab billed (snapshot=0), RFID billed (snapshot=1), Tuition PER_UNIT skipped'
    );

    // Verify ALL_OUTSTANDING payment allocation pays Lab then RFID cleanly with exact centavos
    $ledger = new InProcessPaymentLedger($pdo);
    $pdo->beginTransaction();
    try {
        $payRes = $ledger->postPayment(new PostPaymentCommand(
            PostPaymentCommand::SOURCE_CASHIER,
            'OR-2026-991520',
            $h4StudentId,
            $h4BillId,
            '1800.00',
            null,
            991520,
            new AllocationSelection(AllocationSelection::ALL_OUTSTANDING),
            new CashierTender('1800.00')
        ));
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $allocRows = $pdo->prepare(
        'SELECT bi.fee_name, pa.allocated_amount FROM payment_allocations pa
         JOIN billing_items bi ON bi.billing_item_id = pa.billing_item_id
         WHERE pa.payment_id = ? ORDER BY pa.allocation_id'
    );
    $allocRows->execute([$payRes->paymentId]);
    $allocs = $allocRows->fetchAll(PDO::FETCH_KEY_PAIR);
    p15bAssert(
        ($allocs['Computer Lab'] ?? '') === '1200.00'
        && ($allocs['RFID Card Issuance'] ?? '') === '250.00'
        && ($allocs['H3 Lab Fee'] ?? '') === '350.00',
        'H-4 Allocation: ALL_OUTSTANDING pays billed FIXED groups (including excluded=1 RFID) in exact centavos'
    );

    // ========================================================================
    // PART 3 (H-1 & UI): Read-Only JS Guards, Billing Basis UI, & Labels
    // ========================================================================
    $catJs = (string) file_get_contents($root . '/modules/payment/assets/js/fee-setup-catalogue.js');
    $commonJs = (string) file_get_contents($root . '/modules/payment/assets/js/fee-setup-common.js');
    $schedJs = (string) file_get_contents($root . '/modules/payment/assets/js/fee-setup-schedule.js');
    $feeSetupPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting/fee-setup.php');

    p15bAssert(
        str_contains($catJs, "var codeAddBtn = $('fcCodeAdd')")
        && str_contains($catJs, 'if (canManage && codeAddBtn)')
        && !str_contains($catJs, "$('fcCodeAdd').addEventListener"),
        'H-1: fee-setup-catalogue.js guards #fcCodeAdd with canManage && codeAddBtn'
    );
    p15bAssert(
        (bool) preg_match('/function\s+gate\s*\(\s*root\s*,\s*button\s*,\s*valid\s*\)\s*\{\s*if\s*\(\s*!root\s*\|\|\s*!button\s*\)\s*return\s+function\s*\(\s*\)\s*\{\s*\};/', $commonJs),
        'H-1: fee-setup-common.js gate() safely returns no-op when root or button is null'
    );
    p15bAssert(
        str_contains($catJs, 'billing_basis')
        && str_contains($catJs, 'PER_UNIT')
        && str_contains($catJs, 'Per unit'),
        'H-4 UI: fee-setup-catalogue.js exposes billing_basis selector and Per unit badge'
    );
    p15bAssert(
        str_contains($schedJs, 'GROUP_IS_ACTIVE')
        && str_contains($schedJs, 'Fee group is active (not archived)'),
        'H-3 UI: fee-setup-schedule.js maps GROUP_IS_ACTIVE activation check to plain-English label'
    );
    $hasCommonVer = preg_match('/fee-setup-common\.js\?v=(\d+)/', $feeSetupPhp, $mCom) === 1 && (int) $mCom[1] >= 4;
    $hasCatVer = preg_match('/fee-setup-catalogue\.js\?v=(\d+)/', $feeSetupPhp, $mCat) === 1 && (int) $mCat[1] >= 4;
    $hasSchVer = preg_match('/fee-setup-schedule\.js\?v=(\d+)/', $feeSetupPhp, $mSch) === 1 && (int) $mSch[1] >= 6;
    p15bAssert(
        $hasCommonVer && $hasCatVer && $hasSchVer,
        'H-1/H-3/H-4 UI: fee-setup.php bumps cache-busters (common >= v4, catalogue >= v4, schedule >= v6)'
    );

    echo "\nPhase 15B (Batch B) MariaDB 11.8.8 Regression Summary: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 0 : 1);
} finally {
    foreach ([$freshDb, $migDb] as $db) {
        try {
            $rootPdo->exec("DROP DATABASE IF EXISTS `{$db}`");
        } catch (Throwable) {
        }
    }
}
