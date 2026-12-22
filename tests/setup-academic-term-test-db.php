<?php

declare(strict_types=1);

/*
 * FS-T4b: create the isolated test database `pms_payment_db_test` (local only).
 *
 * Schema only: legacy tables from a schema-only SQL file plus migrations A, B and C from this repository.
 * No data is copied. The schema file must come from `mysqldump --no-data --triggers --routines`;
 * the script refuses a file that contains INSERT statements, CREATE DATABASE, or USE.
 * Migration A's own guard names pms_payment_db, so the guard literal is rewritten to the test
 * database in memory only (exactly one replacement, checked). The repository files are unchanged.
 * Migration C (FS-T12) accepts pms_payment_db..._test natively and runs unchanged.
 *
 * Usage:
 *   ACADEMIC_TERM_TEST_PORT=3307 ACADEMIC_TERM_TEST_USER=root ACADEMIC_TERM_TEST_PASS=... \
 *   ACADEMIC_TERM_TEST_MYSQL="C:/xampp/mysql/bin/mysql.exe" \
 *   php tests/setup-academic-term-test-db.php --schema-file=PATH [--recreate]
 *
 * --recreate drops and recreates pms_payment_db_test only. No other database is ever dropped.
 */

require_once __DIR__ . '/helpers/academic-term-test-db.php';

$options = getopt('', ['schema-file:', 'recreate']);
$schemaFile = (string) ($options['schema-file'] ?? '');
if ($schemaFile === '' || !is_file($schemaFile)) {
    fwrite(STDERR, "Usage: php tests/setup-academic-term-test-db.php --schema-file=PATH [--recreate]\n");
    exit(2);
}
$schema = (string) file_get_contents($schemaFile);
if (preg_match('/^\s*INSERT\s+INTO\b/mi', $schema) || preg_match('/^\s*(CREATE\s+DATABASE|USE\s)/mi', $schema)) {
    fwrite(STDERR, "REFUSED: the schema file contains data or database-switching statements.\n");
    exit(2);
}

// Drop the legacy file's copies of the migration A and B tables; the migrations themselves create them.
// The fees table must be the pre-migration-B shape, because migration B alters it (FS-T6).
if (str_contains($schema, '`fee_catalog_group_id`')) {
    fwrite(STDERR, "REFUSED: the schema file already has migration B's fees columns. Use a schema dump taken before FS-T6.\n");
    exit(2);
}
$sections = preg_split('/(?=^--\s*\R-- Table structure for table `)/m', $schema);
$kept = array_filter($sections, fn(string $s): bool => !preg_match(
    '/^--\s*\R-- Table structure for table `(academic_|fee_catalog_groups`|fee_group_version|fee_breakdown_line|fee_program_codes`)/m', $s));
$legacySchema = implode('', $kept);

$server = academicTestServer();
$admin = new PDO("mysql:host={$server['host']};port={$server['port']};charset=utf8mb4", $server['user'], $server['pass'], academicTestPdoOptions());
$exists = $admin->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
$exists->execute([ACADEMIC_TERM_TEST_DB]);
if ((int) $exists->fetchColumn() > 0) {
    if (!array_key_exists('recreate', $options)) {
        fwrite(STDERR, 'REFUSED: ' . ACADEMIC_TERM_TEST_DB . " already exists. Use --recreate to rebuild it.\n");
        exit(2);
    }
    $admin->exec('DROP DATABASE `' . ACADEMIC_TERM_TEST_DB . '`');
}
$admin->exec('CREATE DATABASE `' . ACADEMIC_TERM_TEST_DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');

function runMysql(string $sql, string $label): string
{
    $server = academicTestServer();
    $mysql = (string) (getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql');
    $env = getenv();
    $env['MYSQL_PWD'] = $server['pass'];
    $cmd = [$mysql, '-h', $server['host'], '-P', $server['port'], '-u', $server['user'], '--table',
        '--default-character-set=utf8mb4', ACADEMIC_TERM_TEST_DB];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env, ['bypass_shell' => true]);
    if (!is_resource($proc)) throw new RuntimeException("Cannot start mysql for $label.");
    // Same session sql_mode as production (default), so schema load, migration A, and validation
    // run under strict rules. ACADEMIC_TERM_TEST_SQL_MODE=SERVER keeps the server default.
    $mode = academicTestSqlMode();
    if ($mode !== null) fwrite($pipes[0], "SET SESSION sql_mode = '" . str_replace("'", '', $mode) . "';\n");
    fwrite($pipes[0], "SET SESSION time_zone = '" . ACADEMIC_TERM_SESSION_TIME_ZONE . "';\n");
    fwrite($pipes[0], $sql);
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($proc) !== 0) throw new RuntimeException("$label failed: " . trim($err));
    return $out;
}

/** Point a repository migration file at the test database, in memory only. */
function forTestDb(string $path): string
{
    $sql = (string) file_get_contents($path);
    $count = 0;
    $sql = str_replace("DATABASE() <> 'pms_payment_db' THEN", "DATABASE() <> '" . ACADEMIC_TERM_TEST_DB . "' THEN", $sql, $count);
    if ($count !== 1) throw new RuntimeException("Expected one database guard in $path, found $count.");
    return $sql;
}

$migrations = ROOT_PATH . '/modules/payment/database/migrations';
runMysql($legacySchema, 'legacy schema');
$pdo = academicTestPdo();
$legacyTables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")->fetchColumn();
echo "Legacy schema loaded: $legacyTables tables, no data.\n";
runMysql(forTestDb("$migrations/fee-setup-v2-terms-preflight.sql"), 'migration A preflight');
runMysql(forTestDb("$migrations/fee-setup-v2-terms-migration.sql"), 'migration A');
$validation = runMysql(forTestDb("$migrations/fee-setup-v2-terms-validation.sql"), 'migration A validation');
preg_match('/\|\s+(\d+)\s+\|\s+(\d+)\s+\|\s+(\d+)\s+\|/', $validation, $m);
echo 'Migration A validation: ' . ($m ? "{$m[2]}/{$m[1]} passed, {$m[3]} failed" : 'no summary') . "\n";
// FS-T6: migration B (catalogue and versions), with the same in-memory guard rewrite.
runMysql(forTestDb("$migrations/fee-setup-v2-catalog-preflight.sql"), 'migration B preflight');
runMysql(forTestDb("$migrations/fee-setup-v2-catalog-migration.sql"), 'migration B');
$validationB = runMysql(forTestDb("$migrations/fee-setup-v2-catalog-validation.sql"), 'migration B validation');
preg_match('/\|\s+(\d+)\s+\|\s+(\d+)\s+\|\s+(\d+)\s+\|/', $validationB, $mb);
echo 'Migration B validation: ' . ($mb ? "{$mb[2]}/{$mb[1]} passed, {$mb[3]} failed" : 'no summary') . "\n";
// FS-T12: migration C (billing snapshot, One-Time ledger, RESTRICT). Its guard accepts pms_payment_db..._test
// databases natively, so the file is run unchanged.
runMysql((string) file_get_contents("$migrations/billing-schedule-snapshot-preflight.sql"), 'migration C preflight');
runMysql((string) file_get_contents("$migrations/billing-schedule-snapshot-migration.sql"), 'migration C');
$validationC = runMysql((string) file_get_contents("$migrations/billing-schedule-snapshot-validation.sql"), 'migration C validation');
preg_match('/\|\s+(\d+)\s+\|\s+(\d+)\s+\|\s+(\d+)\s+\|/', $validationC, $mc);
echo 'Migration C validation: ' . ($mc ? "{$mc[2]}/{$mc[1]} passed, {$mc[3]} failed" : 'no summary') . "\n";
echo trim(runMysql((string) file_get_contents(__DIR__ . '/fixtures/academic-term-test-db-preflight.sql'), 'test DB preflight')) . "\n";
$total = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")->fetchColumn();
echo 'READY: ' . ACADEMIC_TERM_TEST_DB . " with $total tables.\n";
