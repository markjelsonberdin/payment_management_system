<?php

declare(strict_types=1);

/*
 * S0-2a race worker (pms_payment_db_test only). Waits for a shared start time, then posts ONE gateway payment
 * through the Ledger in its own transaction and commits. Prints one JSON line:
 *   {"ok":true,"replayed":bool,"body":{...}}  or  {"ok":false,"code":"...","driver":int|null}
 * Usage: php ledger-posting-race-worker.php <start_at> <reference> <student_id> <billing_id> <amount> <provider_centavos>
 */

if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/ledger-posting-test-kit.php';

$startAt = (float) $argv[1];
$pdo = academicTestPdo();
$ledger = new InProcessPaymentLedger($pdo);
$command = new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, (string) $argv[2], (int) $argv[3], (int) $argv[4], (string) $argv[5], (int) $argv[6]);
while (microtime(true) < $startAt) usleep(200);
try {
    $pdo->beginTransaction();
    $result = $ledger->postPayment($command);
    $pdo->commit();
    echo json_encode(['ok' => true, 'replayed' => $result->replayed, 'body' => $result->toArray()]), "\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo json_encode([
        'ok' => false,
        'code' => $e instanceof LedgerPostingException ? $e->errorCode : get_class($e),
        'driver' => $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? 0) : null,
    ]), "\n";
}
