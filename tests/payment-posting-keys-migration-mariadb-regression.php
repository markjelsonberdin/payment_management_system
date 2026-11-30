<?php
declare(strict_types=1);
/*
 * S0-2c regression (pms_payment_db_test only): the dev-only migration payment-posting-keys-*.sql (owner decision C-2).
 *
 *   1. the guard of every script refuses a database that is neither pms_payment_db nor pms_payment_db..._test
 *      (run against information_schema, where nothing can be created anyway)
 *   2. the migration refuses when it is already applied, and changes nothing
 *   3. the rollback refuses while a key row exists (it never deletes ledger facts) and changes nothing
 *   4. the rollback works when the table is empty: the table and its two triggers are gone, nothing else changed
 *   5. preflight -> migration -> validation again from the repository files (validation: every check passes)
 *   6. AC-30.12: UPDATE and DELETE are refused; the primary key, the one-key-per-payment UNIQUE, the foreign key
 *      (RESTRICT) and the concern key CHECK refuse bad rows (inside one transaction, rolled back)
 *   6b. the test kit's safety net: the start-of-test check fails closed on a missing or a changed trigger, and a
 *      trigger swap interrupted by a fatal error or exit() (helpers/ledger-posting-key-swap-crash-worker.php) is
 *      restored by the kit's shutdown handler
 *   7. end state: the table, the two triggers, no rows
 * Step 5 re-applies the migration from the file, so a migration file that lost a trigger fails this test (mutation M4).
 * The scripts run through the mysql/mariadb client (they use DELIMITER): ACADEMIC_TERM_TEST_MYSQL is its path.
 * Fixture rows are synthetic ("S02C-MIG") and removed. The dev database pms_payment_db is never touched.
 * Exit: 0 PASS, 77 NOT RUN (prints "SKIP: <reason>"), anything else FAIL.
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... ACADEMIC_TERM_TEST_MYSQL=... \
 *        php tests/payment-posting-keys-migration-mariadb-regression.php
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/ledger-posting-key-test-kit.php';
if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(77);
}
$client = (string) getenv('ACADEMIC_TERM_TEST_MYSQL');
if ($client === '') {
    fwrite(STDERR, "REFUSED: ACADEMIC_TERM_TEST_MYSQL (path of the mysql/mariadb client) is required to run the migration scripts.\n");
    exit(2);
}
$migrations = ROOT_PATH . '/modules/payment/database/migrations';
$checks = 0;
function pk(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

/** @return array{code:int,out:string,err:string} */
function pkRun(string $script, string $database): array
{
    global $client, $migrations;
    $server = academicTestServer();
    $env = getenv();
    $env['MYSQL_PWD'] = $server['pass'];
    $cmd = [$client, '-h', $server['host'], '-P', $server['port'], '-u', $server['user'], '--table', '--default-character-set=utf8mb4', $database];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env, ['bypass_shell' => true]);
    if (!is_resource($proc)) throw new RuntimeException("Cannot start the client for $script.");
    // A refused script stops the client at the guard, before it has read the whole file: that broken pipe is expected.
    @fwrite($pipes[0], (string) file_get_contents("$migrations/payment-posting-keys-$script.sql"));
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['code' => proc_close($proc), 'out' => $out, 'err' => $err];
}

/** Every table and trigger name of the test database except the new table and its triggers, and the money row counts. */
function pkFootprint(PDO $pdo): array
{
    return [
        'tables' => array_map('strval', $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()
            AND table_name <> 'payment_posting_keys' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN)),
        'triggers' => array_map('strval', $pdo->query("SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema = DATABASE()
            AND event_object_table <> 'payment_posting_keys' ORDER BY trigger_name")->fetchAll(PDO::FETCH_COLUMN)),
        'rows' => array_map('intval', $pdo->query('SELECT (SELECT COUNT(*) FROM payments), (SELECT COUNT(*) FROM payment_allocations),
            (SELECT COUNT(*) FROM billing), (SELECT COUNT(*) FROM billing_items), (SELECT COUNT(*) FROM payment_concerns),
            (SELECT COUNT(*) FROM payment_allocation_selections), (SELECT COUNT(*) FROM payment_selection_items)')->fetch(PDO::FETCH_NUM)),
    ];
}

function pkTriggers(PDO $pdo): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()
        AND event_object_table = 'payment_posting_keys'")->fetchColumn();
}

function pkRows(PDO $pdo): int
{
    return (int) $pdo->query('SELECT COUNT(*) FROM payment_posting_keys')->fetchColumn();
}

/** Creates one student/billing and two Payment Concern payments; returns the ids. */
function pkFixture(PDO $pdo): array
{
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (990981, 'S02C-MIG-1', 'S02C-MIG Student', 'BSIT', '1', 'Enrolled')");
    $fx['student'] = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO billing (student_id, billing_type, academic_year, semester, total_amount) VALUES (?, 'Assessment', '2190-2191', '1st', '100.00')")->execute([$fx['student']]);
    $fx['billing'] = (int) $pdo->lastInsertId();
    foreach ([1, 2] as $n) {
        $pdo->prepare("INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, payment_channel, reference_number, payment_status, payment_date, verified_at)
            VALUES (?, ?, 990821, 'Payment Concern', 'Bank Transfer', '10.00', 'Bank', ?, 'Verified', CURDATE(), CURRENT_TIMESTAMP)")
            ->execute([$fx['student'], $fx['billing'], "S02C-MIG-$n"]);
        $fx['payment' . $n] = (int) $pdo->lastInsertId();
    }
    return $fx;
}

function pkRemoveFixture(PDO $pdo): void
{
    $students = array_map('intval', $pdo->query("SELECT student_id FROM students WHERE student_number LIKE 'S02C-MIG-%'")->fetchAll(PDO::FETCH_COLUMN));
    if ($students === []) return;
    $in = implode(',', $students);
    $payments = array_map('intval', $pdo->query("SELECT payment_id FROM payments WHERE student_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN));
    if ($payments !== []) {
        ledgerPostingKeyTestDelete($pdo, $payments);
        $pdo->exec('DELETE FROM payments WHERE payment_id IN (' . implode(',', $payments) . ')');
    }
    $pdo->exec("DELETE FROM billing WHERE student_id IN ($in)");
    $pdo->exec("DELETE FROM students WHERE student_id IN ($in)");
}

/** Expects a PDOException with one of $codes (MariaDB error numbers). */
function pkRefused(PDO $pdo, string $sql, array $codes, string $message): void
{
    try {
        $pdo->exec($sql);
    } catch (PDOException $e) {
        $code = (int) ($e->errorInfo[1] ?? 0);
        pk(in_array($code, $codes, true), "$message (got error $code: " . substr($e->getMessage(), 0, 140) . ')');
        return;
    }
    pk(false, "$message (nothing was refused)");
}

$pdo = academicTestPdo();
$identity = $pdo->query('SELECT DATABASE() AS db, VERSION() AS version')->fetch();
echo "Server {$identity['version']}, database {$identity['db']}\n";
$failed = false;
$validationSummary = '';
try {
    pkRemoveFixture($pdo);
    ledgerPostingKeyAssertTriggers($pdo);
    pk(pkRows($pdo) === 0, 'start: the migration is applied and payment_posting_keys is empty');
    $footprint = pkFootprint($pdo);

    // 1. The guard of every script refuses another database.
    foreach (['preflight', 'migration', 'validation', 'rollback'] as $script) {
        $r = pkRun($script, 'information_schema');
        pk($r['code'] !== 0 && str_contains($r['err'], 'refused: target must be pms_payment_db or a pms_payment_db..._test database'),
            "guard: the $script script refuses information_schema (exit {$r['code']})");
    }

    // 2. Already applied -> refused, nothing changed.
    $r = pkRun('migration', ACADEMIC_TERM_TEST_DB);
    pk($r['code'] !== 0 && str_contains($r['err'], 'already applied'), 'the migration refuses when it is already applied');
    pk(pkFootprint($pdo) === $footprint && pkTriggers($pdo) === 2, 'the refused migration changed nothing');
    $r = pkRun('preflight', ACADEMIC_TERM_TEST_DB);
    pk($r['code'] !== 0 && str_contains($r['err'], 'already exists'), 'the preflight stops when the table already exists');

    // 3. The rollback refuses while a ledger row exists.
    $fx = pkFixture($pdo);
    $pdo->prepare("INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES (?, 'CONCERN', ?)")->execute(['concern:990981', $fx['payment1']]);
    $r = pkRun('rollback', ACADEMIC_TERM_TEST_DB);
    pk($r['code'] !== 0 && str_contains($r['err'], 'holds ledger rows'), 'the rollback refuses while a key row exists');
    pk(ledgerPostingKeyTableExists($pdo) && pkTriggers($pdo) === 2 && ledgerPostingKeyRead($pdo, $fx['payment1']) === ['concern:990981', 'CONCERN'],
        'the refused rollback changed nothing (table, triggers and the row are still there)');
    pkRemoveFixture($pdo);
    pk(pkFootprint($pdo) === $footprint && pkRows($pdo) === 0, 'the fixture is removed (test-only trigger swap); nothing else changed');

    // 4. The rollback works when the table is empty.
    $r = pkRun('rollback', ACADEMIC_TERM_TEST_DB);
    pk($r['code'] === 0 && str_contains($r['out'], 'ROLLED BACK'), 'the rollback runs when the table is empty');
    pk(!ledgerPostingKeyTableExists($pdo) && pkTriggers($pdo) === 0 && pkFootprint($pdo) === $footprint,
        'after the rollback the table and its two triggers are gone and nothing else changed');
    $r = pkRun('rollback', ACADEMIC_TERM_TEST_DB);
    pk($r['code'] !== 0 && str_contains($r['err'], 'not present'), 'a second rollback refuses (not applied)');

    // 5. Preflight -> migration -> validation from the repository files.
    $r = pkRun('preflight', ACADEMIC_TERM_TEST_DB);
    pk($r['code'] === 0 && str_contains($r['out'], 'READY'), 'the preflight is READY on the rolled-back database');
    $r = pkRun('migration', ACADEMIC_TERM_TEST_DB);
    pk($r['code'] === 0 && str_contains($r['out'], 'APPLIED'), 'the migration applies again');
    $r = pkRun('validation', ACADEMIC_TERM_TEST_DB);
    preg_match('/\|\s+(\d+)\s+\|\s+(\d+)\s+\|\s+(\d+)\s+\|/', $r['out'], $m);
    $validationSummary = $m ? "{$m[2]}/{$m[1]} passed, {$m[3]} failed" : 'no summary';
    pk($r['code'] === 0 && $m && $m[1] === $m[2] && $m[3] === '0' && str_contains($r['out'], 'S0-2c validation | PASS'),
        "the validation passes every check ($validationSummary)" . ($r['code'] !== 0 ? ': ' . trim($r['err']) : ''));
    pk(pkFootprint($pdo) === $footprint && pkRows($pdo) === 0, 'the migration changed no existing table, trigger or row');
    ledgerPostingKeyAssertTriggers($pdo);
    pk(true, 'the re-applied triggers are exactly the migration ones');

    // 6. AC-30.12 and the keys, in one transaction that is rolled back.
    $pdo->beginTransaction();
    $fx = pkFixture($pdo);
    [$p1, $p2] = [$fx['payment1'], $fx['payment2']];
    $pdo->exec("INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('concern:990981', 'CONCERN', $p1)");
    pkRefused($pdo, "UPDATE payment_posting_keys SET posting_key = 'concern:990982' WHERE payment_id = $p1", [1644], 'AC-30.12 UPDATE of a key is refused');
    pkRefused($pdo, "DELETE FROM payment_posting_keys WHERE payment_id = $p1", [1644], 'AC-30.12 DELETE of a key is refused');
    pkRefused($pdo, "DELETE FROM payments WHERE payment_id = $p1", [1451], 'the payment of a key cannot be deleted (FK RESTRICT)');
    pkRefused($pdo, "UPDATE payments SET payment_id = 4294967280 WHERE payment_id = $p1", [1451], 'the payment id of a key cannot change (FK RESTRICT)');
    pkRefused($pdo, "INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('concern:990983', 'CONCERN', 4294967290)", [1452], 'a key needs an existing payment (FK)');
    pkRefused($pdo, "INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('concern:990981', 'CONCERN', $p2)", [1062], 'a key is used once (PK)');
    pkRefused($pdo, "INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('concern:990984', 'CONCERN', $p1)", [1062], 'a payment has one key (UNIQUE)');
    foreach (['concern:0', 'concern:', 'concern:01', 'concern:12a', 'CONCERN:12', 'concern: 12', 'concern:12 ', 'receipt:12'] as $bad) {
        pkRefused($pdo, 'INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES (' . $pdo->quote($bad) . ", 'CONCERN', $p2)", [4025],
            "the concern key CHECK refuses " . json_encode($bad));
    }
    pkRefused($pdo, "INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('concern:990985', 'REFUND', $p2)", [1265], 'an unknown posting source is refused (ENUM, strict mode)');
    pkRefused($pdo, "INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES (NULL, 'CONCERN', $p2)", [1048], 'a key cannot be NULL');
    $pdo->exec("INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('pi_S02C-MIG-any-text', 'GATEWAY', $p2)");
    pk(ledgerPostingKeyRead($pdo, $p2) === ['pi_S02C-MIG-any-text', 'GATEWAY'], 'a GATEWAY key is not bound by the concern pattern (the CHECK applies to CONCERN only)');
    $pdo->rollBack();
    pk(pkFootprint($pdo) === $footprint && pkRows($pdo) === 0, 'the rolled-back checks left no row');

    // 6b. The test kit's safety net: fail closed on a missing or a changed trigger; restore at shutdown.
    $kitRefuses = static function (PDO $pdo, string $expect): bool {
        try {
            ledgerPostingKeyAssertTriggers($pdo);
        } catch (RuntimeException $e) {
            return str_contains($e->getMessage(), $expect);
        }
        return false;
    };
    $original = $pdo->query('SHOW CREATE TRIGGER `trg_ppk_no_delete`')->fetch(PDO::FETCH_ASSOC);
    $pdo->exec('DROP TRIGGER `trg_ppk_no_delete`');
    $missingRefused = $kitRefuses($pdo, 'missing: trg_ppk_no_delete');
    $pdo->exec((string) $original['SQL Original Statement']);
    pk($missingRefused, 'the start-of-test check fails closed when a trigger is missing (trg_ppk_no_delete)');
    $original = $pdo->query('SHOW CREATE TRIGGER `trg_ppk_no_update`')->fetch(PDO::FETCH_ASSOC);
    $pdo->exec('DROP TRIGGER `trg_ppk_no_update`');
    $pdo->exec("CREATE TRIGGER trg_ppk_no_update BEFORE UPDATE ON payment_posting_keys FOR EACH ROW
        BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S02C-MIG changed text'; END");
    $changedRefused = $kitRefuses($pdo, 'changed: trg_ppk_no_update');
    $pdo->exec('DROP TRIGGER `trg_ppk_no_update`');
    $pdo->exec((string) $original['SQL Original Statement']);
    pk($changedRefused, 'the start-of-test check fails closed when a trigger body differs from the migration (trg_ppk_no_update)');
    ledgerPostingKeyAssertTriggers($pdo);
    pk(true, 'the triggers are exactly the migration ones again');
    foreach (['fatal', 'exit'] as $mode) {
        $proc = proc_open([PHP_BINARY, __DIR__ . '/helpers/ledger-posting-key-swap-crash-worker.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $restored = true;
        try {
            ledgerPostingKeyAssertTriggers($pdo);
        } catch (RuntimeException) {
            $restored = false;
        }
        pk($code !== 0 && str_contains($out, 'DROPPED 2') && str_contains($err, 'restored at shutdown') && $restored,
            "a key swap interrupted by $mode (exit $code, after 2 triggers were dropped) is restored by the shutdown handler, exactly as in the migration");
    }
} catch (Throwable $e) {
    echo 'ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (line ' . $e->getLine() . ")\n";
    $failed = true;
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    try {
        if (ledgerPostingKeyTableExists($pdo)) pkRemoveFixture($pdo);
    } catch (Throwable $e) {
        echo 'CLEAN-UP ERROR: ' . $e->getMessage() . "\n";
        $failed = true;
    }
    // Leave the test database usable: if a failure happened after the rollback, apply the migration again.
    if (!ledgerPostingKeyTableExists($pdo)) {
        $r = pkRun('migration', ACADEMIC_TERM_TEST_DB);
        echo 'RE-APPLIED after a failure: exit ' . $r['code'] . "\n";
        $failed = true;
    }
}

// 7. End state.
$table = ledgerPostingKeyTableExists($pdo);
$triggers = pkTriggers($pdo);
$rows = $table ? pkRows($pdo) : -1;
$left = (int) $pdo->query("SELECT COUNT(*) FROM students WHERE student_number LIKE 'S02C-MIG-%'")->fetchColumn();
echo ($table && $triggers === 2 && $rows === 0 && $left === 0 ? 'CLEAN' : 'NOT CLEAN') . ': payment_posting_keys ' . ($table ? 'present' : 'MISSING') . ", $triggers of 2 triggers, $rows rows, $left fixture students left\n";
if ($failed || !$table || $triggers !== 2 || $rows !== 0 || $left !== 0) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks S0-2c migration checks on {$identity['db']} ({$identity['version']}); validation $validationSummary.\n";
