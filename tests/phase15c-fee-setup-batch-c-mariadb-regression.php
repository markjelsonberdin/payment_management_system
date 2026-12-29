<?php
declare(strict_types=1);

/**
 * Phase 15C (Batch C) Live MariaDB 11.8.8 Regression Suite — UX, Validation & Dark-Mode Polish:
 *  - Medium #3: Copy Schedule `in_target` counts only `status IN ('Draft', 'Active')`, so archiving an unused
 *               draft in the target term does NOT permanently block Copy Schedule, while `Draft` and `Active`
 *               versions still skip the group (`HAS_VERSION_IN_TARGET`).
 *  - Medium #5: `FeeScheduleVersionService::appliesInput()` rejects `$flag === null && $list !== []` with
 *               `INVALID_APPLICABILITY`; `AcademicTermService::ayCode()` enforces consecutive years (`YYYY-(YYYY+1)`).
 *  - Medium #7: `FeeCatalogApiController` returns 403 `FEE_VIEW_REQUIRED` on unauthorized GET;
 *               `ReadyBillingFactory::openTermId()` uses standardized English message.
 *  - Medium #1, #2, #4, #6: Cross-tab `sms:fee-setup-mutated` sync, deferred Terms load, fresh `row_version` in
 *               `openDetails()`, `STATEMENT_IN_PROGRESS`/`STATEMENT_REOPENED` labels, WAI-ARIA tab keyboard nav,
 *               narrowed-scope pruning, double-click busy protection on `duplicate` & `archive_program_code`,
 *               leading-zero `cents()` regex parity, dark-mode tag/chip overrides, sticky `.fs-termbar.is-stuck`,
 *               responsive `#tbTerm`, and bumped asset cache-busters.
 *
 * Uses a disposable MariaDB 11.8.8 database (`p15c_fee_setup_test`), always dropped in `finally`.
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeCatalogApiController.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeScheduleApiController.php';
require_once ROOT_PATH . '/modules/payment/includes/billing/ready/ReadyBillingFactory.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

final class P15cNoCloseBlockers implements TermCloseBlockerReader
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

function p15cAssert(bool $cond, string $label): void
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

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$testDb = 'p15c_fee_setup_test';

$actor = [
    'user_id' => 991530,
    'user_name' => 'P15C Accounting Admin',
    'role_key' => 'accounting_admin',
    'permissions' => ['fee.manage', 'fee.activate', 'academic_term.manage'],
    'ip_address' => '127.0.0.1',
    'user_agent' => 'P15C-Suite',
];

$apiCtx = static fn(array $perms = ['fee.view', 'fee.manage', 'fee.activate']): array => [
    'authenticated' => true,
    'csrf_valid' => true,
    'correlation_id' => CatalogCorrelationId::generate(),
    'permissions' => $perms,
    'actor' => $actor,
];

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    $rootPdo->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $runSqlFile($testDb, $root . '/modules/payment/database/staging_payment_schema.sql');

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $testDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($pdo);

    $outbox = new PaymentAuditOutboxService($pdo, null);
    $mutation = new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox);
    $catalogue = new FeeCatalogService($pdo, $mutation, $outbox);
    $catalogApi = new FeeCatalogApiController($catalogue);
    $schedule = new FeeScheduleVersionService($pdo, $mutation, $outbox, new AdminProgramListScopeProvider($pdo));
    $scheduleApi = new FeeScheduleApiController($schedule);
    $terms = new AcademicTermService($pdo, $mutation, $outbox, new BillingTermActivityReader($pdo), new P15cNoCloseBlockers(), $schedule);

    // ========================================================================
    // PART 1: Server-Side Validation & Controller Hardening (Task C1)
    // ========================================================================

    // 1. ReadyBillingFactory uses English message when no Open term exists
    $rbfMessage = '';
    $rbfCode = '';
    $rbfStatus = 0;
    try {
        ReadyBillingFactory::openTermId($pdo);
    } catch (PublishedBillingException $e) {
        $rbfCode = $e->errorCode;
        $rbfMessage = $e->getMessage();
        $rbfStatus = $e->httpStatus;
    }
    p15cAssert(
        $rbfCode === 'NO_OPEN_TERM'
        && $rbfStatus === 409
        && $rbfMessage === 'No Open academic term is available for billing.',
        'M-7: ReadyBillingFactory::openTermId() throws standardized English message when no Open term exists'
    );

    // 2. FeeCatalogApiController unauthorized GET returns 403 FEE_VIEW_REQUIRED
    $noViewGet = $catalogApi->handle('GET', ['action' => 'catalogue'], [], $apiCtx([]));
    $noManagePost = $catalogApi->handle('POST', [], [
        'action' => 'create_group',
        'data' => [
            'category_code' => 'NON_ACADEMIC',
            'group_name' => 'Unauthorized',
            'excluded_from_enrollment_priority' => false,
            'reason' => 'Auth check',
        ],
    ], $apiCtx(['fee.view']));
    p15cAssert(
        $noViewGet['status'] === 403 && ($noViewGet['body']['error'] ?? '') === 'FEE_VIEW_REQUIRED',
        'M-7: FeeCatalogApiController returns 403 FEE_VIEW_REQUIRED on unauthorized GET'
    );
    p15cAssert(
        $noManagePost['status'] === 403 && ($noManagePost['body']['error'] ?? '') === 'FEE_MANAGE_REQUIRED',
        'M-7: FeeCatalogApiController still returns 403 FEE_MANAGE_REQUIRED on unauthorized POST'
    );

    // 3. AcademicTermService::createYear() enforces consecutive AY codes (YYYY-(YYYY+1))
    $rejectedBadAys = true;
    foreach (['2026-2020', '2026-2099', '2026-2026'] as $badAy) {
        $caught = '';
        try {
            $terms->createYear(CatalogCorrelationId::generate(), [
                'ay_code' => $badAy,
                'start_date' => '2026-06-01',
                'end_date' => '2027-05-31',
            ], $actor);
        } catch (AcademicTermValidationException $e) {
            $caught = $e->getMessage();
        }
        if ($caught !== 'INVALID_AY_CODE') {
            $rejectedBadAys = false;
        }
    }
    p15cAssert($rejectedBadAys, 'M-5: AcademicTermService::createYear() rejects non-consecutive AY codes (2026-2020, 2026-2099, 2026-2026)');

    $ay1 = $terms->createYear(CatalogCorrelationId::generate(), [
        'ay_code' => '2025-2026',
        'start_date' => '2025-06-01',
        'end_date' => '2026-05-31',
    ], $actor)['result'];
    $ay2 = $terms->createYear(CatalogCorrelationId::generate(), [
        'ay_code' => '2026-2027',
        'start_date' => '2026-06-01',
        'end_date' => '2027-05-31',
    ], $actor)['result'];
    p15cAssert(
        ($ay2['ay_code'] ?? '') === '2026-2027',
        'M-5: AcademicTermService::createYear() accepts valid consecutive AY 2026-2027'
    );

    // Setup terms, program code, groups, and breakdowns for M-3 & M-5 tests
    $catalogue->addProgramCode(CatalogCorrelationId::generate(), [
        'program_code' => 'BSIT',
        'program_name' => 'BS Information Technology',
        'reason' => 'P15C fixture',
    ], $actor);

    $srcTerm = $terms->createTerm(CatalogCorrelationId::generate(), [
        'academic_year_id' => (int) $ay1['academic_year_id'],
        'semester_type' => '1st',
        'term_name' => '1st Semester 2025-2026',
        'start_date' => '2025-08-01',
        'end_date' => '2025-12-20',
    ], $actor)['result'];
    $tgtUpcoming = $terms->createTerm(CatalogCorrelationId::generate(), [
        'academic_year_id' => (int) $ay2['academic_year_id'],
        'semester_type' => '1st',
        'term_name' => '1st Semester 2026-2027',
        'start_date' => '2026-08-01',
        'end_date' => '2026-12-20',
    ], $actor)['result'];
    $tgtOpen = $terms->createTerm(CatalogCorrelationId::generate(), [
        'academic_year_id' => (int) $ay2['academic_year_id'],
        'semester_type' => '2nd',
        'term_name' => '2nd Semester 2026-2027',
        'start_date' => '2027-01-10',
        'end_date' => '2027-05-20',
    ], $actor)['result'];

    $gMisc = $catalogue->createGroup(CatalogCorrelationId::generate(), [
        'category_code' => 'NON_ACADEMIC',
        'group_name' => 'Misc C Group',
        'excluded_from_enrollment_priority' => false,
        'reason' => 'P15C fixture',
    ], $actor)['result'];
    $gLab = $catalogue->createGroup(CatalogCorrelationId::generate(), [
        'category_code' => 'ACADEMIC',
        'group_name' => 'Lab C Group',
        'excluded_from_enrollment_priority' => false,
        'reason' => 'P15C fixture',
    ], $actor)['result'];
    $fReg = (int) $catalogue->createBreakdown(CatalogCorrelationId::generate(), [
        'fee_catalog_group_id' => (int) $gMisc['fee_catalog_group_id'],
        'fee_name' => 'Registration C',
        'reason' => 'P15C fixture',
    ], $actor)['result']['fee_id'];
    $fLab = (int) $catalogue->createBreakdown(CatalogCorrelationId::generate(), [
        'fee_catalog_group_id' => (int) $gLab['fee_catalog_group_id'],
        'fee_name' => 'Computer Lab C',
        'reason' => 'P15C fixture',
    ], $actor)['result']['fee_id'];

    // 4. appliesInput() rejects $flag === null && $list !== [] on createDraft() and updateDraft()
    $createNullProgResp = $scheduleApi->handle('POST', [], [
        'action' => 'create_draft',
        'data' => [
            'academic_term_id' => (int) $tgtUpcoming['academic_term_id'],
            'fee_catalog_group_id' => (int) $gMisc['fee_catalog_group_id'],
            'all_programs' => null,
            'programs' => ['BSIT'],
            'all_year_levels' => true,
            'year_levels' => [],
            'reason' => 'Null flag with non-empty programs',
        ],
    ], $apiCtx());
    $createNullYearResp = $scheduleApi->handle('POST', [], [
        'action' => 'create_draft',
        'data' => [
            'academic_term_id' => (int) $tgtUpcoming['academic_term_id'],
            'fee_catalog_group_id' => (int) $gMisc['fee_catalog_group_id'],
            'all_programs' => true,
            'programs' => [],
            'all_year_levels' => null,
            'year_levels' => ['1'],
            'reason' => 'Null flag with non-empty year_levels',
        ],
    ], $apiCtx());
    p15cAssert(
        $createNullProgResp['status'] === 422
        && ($createNullProgResp['body']['error'] ?? '') === 'INVALID_APPLICABILITY'
        && $createNullYearResp['status'] === 422
        && ($createNullYearResp['body']['error'] ?? '') === 'INVALID_APPLICABILITY',
        'M-5: createDraft() rejects all_programs=null with non-empty programs and all_year_levels=null with non-empty year_levels (INVALID_APPLICABILITY)'
    );

    $validDraft = $schedule->createDraft(CatalogCorrelationId::generate(), [
        'academic_term_id' => (int) $tgtUpcoming['academic_term_id'],
        'fee_catalog_group_id' => (int) $gMisc['fee_catalog_group_id'],
        'all_programs' => null,
        'programs' => [],
        'all_year_levels' => null,
        'year_levels' => [],
        'reason' => 'Valid unset draft',
    ], $actor)['result'];
    $updateNullProgResp = $scheduleApi->handle('POST', [], [
        'action' => 'update_draft',
        'fee_group_version_id' => (int) $validDraft['fee_group_version_id'],
        'data' => [
            'row_version' => (int) $validDraft['row_version'],
            'all_programs' => null,
            'programs' => ['BSIT'],
            'all_year_levels' => true,
            'year_levels' => [],
            'lines' => [],
            'reason' => 'Dangling scope attempt',
        ],
    ], $apiCtx());
    $danglingScopes = (int) $pdo->query(
        'SELECT COUNT(*) FROM fee_group_version_scopes WHERE fee_group_version_id = ' . (int) $validDraft['fee_group_version_id']
    )->fetchColumn();
    p15cAssert(
        $updateNullProgResp['status'] === 422
        && ($updateNullProgResp['body']['error'] ?? '') === 'INVALID_APPLICABILITY'
        && $danglingScopes === 0,
        'M-5: updateDraft() rejects all_programs=null with non-empty programs and persists zero dangling scope rows'
    );

    // 5. Copy Schedule copies group when target only has an Archived draft, and STILL skips Draft / Active
    // Activate Misc C and Lab C in source term, then Close source term
    $terms->openTerm((int) $srcTerm['academic_term_id'], CatalogCorrelationId::generate(), [
        'row_version' => (int) $srcTerm['row_version'],
        'confirm' => true,
    ], $actor);
    $allApplies = ['all_programs' => true, 'programs' => [], 'all_year_levels' => true, 'year_levels' => []];
    foreach ([[(int) $gMisc['fee_catalog_group_id'], $fReg, '300.00'], [(int) $gLab['fee_catalog_group_id'], $fLab, '450.00']] as [$gid, $fid, $amt]) {
        $d = $schedule->createDraft(CatalogCorrelationId::generate(), [
            'academic_term_id' => (int) $srcTerm['academic_term_id'],
            'fee_catalog_group_id' => $gid,
            'reason' => 'Source schedule',
            'lines' => [['fee_id' => $fid, 'amount' => $amt, 'behavior' => 'Standard', 'programs' => null, 'year_levels' => null]],
        ] + $allApplies, $actor)['result'];
        $schedule->activate((int) $d['fee_group_version_id'], CatalogCorrelationId::generate(), [
            'row_version' => (int) $d['row_version'],
            'confirm' => true,
        ], $actor);
    }
    $srcOpenRow = $terms->term((int) $srcTerm['academic_term_id']);
    $terms->closeTerm((int) $srcTerm['academic_term_id'], CatalogCorrelationId::generate(), [
        'row_version' => (int) $srcOpenRow['row_version'],
        'reason' => 'Close source term',
        'confirm_all_enrolled_assessed' => true,
    ], $actor);

    // In tgtUpcoming: archive the Misc C draft (Archived), and create an active Draft for Lab C (Draft)
    $schedule->archiveDraft((int) $validDraft['fee_group_version_id'], CatalogCorrelationId::generate(), [
        'row_version' => (int) $validDraft['row_version'],
        'reason' => 'Discarding unused draft before Copy Schedule',
        'confirm' => true,
    ], $actor);
    $schedule->createDraft(CatalogCorrelationId::generate(), [
        'academic_term_id' => (int) $tgtUpcoming['academic_term_id'],
        'fee_catalog_group_id' => (int) $gLab['fee_catalog_group_id'],
        'reason' => 'Existing target draft for Lab C',
    ] + $allApplies, $actor);

    $preview = $schedule->copyPreview((int) $srcTerm['academic_term_id'], (int) $tgtUpcoming['academic_term_id']);
    $willNames = array_column($preview['will_copy'], 'group_name');
    $skipMap = [];
    foreach ($preview['skipped_groups'] as $sg) {
        $skipMap[$sg['group_name']] = $sg['why'];
    }
    p15cAssert(
        $willNames === ['Misc C Group']
        && ($skipMap['Lab C Group'] ?? null) === 'HAS_VERSION_IN_TARGET',
        'M-3: copyPreview() includes group with only Archived target draft and skips group with existing Draft'
    );

    $copyRes = $schedule->copySchedule(CatalogCorrelationId::generate(), [
        'source_term_id' => (int) $srcTerm['academic_term_id'],
        'target_term_id' => (int) $tgtUpcoming['academic_term_id'],
        'reason' => 'Copy after archiving unused draft',
    ], $actor)['result'];
    p15cAssert(
        count($copyRes['created_version_ids']) === 1
        && count($copyRes['skipped_groups']) === 1
        && $schedule->version($copyRes['created_version_ids'][0])['group_name'] === 'Misc C Group',
        'M-3: copySchedule() creates new Draft for group whose prior target draft was Archived'
    );

    // Also verify target term with an Active version STILL skips that group
    $terms->openTerm((int) $tgtOpen['academic_term_id'], CatalogCorrelationId::generate(), [
        'row_version' => (int) $tgtOpen['row_version'],
        'confirm' => true,
    ], $actor);
    $activeTargetDraft = $schedule->createDraft(CatalogCorrelationId::generate(), [
        'academic_term_id' => (int) $tgtOpen['academic_term_id'],
        'fee_catalog_group_id' => (int) $gMisc['fee_catalog_group_id'],
        'reason' => 'Already active in target',
        'lines' => [['fee_id' => $fReg, 'amount' => '320.00', 'behavior' => 'Standard', 'programs' => null, 'year_levels' => null]],
    ] + $allApplies, $actor)['result'];
    $schedule->activate((int) $activeTargetDraft['fee_group_version_id'], CatalogCorrelationId::generate(), [
        'row_version' => (int) $activeTargetDraft['row_version'],
        'confirm' => true,
    ], $actor);
    $previewActive = $schedule->copyPreview((int) $srcTerm['academic_term_id'], (int) $tgtOpen['academic_term_id']);
    $activeSkipMap = [];
    foreach ($previewActive['skipped_groups'] as $sg) {
        $activeSkipMap[$sg['group_name']] = $sg['why'];
    }
    p15cAssert(
        array_column($previewActive['will_copy'], 'group_name') === ['Lab C Group']
        && ($activeSkipMap['Misc C Group'] ?? null) === 'HAS_VERSION_IN_TARGET',
        'M-3: copyPreview() still skips group that has an Active version in target term'
    );

    // ========================================================================
    // PART 2: Frontend Workflow, Double-Click, Dark Mode, Responsive & A11y (Task C2)
    // ========================================================================
    $tabsJs = (string) file_get_contents($root . '/modules/payment/assets/js/fee-setup-tabs.js');
    $catJs = (string) file_get_contents($root . '/modules/payment/assets/js/fee-setup-catalogue.js');
    $schedJs = (string) file_get_contents($root . '/modules/payment/assets/js/fee-setup-schedule.js');
    $css = (string) file_get_contents($root . '/modules/payment/assets/css/fee-setup-tabs.css');
    $pagePhp = (string) file_get_contents($root . '/modules/payment/pages/accounting/fee-setup.php');

    // M-1: Cross-tab mutation event + Schedule dirty refresh
    p15cAssert(
        str_contains($tabsJs, "new CustomEvent('sms:fee-setup-mutated', { detail: { source: 'terms' } })")
        && str_contains($catJs, "new CustomEvent('sms:fee-setup-mutated', { detail: { source: 'catalogue' } })")
        && str_contains($schedJs, "addEventListener('sms:fee-setup-mutated'")
        && str_contains($schedJs, 'state.dirty'),
        'M-1: Cross-tab sms:fee-setup-mutated event dispatched by Terms & Catalogue and consumed by Schedule'
    );

    // M-1: Deferred Academic Terms load
    p15cAssert(
        !preg_match('/\n\s*load\(\);\s*\n\}\);\s*$/', $tabsJs)
        && str_contains($tabsJs, "initialTab === 'terms'"),
        'M-1: fee-setup-tabs.js defers initial load() until Academic Terms tab is active'
    );

    // M-1: Fresh row_version sync in openDetails()
    p15cAssert(
        str_contains($tabsJs, 'state.terms[idx] = Object.assign('),
        'M-1: fee-setup-tabs.js openDetails() syncs fresh term row_version into state.terms'
    );

    // M-7: Missing close-blocker labels
    p15cAssert(
        str_contains($tabsJs, 'STATEMENT_IN_PROGRESS:')
        && str_contains($tabsJs, 'STATEMENT_REOPENED:'),
        'M-7: fee-setup-tabs.js maps STATEMENT_IN_PROGRESS and STATEMENT_REOPENED close-blocker labels'
    );

    // M-6: WAI-ARIA keyboard tab navigation & roving tabindex
    p15cAssert(
        str_contains($tabsJs, "'ArrowRight'")
        && str_contains($tabsJs, "'ArrowLeft'")
        && str_contains($tabsJs, "'Home'")
        && str_contains($tabsJs, "'End'")
        && str_contains($tabsJs, "'tabindex'"),
        'M-6: fee-setup-tabs.js implements WAI-ARIA ArrowLeft/ArrowRight/Home/End keyboard navigation and roving tabindex'
    );

    // M-2: Narrowed line scope pruning on group scope change
    p15cAssert(
        str_contains($schedJs, 'function pruneNarrowedScopes(')
        && str_contains($schedJs, "pruneNarrowedScopes('prog')")
        && str_contains($schedJs, "pruneNarrowedScopes('year')"),
        'M-2: fee-setup-schedule.js prunes stale narrowed line scopes and re-renders when group scope changes'
    );

    // M-4: Double-click busy protection on duplicate & archive_program_code
    p15cAssert(
        !str_contains($catJs, 'K.submit(null, { cid: null }')
        && str_contains($catJs, '_archiveCtx')
        && !str_contains($schedJs, 'K.submit(null, { cid: null }')
        && str_contains($schedJs, '_dupCtx'),
        'M-4: archive_program_code and duplicate pass trigger button + persistent ctx to K.submit()'
    );

    // M-5: Tightened cents() regex rejecting leading zeros
    p15cAssert(
        str_contains($schedJs, '/^(0|[1-9]\\d{0,7})(?:\\.(\\d{1,2}))?$/'),
        'M-5: fee-setup-schedule.js cents() preview regex rejects leading zeros matching PHP AMOUNT_PATTERN'
    );

    // M-6: Dark-mode tag & chip overrides, sticky termbar fix, and responsive #tbTerm
    p15cAssert(
        str_contains($css, '[data-theme="dark"] .fs-tag.is-gray')
        && str_contains($css, '[data-theme="dark"] .fs-tag.is-green')
        && str_contains($css, '[data-theme="dark"] .fs-tag.is-amber')
        && str_contains($css, '[data-theme="dark"] .fs-tag.is-blue')
        && str_contains($css, '[data-theme="dark"] .fs-tag.is-outline-gray')
        && str_contains($css, '[data-theme="dark"] .fs-chip.is-priority'),
        'M-6: fee-setup-tabs.css defines dark-mode high-contrast overrides for all .fs-tag.is-* and .fs-chip.is-priority'
    );
    p15cAssert(
        str_contains($css, '.fs-toolbar-sticky.fs-termbar.is-stuck')
        && str_contains($css, 'clip-path: none;')
        && (bool) preg_match('/@media\s*\(max-width:\s*575\.98px\)[\s\S]*\.fs-termbar\s+#tbTerm\s*\{[^}]*min-width:\s*0/', $css),
        'M-6: fee-setup-tabs.css scopes sticky .fs-termbar.is-stuck card style and responsive #tbTerm min-width: 0'
    );

    // Cache-busters in fee-setup.php (v10+, tabs v5+, catalogue v5+, schedule v7+)
    $verAtLeast = static function (string $src, string $asset, int $min): bool {
        return (bool) preg_match('/' . preg_quote($asset, '/') . '\?v=(\d+)/', $src, $m) && (int) $m[1] >= $min;
    };
    p15cAssert(
        $verAtLeast($pagePhp, 'fee-setup-tabs.css', 10)
        && $verAtLeast($pagePhp, 'fee-setup-tabs.js', 5)
        && $verAtLeast($pagePhp, 'fee-setup-catalogue.js', 5)
        && $verAtLeast($pagePhp, 'fee-setup-schedule.js', 7),
        'Batch C UI: fee-setup.php bumps cache-busters (css >=v10, tabs >=v5, catalogue >=v5, schedule >=v7)'
    );

    echo "\nPhase 15C (Batch C) MariaDB 11.8.8 Regression Summary: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 0 : 1);
} finally {
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    } catch (Throwable) {
    }
}
