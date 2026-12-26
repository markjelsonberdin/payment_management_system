<?php
declare(strict_types=1);

/**
 * Phase 15A (Batch A) Live MariaDB 11.8.8 Regression Suite — Deployment & Configuration Integrity:
 *  - C-1: Canonical `.env` loading & explicit `PAYMENT_FEE_SETUP_TABS_ENABLED` precedence across
 *         `config/config.php` (before and after `db_connect.php`), sidebar registry, `SystemHealthService::readiness()`,
 *         `.env.example`, and `docker-compose.yml`.
 *  - C-2: Fresh empty MariaDB 11.8.8 database provisioning directly from `staging_payment_schema.sql`
 *         (`academic_calendar_lock (1)` seeded) + idempotent `stage_e_fee_setup_hardening_additive.sql`.
 *  - H-2: Real MariaDB 11.8.8 D-4 least-privilege service accounts (`svc_fee_catalogue` & `svc_financial_core`)
 *         executing live Fee Setup writes (`payment_audit_outbox`), `FeeSchedulePublishedReader` (`LEFT JOIN fees`),
 *         and strict negative privilege denials (`SQLSTATE[42000]` / error `1142`).
 *
 * Restores any temporary `.env` swap and drops all disposable DBs/users in `finally`.
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeSchedulePublishedReader.php';
require_once ROOT_PATH . '/modules/payment/includes/SystemHealthService.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

final class P15aNoActivityReader implements TermActivityReader
{
    public function hasFinancialActivity(string $ayCode, string $semesterType): bool
    {
        return false;
    }
}

final class P15aNoCloseBlockers implements TermCloseBlockerReader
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

function p15aAssert(bool $cond, string $label): void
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

/**
 * Run a PHP snippet in an isolated child process with controlled OS environment variables.
 *
 * @param array<string,?string> $envOverrides Keys with null values are removed from child env.
 * @return array<string,mixed>
 */
function p15aRunPhpSubprocess(string $code, array $envOverrides): array
{
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    foreach ($envOverrides as $k => $v) {
        if ($v === null) {
            unset($env[$k]);
        } else {
            $env[$k] = $v;
        }
    }
    $proc = proc_open(
        [PHP_BINARY, '-r', $code],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env,
        ['bypass_shell' => true]
    );
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to spawn PHP subprocess');
    }
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    $decoded = json_decode(trim($stdout), true);
    return [
        'exit' => $exit,
        'stdout' => $stdout,
        'stderr' => $stderr,
        'json' => is_array($decoded) ? $decoded : null,
    ];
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

// ============================================================================
// PART 1 (C-1): Canonical `.env` Loading & Explicit Feature Flag Precedence
// ============================================================================
$envPath = $root . '/modules/payment/.env';
$origEnvExisted = is_file($envPath);
$origEnvBytes = $origEnvExisted ? (string) file_get_contents($envPath) : '';
$rootSlash = str_replace('\\', '/', $root);

// Order A: config/config.php BEFORE db_connect.php (sidebar + 3 Fee Setup APIs)
$codeConfigFirst = <<<PHP
define('PAYMENT_DB_SAFE_FAILURE', true);
require '{$rootSlash}/config/config.php';
\$beforeFlag = paymentFeeSetupTabsEnabled();
\$beforeSales = paymentSchoolSalesSellingEnabled();
\$sidebarHasTabs = in_array('accounting/fee-setup', \$MODULES['payment']['groups']['ACCOUNTING ADMIN PORTAL'], true);
require '{$rootSlash}/modules/payment/database/db_connect.php';
\$afterFlag = paymentFeeSetupTabsEnabled();
\$afterSales = paymentSchoolSalesSellingEnabled();
echo json_encode([
    'before_flag' => \$beforeFlag,
    'after_flag' => \$afterFlag,
    'sidebar_has_tabs' => \$sidebarHasTabs,
    'before_sales' => \$beforeSales,
    'after_sales' => \$afterSales,
]);
PHP;

// Order B: db_connect.php BEFORE config/config.php (pages/accounting/fee-setup.php order)
$codeDbFirst = <<<PHP
define('PAYMENT_DB_SAFE_FAILURE', true);
require '{$rootSlash}/modules/payment/database/db_connect.php';
require '{$rootSlash}/config/config.php';
\$flag = paymentFeeSetupTabsEnabled();
\$sidebarHasTabs = in_array('accounting/fee-setup', \$MODULES['payment']['groups']['ACCOUNTING ADMIN PORTAL'], true);
echo json_encode([
    'flag' => \$flag,
    'sidebar_has_tabs' => \$sidebarHasTabs,
]);
PHP;

try {
    // Scenario (a): OS env true, .env without flag -> true everywhere
    file_put_contents($envPath, "# temp p15a test env (no flag)\nPAYMENT_DB_HOST=\"127.0.0.1\"\n");
    $r1a = p15aRunPhpSubprocess($codeConfigFirst, ['PAYMENT_FEE_SETUP_TABS_ENABLED' => 'true', 'PAYMENT_SCHOOL_SALES_SELLING_ENABLED' => null]);
    $r1b = p15aRunPhpSubprocess($codeDbFirst, ['PAYMENT_FEE_SETUP_TABS_ENABLED' => 'true']);
    p15aAssert(
        $r1a['exit'] === 0 && is_array($r1a['json'])
        && $r1a['json']['before_flag'] === true && $r1a['json']['after_flag'] === true && $r1a['json']['sidebar_has_tabs'] === true
        && $r1b['exit'] === 0 && is_array($r1b['json']) && $r1b['json']['flag'] === true && $r1b['json']['sidebar_has_tabs'] === true,
        'C-1 (a): OS env true enables Fee Setup tabs consistently before and after db_connect.php'
    );

    // Scenario (b): OS env unset + .env true -> true everywhere (both config-first and db-first!)
    file_put_contents($envPath, "# temp p15a test env\nPAYMENT_FEE_SETUP_TABS_ENABLED=\"true\"\nPAYMENT_SCHOOL_SALES_SELLING_ENABLED=\"true\"\n");
    $r2a = p15aRunPhpSubprocess($codeConfigFirst, ['PAYMENT_FEE_SETUP_TABS_ENABLED' => null, 'PAYMENT_SCHOOL_SALES_SELLING_ENABLED' => null]);
    $r2b = p15aRunPhpSubprocess($codeDbFirst, ['PAYMENT_FEE_SETUP_TABS_ENABLED' => null]);
    p15aAssert(
        $r2a['exit'] === 0 && is_array($r2a['json'])
        && $r2a['json']['before_flag'] === true && $r2a['json']['after_flag'] === true && $r2a['json']['sidebar_has_tabs'] === true
        && $r2a['json']['before_sales'] === true && $r2a['json']['after_sales'] === true
        && $r2b['exit'] === 0 && is_array($r2b['json']) && $r2b['json']['flag'] === true && $r2b['json']['sidebar_has_tabs'] === true,
        'C-1 (b): OS env unset + .env true enables Fee Setup tabs & School Sales before and after db_connect.php'
    );

    // Scenario (c): OS env false + .env true -> false everywhere (OS env precedence!)
    $r3a = p15aRunPhpSubprocess($codeConfigFirst, ['PAYMENT_FEE_SETUP_TABS_ENABLED' => 'false', 'PAYMENT_SCHOOL_SALES_SELLING_ENABLED' => 'false']);
    $r3b = p15aRunPhpSubprocess($codeDbFirst, ['PAYMENT_FEE_SETUP_TABS_ENABLED' => 'false']);
    p15aAssert(
        $r3a['exit'] === 0 && is_array($r3a['json'])
        && $r3a['json']['before_flag'] === false && $r3a['json']['after_flag'] === false && $r3a['json']['sidebar_has_tabs'] === false
        && $r3a['json']['before_sales'] === false && $r3a['json']['after_sales'] === false
        && $r3b['exit'] === 0 && is_array($r3b['json']) && $r3b['json']['flag'] === false && $r3b['json']['sidebar_has_tabs'] === false,
        'C-1 (c): OS env false overrides .env true (platform/HostForge env precedence preserved)'
    );

    // Scenario (d): unset everywhere -> false everywhere (fail-closed!)
    file_put_contents($envPath, "# temp p15a test env (empty)\n");
    $r4a = p15aRunPhpSubprocess($codeConfigFirst, ['PAYMENT_FEE_SETUP_TABS_ENABLED' => null, 'PAYMENT_SCHOOL_SALES_SELLING_ENABLED' => null]);
    $r4b = p15aRunPhpSubprocess($codeDbFirst, ['PAYMENT_FEE_SETUP_TABS_ENABLED' => null]);
    p15aAssert(
        $r4a['exit'] === 0 && is_array($r4a['json'])
        && $r4a['json']['before_flag'] === false && $r4a['json']['after_flag'] === false && $r4a['json']['sidebar_has_tabs'] === false
        && $r4b['exit'] === 0 && is_array($r4b['json']) && $r4b['json']['flag'] === false && $r4b['json']['sidebar_has_tabs'] === false,
        'C-1 (d): Unset in OS env and .env stays fail-closed (false)'
    );
} finally {
    if ($origEnvExisted) {
        file_put_contents($envPath, $origEnvBytes);
    } elseif (is_file($envPath)) {
        @unlink($envPath);
    }
}

// Verify .env.example & docker-compose.yml documentation/env forwarding
$envExample = (string) file_get_contents($root . '/modules/payment/.env.example');
p15aAssert(
    (bool) preg_match('/^PAYMENT_FEE_SETUP_TABS_ENABLED="?true"?\r?$/m', $envExample),
    'C-1: modules/payment/.env.example documents PAYMENT_FEE_SETUP_TABS_ENABLED=true'
);

$composeSrc = (string) file_get_contents($root . '/docker-compose.yml');
$hasWebGatewayFlag = (bool) preg_match('/^  web-gateway:\r?\n(?:(?!^  [a-z0-9_-]+:).*\r?\n)*?      PAYMENT_FEE_SETUP_TABS_ENABLED:\s*\$\{PAYMENT_FEE_SETUP_TABS_ENABLED:-true\}/m', $composeSrc);
$hasFeeCatFlag = (bool) preg_match('/^  svc-fee-catalogue:\r?\n(?:(?!^  [a-z0-9_-]+:).*\r?\n)*?      PAYMENT_FEE_SETUP_TABS_ENABLED:\s*\$\{PAYMENT_FEE_SETUP_TABS_ENABLED:-true\}/m', $composeSrc);
p15aAssert($hasWebGatewayFlag, 'C-1: docker-compose.yml passes PAYMENT_FEE_SETUP_TABS_ENABLED:-true to web-gateway');
p15aAssert($hasFeeCatFlag, 'C-1: docker-compose.yml passes PAYMENT_FEE_SETUP_TABS_ENABLED:-true to svc-fee-catalogue');

// Verify SystemHealthService::readiness() both WITH config.php and STANDALONE without config.php
$healthCheckCode = static function (bool $loadConfig) use ($rootSlash, $srv): string {
    $cfgLine = $loadConfig ? "require '{$rootSlash}/config/config.php';" : '';
    $host = addslashes($srv['host']);
    $port = (int) $srv['port'];
    $user = addslashes($srv['user']);
    $pass = addslashes($srv['pass']);
    return <<<PHP
{$cfgLine}
require '{$rootSlash}/modules/payment/includes/SystemHealthService.php';
\$pdo = new PDO('mysql:host={$host};port={$port};charset=utf8mb4', '{$user}', '{$pass}', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
\$res = SystemHealthService::readiness(\$pdo, \$pdo, 'SMS2');
echo json_encode(\$res);
PHP;
};

$hOnCfg = p15aRunPhpSubprocess($healthCheckCode(true), ['PAYMENT_FEE_SETUP_TABS_ENABLED' => 'true']);
p15aAssert(
    $hOnCfg['exit'] === 0 && is_array($hOnCfg['json'])
    && ($hOnCfg['json']['http_status'] ?? 0) === 200
    && ($hOnCfg['json']['body']['status'] ?? '') === 'ready'
    && ($hOnCfg['json']['body']['fee_setup_tabs_enabled'] ?? null) === true
    && !array_key_exists('fee_setup_tabs_warning', (array) ($hOnCfg['json']['body'] ?? [])),
    'C-1: SystemHealthService::readiness() (with config.php, flag=true) returns 200 ready with fee_setup_tabs_enabled=true and no warning'
);

$hOffCfg = p15aRunPhpSubprocess($healthCheckCode(true), ['PAYMENT_FEE_SETUP_TABS_ENABLED' => 'false']);
p15aAssert(
    $hOffCfg['exit'] === 0 && is_array($hOffCfg['json'])
    && ($hOffCfg['json']['http_status'] ?? 0) === 200
    && ($hOffCfg['json']['body']['status'] ?? '') === 'ready'
    && ($hOffCfg['json']['body']['fee_setup_tabs_enabled'] ?? null) === false
    && ($hOffCfg['json']['body']['fee_setup_tabs_warning'] ?? '') === 'FEE_SETUP_TABS_DISABLED_WHILE_LEGACY_FROZEN',
    'C-1: SystemHealthService::readiness() (with config.php, flag=false) keeps HTTP 200 ready and emits non-fatal fee_setup_tabs_warning'
);

$hOffStandalone = p15aRunPhpSubprocess($healthCheckCode(false), ['PAYMENT_FEE_SETUP_TABS_ENABLED' => 'false']);
$hOnStandalone = p15aRunPhpSubprocess($healthCheckCode(false), ['PAYMENT_FEE_SETUP_TABS_ENABLED' => 'true']);
p15aAssert(
    $hOffStandalone['exit'] === 0 && is_array($hOffStandalone['json'])
    && ($hOffStandalone['json']['http_status'] ?? 0) === 200
    && ($hOffStandalone['json']['body']['fee_setup_tabs_enabled'] ?? null) === false
    && ($hOffStandalone['json']['body']['fee_setup_tabs_warning'] ?? '') === 'FEE_SETUP_TABS_DISABLED_WHILE_LEGACY_FROZEN'
    && $hOnStandalone['exit'] === 0 && is_array($hOnStandalone['json'])
    && ($hOnStandalone['json']['body']['fee_setup_tabs_enabled'] ?? null) === true,
    'C-1: SystemHealthService::readiness() works cleanly standalone without config.php loaded'
);

// ============================================================================
// PART 2 (C-2) & PART 3 (H-2): Fresh Empty MariaDB 11.8.8 DB + Real D-4 Users
// ============================================================================
$freshDb = 'p15a_fresh_pay_test';
$feeCatUser = 'p15a_svc_fee_catalogue';
$finCoreUser = 'p15a_svc_financial_core';
$svcSecret = 'P15a_D4_Secret_482910!';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$connectFreshAs = static function (string $user, string $pass) use ($srv, $freshDb): PDO {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $freshDb),
        $user,
        $pass,
        academicTestPdoOptions()
    );
    academicTestApplySession($pdo);
    return $pdo;
};

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$freshDb}`");
    $rootPdo->exec("CREATE DATABASE `{$freshDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $runSqlFile($freshDb, $root . '/modules/payment/database/staging_payment_schema.sql');

    $freshRootPdo = $connectFreshAs($srv['user'], $srv['pass']);

    // C-2: Verify academic_calendar_lock (1) is seeded immediately on fresh import
    $lockIds = $freshRootPdo->query('SELECT lock_id FROM academic_calendar_lock')->fetchAll(PDO::FETCH_COLUMN);
    p15aAssert(
        count($lockIds) === 1 && (int) $lockIds[0] === 1,
        'C-2: Fresh staging_payment_schema.sql seeds academic_calendar_lock with lock_id = 1'
    );

    // C-2: Execute real AcademicTermService createYear / createTerm / openTerm on fresh empty DB
    $actor = [
        'user_id' => 991501,
        'user_name' => 'P15A Fresh Install Admin',
        'role_key' => 'accounting_admin',
        'permissions' => ['fee.manage', 'fee.activate', 'academic_term.manage'],
        'ip_address' => '127.0.0.1',
        'user_agent' => 'P15A-Suite',
    ];
    $freshOutbox = new PaymentAuditOutboxService($freshRootPdo, null);
    $freshMutation = new SchoolSalesCatalogMutationInfrastructure($freshRootPdo, $freshOutbox);
    $freshTerms = new AcademicTermService(
        $freshRootPdo,
        $freshMutation,
        $freshOutbox,
        new BillingTermActivityReader($freshRootPdo),
        new P15aNoCloseBlockers()
    );

    $freshFlowOk = false;
    try {
        $ayRes = $freshTerms->createYear(CatalogCorrelationId::generate(), [
            'ay_code' => '2026-2027',
            'start_date' => '2026-06-01',
            'end_date' => '2027-05-31',
            'description' => 'Fresh DB install AY',
        ], $actor);
        $ayId = (int) $ayRes['result']['academic_year_id'];

        $termRes = $freshTerms->createTerm(CatalogCorrelationId::generate(), [
            'academic_year_id' => $ayId,
            'semester_type' => '1st',
            'term_name' => '1st Semester 2026-2027',
            'start_date' => '2026-08-01',
            'end_date' => '2026-12-20',
        ], $actor);
        $termId = (int) $termRes['result']['academic_term_id'];
        $termRv = (int) $termRes['result']['row_version'];

        $openRes = $freshTerms->openTerm($termId, CatalogCorrelationId::generate(), [
            'row_version' => $termRv,
            'confirm' => true,
        ], $actor);
        $freshFlowOk = ($openRes['result']['status'] ?? '') === 'OPEN';
    } catch (Throwable $e) {
        echo "  [detail] Fresh DB AcademicTermService failed: {$e->getMessage()}\n";
    }
    p15aAssert($freshFlowOk, 'C-2: AcademicTermService createYear -> createTerm -> openTerm succeeds on fresh empty DB');

    // C-2: Verify additive migration file exists and runs cleanly twice (idempotency)
    $stageESql = $root . '/database/migrations/phase14/stage_e_fee_setup_hardening_additive.sql';
    $stageEExists = is_file($stageESql);
    p15aAssert($stageEExists, 'C-2: database/migrations/phase14/stage_e_fee_setup_hardening_additive.sql exists');
    if ($stageEExists) {
        $runSqlFile($freshDb, $stageESql);
        $runSqlFile($freshDb, $stageESql);
        $lockCountAfter = (int) $freshRootPdo->query('SELECT COUNT(*) FROM academic_calendar_lock WHERE lock_id = 1')->fetchColumn();
        p15aAssert($lockCountAfter === 1, 'C-2: stage_e_fee_setup_hardening_additive.sql executes idempotently twice');
    }

    // ------------------------------------------------------------------------
    // H-2: Provision disposable D-4 users mirroring d4-ten-service-db-users.sql
    // ------------------------------------------------------------------------
    $d4Sql = (string) file_get_contents($root . '/database/migrations/d4-ten-service-db-users.sql');
    $d4Stmts = [];
    foreach (explode(';', $d4Sql) as $rawStmt) {
        $clean = trim((string) preg_replace('/^\s*--.*$/m', '', $rawStmt));
        if ($clean === '') {
            continue;
        }
        $isFeeCat = str_contains($clean, "'svc_fee_catalogue'@");
        $isFinCore = str_contains($clean, "'svc_financial_core'@");
        if (!$isFeeCat && !$isFinCore) {
            continue;
        }
        $rewritten = str_replace(
            ['`payment_db`', "@'%'", "'svc_fee_catalogue'", "'svc_financial_core'"],
            ["`{$freshDb}`", "@'127.0.0.1'", "'{$feeCatUser}'", "'{$finCoreUser}'"],
            $clean
        );
        $rewritten = (string) preg_replace("/IDENTIFIED BY 'CHANGE_ME_[^']+'/i", "IDENTIFIED BY '{$svcSecret}'", $rewritten);
        $d4Stmts[] = $rewritten;
    }

    $rootPdo->exec("DROP USER IF EXISTS '{$feeCatUser}'@'127.0.0.1'");
    $rootPdo->exec("DROP USER IF EXISTS '{$finCoreUser}'@'127.0.0.1'");
    foreach ($d4Stmts as $stmt) {
        $rootPdo->exec($stmt);
    }
    $rootPdo->exec('FLUSH PRIVILEGES');
    p15aAssert(count($d4Stmts) >= 50, 'H-2: Provisioned disposable D-4 users from d4-ten-service-db-users.sql (' . count($d4Stmts) . ' statements)');

    // H-2 Positive (1): svc_fee_catalogue executes real AcademicTermService + FeeCatalogService + FeeScheduleVersionService writes
    $feeCatPdo = $connectFreshAs($feeCatUser, $svcSecret);
    $catOutbox = new PaymentAuditOutboxService($feeCatPdo, null);
    $catMutation = new SchoolSalesCatalogMutationInfrastructure($feeCatPdo, $catOutbox);
    $catTerms = new AcademicTermService(
        $feeCatPdo,
        $catMutation,
        $catOutbox,
        new P15aNoActivityReader(),
        new P15aNoCloseBlockers()
    );
    $catCatalog = new FeeCatalogService($feeCatPdo, $catMutation, $catOutbox);
    $catSchedule = new FeeScheduleVersionService($feeCatPdo, $catMutation, $catOutbox, new AdminProgramListScopeProvider($feeCatPdo));

    $catAyCid = CatalogCorrelationId::generate();
    $catGrpCid = CatalogCorrelationId::generate();
    $openTermId = $termId ?? 0;
    $d4FeeCatWriteOk = false;
    try {
        $d4Ay = $catTerms->createYear($catAyCid, [
            'ay_code' => '2027-2028',
            'start_date' => '2027-06-01',
            'end_date' => '2028-05-31',
        ], $actor)['result'];
        $catTerms->createTerm(CatalogCorrelationId::generate(), [
            'academic_year_id' => (int) $d4Ay['academic_year_id'],
            'semester_type' => '1st',
            'term_name' => '1st Semester 2027-2028',
            'start_date' => '2027-08-01',
            'end_date' => '2027-12-20',
        ], $actor);

        $d4Group = $catCatalog->createGroup($catGrpCid, [
            'category_code' => 'NON_ACADEMIC',
            'group_name' => 'P15A Laboratory Fees',
            'excluded_from_enrollment_priority' => false,
            'reason' => 'D-4 least-privilege verification',
        ], $actor)['result'];
        $d4Fee = $catCatalog->createBreakdown(CatalogCorrelationId::generate(), [
            'fee_catalog_group_id' => (int) $d4Group['fee_catalog_group_id'],
            'fee_name' => 'Computer Lab Fee',
            'reason' => 'D-4 least-privilege verification',
        ], $actor)['result'];

        $d4Draft = $catSchedule->createDraft(CatalogCorrelationId::generate(), [
            'academic_term_id' => $openTermId,
            'fee_catalog_group_id' => (int) $d4Group['fee_catalog_group_id'],
            'reason' => 'D-4 published schedule verification',
            'all_programs' => true,
            'programs' => [],
            'all_year_levels' => true,
            'year_levels' => [],
            'lines' => [
                [
                    'fee_id' => (int) $d4Fee['fee_id'],
                    'amount' => '1250.00',
                    'behavior' => 'Standard',
                    'programs' => null,
                    'year_levels' => null,
                ],
            ],
        ], $actor)['result'];

        $catSchedule->activate((int) $d4Draft['fee_group_version_id'], CatalogCorrelationId::generate(), [
            'row_version' => (int) $d4Draft['row_version'],
            'confirm' => true,
        ], $actor);

        $d4FeeCatWriteOk = true;
    } catch (Throwable $e) {
        echo "  [detail] svc_fee_catalogue write failed: {$e->getMessage()}\n";
    }
    p15aAssert($d4FeeCatWriteOk, 'H-2: svc_fee_catalogue executes AcademicTermService, FeeCatalogService & FeeScheduleVersionService writes');

    $auditCheck = $freshRootPdo->prepare('SELECT COUNT(*) FROM payment_audit_outbox WHERE correlation_id IN (?, ?)');
    $auditCheck->execute([$catAyCid, $catGrpCid]);
    p15aAssert(
        (int) $auditCheck->fetchColumn() === 2,
        'H-2: svc_fee_catalogue writes durable audit rows to payment_audit_outbox'
    );

    // H-2 Positive (2): svc_financial_core executes FeeSchedulePublishedReader::publishedSchedule() (LEFT JOIN fees)
    $finCorePdo = $connectFreshAs($finCoreUser, $svcSecret);
    $publishedOk = false;
    if ($openTermId > 0) {
        try {
            $reader = new FeeSchedulePublishedReader($finCorePdo);
            $sched = $reader->publishedSchedule($openTermId);
            $publishedOk = count($sched['groups'] ?? []) === 1
                && count($sched['groups'][0]['lines'] ?? []) === 1
                && ($sched['groups'][0]['lines'][0]['amount'] ?? '') === '1250.00'
                && ($sched['groups'][0]['lines'][0]['fee_code'] ?? '') !== '';
        } catch (Throwable $e) {
            echo "  [detail] svc_financial_core FeeSchedulePublishedReader failed: {$e->getMessage()}\n";
        }
    }
    p15aAssert($publishedOk, 'H-2: svc_financial_core reads published schedule via FeeSchedulePublishedReader (LEFT JOIN fees)');

    // H-2 Negative (1): svc_fee_catalogue DENIED INSERT INTO payments (SQLSTATE[42000] / 1142)
    $feeCatPaymentsDenied = false;
    try {
        $feeCatPdo->exec("INSERT INTO payments (student_id, amount_paid, payment_method, status) VALUES (1, 100.00, 'Cash', 'Completed')");
    } catch (PDOException $e) {
        $sqlState = (string) $e->getCode();
        $errNo = (int) ($e->errorInfo[1] ?? 0);
        $feeCatPaymentsDenied = ($sqlState === '42000' && $errNo === 1142);
    }
    p15aAssert($feeCatPaymentsDenied, 'H-2 Negative: svc_fee_catalogue denied INSERT INTO payments (SQLSTATE 42000 / 1142)');

    // H-2 Negative (2): svc_financial_core DENIED UPDATE fees (SQLSTATE[42000] / 1142)
    $finCoreFeesUpdateDenied = false;
    try {
        $finCorePdo->exec("UPDATE fees SET fee_name = 'Rogue Fee' WHERE fee_id = 1");
    } catch (PDOException $e) {
        $sqlState = (string) $e->getCode();
        $errNo = (int) ($e->errorInfo[1] ?? 0);
        $finCoreFeesUpdateDenied = ($sqlState === '42000' && $errNo === 1142);
    }
    p15aAssert($finCoreFeesUpdateDenied, 'H-2 Negative: svc_financial_core denied UPDATE fees (SQLSTATE 42000 / 1142)');

    echo "\nPhase 15A (Batch A) MariaDB 11.8.8 Regression Summary: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 0 : 1);
} finally {
    foreach ([$feeCatUser, $finCoreUser] as $u) {
        try {
            $rootPdo->exec("DROP USER IF EXISTS '{$u}'@'127.0.0.1'");
        } catch (Throwable) {
        }
    }
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$freshDb}`");
        $rootPdo->exec('FLUSH PRIVILEGES');
    } catch (Throwable) {
    }
}
