<?php

declare(strict_types=1);

/*
 * Lock-order worker: makes ONE AcademicTermService write call on pms_payment_db_test with a
 * 4-second lock wait, while the test runner holds the calendar lock. Prints the outcome.
 * Usage: php academic-term-lock-order-worker.php <method>
 */

require_once __DIR__ . '/academic-term-test-db.php';

$pdo = academicTestPdo();
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 4');
$svc = academicTestService($pdo);
$actor = academicTestAdmin(990250);
$cid = CatalogCorrelationId::generate();

// Ids that do not exist: every write must reach the calendar lock before it looks anything up.
$calls = [
    'createYear' => fn() => $svc->createYear($cid, ['ay_code' => '2301-2302', 'start_date' => '2301-06-01', 'end_date' => '2302-05-31'], $actor),
    'updateYear' => fn() => $svc->updateYear(999999, $cid, ['row_version' => 1, 'reason' => 'x', 'description' => 'x'], $actor),
    'archiveYear' => fn() => $svc->archiveYear(999999, $cid, ['row_version' => 1, 'reason' => 'x', 'confirm' => true], $actor),
    'createTerm' => fn() => $svc->createTerm($cid, ['academic_year_id' => 999999, 'semester_type' => '1st', 'term_name' => 'x',
        'start_date' => '2301-06-01', 'end_date' => '2301-10-31'], $actor),
    'updateTerm' => fn() => $svc->updateTerm(999999, $cid, ['row_version' => 1, 'reason' => 'x', 'term_name' => 'y'], $actor),
    'openTerm' => fn() => $svc->openTerm(999999, $cid, ['row_version' => 1, 'confirm' => true], $actor),
    'closeTerm' => fn() => $svc->closeTerm(999999, $cid, ['row_version' => 1, 'reason' => 'x', 'confirm_all_enrolled_assessed' => true], $actor),
    'archiveTerm' => fn() => $svc->archiveTerm(999999, $cid, ['row_version' => 1, 'reason' => 'x', 'confirm' => true], $actor),
];
$method = (string) ($argv[1] ?? '');
if ($method === 'warmup') {
    // Warm-up only: PHP start, autoload, connection, and service construction. Takes no lock.
    $pdo->query('SELECT 1')->fetchAll();
    echo "WARMUP_OK\n";
    exit(0);
}
if (!isset($calls[$method])) {
    fwrite(STDERR, "Unknown method\n");
    exit(2);
}
try {
    $calls[$method]();
    echo "UNEXPECTED SUCCESS\n";
} catch (Throwable $e) {
    echo get_class($e), ':', $e->getMessage(), "\n";
}
