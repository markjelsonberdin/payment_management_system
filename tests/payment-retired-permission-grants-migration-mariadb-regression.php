<?php
declare(strict_types=1);

/*
 * RBAC-EV: migration test for database/migrations/payment-retired-permission-grants-*.sql (owner decision RE-2 = C).
 *
 * Runs the real SQL files with the mariadb/mysql client, exactly as an operator would, against the local Core TEST
 * database (default pms_core_db_ui_test). Proves:
 *   G1-G4  guard refusals: a Payment database, a wrong database name holding a role_permissions copy, no database;
 *          nothing is created or changed where it refuses
 *   A1     already applied -> refused, nothing changed
 *   M1-M6  on a target set widened with synthetic rows (alias, case/trailing-space variant, several roles) and
 *          near-miss rows that are NOT targets: exactly the target rows are removed and backed up, the near-miss and
 *          every other row are unchanged, copied = deleted, the validation passes 8/8
 *   R1-R4  rollback refuses when the backup is incomplete (a row removed) or changed (a value altered), or when a
 *          retired row exists again; nothing is changed by a refusal
 *   R5     rollback restores every row exactly (id, role_key, module_key, granted, updated_at) and drops the backup
 *   R6     rollback after a migration that stopped before its delete drops only the empty backup table
 * The database is left as it was found (role_permissions and the backup rows compared at the end; synthetic rows use
 * ids 990001-990008 and are removed). Uses the ACADEMIC_TERM_TEST_* connection settings of the suite (same local
 * server and client); RBAC_EV_CORE_TEST_DB may name the Core test database (pms_core_db_ui_test or pms_core_db).
 * Exit 0 = PASS, 77 = NOT RUN (settings missing), anything else = FAIL.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(2);
}

$host = getenv('ACADEMIC_TERM_TEST_HOST') ?: '';
$port = getenv('ACADEMIC_TERM_TEST_PORT') ?: '';
$user = getenv('ACADEMIC_TERM_TEST_USER');
$pass = (string) (getenv('ACADEMIC_TERM_TEST_PASS') ?: '');
$client = (string) (getenv('ACADEMIC_TERM_TEST_MYSQL') ?: '');
$coreDb = getenv('RBAC_EV_CORE_TEST_DB') ?: 'pms_core_db_ui_test';
$paymentDb = 'pms_payment_db_test';
if ($host === '' || $port === '' || $user === false || $client === '') {
    echo "SKIP: ACADEMIC_TERM_TEST_HOST/PORT/USER/MYSQL are not set. No database access was attempted.\n";
    exit(77);
}
if (preg_match('#^/([a-zA-Z])/(.*)$#', $client, $m)) $client = strtoupper($m[1]) . ':/' . $m[2];
if (!is_file($client)) {
    echo "SKIP: the mariadb client $client does not exist. No database access was attempted.\n";
    exit(77);
}
if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
    fwrite(STDERR, "REFUSED: the test server must be local.\n");
    exit(2);
}
if (!in_array($coreDb, ['pms_core_db_ui_test', 'pms_core_db'], true)) {
    fwrite(STDERR, "REFUSED: RBAC_EV_CORE_TEST_DB must be pms_core_db_ui_test or pms_core_db.\n");
    exit(2);
}

const MIG_DIR = __DIR__ . '/../database/migrations/';
const SYNTHETIC_IDS = [990001, 990002, 990003, 990004, 990005, 990006, 990007, 990008];
const RETIRED_KEYS = ['billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve', 'payment.managed_bulk_approve'];

$checks = 0;
$failures = [];
function migCheck(bool $ok, string $id, string $message): void
{
    global $checks, $failures;
    $checks++;
    if (!$ok) $failures[] = "[$id] $message";
}

/** Runs one script file with the client; returns [exit code, output]. */
function runSql(?string $database, string $file, string $prefix = ''): array
{
    global $client, $host, $port, $user, $pass;
    $args = [$client, '-h' . $host, '-P' . $port, '-u' . $user, '--table'];
    if ($pass !== '') $args[] = '-p' . $pass;
    if ($database !== null) $args[] = $database;
    // Files, not pipes: on Windows a client that writes while the test still writes its input would deadlock.
    $in = tempnam(sys_get_temp_dir(), 'rbacev');
    $outFile = tempnam(sys_get_temp_dir(), 'rbacev');
    file_put_contents($in, $prefix . "\n" . file_get_contents(MIG_DIR . $file));
    $proc = proc_open($args, [0 => ['file', $in, 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $outFile, 'a']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('cannot start the mariadb client');
    $rc = proc_close($proc);
    $out = (string) file_get_contents($outFile);
    @unlink($in);
    @unlink($outFile);
    return [$rc, $out];
}

function pdoFor(string $database): PDO
{
    global $host, $port, $user, $pass;
    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4", (string) $user, $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION', time_zone = '+08:00'");
    return $pdo;
}

function rpRows(PDO $pdo): array
{
    return $pdo->query('SELECT id, role_key, module_key, granted, updated_at FROM role_permissions ORDER BY id')->fetchAll();
}

function backupExists(PDO $pdo): bool
{
    return (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_retired_grant_backup'")->fetchColumn() === 1;
}

function backupRows(PDO $pdo): array
{
    return backupExists($pdo)
        ? $pdo->query('SELECT id, role_key, module_key, granted, updated_at FROM payment_retired_grant_backup ORDER BY id')->fetchAll()
        : [];
}

function isTarget(string $key): bool
{
    return in_array(strtolower(rtrim($key, ' ')), RETIRED_KEYS, true);
}

function setLine(string $out): ?string
{
    return preg_match('/(SET @rbac_ev_pf_target_rows = [^|]*;)/', $out, $m) ? trim($m[1]) : null;
}

$core = null;
$initialRp = $initialBackup = null;
$initialApplied = false;
try {
    $exists = pdoFor('information_schema')->prepare('SELECT COUNT(*) FROM schemata WHERE schema_name = ?');
    $exists->execute([$coreDb]);
    if ((int) $exists->fetchColumn() !== 1) {
        echo "SKIP: the Core test database $coreDb does not exist on this server (set RBAC_EV_CORE_TEST_DB). No change was made.\n";
        exit(77);
    }
    $core = pdoFor($coreDb);
    $identity = $core->query('SELECT DATABASE() db, VERSION() v')->fetch();
    $initialRp = rpRows($core);
    $initialApplied = backupExists($core);
    $initialBackup = backupRows($core);
    if (array_intersect(array_column($initialRp, 'id'), SYNTHETIC_IDS) !== []) {
        fwrite(STDERR, "REFUSED: role_permissions already holds a row with a synthetic test id (990001-990008).\n");
        exit(2);
    }

    // ------------------------------------------------------------ G: guard refusals
    $payment = pdoFor($paymentDb);
    $paymentTablesBefore = (int) $payment->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
    foreach (['preflight', 'migration', 'validation', 'rollback'] as $step) {
        [$rc, $out] = runSql($paymentDb, "payment-retired-permission-grants-$step.sql", "SET @rbac_ev_pf_target_rows = 0, @rbac_ev_pf_target_checksum = 'x', @rbac_ev_pf_other_rows = 0, @rbac_ev_pf_other_checksum = 'x';");
        migCheck($rc !== 0 && str_contains($out, 'refused: target must be the local Core database'), 'G1', "$step on the Payment database $paymentDb must be refused by the name guard");
    }
    migCheck((int) $payment->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn() === $paymentTablesBefore
        && !backupExists($payment), 'G1', 'nothing was created in the Payment database');

    $probe = 'rbac_ev_guard_probe_test';
    $core->exec("DROP DATABASE IF EXISTS `$probe`");
    $core->exec("CREATE DATABASE `$probe`");
    $core->exec("CREATE TABLE `$probe`.role_permissions LIKE `$coreDb`.role_permissions");
    $core->exec("INSERT INTO `$probe`.role_permissions (id, role_key, module_key, granted, updated_at) SELECT id, role_key, 'billing.bulk.approve', 1, NOW() FROM `$coreDb`.role_permissions ORDER BY id LIMIT 1");
    [$rc, $out] = runSql($probe, 'payment-retired-permission-grants-migration.sql');
    $probePdo = pdoFor($probe);
    migCheck($rc !== 0 && str_contains($out, 'refused: target must be the local Core database'), 'G2', 'a wrong database name holding a role_permissions copy must be refused');
    migCheck(!backupExists($probePdo) && (int) $probePdo->query('SELECT COUNT(*) FROM role_permissions')->fetchColumn() === 1, 'G2', 'nothing changed in the wrong-name database');
    $probePdo = null;
    $core->exec("DROP DATABASE `$probe`");
    [$rc, $out] = runSql(null, 'payment-retired-permission-grants-migration.sql');
    migCheck($rc !== 0 && str_contains($out, 'refused: target must be the local Core database'), 'G3', 'no database selected must be refused');
    [$rc, $out] = runSql(null, 'payment-retired-permission-grants-rollback.sql');
    migCheck($rc !== 0 && str_contains($out, 'refused'), 'G4', 'rollback with no database selected must be refused');
    migCheck(rpRows($core) === $initialRp && backupRows($core) === $initialBackup, 'G', 'the Core test database is unchanged by the refusals');

    // ------------------------------------------------------------ A: already applied
    if (!$initialApplied) {
        [$rc, $out] = runSql($coreDb, 'payment-retired-permission-grants-migration.sql');
        migCheck($rc === 0, 'A0', "precondition: apply the migration once ($out)");
    }
    $appliedRp = rpRows($core);
    $appliedBackup = backupRows($core);
    [$rc, $out] = runSql($coreDb, 'payment-retired-permission-grants-migration.sql');
    migCheck($rc !== 0 && str_contains($out, 'already applied'), 'A1', 'a second migration run must be refused as already applied');
    migCheck(rpRows($core) === $appliedRp && backupRows($core) === $appliedBackup, 'A1', 'the refused re-run changed nothing');

    // Back to "not applied", the state the synthetic scenario starts from.
    [$rc, $out] = runSql($coreDb, 'payment-retired-permission-grants-rollback.sql');
    migCheck($rc === 0 && str_contains($out, 'RESTORED'), 'R0', 'rollback of the existing application restores its rows');
    migCheck(!backupExists($core), 'R0', 'rollback dropped the backup table');

    // ------------------------------------------------------------ M: exact rows removed and backed up
    $core->exec("INSERT INTO role_permissions (id, role_key, module_key, granted, updated_at) VALUES
        (990001, 'accounting_officer', 'payment.verify', 0, '2026-11-01 08:00:01'),
        (990002, 'cashier', 'ar.manage', 1, '2026-11-01 08:00:02'),
        (990003, 'mis_admin', 'payment.managed_bulk_approve', 1, '2026-11-01 08:00:03'),
        (990004, 'accounting_officer', 'Billing.Bulk.Approve ', 1, '2026-11-01 08:00:04'),
        (990005, 'student', 'payment.reconciliation.exception.approve', 1, '2026-11-01 08:00:05'),
        (990006, 'cashier', 'payment.verify.bank', 1, '2026-11-01 08:00:06'),
        (990007, 'accounting_officer', 'ar.managed', 1, '2026-11-01 08:00:07'),
        (990008, 'mis_admin', 'xbilling.bulk.approve', 1, '2026-11-01 08:00:08')");
    $before = rpRows($core);
    $expectedTargets = array_values(array_filter($before, static fn(array $r): bool => isTarget((string) $r['module_key'])));
    $expectedOthers = array_values(array_filter($before, static fn(array $r): bool => !isTarget((string) $r['module_key'])));
    migCheck(count($expectedTargets) >= 6, 'M0', 'scenario holds the original target row(s) plus five synthetic targets');

    [$rc, $pf] = runSql($coreDb, 'payment-retired-permission-grants-preflight.sql');
    $set = setLine($pf);
    migCheck($rc === 0 && $set !== null && str_contains($set, '@rbac_ev_pf_target_rows = ' . count($expectedTargets) . ','), 'M1', 'preflight READY and counts every target row');
    migCheck((bool) preg_match('/not byte-exact[^\n]*\|\s+1 \|/', $pf), 'M1', 'preflight reports the one case/trailing-space variant');

    [$rc, $out] = runSql($coreDb, 'payment-retired-permission-grants-migration.sql');
    $n = count($expectedTargets);
    migCheck($rc === 0 && (bool) preg_match("/\| APPLIED \|[^\n]*\|\s+$n \|\s+$n \|\s+$n \|/", $out), 'M2', "migration APPLIED with $n target, $n copied, $n deleted ($out)");
    $after = rpRows($core);
    migCheck($after === $expectedOthers, 'M3', 'role_permissions now holds exactly the non-target rows, unchanged (near-miss rows kept)');
    migCheck(backupRows($core) === $expectedTargets, 'M4', 'the backup holds exactly the target rows with identical values');
    migCheck(count(array_filter($after, static fn(array $r): bool => in_array((int) $r['id'], [990006, 990007, 990008], true))) === 3, 'M5', 'the three near-miss rows are still present');

    [$rc, $out] = runSql($coreDb, 'payment-retired-permission-grants-validation.sql', (string) $set);
    migCheck($rc === 0 && str_contains($out, '8/8'), 'M6', "validation passes 8/8 ($out)");
    [$rc, $out] = runSql($coreDb, 'payment-retired-permission-grants-validation.sql');
    migCheck($rc !== 0 && str_contains($out, 'preflight values are not set'), 'M6', 'validation refuses without the preflight values');

    // ------------------------------------------------------------ R: rollback refusals, then exact restore
    $backupBefore = backupRows($core);
    $removed = $core->query('SELECT * FROM payment_retired_grant_backup WHERE id = 990002')->fetch();
    $core->exec('DELETE FROM payment_retired_grant_backup WHERE id = 990002');
    [$rc, $out] = runSql($coreDb, 'payment-retired-permission-grants-rollback.sql');
    migCheck($rc !== 0 && str_contains($out, 'backup is incomplete or changed (' . ($n - 1) . " of $n rows"), 'R1', 'rollback refuses when a backup row is missing, and says why');
    migCheck(rpRows($core) === $expectedOthers && backupExists($core), 'R1', 'the refused rollback changed nothing');
    $ins = $core->prepare('INSERT INTO payment_retired_grant_backup (id, role_key, module_key, granted, updated_at, backed_up_at) VALUES (?, ?, ?, ?, ?, ?)');
    $ins->execute([$removed['id'], $removed['role_key'], $removed['module_key'], $removed['granted'], $removed['updated_at'], $removed['backed_up_at']]);
    migCheck(backupRows($core) === $backupBefore, 'R1', 'test repaired the backup');

    $core->exec('UPDATE payment_retired_grant_backup SET granted = 1 - granted WHERE id = 990001');
    [$rc, $out] = runSql($coreDb, 'payment-retired-permission-grants-rollback.sql');
    migCheck($rc !== 0 && str_contains($out, 'checksum different'), 'R2', 'rollback refuses when a backed-up value was changed');
    migCheck(rpRows($core) === $expectedOthers, 'R2', 'the refused rollback changed nothing');
    $core->exec('UPDATE payment_retired_grant_backup SET granted = 1 - granted WHERE id = 990001');
    migCheck(backupRows($core) === $backupBefore, 'R2', 'test repaired the backup');

    $core->exec("INSERT INTO role_permissions (id, role_key, module_key, granted, updated_at) VALUES (990009, 'cashier', 'payment.verify', 1, '2026-11-01 08:00:09')");
    [$rc, $out] = runSql($coreDb, 'payment-retired-permission-grants-rollback.sql');
    migCheck($rc !== 0 && str_contains($out, 'exist again'), 'R3', 'rollback refuses when a retired row exists again');
    $core->exec('DELETE FROM role_permissions WHERE id = 990009');
    migCheck(rpRows($core) === $expectedOthers && backupRows($core) === $backupBefore, 'R3', 'nothing changed by the refusal');

    [$rc, $out] = runSql($coreDb, 'payment-retired-permission-grants-rollback.sql');
    migCheck($rc === 0 && (bool) preg_match("/\| RESTORED \|\s+$n \|/", $out), 'R5', "rollback RESTORED $n rows ($out)");
    migCheck(rpRows($core) === $before, 'R5', 'role_permissions equals the pre-migration rows exactly (id, role, key, granted, updated_at)');
    migCheck(!backupExists($core), 'R5', 'the backup table was dropped after a complete restore');

    // R6: a migration that stopped before its delete leaves an empty backup; rollback only drops it.
    $sum = $core->query("SELECT COUNT(*) n, SHA2(COALESCE(GROUP_CONCAT(CONCAT_WS(CHAR(31), id, role_key, module_key, granted, DATE_FORMAT(updated_at, '%Y-%m-%d %H:%i:%s')) ORDER BY id SEPARATOR '\\n'), ''), 256) s
        FROM role_permissions WHERE CONVERT(LOWER(RTRIM(module_key)) USING utf8mb4) COLLATE utf8mb4_bin IN ('" . implode("','", RETIRED_KEYS) . "')")->fetch();
    $core->exec("CREATE TABLE payment_retired_grant_backup (id INT UNSIGNED NOT NULL, role_key VARCHAR(40) NOT NULL, module_key VARCHAR(60) NOT NULL,
        granted TINYINT(1) NOT NULL, updated_at DATETIME NOT NULL, backed_up_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='RBAC-EV retired grant backup;rows={$sum['n']};sha256={$sum['s']}'");
    [$rc, $out] = runSql($coreDb, 'payment-retired-permission-grants-rollback.sql');
    migCheck($rc === 0 && str_contains($out, 'NOTHING WAS DELETED'), 'R6', 'rollback of a stopped migration reports that nothing was deleted');
    migCheck(rpRows($core) === $before && !backupExists($core), 'R6', 'rows unchanged and the empty backup dropped');
} catch (Throwable $e) {
    $failures[] = 'unexpected ' . get_class($e) . ': ' . $e->getMessage();
} finally {
    // Leave the database as found: remove the synthetic rows, then re-apply the migration if it was applied before.
    $restored = 'not attempted';
    if ($core instanceof PDO && $initialRp !== null) {
        try {
            $core->exec('DELETE FROM role_permissions WHERE id IN (' . implode(',', SYNTHETIC_IDS) . ', 990009)');
            if (backupExists($core)) $core->exec('DELETE FROM payment_retired_grant_backup WHERE id IN (' . implode(',', SYNTHETIC_IDS) . ')');
            if ($initialApplied && !backupExists($core)) runSql($coreDb, 'payment-retired-permission-grants-migration.sql');
            if (!$initialApplied && backupExists($core)) runSql($coreDb, 'payment-retired-permission-grants-rollback.sql');
            $same = rpRows($core) === $initialRp && backupRows($core) === $initialBackup;
            $restored = $same ? 'yes' : 'NO';
            if (!$same) $failures[] = '[END] the Core test database was not left as found; restore role_permissions from the backup';
        } catch (Throwable $e) {
            $restored = 'NO (' . $e->getMessage() . ')';
            $failures[] = '[END] restore failed: ' . $e->getMessage();
        }
    }
    echo "STATE LEFT AS FOUND: $restored\n";
}

if ($failures !== []) {
    foreach ($failures as $f) echo "FAIL: $f\n";
    echo 'FAIL: ' . count($failures) . " of $checks retired-grant migration checks failed.\n";
    exit(1);
}
echo "PASS: $checks retired-permission-grants migration checks on {$identity['db']} ({$identity['v']}): guards, already applied, exact rows, validation 8/8, rollback refusals and exact restore.\n";
exit(0);
