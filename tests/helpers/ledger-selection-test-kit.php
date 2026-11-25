<?php

declare(strict_types=1);

/*
 * S0-2b2a test helper (pms_payment_db_test only): removing the selection rows of TEST payments.
 *
 * payment_allocation_selections and payment_selection_items are append-only: their BEFORE UPDATE / BEFORE DELETE
 * triggers refuse every change, and their foreign keys to payments and billing_items are RESTRICT. The cashier tests
 * commit real walk-in postings and must remove their fixtures afterwards, so (owner decision, 2026-11-25) only this
 * test helper, and only on pms_payment_db_test from localhost:
 *   1. reads the four append-only triggers with SHOW CREATE TRIGGER (all four must exist, or it refuses);
 *   2. drops them, deletes the selection rows of the given test payments only, and
 *   3. re-creates the triggers from the exact text read in step 1 (with their own sql_mode), then checks all four
 *      exist again. Step 3 runs in `finally`, so it also runs when the delete fails.
 * The migration itself has no bypass: in pms_payment_db and in production the triggers always refuse.
 * Every test that uses the cashier kits calls ledgerSelectionAssertTriggers() first, so a run refuses to start if an
 * earlier clean-up was interrupted and a trigger is missing (re-apply the migration or recover from the backup).
 */

require_once __DIR__ . '/academic-term-test-db.php';

const LEDGER_SELECTION_APPEND_ONLY_TRIGGERS = ['trg_pas_no_update', 'trg_pas_no_delete', 'trg_psi_no_update', 'trg_psi_no_delete'];

function ledgerSelectionTablesExist(PDO $pdo): bool
{
    return (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name IN ('payment_allocation_selections', 'payment_selection_items')")->fetchColumn() === 2;
}

/** Refuses unless both selection tables and all four append-only triggers exist in the test database. */
function ledgerSelectionAssertTriggers(PDO $pdo): void
{
    academicTestAssertTarget($pdo);
    if (!ledgerSelectionTablesExist($pdo)) {
        throw new RuntimeException('REFUSED: the S0-2b2a selection tables are missing in ' . ACADEMIC_TERM_TEST_DB
            . '. Apply modules/payment/database/migrations/payment-allocation-selection-migration.sql first.');
    }
    $in = "'" . implode("','", LEDGER_SELECTION_APPEND_ONLY_TRIGGERS) . "'";
    $found = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name IN ($in)")->fetchColumn();
    if ($found !== count(LEDGER_SELECTION_APPEND_ONLY_TRIGGERS)) {
        throw new RuntimeException("REFUSED: only $found of 4 append-only selection triggers exist in " . ACADEMIC_TERM_TEST_DB
            . ' (an earlier clean-up was interrupted). Re-apply the migration or restore the backup.');
    }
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
    $definitions = [];
    foreach (LEDGER_SELECTION_APPEND_ONLY_TRIGGERS as $name) {
        $row = $pdo->query('SHOW CREATE TRIGGER `' . $name . '`')->fetch(PDO::FETCH_ASSOC);
        $sql = (string) ($row['SQL Original Statement'] ?? '');
        if (!preg_match('/^CREATE\b.*\bTRIGGER\s+`?' . preg_quote($name, '/') . '`?\s+BEFORE\s+(UPDATE|DELETE)\s+ON\s+`?payment_(allocation_selections|selection_items)`?/is', $sql)) {
            throw new RuntimeException("REFUSED: unexpected definition for trigger $name; nothing was changed.");
        }
        $definitions[$name] = ['sql' => $sql, 'sql_mode' => (string) ($row['sql_mode'] ?? '')];
    }
    $sessionMode = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
    try {
        foreach (array_keys($definitions) as $name) {
            $pdo->exec('DROP TRIGGER `' . $name . '`');
        }
        $pdo->exec("DELETE FROM payment_selection_items WHERE payment_id IN ($in)");
        $pdo->exec("DELETE FROM payment_allocation_selections WHERE payment_id IN ($in)");
    } finally {
        $existing = array_map('strval', $pdo->query("SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema = DATABASE()")->fetchAll(PDO::FETCH_COLUMN));
        foreach ($definitions as $name => $definition) {
            if (in_array($name, $existing, true)) continue;
            $pdo->prepare('SET SESSION sql_mode = ?')->execute([$definition['sql_mode']]);
            $pdo->exec($definition['sql']);
        }
        $pdo->prepare('SET SESSION sql_mode = ?')->execute([$sessionMode]);
        ledgerSelectionAssertTriggers($pdo);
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
