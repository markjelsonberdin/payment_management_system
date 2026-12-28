<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentReportingScope.php';
require_once __DIR__ . '/CashierReportingPeriod.php';

/** Cashier-owned Transactions export query and its applied filters. */
final class CashierHistoryExportService
{
    private ?bool $voidTablesInstalled = null;

    public function __construct(private PDO $pdo, private int $cashierId)
    {
        if ($cashierId <= 0) {
            throw new InvalidArgumentException('A valid cashier identity is required.');
        }
    }

    private function hasVoidTables(): bool
    {
        if ($this->voidTablesInstalled !== null) {
            return $this->voidTablesInstalled;
        }
        try {
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $stmt = $this->pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('cashier_sale_voids','cash_sale_line_reversals')");
            } else {
                $stmt = $this->pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('cashier_sale_voids','cash_sale_line_reversals')");
            }
            $count = 0;
            if ($stmt instanceof PDOStatement) {
                $count = (int) $stmt->fetchColumn();
                $stmt->closeCursor();
            }
            return $this->voidTablesInstalled = ($count === 2);
        } catch (Throwable) {
            return $this->voidTablesInstalled = false;
        }
    }

    private function query(array $filters): array
    {
        $official = PaymentReportingScope::officialCondition('p');
        $hasVoids = $this->hasVoidTables();
        $where = ['1=1'];
        $params = [$this->cashierId, $this->cashierId];
        $dateRange = (string) ($filters['date_range'] ?? '');
        $periodMonth = $filters['period_month'] ?? null;
        $periodYear = $filters['period_year'] ?? null;
        if (in_array($dateRange, ['today', 'week', 'month', 'year'], true)) {
            $range = CashierReportingPeriod::resolve($dateRange, null, $periodMonth, $periodYear);
            $where[] = 'h.recorded_at >= ? AND h.recorded_at < ?';
            $params[] = CashierReportingPeriod::sql($range['current_start']);
            $params[] = CashierReportingPeriod::sql($range['current_end_exclusive']);
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(h.student_number LIKE ? OR h.full_name LIKE ? OR h.receipt LIKE ? OR h.reference LIKE ? OR h.details LIKE ?)';
            $needle = '%' . $search . '%';
            array_push($params, $needle, $needle, $needle, $needle, $needle);
        }
        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, ['Verified', 'Completed', 'Partially Refunded', 'Voided / Refunded'], true)) {
            $where[] = 'h.status = ?';
            $params[] = $status;
        }
        $channel = (string) ($filters['channel'] ?? '');
        if ($channel !== '' && $channel !== 'Cash') {
            $where[] = '1=0';
        }

        $saleVoidJoin = $hasVoids
            ? "LEFT JOIN (
                    SELECT r.original_cash_sale_id, SUM(r.refunded_line_total) AS refunded_total
                    FROM cash_sale_line_reversals r
                    JOIN cashier_sale_voids v ON v.cashier_sale_void_id = r.cashier_sale_void_id
                    WHERE v.status = 'Completed'
                    GROUP BY r.original_cash_sale_id
               ) sale_voids ON sale_voids.original_cash_sale_id = cs.cash_sale_id"
            : '';
        $saleNetExpr = $hasVoids
            ? 'GREATEST(cs.total_amount - COALESCE(MAX(sale_voids.refunded_total), 0.00), 0.00)'
            : 'cs.total_amount';
        $saleStatusExpr = $hasVoids
            ? "CASE
                    WHEN COALESCE(MAX(sale_voids.refunded_total), 0.00) <= 0 THEN 'Completed'
                    WHEN GREATEST(cs.total_amount - COALESCE(MAX(sale_voids.refunded_total), 0.00), 0.00) <= 0 THEN 'Voided / Refunded'
                    ELSE 'Partially Refunded'
               END"
            : 'cs.sale_status';

        $sql = "SELECT * FROM (
            SELECT 'Academic Payment' AS transaction_type, p.payment_id AS record_id,
                COALESCE(p.receipt_number,p.reference_number) AS receipt, p.reference_number AS reference,
                s.student_number, s.full_name, COALESCE(aa.allocated_total,0) AS total, p.verified_at AS recorded_at,
                p.remarks, 'Cash' AS payment_method, p.payment_status AS status,
                aa.details, p.amount AS header_amount,
                (p.amount-COALESCE(aa.allocated_total,0)) AS amount_difference,
                IF(aa.payment_id IS NULL OR p.amount<>COALESCE(aa.allocated_total,0),1,0) AS allocation_mismatch
            FROM payments p
            JOIN students s ON s.student_id=p.student_id
            LEFT JOIN (
                SELECT pa.payment_id, SUM(pa.allocated_amount) AS allocated_total,
                    CONVERT(GROUP_CONCAT(DISTINCT fc.category_name ORDER BY fc.category_name SEPARATOR ', ') USING utf8mb4) COLLATE utf8mb4_general_ci AS details
                FROM payment_allocations pa
                LEFT JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id
                LEFT JOIN fees f ON f.fee_id=bi.fee_id
                LEFT JOIN fee_categories fc ON fc.category_id=f.category_id
                GROUP BY pa.payment_id
            ) aa ON aa.payment_id=p.payment_id
            WHERE p.transaction_type='Walk-in' AND p.payment_method='Walk-in' AND p.payment_channel='Cash'
                AND p.verified_by=? AND p.verified_at IS NOT NULL AND {$official}
            UNION ALL
            SELECT 'School Sale', cs.cash_sale_id, cs.receipt_number, NULL AS reference,
                s.student_number, s.full_name, {$saleNetExpr}, cs.sold_at,
                cs.remarks, 'Cash', {$saleStatusExpr},
                CONVERT(GROUP_CONCAT(csi.item_name_snapshot ORDER BY csi.cash_sale_line_id SEPARATOR ', ') USING utf8mb4) COLLATE utf8mb4_general_ci,
                cs.total_amount, 0, 0
            FROM cash_sales cs
            JOIN students s ON s.student_id=cs.student_id
            JOIN cash_sale_items csi ON csi.cash_sale_id=cs.cash_sale_id
            {$saleVoidJoin}
            WHERE cs.cashier_id=? AND cs.sale_status='Completed'
            GROUP BY cs.cash_sale_id
        ) h WHERE " . implode(' AND ', $where);
        return [$sql, $params];
    }

    public function count(array $filters = []): int
    {
        [$sql, $params] = $this->query($filters);
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM (' . $sql . ') cashier_export_scope');
        $stmt->execute($params);
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $count;
    }

    public function cursor(array $filters = []): PDOStatement
    {
        [$sql, $params] = $this->query($filters);
        $stmt = $this->pdo->prepare($sql . ' ORDER BY h.recorded_at DESC, h.transaction_type ASC, h.record_id DESC');
        $stmt->execute($params);
        return $stmt;
    }
}
