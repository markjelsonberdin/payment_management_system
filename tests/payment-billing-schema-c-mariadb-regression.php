<?php

declare(strict_types=1);

/*
 * FS-T12 (migration C) concurrency regression on the isolated test database (pms_payment_db_test).
 * The database rules themselves are covered by billing-schedule-snapshot-validation.sql (65 checks, rolled back).
 * This file checks that they hold between concurrent sessions:
 *
 *   1. Real two-process races, N rounds each: (a) both insert an Assessment billing for the same student-term;
 *      (b) both insert the same breakdown, one on the Assessment and one on the Adjustment billing of one student-term.
 *      Both commit. Exactly one wins each round; the other is refused by the database.
 *   2. Two sessions, one breakdown, two billings of one student-term (Assessment + Adjustment, review fix #1):
 *      the second session waits on the first and is refused after the first commits.
 *   3. Two sessions, One-Time ledger: a second CHARGE for the same student and breakdown (another item, another
 *      term) waits on the first session's uncommitted CHARGE. Ledger rows are never committed here: the ledger is
 *      append-only, so a committed test row could never be removed. Both sessions roll back.
 *
 * Fixtures are committed rows marked FS-T12-TEST and are removed at the start and end (billing rows have no
 * ledger rows, so RESTRICT allows the cleanup: items first, then billing).
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... php tests/payment-billing-schema-c-mariadb-regression.php [--rounds=20]
 */

if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/academic-term-test-db.php';
if (getenv('ACADEMIC_TERM_TEST_USER') === false) { echo "NOT RUN: ACADEMIC_TERM_TEST_* settings are not set.\n"; exit(0); }

$rounds = max(1, (int) (getopt('', ['rounds:'])['rounds'] ?? 20));
$checks = 0;
function c12(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) { echo "FAIL: $message\n"; exit(1); }
}
function c12Driver(callable $fn): ?int
{
    try { $fn(); return null; } catch (PDOException $e) { return (int) ($e->errorInfo[1] ?? 0); }
}

$pdo = academicTestPdo();
$version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
$snapshot = (string) ($pdo->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch()['Value'] ?? 'n/a');
c12((int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'one_time_fee_ledger'")->fetchColumn() === 1,
    'migration C is applied on the test database');

function c12Cleanup(PDO $pdo): void
{
    $ids = $pdo->query("SELECT student_id FROM students WHERE student_number LIKE 'FS-T12-TEST-%'")->fetchAll(PDO::FETCH_COLUMN);
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        $pdo->exec("DELETE bi FROM billing_items bi JOIN billing b ON b.billing_id = bi.billing_id WHERE b.student_id IN ($in)");
        $pdo->exec("DELETE FROM billing WHERE student_id IN ($in)");
        $pdo->exec("DELETE FROM students WHERE student_id IN ($in)");
    }
    $pdo->exec("DELETE FROM fees WHERE fee_code LIKE 'FS-T12-TEST-%'");
}
c12Cleanup($pdo);

$student = function (int $n) use ($pdo): int {
    $pdo->prepare("INSERT INTO students (user_id, student_number, full_name, course, year_level) VALUES (?, ?, ?, 'BSIT', '1')")
        ->execute([990300 + $n, "FS-T12-TEST-$n", "FS-T12-TEST student $n"]);
    return (int) $pdo->lastInsertId();
};
$pdo->prepare("INSERT INTO fees (fee_code, fee_name, default_amount) VALUES ('FS-T12-TEST-F1', 'FS-T12-TEST breakdown', '0.00')")->execute();
$feeId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO fees (fee_code, fee_name, default_amount) VALUES ('FS-T12-TEST-F2', 'FS-T12-TEST one-time', '0.00')")->execute();
$oneTimeFeeId = (int) $pdo->lastInsertId();

// -------------------------------------------------------------- 1. two-process races
$worker = __DIR__ . '/helpers/billing-schema-c-race-worker.php';
/** Start two workers at the same moment; @param list<list<string>> $argSets @return list<array{ok:bool,driver:?int}> */
$race = function (array $argSets) use ($worker): array {
    $start = sprintf('%.6f', microtime(true) + 0.35);
    $procs = []; $pipes = [];
    foreach ($argSets as $w => $args) {
        $procs[$w] = proc_open(array_merge([PHP_BINARY, $worker, $start], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$w], null, getenv());
    }
    $results = [];
    foreach ($procs as $w => $p) {
        $out = stream_get_contents($pipes[$w][1]); fclose($pipes[$w][1]); fclose($pipes[$w][2]); proc_close($p);
        $results[] = json_decode(trim((string) $out), true);
    }
    return $results;
};
$refusals = ['billing' => [], 'item' => []];
// 1a. Item 4: both insert an Assessment billing for the same student-term (no items, so only the billing key decides).
$raceStudent = $student(1);
for ($r = 1; $r <= $rounds; $r++) {
    $term = 990600 + $r;
    $results = $race([['billing', (string) $raceStudent, (string) $term], ['billing', (string) $raceStudent, (string) $term]]);
    $ok = array_values(array_filter($results, static fn($x) => is_array($x) && $x['ok'] === true));
    $no = array_values(array_filter($results, static fn($x) => is_array($x) && $x['ok'] === false));
    $billings = (int) $pdo->query("SELECT COUNT(*) FROM billing WHERE student_id = $raceStudent AND academic_term_id = $term")->fetchColumn();
    c12(count($ok) === 1 && count($no) === 1 && $billings === 1, "billing race round $r: exactly one assessment billing for the student-term (ok=" . count($ok) . ", billings=$billings)");
    $refusals['billing'][] = $no[0]['driver'];
}
// 1b. Review fix #1: both insert the same breakdown, one on the Assessment and one on the Adjustment billing of one student-term.
$raceStudentB = $student(4);
for ($r = 1; $r <= $rounds; $r++) {
    $term = 990900 + $r;
    $pdo->prepare("INSERT INTO billing (student_id, billing_type, academic_year, semester, academic_term_id) VALUES (?, 'Assessment', '2191-2192', '1st', ?)")->execute([$raceStudentB, $term]);
    $bA = (string) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO billing (student_id, billing_type, academic_year, semester, academic_term_id) VALUES (?, 'Adjustment', '2191-2192', '1st', ?)")->execute([$raceStudentB, $term]);
    $bB = (string) $pdo->lastInsertId();
    $results = $race([['item', $bA, (string) $raceStudentB, (string) $term, (string) $feeId, '11'], ['item', $bB, (string) $raceStudentB, (string) $term, (string) $feeId, '12']]);
    $ok = array_values(array_filter($results, static fn($x) => is_array($x) && $x['ok'] === true));
    $no = array_values(array_filter($results, static fn($x) => is_array($x) && $x['ok'] === false));
    $items = (int) $pdo->query("SELECT COUNT(*) FROM billing_items WHERE billing_student_id = $raceStudentB AND billing_academic_term_id = $term AND term_breakdown_key = $feeId")->fetchColumn();
    c12(count($ok) === 1 && count($no) === 1 && $items === 1, "item race round $r: exactly one charge of the breakdown across both billings (ok=" . count($ok) . ", items=$items)");
    $refusals['item'][] = $no[0]['driver'];
}
$refusalCodes = ['billing' => array_count_values(array_map('strval', $refusals['billing'])), 'item' => array_count_values(array_map('strval', $refusals['item']))];
foreach ($refusalCodes as $kind => $codes) {
    c12(array_diff(array_keys($codes), ['1062', '1213', '1020']) === [], "every losing $kind worker was refused by the database (1062 duplicate, or 1213/1020 conflict)");
}

// -------------------------------------------------------------- 2. two sessions, one breakdown, Assessment + Adjustment billing
$s2 = $student(2); $term2 = 990701;
$pdo->prepare("INSERT INTO billing (student_id, billing_type, academic_year, semester, academic_term_id) VALUES (?, 'Assessment', '2191-2192', '1st', ?)")->execute([$s2, $term2]);
$bAssess = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO billing (student_id, billing_type, academic_year, semester, academic_term_id) VALUES (?, 'Adjustment', '2191-2192', '1st', ?)")->execute([$s2, $term2]);
$bAdjust = (int) $pdo->lastInsertId();
$itemSql = "INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id,
        fee_breakdown_line_id, billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot,
        group_name_snapshot, behavior_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (?, ?, 'FS-T12-TEST breakdown', 'FS-T12 test', '120.50', '120.50', 1, ?, ?, ?, 'NON_ACADEMIC', 1, 'FS-T12-TEST group', ?, 1, 0)";
$a = academicTestPdo(); $b = academicTestPdo();
$b->exec('SET SESSION innodb_lock_wait_timeout = 2');
$a->beginTransaction(); $b->beginTransaction();
$a->prepare($itemSql)->execute([$bAssess, $feeId, 1, $s2, $term2, 'Standard']);
$t0 = microtime(true);
$first = c12Driver(fn() => $b->prepare($itemSql)->execute([$bAdjust, $feeId, 2, $s2, $term2, 'Standard']));
$waited = microtime(true) - $t0;
c12($first === 1205 && $waited >= 1.5, "second session waits on the first one's uncommitted item (got " . var_export($first, true) . sprintf(', waited %.1fs)', $waited));
$a->commit();
$second = c12Driver(fn() => $b->prepare($itemSql)->execute([$bAdjust, $feeId, 2, $s2, $term2, 'Standard']));
c12($second === 1062, 'after the first commit, the same breakdown on the Adjustment billing of that student-term is refused (got ' . var_export($second, true) . ')');
$b->rollBack();
c12((int) $pdo->query("SELECT COUNT(*) FROM billing_items WHERE billing_student_id = $s2 AND billing_academic_term_id = $term2 AND term_breakdown_key = $feeId")->fetchColumn() === 1,
    'exactly one charge of the breakdown for the student-term');

// -------------------------------------------------------------- 3. two sessions, One-Time ledger (never committed)
$s3 = $student(3);
$ids = [];
foreach ([990801, 990802] as $t) {
    $pdo->prepare("INSERT INTO billing (student_id, billing_type, academic_year, semester, academic_term_id) VALUES (?, 'Assessment', '2191-2192', '1st', ?)")->execute([$s3, $t]);
    $bid = (int) $pdo->lastInsertId();
    $pdo->prepare($itemSql)->execute([$bid, $oneTimeFeeId, 3, $s3, $t, 'One-Time']);
    $ids[] = (int) $pdo->lastInsertId();
}
$charge = "INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, charge_no, actor_user_id, correlation_id) VALUES (?, ?, 'CHARGE', ?, 1, 1, UUID())";
$a = academicTestPdo(); $b = academicTestPdo();
$b->exec('SET SESSION innodb_lock_wait_timeout = 2');
$a->beginTransaction(); $b->beginTransaction();
$a->prepare($charge)->execute([$s3, $oneTimeFeeId, $ids[0]]);
$t0 = microtime(true);
$blocked = c12Driver(fn() => $b->prepare($charge)->execute([$s3, $oneTimeFeeId, $ids[1]]));
$waited = microtime(true) - $t0;
c12($blocked === 1205 && $waited >= 1.5, 'a second One-Time CHARGE (other item, other term) waits on the first uncommitted CHARGE (got ' . var_export($blocked, true) . ')');
$dup = c12Driver(fn() => $a->prepare($charge)->execute([$s3, $oneTimeFeeId, $ids[1]]));
c12($dup === 1062, 'the same session cannot add a second CHARGE for the student and breakdown (got ' . var_export($dup, true) . ')');
$a->rollBack();
$after = c12Driver(fn() => $b->prepare($charge)->execute([$s3, $oneTimeFeeId, $ids[1]]));
c12($after === null, 'after the first session rolls back, the other CHARGE goes through (one CHARGE at a time)');
$b->rollBack();
c12((int) $pdo->query("SELECT COUNT(*) FROM one_time_fee_ledger WHERE student_id = $s3")->fetchColumn() === 0, 'no ledger row was committed');

c12Cleanup($pdo);
c12((int) $pdo->query("SELECT COUNT(*) FROM students WHERE student_number LIKE 'FS-T12-TEST-%'")->fetchColumn() === 0, 'fixtures removed');


echo "PASS: $checks FS-T12 concurrency checks on $version (innodb_snapshot_isolation=$snapshot); billing race and item race each $rounds/$rounds rounds with exactly one winner; refusal codes "
    . json_encode($refusalCodes) . ".\n";
