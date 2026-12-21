<?php
declare(strict_types=1);

/**
 * Phase 3 (Database Migration Foundation): Idempotent Per-Service Data Copier & SHA-256 Verifier
 * (`DATABASE_PRESERVATION_PLAN.md` Stage 3).
 *
 * Guarantees:
 * - Refuses writes into protected production database names (`payment_db`, `pms_core_db`,
 *   `sms2_core_db`, `pms_payment_db`) unless explicitly overridden by a controlled cutover flag.
 * - Never deletes or modifies source rows.
 * - Copies rows idempotently (`INSERT IGNORE`) in deterministic primary-key order.
 * - Verifies exact `source_count === target_count` AND byte-for-byte ordered `SHA-256` row digest parity.
 */
final class ServiceDataMigrator
{
    /** @var list<string> Protected production database names blocked by default */
    private const PROTECTED_TARGETS = [
        'payment_db',
        'pms_core_db',
        'sms2_core_db',
        'pms_payment_db',
    ];

    /**
     * @param list<string> $tables Ordered list of tables to copy and verify
     * @return array{
     *   target_database:string,
     *   parity_passed:bool,
     *   tables:array<string,array{source_count:int,target_count:int,rows_inserted:int,source_sha256:string,target_sha256:string,parity_passed:bool}>
     * }
     */
    public function copyAndVerify(
        PDO $sourcePdo,
        PDO $targetPdo,
        array $tables,
        string $targetDatabaseName,
        bool $allowProtectedTarget = false
    ): array {
        $cleanTarget = strtolower(trim($targetDatabaseName));
        if ($cleanTarget === '') {
            throw new InvalidArgumentException('REFUSED: targetDatabaseName is required.');
        }
        $actualTargetDb = strtolower(trim((string) $targetPdo->query('SELECT DATABASE()')->fetchColumn()));
        if ($actualTargetDb === '' || $actualTargetDb !== $cleanTarget) {
            throw new InvalidArgumentException("REFUSED: targetPdo active database '{$actualTargetDb}' does not match declared target '{$cleanTarget}'.");
        }
        if (!$allowProtectedTarget && (in_array($cleanTarget, self::PROTECTED_TARGETS, true) || in_array($actualTargetDb, self::PROTECTED_TARGETS, true))) {
            throw new InvalidArgumentException("REFUSED: direct migration into protected database '{$actualTargetDb}' is blocked without explicit cutover authorization.");
        }
        $targetPdo->exec("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',NO_AUTO_VALUE_ON_ZERO')");

        $results = [];
        $allPassed = true;

        foreach ($tables as $table) {
            if (preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1) {
                throw new InvalidArgumentException("REFUSED: invalid table identifier '{$table}'.");
            }

            $columns = $this->writableColumns($sourcePdo, $table);
            $orderBy = $this->primaryKeyOrderBy($sourcePdo, $table, $columns);

            $colList = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $columns));
            $placeholders = implode(', ', array_fill(0, count($columns), '?'));

            $insertStmt = $targetPdo->prepare("INSERT IGNORE INTO `{$table}` ({$colList}) VALUES ({$placeholders})");
            $readStmt = $sourcePdo->query("SELECT {$colList} FROM `{$table}` ORDER BY {$orderBy}");

            $inserted = 0;
            $targetPdo->beginTransaction();
            try {
                while ($row = $readStmt->fetch(PDO::FETCH_NUM)) {
                    $insertStmt->execute($row);
                    $inserted += $insertStmt->rowCount();
                }
                $targetPdo->commit();
            } catch (Throwable $e) {
                if ($targetPdo->inTransaction()) {
                    $targetPdo->rollBack();
                }
                throw $e;
            }

            $srcCount = (int) $sourcePdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
            $dstCount = (int) $targetPdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
            $srcHash = $this->computeTableDigest($sourcePdo, $table, $columns, $orderBy);
            $dstHash = $this->computeTableDigest($targetPdo, $table, $columns, $orderBy);
            $ok = ($srcCount === $dstCount) && ($srcHash === $dstHash);
            if (!$ok) {
                $allPassed = false;
            }

            $results[$table] = [
                'source_count' => $srcCount,
                'target_count' => $dstCount,
                'rows_inserted' => $inserted,
                'source_sha256' => $srcHash,
                'target_sha256' => $dstHash,
                'parity_passed' => $ok,
            ];
        }

        return [
            'target_database' => $targetDatabaseName,
            'parity_passed' => $allPassed,
            'tables' => $results,
        ];
    }

    /** @return list<string> Excludes generated columns so INSERT IGNORE stays valid */
    private function writableColumns(PDO $pdo, string $table): array
    {
        $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $stmt = $pdo->prepare(
            "SELECT column_name, extra
             FROM information_schema.columns
             WHERE table_schema = ? AND table_name = ?
             ORDER BY ordinal_position ASC"
        );
        $stmt->execute([$dbName, $table]);
        $cols = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $extra = strtoupper((string) ($row['extra'] ?? ''));
            if (str_contains($extra, 'GENERATED')) {
                continue;
            }
            $cols[] = (string) $row['column_name'];
        }
        if ($cols === []) {
            throw new RuntimeException("No writable columns found for table `{$table}`.");
        }
        return $cols;
    }

    /** @param list<string> $fallbackColumns */
    private function primaryKeyOrderBy(PDO $pdo, string $table, array $fallbackColumns): string
    {
        $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $stmt = $pdo->prepare(
            "SELECT column_name
             FROM information_schema.key_column_usage
             WHERE table_schema = ? AND table_name = ? AND constraint_name = 'PRIMARY'
             ORDER BY ordinal_position ASC"
        );
        $stmt->execute([$dbName, $table]);
        $pkCols = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $orderCols = $pkCols !== [] ? $pkCols : [$fallbackColumns[0]];
        return implode(', ', array_map(static fn(string $c): string => "`{$c}` ASC", $orderCols));
    }

    /** @param list<string> $columns */
    private function computeTableDigest(PDO $pdo, string $table, array $columns, string $orderBy): string
    {
        $colList = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $columns));
        $ctx = hash_init('sha256');
        $stmt = $pdo->query("SELECT {$colList} FROM `{$table}` ORDER BY {$orderBy}");
        while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
            $encoded = [];
            foreach ($row as $val) {
                $encoded[] = $val === null ? '<NULL>' : (string) $val;
            }
            hash_update($ctx, implode("\x1F", $encoded) . "\n");
        }
        return hash_final($ctx);
    }
}
