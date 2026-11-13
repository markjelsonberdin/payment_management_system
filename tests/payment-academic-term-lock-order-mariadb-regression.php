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
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-academic-term-lock-order-mariadb-regression.php
 * Note: uses information_schema.INNODB_TRX / INNODB_LOCK_WAITS / INNODB_LOCKS (checked on 10.4).
 */

require_once __DIR__ . '/helpers/academic-term-test-db.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "NOT RUN: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(0);
}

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
$methods = ['createYear', 'updateYear', 'archiveYear', 'createTerm', 'updateTerm', 'openTerm', 'closeTerm', 'archiveTerm'];
$passed = 0;

foreach ($methods as $method) {
    $holder->beginTransaction();
    $holder->query('SELECT lock_id FROM academic_calendar_lock WHERE lock_id = 1 FOR UPDATE')->fetchAll();
    $proc = proc_open([PHP_BINARY, $worker, $method], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) throw new RuntimeException('Cannot start worker.');
    $seen = null;
    for ($i = 0; $i < 60 && $seen === null; $i++) {
        usleep(50000);
        $row = $observer->query(
            "SELECT t.trx_tables_locked, t.trx_lock_structs, l.lock_table
             FROM information_schema.INNODB_TRX t
             JOIN information_schema.INNODB_LOCK_WAITS w ON w.requesting_trx_id = t.trx_id
             JOIN information_schema.INNODB_LOCKS l ON l.lock_id = w.requested_lock_id
             WHERE t.trx_state = 'LOCK WAIT'"
        )->fetch();
        if ($row) $seen = $row;
    }
    $out = trim((string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    $holder->rollBack();

    $first = $seen !== null && str_contains((string) $seen['lock_table'], '`academic_calendar_lock`') && (int) $seen['trx_tables_locked'] === 1;
    $clean = $out === 'AcademicTermConflictException:ACADEMIC_TERM_CONCURRENCY_CONFLICT';
    if ($first && $clean) $passed++;
    printf("%-12s waits on %-48s tables_locked=%s -> %s %s\n", $method, $seen['lock_table'] ?? 'NOTHING',
        $seen['trx_tables_locked'] ?? '-', $out, ($first && $clean) ? 'PASS' : 'FAIL');
}

$addedOutbox = (int) $observer->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn() - $baseOutbox;
$addedRows = (int) $observer->query($termRows)->fetchColumn();
$ok = $passed === count($methods) && $addedOutbox === 0 && $addedRows === 0;
echo ($ok ? 'PASS' : 'FAIL') . ": $passed/" . count($methods) . " write paths take the calendar lock first; rows written: outbox $addedOutbox, term $addedRows."
    . " On {$identity['db']} ({$identity['version']}), sql_mode {$identity['mode']}.\n";
exit($ok ? 0 : 1);
