<?php
declare(strict_types=1);
/*
 * S0-2b2a regression (pms_payment_db_test only): the dev-only migration payment-allocation-selection-*.sql.
 *
 *   1. the guard of every script refuses a database that is neither pms_payment_db nor pms_payment_db..._test
 *      (run against information_schema, where nothing can be created anyway)
 *   2. the migration refuses when it is already applied, and changes nothing
 *   3. the rollback refuses while a selection row exists (it never deletes ledger facts) and changes nothing
 *   4. the rollback works when the tables are empty: both tables and the five triggers are gone, nothing else changed
 *   5. preflight -> migration -> validation again from the repository files (validation: every check passes)
 *   6. AC-30.12: UPDATE and DELETE are refused on both tables; the CHECKs and foreign keys refuse bad rows
 *      (inside one transaction, rolled back)
 *   6b. the test kit's safety net: the start-of-test check fails closed on a missing or a changed trigger, and a
 *      trigger swap interrupted by a fatal error or exit() (helpers/ledger-selection-swap-crash-worker.php) is
 *      restored by the kit's shutdown handler
 *   7. end state: both tables, the five triggers, no rows
 * Step 5 re-applies the migration from the file, so a migration file that lost a trigger fails this test (mutation M4).
 * The scripts run through the mysql/mariadb client (they use DELIMITER): ACADEMIC_TERM_TEST_MYSQL is its path.
 * Fixture rows are synthetic ("S02B2A-MIG") and removed. The dev database pms_payment_db is never touched.
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... ACADEMIC_TERM_TEST_MYSQL=... \
 *        php tests/payment-allocation-selection-migration-mariadb-regression.php
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/ledger-selection-test-kit.php';
if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "NOT RUN: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(0);
}
$client = (string) getenv('ACADEMIC_TERM_TEST_MYSQL');
if ($client === '') {
    fwrite(STDERR, "REFUSED: ACADEMIC_TERM_TEST_MYSQL (path of the mysql/mariadb client) is required to run the migration scripts.\n");
    exit(2);
}
$migrations = ROOT_PATH . '/modules/payment/database/migrations';
$checks = 0;
function mg(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

/** @return array{code:int,out:string,err:string} */
function mgRun(string $script, string $database): array
{
    global $client, $migrations;
    $server = academicTestServer();
    $env = getenv();
    $env['MYSQL_PWD'] = $server['pass'];
    $cmd = [$client, '-h', $server['host'], '-P', $server['port'], '-u', $server['user'], '--table', '--default-character-set=utf8mb4', $database];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env, ['bypass_shell' => true]);
    if (!is_resource($proc)) throw new RuntimeException("Cannot start the client for $script.");
    // A refused script stops the client at the guard, before it has read the whole file: that broken pipe is expected.
    @fwrite($pipes[0], (string) file_get_contents("$migrations/payment-allocation-selection-$script.sql"));
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['code' => proc_close($proc), 'out' => $out, 'err' => $err];
}

/** Every table and trigger name of the test database except the two new tables and their triggers. */
function mgFootprint(PDO $pdo): array
{
    return [
        'tables' => array_map('strval', $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()
            AND table_name NOT IN ('payment_allocation_selections', 'payment_selection_items') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN)),
        'triggers' => array_map('strval', $pdo->query("SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema = DATABASE()
            AND event_object_table NOT IN ('payment_allocation_selections', 'payment_selection_items') ORDER BY trigger_name")->fetchAll(PDO::FETCH_COLUMN)),
        'rows' => array_map('intval', $pdo->query('SELECT (SELECT COUNT(*) FROM payments), (SELECT COUNT(*) FROM payment_allocations),
            (SELECT COUNT(*) FROM billing), (SELECT COUNT(*) FROM billing_items)')->fetch(PDO::FETCH_NUM)),
    ];
}

function mgSelectionTriggers(PDO $pdo): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()
        AND event_object_table IN ('payment_allocation_selections', 'payment_selection_items')")->fetchColumn();
}

/** Creates one committed student/billing/item/payment fixture; returns the ids. */
function mgFixture(PDO $pdo): array
{
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (990971, 'S02B2A-MIG-1', 'S02B2A-MIG Student', 'BSIT', '1', 'Enrolled')");
    $fx['student'] = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO fee_categories (category_name, priority_order, status) VALUES ('S02B2A-MIG category', 9, 'Active')");
    $fx['category'] = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO fees (fee_name, category_id, default_amount, is_required, status) VALUES ('S02B2A-MIG fee', ?, '0.00', 0, 'Inactive')")->execute([$fx['category']]);
    $fx['fee'] = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO billing (student_id, billing_type, academic_year, semester, total_amount) VALUES (?, 'Assessment', '2190-2191', '1st', '100.00')")->execute([$fx['student']]);
    $fx['billing'] = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount) VALUES (?, ?, 'S02B2A-MIG fee', 'Assessment', '100.00', '100.00')")
        ->execute([$fx['billing'], $fx['fee']]);
    $fx['item'] = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, cash_received, change_amount, payment_channel, reference_number, payment_status, payment_date, receipt_number, verified_at)
        VALUES (?, ?, 990811, 'Walk-in', 'Walk-in', '10.00', '10.00', '0.00', 'Cash', 'S02B2A-MIG-1', 'Verified', CURDATE(), 'S02B2A-MIG-1', CURRENT_TIMESTAMP)")
        ->execute([$fx['student'], $fx['billing']]);
    $fx['payment'] = (int) $pdo->lastInsertId();
    return $fx;
}

function mgRemoveFixture(PDO $pdo): void
{
    $students = array_map('intval', $pdo->query("SELECT student_id FROM students WHERE student_number LIKE 'S02B2A-MIG-%'")->fetchAll(PDO::FETCH_COLUMN));
    if ($students !== []) {
        $in = implode(',', $students);
        $payments = array_map('intval', $pdo->query("SELECT payment_id FROM payments WHERE student_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN));
        if ($payments !== []) {
            ledgerSelectionTestDelete($pdo, $payments);
            $pdo->exec('DELETE FROM payments WHERE payment_id IN (' . implode(',', $payments) . ')');
        }
        $pdo->exec("DELETE bi FROM billing_items bi JOIN billing b ON b.billing_id = bi.billing_id WHERE b.student_id IN ($in)");
        $pdo->exec("DELETE FROM billing WHERE student_id IN ($in)");
        $pdo->exec("DELETE FROM students WHERE student_id IN ($in)");
    }
    $pdo->exec("DELETE FROM fees WHERE fee_name = 'S02B2A-MIG fee'");
    $pdo->exec("DELETE FROM fee_categories WHERE category_name = 'S02B2A-MIG category'");
}

/** Expects a PDOException with one of $codes (MariaDB error numbers). */
function mgRefused(PDO $pdo, string $sql, array $codes, string $message): void
{
    try {
        $pdo->exec($sql);
    } catch (PDOException $e) {
        $code = (int) ($e->errorInfo[1] ?? 0);
        mg(in_array($code, $codes, true), "$message (got error $code: " . substr($e->getMessage(), 0, 140) . ')');
        return;
    }
    mg(false, "$message (nothing was refused)");
}

$pdo = academicTestPdo();
$identity = $pdo->query('SELECT DATABASE() AS db, VERSION() AS version')->fetch();
echo "Server {$identity['version']}, database {$identity['db']}\n";
$failed = false;
$validationSummary = '';
try {
    mgRemoveFixture($pdo);
    ledgerSelectionAssertTriggers($pdo);
    mg((int) $pdo->query('SELECT (SELECT COUNT(*) FROM payment_allocation_selections) + (SELECT COUNT(*) FROM payment_selection_items)')->fetchColumn() === 0,
        'start: the migration is applied and both tables are empty');
    $footprint = mgFootprint($pdo);

    // 1. The guard of every script refuses another database.
    foreach (['preflight', 'migration', 'validation', 'rollback'] as $script) {
        $r = mgRun($script, 'information_schema');
        mg($r['code'] !== 0 && str_contains($r['err'], 'refused: target must be pms_payment_db or a pms_payment_db..._test database'),
            "guard: the $script script refuses information_schema (exit {$r['code']})");
    }

    // 2. Already applied -> refused, nothing changed.
    $r = mgRun('migration', ACADEMIC_TERM_TEST_DB);
    mg($r['code'] !== 0 && str_contains($r['err'], 'already applied'), 'the migration refuses when it is already applied');
    mg(mgFootprint($pdo) === $footprint && mgSelectionTriggers($pdo) === 5, 'the refused migration changed nothing');

    // 3. The rollback refuses while a ledger row exists.
    $fx = mgFixture($pdo);
    $pdo->prepare("INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type) VALUES (?, 'CASHIER', 'SPECIFIC_ITEMS')")->execute([$fx['payment']]);
    $pdo->prepare('INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES (?, ?, 1)')->execute([$fx['payment'], $fx['item']]);
    $r = mgRun('rollback', ACADEMIC_TERM_TEST_DB);
    mg($r['code'] !== 0 && str_contains($r['err'], 'hold ledger rows'), 'the rollback refuses while a selection row exists');
    mg(ledgerSelectionTablesExist($pdo) && mgSelectionTriggers($pdo) === 5 && ledgerSelectionRead($pdo, $fx['payment'])['items'] === [$fx['item']],
        'the refused rollback changed nothing (tables, triggers and the row are still there)');
    mgRemoveFixture($pdo);
    mg(mgFootprint($pdo) === $footprint, 'the fixture is removed (test-only trigger swap); nothing else changed');

    // 4. The rollback works when the tables are empty.
    $r = mgRun('rollback', ACADEMIC_TERM_TEST_DB);
    mg($r['code'] === 0 && str_contains($r['out'], 'ROLLED BACK'), 'the rollback runs when both tables are empty');
    mg(!ledgerSelectionTablesExist($pdo) && mgSelectionTriggers($pdo) === 0 && mgFootprint($pdo) === $footprint,
        'after the rollback both tables and the five triggers are gone and nothing else changed');

    // 5. Preflight -> migration -> validation from the repository files.
    $r = mgRun('preflight', ACADEMIC_TERM_TEST_DB);
    mg($r['code'] === 0 && str_contains($r['out'], 'READY'), 'the preflight is READY on the rolled-back database');
    $r = mgRun('migration', ACADEMIC_TERM_TEST_DB);
    mg($r['code'] === 0 && str_contains($r['out'], 'APPLIED'), 'the migration applies again');
    $r = mgRun('validation', ACADEMIC_TERM_TEST_DB);
    preg_match('/\|\s+(\d+)\s+\|\s+(\d+)\s+\|\s+(\d+)\s+\|/', $r['out'], $m);
    $validationSummary = $m ? "{$m[2]}/{$m[1]} passed, {$m[3]} failed" : 'no summary';
    mg($r['code'] === 0 && $m && $m[1] === $m[2] && $m[3] === '0' && str_contains($r['out'], 'S0-2b2a validation | PASS'),
        "the validation passes every check ($validationSummary)" . ($r['code'] !== 0 ? ': ' . trim($r['err']) : ''));
    mg(mgFootprint($pdo) === $footprint, 'the migration changed no existing table, trigger or row');

    // 6. AC-30.12 and the keys, in one transaction that is rolled back.
    $pdo->beginTransaction();
    $fx = mgFixture($pdo);
    $pdo->exec("INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type) VALUES ({$fx['payment']}, 'CASHIER', 'SPECIFIC_ITEMS')");
    $pdo->exec("INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES ({$fx['payment']}, {$fx['item']}, 1)");
    mgRefused($pdo, "UPDATE payment_allocation_selections SET selection_type = 'ALL_OUTSTANDING' WHERE payment_id = {$fx['payment']}", [1644], 'AC-30.12 UPDATE of a selection is refused');
    mgRefused($pdo, "DELETE FROM payment_allocation_selections WHERE payment_id = {$fx['payment']}", [1644], 'AC-30.12 DELETE of a selection is refused');
    mgRefused($pdo, "UPDATE payment_selection_items SET `position` = 2 WHERE payment_id = {$fx['payment']}", [1644], 'AC-30.12 UPDATE of a selection item is refused');
    mgRefused($pdo, "DELETE FROM payment_selection_items WHERE payment_id = {$fx['payment']}", [1644], 'AC-30.12 DELETE of a selection item is refused');
    mgRefused($pdo, "DELETE FROM payments WHERE payment_id = {$fx['payment']}", [1451], 'the payment of a selection cannot be deleted (FK RESTRICT)');
    mgRefused($pdo, "DELETE FROM billing_items WHERE billing_item_id = {$fx['item']}", [1451], 'a selected billing item cannot be deleted (FK RESTRICT)');
    mgRefused($pdo, "INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type) VALUES (4294967290, 'CASHIER', 'ALL_OUTSTANDING')", [1452], 'a selection needs an existing payment (FK)');
    mgRefused($pdo, "INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES ({$fx['payment']}, 4294967290, 2)", [1452], 'a selection item needs an existing billing item (FK)');
    mgRefused($pdo, "INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES ({$fx['payment']}, {$fx['item']}, 2)", [1062], 'an item is listed once per selection (PK)');
    $pdo->exec("INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, payment_channel, reference_number, payment_status, payment_date, verified_at)
        VALUES ({$fx['student']}, {$fx['billing']}, 990811, 'Walk-in', 'Walk-in', '1.00', 'Cash', 'S02B2A-MIG-2', 'Verified', CURDATE(), CURRENT_TIMESTAMP)");
    $p2 = (int) $pdo->lastInsertId();
    mgRefused($pdo, "INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type) VALUES ($p2, 'CASHIER', 'LEGACY_CATEGORY')", [4025], 'LEGACY_CATEGORY without a category is refused (CHECK)');
    mgRefused($pdo, "INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type, category_id) VALUES ($p2, 'CASHIER', 'ALL_OUTSTANDING', {$fx['category']})", [4025], 'a target on ALL_OUTSTANDING is refused (CHECK)');
    $pdo->exec("INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type) VALUES ($p2, 'CASHIER', 'ALL_OUTSTANDING')");
    mgRefused($pdo, "INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES ($p2, {$fx['item']}, 1)", [1644], 'items exist only for a SPECIFIC_ITEMS selection (trigger)');
    $pdo->rollBack();
    mg(mgFootprint($pdo) === $footprint && (int) $pdo->query('SELECT (SELECT COUNT(*) FROM payment_allocation_selections) + (SELECT COUNT(*) FROM payment_selection_items)')->fetchColumn() === 0,
        'the rolled-back checks left no row');

    // 6b. The test kit's safety net (S0-2b2a follow-up). The start-of-test check fails closed on a missing or a changed
    //     trigger, and a swap interrupted by a fatal error or exit() is restored by the kit's shutdown handler.
    ledgerSelectionAssertTriggers($pdo);
    mg(true, 'the start-of-test check accepts the five migration triggers');
    $kitRefuses = static function (PDO $pdo, string $expect): bool {
        try {
            ledgerSelectionAssertTriggers($pdo);
        } catch (RuntimeException $e) {
            return str_contains($e->getMessage(), $expect);
        }
        return false;
    };
    $original = $pdo->query('SHOW CREATE TRIGGER `trg_psi_before_insert`')->fetch(PDO::FETCH_ASSOC);
    $pdo->exec('DROP TRIGGER `trg_psi_before_insert`');
    $missingRefused = $kitRefuses($pdo, 'missing: trg_psi_before_insert');
    $pdo->exec((string) $original['SQL Original Statement']);
    mg($missingRefused, 'the start-of-test check fails closed when a trigger is missing (trg_psi_before_insert)');
    $original = $pdo->query('SHOW CREATE TRIGGER `trg_psi_no_update`')->fetch(PDO::FETCH_ASSOC);
    $pdo->exec('DROP TRIGGER `trg_psi_no_update`');
    $pdo->exec("CREATE TRIGGER trg_psi_no_update BEFORE UPDATE ON payment_selection_items FOR EACH ROW
        BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S02B2A-MIG changed text'; END");
    $changedRefused = $kitRefuses($pdo, 'changed: trg_psi_no_update');
    $pdo->exec('DROP TRIGGER `trg_psi_no_update`');
    $pdo->exec((string) $original['SQL Original Statement']);
    mg($changedRefused, 'the start-of-test check fails closed when a trigger body differs from the migration (trg_psi_no_update)');
    ledgerSelectionAssertTriggers($pdo);
    mg(true, 'the triggers are exactly the migration ones again');
    foreach (['fatal', 'exit'] as $mode) {
        $proc = proc_open([PHP_BINARY, __DIR__ . '/helpers/ledger-selection-swap-crash-worker.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $restored = true;
        try {
            ledgerSelectionAssertTriggers($pdo);
        } catch (RuntimeException) {
            $restored = false;
        }
        mg($code !== 0 && str_contains($out, 'DROPPED 4') && str_contains($err, 'restored at shutdown') && $restored,
            "a swap interrupted by $mode (exit $code, after 4 triggers were dropped) is restored by the shutdown handler, exactly as in the migration");
    }
} catch (Throwable $e) {
    echo 'ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' (line ' . $e->getLine() . ")\n";
    $failed = true;
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    try {
        mgRemoveFixture($pdo);
    } catch (Throwable $e) {
        echo 'CLEAN-UP ERROR: ' . $e->getMessage() . "\n";
        $failed = true;
    }
    // Leave the test database usable: if a failure happened after the rollback, apply the migration again.
    if (!ledgerSelectionTablesExist($pdo)) {
        $r = mgRun('migration', ACADEMIC_TERM_TEST_DB);
        echo 'RE-APPLIED after a failure: exit ' . $r['code'] . "\n";
        $failed = true;
    }
}

// 7. End state.
$tables = ledgerSelectionTablesExist($pdo);
$triggers = mgSelectionTriggers($pdo);
$rows = $tables ? (int) $pdo->query('SELECT (SELECT COUNT(*) FROM payment_allocation_selections) + (SELECT COUNT(*) FROM payment_selection_items)')->fetchColumn() : -1;
$left = (int) $pdo->query("SELECT COUNT(*) FROM students WHERE student_number LIKE 'S02B2A-MIG-%'")->fetchColumn();
echo ($tables && $triggers === 5 && $rows === 0 && $left === 0 ? 'CLEAN' : 'NOT CLEAN') . ": selection tables " . ($tables ? 'present' : 'MISSING') . ", $triggers of 5 triggers, $rows rows, $left fixture students left\n";
if ($failed || !$tables || $triggers !== 5 || $rows !== 0 || $left !== 0) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks S0-2b2a migration checks on {$identity['db']} ({$identity['version']}); validation $validationSummary.\n";
