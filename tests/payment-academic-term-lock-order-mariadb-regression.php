<?php

declare(strict_types=1);

/*
 * FS-T4 lock-order regression (pms_payment_db_test only).
 *
 * Proves that every AY and term write path takes the calendar lock FIRST: create, edit, archive
 * for years; create, edit, open, close, archive for terms. The runner holds the calendar lock on
 * one connection; a separate process calls one write. While it waits, INNODB_TRX must show it
 * waiting on academic_calendar_lock with no other table locked (trx_tables_locked = 1). It must
 * then fail cleanly with ACADEMIC_TERM_CONCURRENCY_CONFLICT and write nothing.
 *
 * Reliability (Run E, 2026-11-14):
 *   - Warm-up before the first measurement: a simple query and one dummy transaction on both
 *     connections, and one worker start that loads the service without taking any lock.
 *   - The observer polls until the worker is seen waiting, the worker exits, or 10 s pass,
 *     instead of a fixed 3 s window. The worker's own lock wait is 4 s.
 *   - Poll interval is 150 ms, deliberately MORE than 100 ms. InnoDB serves INNODB_TRX,
 *     INNODB_LOCKS and INNODB_LOCK_WAITS from a cache that it refreshes only when more than
 *     100 ms have passed since the cache was last READ (trx0i_s.cc, can_cache_be_updated()).
 *     Reading more often keeps the cache frozen. The old test polled every 50 ms, so only its
 *     first read after the idle gap between methods refreshed the cache; it passed only when the
 *     worker reached the lock before that first read (about 55-60 ms after start). A slower
 *     worker start (cold server, or right after the heavy service regression) was missed and
 *     the test failed although the lock order was correct. That was the flake seen on
 *     2026-11-14. Run E first tried 25 ms and every check failed with a frozen cache, which is
 *     how the cause was found.
 *   - Every line prints how long the wait took to appear. On failure it prints the method, the
 *     elapsed time, the worker state, and the INNODB_TRX and lock-wait rows at that moment.
 *
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-academic-term-lock-order-mariadb-regression.php
 * Note: uses information_schema.INNODB_TRX / INNODB_LOCK_WAITS / INNODB_LOCKS (checked on 10.4).
 */

require_once __DIR__ . '/helpers/academic-term-test-db.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "NOT RUN: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(0);
}

const LOCK_ORDER_POLL_TIMEOUT_MS = 10000;
// Must stay above InnoDB's 100 ms information_schema cache idle time (see the header comment).
const LOCK_ORDER_POLL_INTERVAL_US = 150000;
const LOCK_ORDER_CACHE_IDLE_US = 120000;

$holder = academicTestPdo();
$observer = academicTestPdo();
$identity = $observer->query('SELECT DATABASE() AS db, VERSION() AS version, @@SESSION.sql_mode AS mode')->fetch();
$termRows = 'SELECT (SELECT COUNT(*) FROM academic_years) + (SELECT COUNT(*) FROM academic_terms) + (SELECT COUNT(*) FROM academic_term_status_history)';
if ((int) $observer->query($termRows)->fetchColumn() !== 0) {
    fwrite(STDERR, "REFUSED: term tables in the test DB are not empty.\n");
    exit(2);
}
$baseOutbox = (int) $observer->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn();
$worker = __DIR__ . '/helpers/academic-term-lock-order-worker.php';

/** @return array{0:string,1:int} worker output and exit code */
function lockOrderRunWorker(string $worker, string $method): array
{
    $proc = proc_open([PHP_BINARY, $worker, $method], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) throw new RuntimeException('Cannot start worker.');
    $out = trim((string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [$out, proc_close($proc)];
}

/** @return array{trx:list<array<string,mixed>>,waits:list<array<string,mixed>>} */
function lockOrderSnapshot(PDO $observer): array
{
    $trx = $observer->query(
        "SELECT trx_id, trx_state, trx_mysql_thread_id, trx_tables_locked, trx_lock_structs, trx_rows_locked,
                trx_started, trx_wait_started, LEFT(COALESCE(trx_query, ''), 160) AS trx_query
         FROM information_schema.INNODB_TRX ORDER BY trx_started"
    )->fetchAll(PDO::FETCH_ASSOC);
    $waits = $observer->query(
        'SELECT w.requesting_trx_id, w.blocking_trx_id, l.lock_table, l.lock_mode, l.lock_type, l.lock_index
         FROM information_schema.INNODB_LOCK_WAITS w
         JOIN information_schema.INNODB_LOCKS l ON l.lock_id = w.requested_lock_id'
    )->fetchAll(PDO::FETCH_ASSOC);
    return ['trx' => $trx, 'waits' => $waits];
}

function lockOrderMs(int $startNs): int
{
    return intdiv(hrtime(true) - $startNs, 1000000);
}

// ---- Warm-up (not measured) ----
$warmStart = hrtime(true);
foreach ([$holder, $observer] as $pdo) {
    $pdo->query('SELECT 1')->fetchAll();
    $pdo->beginTransaction();
    $pdo->query('SELECT lock_id FROM academic_calendar_lock WHERE lock_id = 1 FOR UPDATE')->fetchAll();
    $pdo->rollBack();
}
[$warmOut, $warmExit] = lockOrderRunWorker($worker, 'warmup');
if ($warmOut !== 'WARMUP_OK' || $warmExit !== 0) {
    fwrite(STDERR, "REFUSED: worker warm-up failed (exit $warmExit): $warmOut\n");
    exit(2);
}
printf("warm-up      %d ms (query, dummy transaction, one worker start)\n", lockOrderMs($warmStart));

$methods = ['createYear', 'updateYear', 'archiveYear', 'createTerm', 'updateTerm', 'openTerm', 'closeTerm', 'archiveTerm'];
$passed = 0;

foreach ($methods as $method) {
    $holder->beginTransaction();
    $holder->query('SELECT lock_id FROM academic_calendar_lock WHERE lock_id = 1 FOR UPDATE')->fetchAll();
    $start = hrtime(true);
    $proc = proc_open([PHP_BINARY, $worker, $method], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) throw new RuntimeException('Cannot start worker.');

    $seen = null;
    $seenMs = null;
    $snapshot = null;
    $stopReason = 'timeout';
    while (true) {
        $row = $observer->query(
            "SELECT t.trx_tables_locked, t.trx_lock_structs, l.lock_table
             FROM information_schema.INNODB_TRX t
             JOIN information_schema.INNODB_LOCK_WAITS w ON w.requesting_trx_id = t.trx_id
             JOIN information_schema.INNODB_LOCKS l ON l.lock_id = w.requested_lock_id
             WHERE t.trx_state = 'LOCK WAIT'"
        )->fetch();
        if ($row) {
            $seen = $row;
            $seenMs = lockOrderMs($start);
            $snapshot = lockOrderSnapshot($observer); // state at the moment the wait is seen
            $stopReason = 'seen';
            break;
        }
        if (!proc_get_status($proc)['running']) {
            $stopReason = 'worker exited before a lock wait was seen';
            break;
        }
        if (lockOrderMs($start) >= LOCK_ORDER_POLL_TIMEOUT_MS) {
            break;
        }
        usleep(LOCK_ORDER_POLL_INTERVAL_US);
    }
    $stopMs = lockOrderMs($start);
    if ($seen === null) {
        // Let the information_schema cache go idle first, so the failure snapshot is fresh
        // and not the frozen copy the last poll read.
        usleep(LOCK_ORDER_CACHE_IDLE_US);
        $snapshot = lockOrderSnapshot($observer); // state at the moment of failure
    }

    $out = trim((string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    $workerMs = lockOrderMs($start);
    $holder->rollBack();

    $first = $seen !== null && str_contains((string) $seen['lock_table'], '`academic_calendar_lock`') && (int) $seen['trx_tables_locked'] === 1;
    $clean = $out === 'AcademicTermConflictException:ACADEMIC_TERM_CONCURRENCY_CONFLICT';
    if ($first && $clean) $passed++;
    printf("%-12s waits on %-48s tables_locked=%s seen_after=%sms -> %s %s\n", $method, $seen['lock_table'] ?? 'NOTHING',
        $seen['trx_tables_locked'] ?? '-', $seenMs ?? '-', $out, ($first && $clean) ? 'PASS' : 'FAIL');
    if (!($first && $clean)) {
        echo "  FAILURE DETAIL for $method\n";
        echo "    polling stopped: $stopReason at {$stopMs} ms (limit " . LOCK_ORDER_POLL_TIMEOUT_MS . " ms)\n";
        echo "    worker finished at {$workerMs} ms, exit $exit, output: " . ($out === '' ? '(none)' : $out) . "\n";
        echo "    calendar lock first: " . ($first ? 'yes' : 'no') . "; clean conflict: " . ($clean ? 'yes' : 'no') . "\n";
        echo "    INNODB_TRX: " . json_encode($snapshot['trx'], JSON_UNESCAPED_SLASHES) . "\n";
        echo "    lock waits: " . json_encode($snapshot['waits'], JSON_UNESCAPED_SLASHES) . "\n";
    }
}

$addedOutbox = (int) $observer->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn() - $baseOutbox;
$addedRows = (int) $observer->query($termRows)->fetchColumn();
$ok = $passed === count($methods) && $addedOutbox === 0 && $addedRows === 0;
echo ($ok ? 'PASS' : 'FAIL') . ": $passed/" . count($methods) . " write paths take the calendar lock first; rows written: outbox $addedOutbox, term $addedRows."
    . " On {$identity['db']} ({$identity['version']}), sql_mode {$identity['mode']}.\n";
exit($ok ? 0 : 1);
