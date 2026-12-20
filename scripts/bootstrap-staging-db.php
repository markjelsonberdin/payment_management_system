<?php
declare(strict_types=1);

/**
 * Isolated Staging / Test Database Bootstrapper (CLI-ONLY).
 *
 * Loads base Core + complete Phase 1–6 Payment schemas (zero PII) and Stage A RBAC grants,
 * then optionally seeds 6 synthetic role accounts for HostForge Staging UAT.
 *
 * SAFETY LOCKS:
 * - Refuses non-CLI execution.
 * - Refuses APP_ENV !== 'staging' && APP_ENV !== 'test'.
 * - Refuses live production database names ('pms_core_db', 'payment_db').
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$appEnv = strtolower(trim((string) (getenv('APP_ENV') ?: '')));
if (!in_array($appEnv, ['staging', 'test'], true)) {
    fwrite(STDERR, "REFUSED: bootstrap-staging-db.php only runs when APP_ENV is 'staging' or 'test' (got '{$appEnv}').\n");
    exit(1);
}

$coreHost = trim((string) (getenv('SMS2_DB_HOST') ?: getenv('DB_HOST') ?: '127.0.0.1'));
$corePort = trim((string) (getenv('SMS2_DB_PORT') ?: getenv('DB_PORT') ?: '3306'));
$coreDb   = trim((string) (getenv('SMS2_DB_DATABASE') ?: getenv('DB_NAME') ?: ''));
$coreUser = trim((string) (getenv('SMS2_DB_USER') ?: getenv('DB_USER') ?: 'root'));
$corePass = (string) (getenv('SMS2_DB_PASS') !== false ? getenv('SMS2_DB_PASS') : (getenv('DB_PASS') ?: ''));

$payHost  = trim((string) (getenv('PAYMENT_DB_HOST') ?: $coreHost));
$payPort  = trim((string) (getenv('PAYMENT_DB_PORT') ?: $corePort));
$payDb    = trim((string) (getenv('PAYMENT_DB_DATABASE') ?: getenv('PAYMENT_DB_NAME') ?: ''));
$payUser  = trim((string) (getenv('PAYMENT_DB_USER') ?: $coreUser));
$payPass  = (string) (getenv('PAYMENT_DB_PASS') !== false ? getenv('PAYMENT_DB_PASS') : $corePass);

$forbidden = ['pms_core_db', 'payment_db', 'pms_payment_db', 'sms2_db', 'crad_db'];
if ($coreDb === '' || $payDb === '' || in_array(strtolower($coreDb), $forbidden, true) || in_array(strtolower($payDb), $forbidden, true)) {
    fwrite(STDERR, "REFUSED: target database names ('{$coreDb}', '{$payDb}') must be non-empty isolated staging/test schemas.\n");
    exit(1);
}

$root = dirname(__DIR__);

function makePdo(string $host, string $port, string $db, string $user, string $pass): PDO
{
    $dsn = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => true,
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
    ]);
    $pdo->exec("SET time_zone = '+08:00'");
    return $pdo;
}

function execDrained(PDO $pdo, string $sql): void
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute();
    do {
        if ($stmt->columnCount() > 0) {
            $stmt->fetchAll();
        }
    } while ($stmt->nextRowset());
    $stmt->closeCursor();
}

/**
 * Parses a MariaDB SQL file supporting `DELIMITER` directives and executes each statement via PDO.
 */
function runSqlFile(PDO $pdo, string $path, bool $ignoreExistsErrors = false): int
{
    if (!is_file($path)) {
        throw new RuntimeException("SQL file not found: {$path}");
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        throw new RuntimeException("Unable to read SQL file: {$path}");
    }

    $delimiter = ';';
    $buffer = '';
    $executed = 0;

    foreach ($lines as $rawLine) {
        $trimmed = ltrim($rawLine);
        if ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '#')) {
            continue;
        }
        if (preg_match('/^DELIMITER\s+(\S+)\s*$/i', trim($rawLine), $m)) {
            $delimiter = $m[1];
            continue;
        }

        $buffer .= $rawLine . "\n";
        $rtrimmed = rtrim($buffer);
        if (str_ends_with($rtrimmed, $delimiter)) {
            $stmtSql = trim(substr($rtrimmed, 0, -strlen($delimiter)));
            $buffer = '';
            if ($stmtSql === '') {
                continue;
            }
            try {
                execDrained($pdo, $stmtSql);
                $executed++;
            } catch (PDOException $e) {
                $code = (int) ($e->errorInfo[1] ?? 0);
                // 1050 table exists, 1060 duplicate column, 1061 duplicate key, 1062 duplicate entry, 1359 trigger exists
                if ($ignoreExistsErrors && in_array($code, [1050, 1060, 1061, 1062, 1359], true)) {
                    continue;
                }
                throw new RuntimeException("SQL error in " . basename($path) . " (errno {$code}): " . $e->getMessage() . "\nStatement: " . substr($stmtSql, 0, 220), 0, $e);
            }
        }
    }
    $leftover = trim($buffer);
    if ($leftover !== '') {
        try {
            execDrained($pdo, $leftover);
            $executed++;
        } catch (PDOException $e) {
            $code = (int) ($e->errorInfo[1] ?? 0);
            if (!$ignoreExistsErrors || !in_array($code, [1050, 1060, 1061, 1062, 1359], true)) {
                throw new RuntimeException("SQL error in " . basename($path) . " (errno {$code}): " . $e->getMessage(), 0, $e);
            }
        }
    }
    return $executed;
}

function tableExists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
    $stmt->execute([$table]);
    return (bool) $stmt->fetchColumn();
}

echo "=== SMS2 Staging DB Bootstrap (APP_ENV={$appEnv}) ===\n";
$corePdo = makePdo($coreHost, $corePort, $coreDb, $coreUser, $corePass);
$payPdo  = makePdo($payHost, $payPort, $payDb, $payUser, $payPass);

echo "Core DB connected:    {$coreDb} (" . $corePdo->query('SELECT VERSION()')->fetchColumn() . ")\n";
echo "Payment DB connected: {$payDb} (" . $payPdo->query('SELECT VERSION()')->fetchColumn() . ")\n";

// ------------------------------------------------------------------ 1. CORE DB SCHEMA + STAGE A GRANTS
if (!tableExists($corePdo, 'users')) {
    echo "Loading Core base schema (pms_core_schema.sql)...\n";
    $n = runSqlFile($corePdo, $root . '/database/pms_core_schema.sql', true);
    echo "  Executed {$n} statements.\n";
} else {
    echo "Core base schema already present; applying idempotent Stage A migrations...\n";
}

$coreMigrations = [
    'database/pms_core_audit_append_only.sql',
    'database/migrations/pms_core_password_history.sql',
    'modules/payment/database/migrations/payment_accounting_admin_role.sql',
    'modules/payment/database/migrations/payment_mis_admin_role_conversion.sql',
    'modules/payment/database/migrations/payment_accounting_manager_bulk_approval.sql',
    'database/migrations/payment_academic_term_manage_grant.sql',
    'database/migrations/payment_managed_billing_draft_revision_permission.sql',
    'database/migrations/payment_or03_billing_correction_permissions.sql',
    'database/migrations/payment_concern_granular_permissions.sql',
    'database/migrations/payment_reconciliation_granular_permissions.sql',
];
foreach ($coreMigrations as $rel) {
    $n = runSqlFile($corePdo, $root . '/' . $rel, true);
    echo "  Applied {$rel} ({$n} stmts)\n";
}

// ------------------------------------------------------------------ 2. PAYMENT DB COMPLETE SCHEMA
if (!tableExists($payPdo, 'service_event_outbox') || !tableExists($payPdo, 'payments')) {
    echo "Loading complete Phase 1-6 Payment schema (staging_payment_schema.sql)...\n";
    $n = runSqlFile($payPdo, $root . '/modules/payment/database/staging_payment_schema.sql', true);
    echo "  Executed {$n} statements.\n";
} else {
    echo "Payment Phase 1-6 schema already present.\n";
}

// Seed default non-secret configuration rows
$payPdo->exec("INSERT IGNORE INTO fee_policy_config (setting_key, setting_value, description) VALUES ('fee_policy', 'absorb_by_school', 'Default school fee policy')");
$payPdo->exec("INSERT IGNORE INTO payment_gateway_config (setting_key, setting_value, description) VALUES ('gateway_mode', 'test', 'PayMongo staging test mode')");
$payPdo->exec("INSERT IGNORE INTO ocr_service_config (setting_key, setting_value, description) VALUES ('ocr_enabled', '0', 'OCR paused by default (Manual Scan Only)')");
$payPdo->exec("INSERT IGNORE INTO payment_gateway_settings (setting_key, setting_value) VALUES ('fee_policy', 'absorb_by_school'), ('gateway_mode', 'test'), ('ocr_enabled', '0')");

// ------------------------------------------------------------------ 3. SEED 6 SYNTHETIC STAGING UAT ACCOUNTS
$userCount = (int) $corePdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
if ($userCount === 0 || in_array('--seed', $argv, true)) {
    $seedPass = trim((string) (getenv('STAGING_UAT_PASSWORD') ?: ''));
    if ($seedPass === '') {
        $seedPass = 'Stg#' . bin2hex(random_bytes(6)) . '9A!';
    }
    $hash = password_hash($seedPass, PASSWORD_BCRYPT);
    $accounts = [
        ['stg_mis_admin',  'stg.mis@staging.local',     'Staging MIS Admin',          'mis_admin',          null],
        ['stg_acct_admin', 'stg.admin@staging.local',   'Staging Accounting Admin',   'accounting_admin',   null],
        ['stg_acct_mgr',   'stg.manager@staging.local', 'Staging Accounting Manager', 'accounting_manager', null],
        ['stg_acct_off',   'stg.officer@staging.local', 'Staging Accounting Officer', 'accounting_officer', null],
        ['stg_cashier',    'stg.cashier@staging.local', 'Staging Cashier',            'cashier',            null],
        ['stg_student',    'stg.student@staging.local', 'Staging Student',            'student',            '2026-STG-0001'],
    ];
    $ins = $corePdo->prepare(
        "INSERT IGNORE INTO users (username, email, password_hash, full_name, role_key, student_id, status, must_change_password, password_changed_at)
         VALUES (?, ?, ?, ?, ?, ?, 'active', 0, NOW())"
    );
    foreach ($accounts as [$u, $e, $fn, $rk, $sid]) {
        $ins->execute([$u, $e, $hash, $fn, $rk, $sid]);
    }

    // Seed 1 synthetic student record in Payment DB
    $studentUserId = (int) $corePdo->query("SELECT id FROM users WHERE username = 'stg_student' LIMIT 1")->fetchColumn();
    $payPdo->prepare(
        "INSERT IGNORE INTO students (user_id, student_number, full_name, course, year_level, status)
         VALUES (?, '2026-STG-0001', 'Staging Student', 'BSIT', '1st Year', 'Enrolled')"
    )->execute([$studentUserId]);

    echo "Seeded 6 synthetic Staging UAT accounts (usernames: stg_mis_admin, stg_acct_admin, stg_acct_mgr, stg_acct_off, stg_cashier, stg_student).\n";
    echo "Generated one-time Staging UAT password: {$seedPass}\n";
}

$coreTbls = (int) $corePdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
$payTbls  = (int) $payPdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
$payTrgs  = (int) $payPdo->query('SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()')->fetchColumn();
echo "=== BOOTSTRAP COMPLETE: core_tables={$coreTbls} payment_tables={$payTbls} payment_triggers={$payTrgs} ===\n";
