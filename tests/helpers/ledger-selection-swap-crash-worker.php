<?php

declare(strict_types=1);

/*
 * S0-2b2a test worker (pms_payment_db_test only): starts a trigger swap and then stops the process abnormally before
 * the swap is restored, so the migration test can prove that the shutdown handler of ledger-selection-test-kit.php
 * restores the append-only triggers.
 *   fatal  -> a fatal error (E_USER_ERROR) right after the triggers were dropped: `finally` would not run
 *   exit   -> exit(3) right after the triggers were dropped: `finally` would not run either
 * Usage: php ledger-selection-swap-crash-worker.php fatal|exit
 */

if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/ledger-selection-test-kit.php';

$mode = (string) ($argv[1] ?? '');
if (!in_array($mode, ['fatal', 'exit'], true)) {
    fwrite(STDERR, "Usage: php ledger-selection-swap-crash-worker.php fatal|exit\n");
    exit(2);
}
$pdo = academicTestPdo();
ledgerSelectionBeginSwap($pdo);
$dropped = 4 - (int) $pdo->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()
    AND trigger_name IN ('" . implode("','", LEDGER_SELECTION_APPEND_ONLY_TRIGGERS) . "')")->fetchColumn();
fwrite(STDOUT, "DROPPED $dropped\n");
if ($mode === 'fatal') {
    trigger_error('S0-2b2a crash worker: fatal error in the middle of a trigger swap', E_USER_ERROR);
}
exit(3);
