<?php
/** Read-only repeatable-read snapshot for financial exports. */
final class PaymentExportSnapshot
{
    /**
     * Verify all queried tables support consistent reads, then pin this request to one snapshot.
     * Table names are internal constants supplied by callers, never request data.
     */
    public static function begin(PDO $pdo, array $tables): void
    {
        $tables = array_values(array_unique($tables));
        if (!$tables) {
            throw new InvalidArgumentException('At least one export table is required.');
        }

        $placeholders = implode(',', array_fill(0, count($tables), '?'));
        $stmt = $pdo->prepare("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})");
        $stmt->execute($tables);
        $engines = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $engines[$row['TABLE_NAME']] = strtoupper((string) $row['ENGINE']);
        }
        foreach ($tables as $table) {
            if (($engines[$table] ?? '') !== 'INNODB') {
                throw new RuntimeException('Consistent financial exports require all source tables to use InnoDB.');
            }
        }

        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('Unable to start a consistent read-only export snapshot.');
        }
    }
}
