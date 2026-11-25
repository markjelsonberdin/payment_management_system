<?php

declare(strict_types=1);

/*
 * S0-2b2a test helper (pms_payment_db_test only): removing the selection rows of TEST payments.
 *
 * payment_allocation_selections and payment_selection_items are append-only: their BEFORE UPDATE / BEFORE DELETE
 * triggers refuse every change, and their foreign keys to payments and billing_items are RESTRICT. The cashier tests
 * commit real walk-in postings and must remove their fixtures afterwards, so (owner decision, 2026-11-25) only this
 * test helper, and only on pms_payment_db_test from localhost (academicTestAssertTarget, exact name):
 *   1. checks that all five selection triggers exist with the migration's exact definition (fail closed);
 *   2. reads the four append-only triggers with SHOW CREATE TRIGGER, records them as a pending swap, drops them, and
 *      deletes the selection rows of the given test payments only;
 *   3. re-creates every missing trigger from the exact text read in step 2 (with its own sql_mode) and checks all
 *      five against the migration again.
 * Step 3 runs in `finally` AND from a shutdown handler (registered once below). The shutdown handler covers what
 * `finally` does not: a fatal error, exit(), or an uncaught error inside the swap. It cannot cover a killed process
 * (e.g. `kill -9`, a timeout kill, a power loss): then up to four triggers stay dropped in pms_payment_db_test, and
 * the selection rows already deleted stay deleted (each DELETE autocommits). The next test run fails closed at its
 * start (ledgerSelectionAssertTriggers): re-create the triggers from payment-allocation-selection-migration.sql, or
 * run the rollback and the migration again, or restore the backup.
 * The migration itself has no bypass: in pms_payment_db and in production the triggers always refuse.
 */

require_once __DIR__ . '/academic-term-test-db.php';

const LEDGER_SELECTION_APPEND_ONLY_TRIGGERS = ['trg_pas_no_update', 'trg_pas_no_delete', 'trg_psi_no_update', 'trg_psi_no_delete'];
const LEDGER_SELECTION_TABLES = ['payment_allocation_selections', 'payment_selection_items'];

/** @var array{pdo:PDO,definitions:array<string,array{sql:string,sql_mode:string}>}|null a swap that has not been restored yet */
$GLOBALS['ledgerSelectionPendingSwap'] = null;
register_shutdown_function(static function (): void {
    $pending = $GLOBALS['ledgerSelectionPendingSwap'] ?? null;
    if ($pending === null) return;
    try {
        ledgerSelectionRestoreSwap($pending['pdo'], $pending['definitions']);
        fwrite(STDERR, "ledger-selection-test-kit: the append-only triggers were restored at shutdown (the swap did not finish normally).\n");
    } catch (Throwable $e) {
        fwrite(STDERR, 'ledger-selection-test-kit: RESTORE AT SHUTDOWN FAILED: ' . $e->getMessage()
            . ". Re-create the triggers from payment-allocation-selection-migration.sql before the next run.\n");
    }
});

function ledgerSelectionTablesExist(PDO $pdo): bool
{
    return (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name IN ('payment_allocation_selections', 'payment_selection_items')")->fetchColumn() === 2;
}

/**
 * The five triggers exactly as the migration file creates them: name => [timing, event, table, body].
 * @return array<string,array{0:string,1:string,2:string,3:string}>
 */
function ledgerSelectionExpectedTriggers(): array
{
    static $expected = null;
    if ($expected !== null) return $expected;
    $sql = (string) file_get_contents(ROOT_PATH . '/modules/payment/database/migrations/payment-allocation-selection-migration.sql');
    preg_match_all('/^CREATE TRIGGER (\w+) (BEFORE|AFTER) (INSERT|UPDATE|DELETE) ON (\w+) FOR EACH ROW\s*\R(BEGIN\R.*?\REND) \/\//ms', $sql, $m, PREG_SET_ORDER);
    $expected = [];
    foreach ($m as [, $name, $timing, $event, $table, $body]) {
        $expected[$name] = [$timing, $event, $table, ledgerSelectionNormalize($body)];
    }
    ksort($expected);
    if (count($expected) !== 5) {
        throw new RuntimeException('REFUSED: expected 5 CREATE TRIGGER blocks in payment-allocation-selection-migration.sql, found ' . count($expected) . '.');
    }
    return $expected;
}

function ledgerSelectionNormalize(string $body): string
{
    return trim((string) preg_replace('/\s+/', ' ', $body));
}

/**
 * Fails closed unless both selection tables exist and exactly the five migration triggers exist on them, each with the
 * migration's timing, event, table and body. Every test that uses the cashier kits calls this before it starts.
 */
function ledgerSelectionAssertTriggers(PDO $pdo): void
{
    academicTestAssertTarget($pdo);
    if (!ledgerSelectionTablesExist($pdo)) {
        throw new RuntimeException('REFUSED: the S0-2b2a selection tables are missing in ' . ACADEMIC_TERM_TEST_DB
            . '. Apply modules/payment/database/migrations/payment-allocation-selection-migration.sql first.');
    }
    $actual = [];
    foreach ($pdo->query("SELECT trigger_name, action_timing, event_manipulation, event_object_table, action_statement
        FROM information_schema.triggers WHERE trigger_schema = DATABASE()
          AND event_object_table IN ('payment_allocation_selections', 'payment_selection_items')")->fetchAll(PDO::FETCH_NUM) as [$name, $timing, $event, $table, $body]) {
        $actual[(string) $name] = [(string) $timing, (string) $event, (string) $table, ledgerSelectionNormalize((string) $body)];
    }
    ksort($actual);
    $expected = ledgerSelectionExpectedTriggers();
    if ($actual !== $expected) {
        $missing = array_keys(array_diff_key($expected, $actual));
        $extra = array_keys(array_diff_key($actual, $expected));
        $changed = array_keys(array_filter($expected, static fn(array $def, string $name): bool => isset($actual[$name]) && $actual[$name] !== $def, ARRAY_FILTER_USE_BOTH));
        throw new RuntimeException('REFUSED: the selection triggers in ' . ACADEMIC_TERM_TEST_DB . ' differ from the migration (missing: '
            . ($missing ? implode(', ', $missing) : 'none') . '; changed: ' . ($changed ? implode(', ', $changed) : 'none')
            . '; extra: ' . ($extra ? implode(', ', $extra) : 'none') . '). Re-create them from payment-allocation-selection-migration.sql or restore the backup.');
    }
}

/**
 * Step 2: records the four append-only triggers as a pending swap and drops them. Only on pms_payment_db_test, outside
 * any transaction, and only after the exact-definition check. Returns the recorded definitions.
 * @return array<string,array{sql:string,sql_mode:string}>
 */
function ledgerSelectionBeginSwap(PDO $pdo): array
{
    academicTestAssertTarget($pdo);
    if ($pdo->inTransaction()) {
        throw new LogicException('The selection clean-up runs outside any transaction (DROP/CREATE TRIGGER commit implicitly).');
    }
    if (($GLOBALS['ledgerSelectionPendingSwap'] ?? null) !== null) {
        throw new LogicException('A trigger swap is already pending.');
    }
    ledgerSelectionAssertTriggers($pdo);
    $definitions = [];
    foreach (LEDGER_SELECTION_APPEND_ONLY_TRIGGERS as $name) {
        $row = $pdo->query('SHOW CREATE TRIGGER `' . $name . '`')->fetch(PDO::FETCH_ASSOC);
        $sql = (string) ($row['SQL Original Statement'] ?? '');
        if (!preg_match('/^CREATE\b.*\bTRIGGER\s+`?' . preg_quote($name, '/') . '`?\s+BEFORE\s+(UPDATE|DELETE)\s+ON\s+`?payment_(allocation_selections|selection_items)`?/is', $sql)) {
            throw new RuntimeException("REFUSED: unexpected definition for trigger $name; nothing was changed.");
        }
        $definitions[$name] = ['sql' => $sql, 'sql_mode' => (string) ($row['sql_mode'] ?? '')];
    }
    $GLOBALS['ledgerSelectionPendingSwap'] = ['pdo' => $pdo, 'definitions' => $definitions];   // before the first DROP
    foreach (array_keys($definitions) as $name) {
        $pdo->exec('DROP TRIGGER `' . $name . '`');
    }
    return $definitions;
}

/** Step 3: re-creates every missing trigger from its recorded text, checks all five against the migration, clears the swap. */
function ledgerSelectionRestoreSwap(PDO $pdo, array $definitions): void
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
    ledgerSelectionAssertTriggers($pdo);
    $GLOBALS['ledgerSelectionPendingSwap'] = null;
}

/**
 * Deletes the selection rows (and their items) of the given TEST payments, so the kit can then delete the payments.
 * Returns the number of selection rows removed.
 * @param list<int> $paymentIds
 */
function ledgerSelectionTestDelete(PDO $pdo, array $paymentIds): int
{
    academicTestAssertTarget($pdo);
    if ($pdo->inTransaction()) {
        throw new LogicException('The selection clean-up runs outside any transaction (DROP/CREATE TRIGGER commit implicitly).');
    }
    $ids = array_values(array_filter(array_map('intval', $paymentIds), static fn(int $id): bool => $id > 0));
    if ($ids === [] || !ledgerSelectionTablesExist($pdo)) {
        return 0;
    }
    ledgerSelectionAssertTriggers($pdo);
    $in = implode(',', $ids);
    $rows = (int) $pdo->query("SELECT COUNT(*) FROM payment_allocation_selections WHERE payment_id IN ($in)")->fetchColumn();
    if ($rows === 0) {
        return 0;
    }
    $definitions = ledgerSelectionBeginSwap($pdo);
    try {
        $pdo->exec("DELETE FROM payment_selection_items WHERE payment_id IN ($in)");
        $pdo->exec("DELETE FROM payment_allocation_selections WHERE payment_id IN ($in)");
    } finally {
        ledgerSelectionRestoreSwap($pdo, $definitions);
    }
    return $rows;
}

/**
 * The stored selection of a payment, for test assertions.
 * @return array{source:string,type:string,category_id:?int,fee_catalog_group_id:?int,items:list<int>}|null
 */
function ledgerSelectionRead(PDO $pdo, int $paymentId): ?array
{
    $s = $pdo->prepare('SELECT posting_source, selection_type, category_id, fee_catalog_group_id FROM payment_allocation_selections WHERE payment_id = ?');
    $s->execute([$paymentId]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    if ($row === false) return null;
    $i = $pdo->prepare('SELECT billing_item_id FROM payment_selection_items WHERE payment_id = ? ORDER BY `position`');
    $i->execute([$paymentId]);
    return ['source' => (string) $row['posting_source'], 'type' => (string) $row['selection_type'],
        'category_id' => $row['category_id'] === null ? null : (int) $row['category_id'],
        'fee_catalog_group_id' => $row['fee_catalog_group_id'] === null ? null : (int) $row['fee_catalog_group_id'],
        'items' => array_map('intval', $i->fetchAll(PDO::FETCH_COLUMN))];
}
