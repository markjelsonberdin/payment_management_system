<?php

declare(strict_types=1);

/*
 * FS-T10c: seed the fixtures that tests/payment-fee-setup-backend-regression.php needs, in a TEST database only.
 *
 * What it adds (nothing else):
 *   1. The fee taxonomy: 2 groups and 8 types. The rows are NOT retyped here; the two INSERT statements are read
 *      from the repository migration add_fee_setup_database_foundation.sql, so the test always uses the real
 *      reference data. The test DB is built schema-only (FS-T4b), which is why these rows are missing there.
 *   2. Two obviously test-only legacy fee rows (no code, no type, no identity), so the legacy classification
 *      checks have something to classify. They are Inactive, so nothing could ever bill them.
 *
 * Safety guard (same idea as migration A's DATABASE() guard):
 *   - the DSN's dbname must end in _test, AND the connected DATABASE() must end in _test, AND the session must be
 *     from localhost. Anything else is refused before any write. pms_payment_db, payment_db, pms_core_db, and every
 *     production database fail this guard by name.
 *
 * Idempotent: running it again changes nothing. If the taxonomy tables hold anything other than exactly the
 * migration's rows (or nothing), the script refuses instead of guessing.
 *
 * Usage (session env only; never put the password in a file):
 *   FEE_SETUP_TEST_DSN="mysql:host=127.0.0.1;port=3307;dbname=pms_payment_db_test;charset=utf8mb4" \
 *   FEE_SETUP_TEST_USER=root FEE_SETUP_TEST_PASS=... php tests/seed-fee-setup-backend-test-db.php
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only.');
}

require_once __DIR__ . '/helpers/academic-term-test-db.php';

/** The two test-only legacy rows. The names say what they are, so nobody mistakes them for real fees. */
const FEE_SETUP_TEST_LEGACY_ROWS = [
    ['fee_name' => 'TEST ONLY - legacy fee A (FS-T10c fixture)', 'default_amount' => '100.00'],
    ['fee_name' => 'TEST ONLY - legacy fee B (FS-T10c fixture)', 'default_amount' => '200.00'],
];

// ------------------------------------------------------------------ guard 1: the DSN names a *_test database
$dsn = (string) getenv('FEE_SETUP_TEST_DSN');
if ($dsn === '' || !preg_match('/dbname=([^;]+)/', $dsn, $match) || !str_ends_with($match[1], '_test')) {
    fwrite(STDERR, "REFUSED: FEE_SETUP_TEST_DSN must target a database whose name ends in _test.\n");
    exit(2);
}

$pdo = new PDO(
    $dsn,
    (string) (getenv('FEE_SETUP_TEST_USER') ?: 'root'),
    (string) (getenv('FEE_SETUP_TEST_PASS') ?: ''),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

// ------------------------------------------------------------------ guard 2: the server agrees (DATABASE() and host)
$who = $pdo->query('SELECT DATABASE() AS db, USER() AS session_user')->fetch();
$host = substr((string) $who['session_user'], strrpos((string) $who['session_user'], '@') + 1);
if (!is_string($who['db']) || !str_ends_with($who['db'], '_test') || !in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
    fwrite(STDERR, "REFUSED: connected to " . var_export($who['db'], true) . " as {$who['session_user']}; only a local *_test database is allowed.\n");
    exit(2);
}

// Same session settings as every other test connection: production sql_mode and the +08:00 Payment time zone.
academicTestApplySession($pdo);

// ------------------------------------------------------------------ read the taxonomy INSERTs from the migration
$migrationPath = ROOT_PATH . '/modules/payment/database/migrations/add_fee_setup_database_foundation.sql';
$migration = (string) file_get_contents($migrationPath);
$inserts = [];
foreach (['fee_groups', 'fee_types'] as $table) {
    // One statement per table, from "INSERT INTO `table`" to its closing semicolon. The values hold no semicolons.
    if (preg_match_all('/^INSERT INTO `' . $table . '`[^;]*;/m', $migration, $found) !== 1) {
        fwrite(STDERR, "REFUSED: expected exactly one INSERT INTO `$table` in the foundation migration.\n");
        exit(2);
    }
    $inserts[$table] = $found[0][0];
}

/** Codes the migration defines, so the "already seeded" check compares against the source, not a copy. */
preg_match_all("/\\('([A-Z_]+)','[^']+','Active',\\d+\\)/", $inserts['fee_groups'], $groupCodes);
preg_match_all("/SELECT `fee_group_id`,'([A-Z_]+)'/", $inserts['fee_types'], $typeCodes);
$expectedGroups = $groupCodes[1];
$expectedTypes = $typeCodes[1];
if (count($expectedGroups) !== 2 || count($expectedTypes) !== 8) {
    fwrite(STDERR, 'REFUSED: the foundation migration no longer defines 2 groups and 8 types (found '
        . count($expectedGroups) . ' and ' . count($expectedTypes) . "). Review this seed before using it.\n");
    exit(2);
}

$pdo->beginTransaction();
try {
    // -------------------------------------------------------------- taxonomy: empty -> insert; exact -> skip; else refuse
    $groups = $pdo->query('SELECT group_code FROM fee_groups ORDER BY group_code FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
    $types = $pdo->query('SELECT type_code FROM fee_types ORDER BY type_code FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
    $sortedGroups = $expectedGroups;
    sort($sortedGroups);
    $sortedTypes = $expectedTypes;
    sort($sortedTypes);
    if ($groups === [] && $types === []) {
        $pdo->exec($inserts['fee_groups']);
        $pdo->exec($inserts['fee_types']);
        $taxonomyResult = 'inserted 2 groups and 8 types from the foundation migration';
    } elseif ($groups === $sortedGroups && $types === $sortedTypes) {
        $taxonomyResult = 'already present (2 groups, 8 types); unchanged';
    } else {
        throw new RuntimeException('the taxonomy tables hold rows that do not match the foundation migration ('
            . count($groups) . ' groups, ' . count($types) . ' types). Rebuild the test DB instead of seeding over it.');
    }

    // -------------------------------------------------------------- two test-only legacy rows, added only if missing
    $added = 0;
    $find = $pdo->prepare('SELECT fee_id, fee_code, fee_type_id, identity_status, fee_catalog_group_id FROM fees WHERE fee_name = ? FOR UPDATE');
    $insert = $pdo->prepare(
        "INSERT INTO fees (fee_code, category_id, fee_type_id, fee_catalog_group_id, fee_name, default_amount,
                           is_required, status, identity_status, description)
         VALUES (NULL, NULL, NULL, NULL, ?, ?, 0, 'Inactive', NULL, 'Test-only fixture for the Fee Setup backend regression. Never billed.')"
    );
    foreach (FEE_SETUP_TEST_LEGACY_ROWS as $row) {
        $find->execute([$row['fee_name']]);
        $existing = $find->fetch();
        if ($existing === false) {
            // default_amount is bound as a string: DECIMAL in, no float on the way.
            $insert->execute([$row['fee_name'], $row['default_amount']]);
            $added++;
            continue;
        }
        // A fixture row that a test run left classified would make the next run fail; say so instead of hiding it.
        if ($existing['fee_code'] !== null || $existing['fee_type_id'] !== null || $existing['identity_status'] !== null
            || $existing['fee_catalog_group_id'] !== null) {
            throw new RuntimeException("fixture '{$row['fee_name']}' is no longer an unclassified legacy row. Rebuild the test DB.");
        }
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'REFUSED: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "SEEDED {$who['db']}: taxonomy $taxonomyResult; test-only legacy rows added $added (of "
    . count(FEE_SETUP_TEST_LEGACY_ROWS) . ").\n";
