<?php

declare(strict_types=1);

/*
 * FS-T4b: real concurrency tests for AcademicTermService on the isolated test database.
 *
 * Each race starts two separate PHP processes (two PDO connections) at the same instant.
 *  (a) Two parallel Open requests on two different Upcoming terms: exactly one succeeds; the
 *      other fails cleanly, with no partial update, and the failure is audited.
 *  (b) Two parallel date edits that would overlap each other: the calendar lock serializes
 *      them, the loser gets TERM_DATES_OVERLAP, and no overlap exists afterwards.
 *
 * Runs ONLY on pms_payment_db_test (localhost). Never touches pms_payment_db.
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-academic-term-concurrency-mariadb-regression.php [--iterations=25]
 */

require_once __DIR__ . '/helpers/academic-term-test-db.php';

$iterations = max(1, (int) (getopt('', ['iterations:'])['iterations'] ?? 25));
if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "NOT RUN: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(0);
}
$pdo = academicTestPdo();
$identity = $pdo->query('SELECT DATABASE() AS db, VERSION() AS version, @@SESSION.sql_mode AS mode')->fetch();
$svc = academicTestService($pdo);
$admin = academicTestAdmin();
$worker = __DIR__ . '/helpers/academic-term-concurrency-worker.php';

/** @return list<array<string,mixed>> */
function race(string $worker, string $action, array $left, array $right): array
{
    $startAt = microtime(true) + 0.8;
    $procs = [];
    foreach ([$left, $right] as $payload) {
        $cmd = [PHP_BINARY, $worker, $action, base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), sprintf('%.6F', $startAt)];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) throw new RuntimeException('Cannot start worker.');
        $procs[] = [$proc, $pipes];
    }
    $results = [];
    foreach ($procs as [$proc, $pipes]) {
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($proc) !== 0 || trim($out) === '') throw new RuntimeException('Worker failed: ' . trim($err . ' ' . $out));
        $results[] = json_decode(trim($out), true, 512, JSON_THROW_ON_ERROR);
    }
    return $results;
}

function parallel(array $r): bool
{
    return $r[0]['t_start'] < $r[1]['t_end'] && $r[1]['t_start'] < $r[0]['t_end'];
}

function count1(PDO $pdo, string $sql, array $params = []): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

/** @return array{0:array<string,mixed>,1:array<string,mixed>} */
function setupTerms(AcademicTermService $svc, array $admin, array $a, array $b): array
{
    $year = $svc->createYear(CatalogCorrelationId::generate(), ['ay_code' => '2101-2102', 'start_date' => '2101-06-01', 'end_date' => '2102-05-31'], $admin)['result'];
    $ta = $svc->createTerm(CatalogCorrelationId::generate(), ['academic_year_id' => $year['academic_year_id'], 'semester_type' => '1st',
        'term_name' => 'Race term A', 'start_date' => $a[0], 'end_date' => $a[1]], $admin)['result'];
    $tb = $svc->createTerm(CatalogCorrelationId::generate(), ['academic_year_id' => $year['academic_year_id'], 'semester_type' => '2nd',
        'term_name' => 'Race term B', 'start_date' => $b[0], 'end_date' => $b[1]], $admin)['result'];
    return [$ta, $tb];
}

$summary = ['a' => ['pass' => 0, 'parallel' => 0, 'codes' => [], 'waited' => 0], 'b' => ['pass' => 0, 'parallel' => 0, 'codes' => [], 'waited' => 0]];
$failures = [];

try {
    // ------------------------------------------------------------ (a) parallel Open
    for ($i = 1; $i <= $iterations; $i++) {
        academicTestReset($pdo);
        [$ta, $tb] = setupTerms($svc, $admin, ['2101-06-01', '2101-10-31'], ['2101-11-01', '2102-03-31']);
        $ca = CatalogCorrelationId::generate();
        $cb = CatalogCorrelationId::generate();
        $r = race($worker, 'open',
            ['term_id' => $ta['academic_term_id'], 'row_version' => 1, 'correlation_id' => $ca, 'actor_id' => 990201],
            ['term_id' => $tb['academic_term_id'], 'row_version' => 1, 'correlation_id' => $cb, 'actor_id' => 990202]);
        $problems = [];
        $winners = array_values(array_filter($r, fn($x) => $x['ok']));
        $losers = array_values(array_filter($r, fn($x) => !$x['ok']));
        if (count($winners) !== 1 || count($losers) !== 1) {
            $problems[] = 'expected exactly one success, got ' . count($winners);
        } else {
            [$w, $l] = [$winners[0], $losers[0]];
            $summary['a']['codes'][$l['code']] = ($summary['a']['codes'][$l['code']] ?? 0) + 1;
            if ($l['class'] !== AcademicTermValidationException::class || !in_array($l['code'], ['TERM_OPEN_BLOCKED', 'ANOTHER_TERM_IS_OPEN'], true)) {
                $problems[] = "loser failed with {$l['class']} {$l['code']}";
            }
            if ($l['code'] === 'TERM_OPEN_BLOCKED') {
                $failed = array_values(array_filter($l['details']['checks'] ?? [], fn($c) => !$c['passed']));
                if (count($failed) !== 1 || $failed[0]['check'] !== 'NO_OTHER_OPEN_TERM'
                    || ($failed[0]['details']['open_terms'][0]['academic_term_id'] ?? null) !== $w['term_id']) {
                    $problems[] = 'blocked open does not name the winning term';
                }
            }
            if (count1($pdo, "SELECT COUNT(*) FROM academic_terms WHERE status = 'OPEN'") !== 1
                || count1($pdo, "SELECT COUNT(*) FROM academic_terms WHERE status = 'OPEN' AND academic_term_id = ?", [$w['term_id']]) !== 1) {
                $problems[] = 'not exactly one Open term, or the wrong one';
            }
            if (count1($pdo, "SELECT COUNT(*) FROM academic_terms WHERE academic_term_id = ? AND status = 'UPCOMING'
                              AND opened_at IS NULL AND opened_by IS NULL AND row_version = 1", [$l['term_id']]) !== 1) {
                $problems[] = 'loser term was partly changed';
            }
            if (count1($pdo, "SELECT COUNT(*) FROM academic_term_status_history WHERE to_status = 'OPEN'") !== 1) {
                $problems[] = 'status history does not show exactly one opening';
            }
            if (count1($pdo, "SELECT COUNT(*) FROM payment_audit_outbox WHERE action = 'ACADEMIC_TERM_OPEN' AND correlation_id = ?", [$w['correlation_id']]) !== 1) {
                $problems[] = 'winning open is not audited exactly once';
            }
            if (count1($pdo, 'SELECT COUNT(*) FROM payment_audit_outbox WHERE correlation_id = ?', [$l['correlation_id']]) !== 0) {
                $problems[] = 'loser left a row under its own correlation id';
            }
            if (count1($pdo, "SELECT COUNT(*) FROM payment_audit_outbox WHERE action = 'ACADEMIC_TERM_OPEN_REJECTED'
                              AND JSON_VALUE(committed_result, '$.attempt_correlation_id') = ?
                              AND JSON_VALUE(committed_result, '$.code') = ?", [$l['correlation_id'], $l['code']]) !== 1) {
                $problems[] = 'failed open is not audited exactly once';
            }
            if ($l['t_end'] > $w['t_end']) $summary['a']['waited']++;
        }
        if (parallel($r)) $summary['a']['parallel']++;
        if ($problems === []) $summary['a']['pass']++; else $failures[] = "(a) iteration $i: " . implode('; ', $problems);
    }

    // ------------------------------------------------------------ (b) parallel date edits that overlap each other
    for ($i = 1; $i <= $iterations; $i++) {
        academicTestReset($pdo);
        [$ta, $tb] = setupTerms($svc, $admin, ['2101-06-01', '2101-09-30'], ['2101-12-01', '2102-03-31']);
        $r = race($worker, 'edit_dates',
            ['term_id' => $ta['academic_term_id'], 'row_version' => 1, 'correlation_id' => CatalogCorrelationId::generate(),
                'actor_id' => 990201, 'dates' => ['end_date' => '2101-11-15']],
            ['term_id' => $tb['academic_term_id'], 'row_version' => 1, 'correlation_id' => CatalogCorrelationId::generate(),
                'actor_id' => 990202, 'dates' => ['start_date' => '2101-10-15']]);
        $problems = [];
        $winners = array_values(array_filter($r, fn($x) => $x['ok']));
        $losers = array_values(array_filter($r, fn($x) => !$x['ok']));
        if (count($winners) !== 1 || count($losers) !== 1) {
            $problems[] = 'expected exactly one success, got ' . count($winners);
        } else {
            [$w, $l] = [$winners[0], $losers[0]];
            $summary['b']['codes'][$l['code']] = ($summary['b']['codes'][$l['code']] ?? 0) + 1;
            if ($l['class'] !== AcademicTermValidationException::class || $l['code'] !== 'TERM_DATES_OVERLAP') {
                $problems[] = "loser failed with {$l['class']} {$l['code']}";
            } elseif (($l['details']['conflicting_terms'][0]['academic_term_id'] ?? null) !== $w['term_id']) {
                $problems[] = 'overlap error does not name the winning term';
            }
            if (count1($pdo, 'SELECT COUNT(*) FROM academic_terms a JOIN academic_terms b
                              ON a.academic_term_id < b.academic_term_id AND a.start_date <= b.end_date AND b.start_date <= a.end_date') !== 0) {
                $problems[] = 'overlapping terms exist';
            }
            $original = $l['term_id'] === $ta['academic_term_id'] ? $ta : $tb;
            if (count1($pdo, 'SELECT COUNT(*) FROM academic_terms WHERE academic_term_id = ? AND start_date = ? AND end_date = ? AND row_version = 1',
                    [$l['term_id'], $original['start_date'], $original['end_date']]) !== 1) {
                $problems[] = 'loser term was partly changed';
            }
            if (count1($pdo, 'SELECT COUNT(*) FROM academic_terms WHERE academic_term_id = ? AND row_version = 2', [$w['term_id']]) !== 1) {
                $problems[] = 'winning edit not saved';
            }
            if (count1($pdo, "SELECT COUNT(*) FROM payment_audit_outbox WHERE action = 'ACADEMIC_TERM_UPDATE'") !== 1) {
                $problems[] = 'not exactly one audited edit';
            }
            if ($l['t_end'] > $w['t_end']) $summary['b']['waited']++;
        }
        if (parallel($r)) $summary['b']['parallel']++;
        if ($problems === []) $summary['b']['pass']++; else $failures[] = "(b) iteration $i: " . implode('; ', $problems);
    }
} finally {
    academicTestReset($pdo);
}

foreach ($failures as $f) echo "FAIL $f\n";
foreach (['a' => 'parallel Open on two Upcoming terms', 'b' => 'parallel overlapping date edits'] as $k => $label) {
    $codes = implode(', ', array_map(fn($c, $n) => "$c x$n", array_keys($summary[$k]['codes']), $summary[$k]['codes']));
    echo "($k) $label: {$summary[$k]['pass']}/$iterations passed; truly parallel {$summary[$k]['parallel']}/$iterations; "
        . "loser finished after winner {$summary[$k]['waited']}/$iterations; loser codes: $codes\n";
}
$ok = $failures === [] && $summary['a']['parallel'] === $iterations && $summary['b']['parallel'] === $iterations;
echo ($ok ? 'PASS' : 'FAIL') . ": FS-T4b concurrency on {$identity['db']} ({$identity['version']}), sql_mode {$identity['mode']}. Test tables emptied afterwards.\n";
exit($ok ? 0 : 1);
