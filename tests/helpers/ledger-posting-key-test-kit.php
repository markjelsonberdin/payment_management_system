<?php

declare(strict_types=1);

/*
 * S0-2c test helper (pms_payment_db_test only): removing the payment_posting_keys rows of TEST payments.
 *
 * payment_posting_keys is append-only (trg_ppk_no_update / trg_ppk_no_delete refuse every change) and its foreign key
 * to payments is RESTRICT. Tests that post concerns commit real postings and must remove their fixtures, so, exactly
 * as for the selection tables (owner decision 2026-11-25, tests/helpers/ledger-selection-test-kit.php), only this test
 * helper, and only on pms_payment_db_test from localhost (academicTestAssertTarget, exact name):
 *   1. checks that both key triggers exist with the migration's exact definition (fail closed);
 *   2. reads them with SHOW CREATE TRIGGER, records them as a pending swap, drops them, deletes the key rows of the
 *      given test payments only;
 *   3. re-creates them from the exact text read in step 2 and checks them against the migration again.
 * Step 3 runs in `finally` AND from a shutdown handler (fatal error, exit()). A killed process cannot be covered: the
 * next run then fails closed at its start (ledgerPostingKeyAssertTriggers). The migration itself has no bypass.
 */

require_once __DIR__ . '/academic-term-test-db.php';

const LEDGER_POSTING_KEY_TRIGGERS = ['trg_ppk_no_update', 'trg_ppk_no_delete'];

/** @var array{pdo:PDO,definitions:array<string,array{sql:string,sql_mode:string}>}|null */
$GLOBALS['ledgerPostingKeyPendingSwap'] = null;
register_shutdown_function(static function (): void {
    $pending = $GLOBALS['ledgerPostingKeyPendingSwap'] ?? null;
    if ($pending === null) return;
    try {
        ledgerPostingKeyRestoreSwap($pending['pdo'], $pending['definitions']);
        fwrite(STDERR, "ledger-posting-key-test-kit: the append-only key triggers were restored at shutdown (the swap did not finish normally).\n");
    } catch (Throwable $e) {
        fwrite(STDERR, 'ledger-posting-key-test-kit: RESTORE AT SHUTDOWN FAILED: ' . $e->getMessage()
            . ". Re-create the triggers from payment-posting-keys-migration.sql before the next run.\n");
    }
});

function ledgerPostingKeyTableExists(PDO $pdo): bool
{
    return (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_posting_keys'")->fetchColumn() === 1;
}

/** @return array<string,array{0:string,1:string,2:string,3:string}> name => [timing, event, table, body] from the migration */
function ledgerPostingKeyExpectedTriggers(): array
{
    static $expected = null;
    if ($expected !== null) return $expected;
    $sql = (string) file_get_contents(ROOT_PATH . '/modules/payment/database/migrations/payment-posting-keys-migration.sql');
    preg_match_all('/^CREATE TRIGGER (\w+) (BEFORE|AFTER) (INSERT|UPDATE|DELETE) ON (\w+) FOR EACH ROW\s*\R(BEGIN\R.*?\REND) \/\//ms', $sql, $m, PREG_SET_ORDER);
    $expected = [];
    foreach ($m as [, $name, $timing, $event, $table, $body]) {
        $expected[$name] = [$timing, $event, $table, trim((string) preg_replace('/\s+/', ' ', $body))];
    }
    ksort($expected);
    if (array_keys($expected) !== ['trg_ppk_no_delete', 'trg_ppk_no_update']) {
        throw new RuntimeException('REFUSED: expected the 2 key triggers in payment-posting-keys-migration.sql, found ' . implode(', ', array_keys($expected)) . '.');
    }
    return $expected;
}

/** Fails closed unless payment_posting_keys exists with exactly the two migration triggers (timing, event, table, body). */
function ledgerPostingKeyAssertTriggers(PDO $pdo): void
{
    academicTestAssertTarget($pdo);
    if (!ledgerPostingKeyTableExists($pdo)) {
        throw new RuntimeException('REFUSED: payment_posting_keys is missing in ' . ACADEMIC_TERM_TEST_DB
            . '. Apply modules/payment/database/migrations/payment-posting-keys-migration.sql first.');
    }
    $actual = [];
    foreach ($pdo->query("SELECT trigger_name, action_timing, event_manipulation, event_object_table, action_statement
        FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND event_object_table = 'payment_posting_keys'")->fetchAll(PDO::FETCH_NUM) as [$name, $timing, $event, $table, $body]) {
        $actual[(string) $name] = [(string) $timing, (string) $event, (string) $table, trim((string) preg_replace('/\s+/', ' ', (string) $body))];
    }
    ksort($actual);
    $expected = ledgerPostingKeyExpectedTriggers();
    if ($actual !== $expected) {
        $missing = array_keys(array_diff_key($expected, $actual));
        $extra = array_keys(array_diff_key($actual, $expected));
        $changed = array_keys(array_filter($expected, static fn(array $def, string $name): bool => isset($actual[$name]) && $actual[$name] !== $def, ARRAY_FILTER_USE_BOTH));
        throw new RuntimeException('REFUSED: the key triggers in ' . ACADEMIC_TERM_TEST_DB . ' differ from the migration (missing: '
            . ($missing ? implode(', ', $missing) : 'none') . '; changed: ' . ($changed ? implode(', ', $changed) : 'none')
            . '; extra: ' . ($extra ? implode(', ', $extra) : 'none') . '). Re-create them from payment-posting-keys-migration.sql or restore the backup.');
    }
}

/** @return array<string,array{sql:string,sql_mode:string}> */
function ledgerPostingKeyBeginSwap(PDO $pdo): array
{
    academicTestAssertTarget($pdo);
    if ($pdo->inTransaction()) {
        throw new LogicException('The key clean-up runs outside any transaction (DROP/CREATE TRIGGER commit implicitly).');
    }
    if (($GLOBALS['ledgerPostingKeyPendingSwap'] ?? null) !== null) {
        throw new LogicException('A key trigger swap is already pending.');
    }
    ledgerPostingKeyAssertTriggers($pdo);
    $definitions = [];
    foreach (LEDGER_POSTING_KEY_TRIGGERS as $name) {
        $row = $pdo->query('SHOW CREATE TRIGGER `' . $name . '`')->fetch(PDO::FETCH_ASSOC);
        $sql = (string) ($row['SQL Original Statement'] ?? '');
        if (!preg_match('/^CREATE\b.*\bTRIGGER\s+`?' . preg_quote($name, '/') . '`?\s+BEFORE\s+(UPDATE|DELETE)\s+ON\s+`?payment_posting_keys`?/is', $sql)) {
            throw new RuntimeException("REFUSED: unexpected definition for trigger $name; nothing was changed.");
        }
        $definitions[$name] = ['sql' => $sql, 'sql_mode' => (string) ($row['sql_mode'] ?? '')];
    }
    $GLOBALS['ledgerPostingKeyPendingSwap'] = ['pdo' => $pdo, 'definitions' => $definitions];   // before the first DROP
    foreach (array_keys($definitions) as $name) {
        $pdo->exec('DROP TRIGGER `' . $name . '`');
    }
    return $definitions;
}

function ledgerPostingKeyRestoreSwap(PDO $pdo, array $definitions): void
{
    academicTestAssertTarget($pdo);
    if ($pdo->inTransaction()) $pdo->rollBack();
    $sessionMode = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
    $existing = array_map('strval', $pdo->query('SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN));
    foreach ($definitions as $name => $definition) {
        if (in_array($name, $existing, true)) continue;
        $pdo->prepare('SET SESSION sql_mode = ?')->execute([$definition['sql_mode']]);
        $pdo->exec($definition['sql']);
    }
    $pdo->prepare('SET SESSION sql_mode = ?')->execute([$sessionMode]);
    ledgerPostingKeyAssertTriggers($pdo);
    $GLOBALS['ledgerPostingKeyPendingSwap'] = null;
}

/**
 * Deletes the key rows of the given TEST payments, so the kit can then delete the payments. Returns the rows removed.
 * @param list<int> $paymentIds
 */
function ledgerPostingKeyTestDelete(PDO $pdo, array $paymentIds): int
{
    academicTestAssertTarget($pdo);
    if ($pdo->inTransaction()) {
        throw new LogicException('The key clean-up runs outside any transaction (DROP/CREATE TRIGGER commit implicitly).');
    }
    $ids = array_values(array_filter(array_map('intval', $paymentIds), static fn(int $id): bool => $id > 0));
    if ($ids === [] || !ledgerPostingKeyTableExists($pdo)) {
        return 0;
    }
    ledgerPostingKeyAssertTriggers($pdo);
    $in = implode(',', $ids);
    $rows = (int) $pdo->query("SELECT COUNT(*) FROM payment_posting_keys WHERE payment_id IN ($in)")->fetchColumn();
    if ($rows === 0) {
        return 0;
    }
    $definitions = ledgerPostingKeyBeginSwap($pdo);
    try {
        $pdo->exec("DELETE FROM payment_posting_keys WHERE payment_id IN ($in)");
    } finally {
        ledgerPostingKeyRestoreSwap($pdo, $definitions);
    }
    return $rows;
}

/** The key row of a payment, for test assertions: [posting_key, posting_source] or null. */
function ledgerPostingKeyRead(PDO $pdo, int $paymentId): ?array
{
    $s = $pdo->prepare('SELECT posting_key, posting_source FROM payment_posting_keys WHERE payment_id = ?');
    $s->execute([$paymentId]);
    $row = $s->fetch(PDO::FETCH_NUM);
    return $row === false ? null : [(string) $row[0], (string) $row[1]];
}
