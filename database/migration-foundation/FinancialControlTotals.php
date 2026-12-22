<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/modules/payment/includes/PaymentMoney.php';

/**
 * Phase 3 (Database Migration Foundation): Read-Only Centavo-Exact Financial Control Totals
 * & Cutover Parity Gate (`DATABASE_PRESERVATION_PLAN.md` Stage 1 & Stage 3).
 *
 * Guarantees:
 * - Zero PHP floating-point arithmetic (`PaymentMoney::fromDecimalString()` integer centavos only).
 * - Captures exact row counts across every table in `pms_core_db` (13) and `payment_db` (97).
 * - Captures exact centavo totals for billing, billing_items, payments (overall & by status),
 *   payment_allocations, student_credit_ledger, cash_sales, cash_sale_items, cash_sale_line_reversals,
 *   bank_statement_rows, official_receipt_sequences, and deterministic SHA-256 user identity digest.
 * - Blocks migration cutover if ANY financial control total deviates by even ₱0.01 (1 centavo)
 *   or if ANY table row count regresses.
 */
final class FinancialControlTotals
{
    public function __construct(
        private readonly PDO $corePdo,
        private readonly PDO $paymentPdo
    ) {}

    /** @return array<string,mixed> */
    public function capture(): array
    {
        $coreCounts = $this->captureTableCounts($this->corePdo);
        $paymentCounts = $this->captureTableCounts($this->paymentPdo);

        $billingRow = $this->paymentPdo->query(
            "SELECT
                COALESCE(SUM(total_amount), 0.00) AS total_amount,
                COALESCE(SUM(discount_amount), 0.00) AS discount_amount,
                COALESCE(SUM(remaining_balance), 0.00) AS remaining_balance
             FROM billing"
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        $itemsRow = $this->paymentPdo->query(
            "SELECT
                COALESCE(SUM(amount), 0.00) AS amount,
                COALESCE(SUM(paid_amount), 0.00) AS paid_amount
             FROM billing_items"
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        $paymentsAll = $this->queryCentavos($this->paymentPdo, 'SELECT COALESCE(SUM(amount), 0.00) FROM payments');
        $paymentsVerified = $this->queryCentavos($this->paymentPdo, "SELECT COALESCE(SUM(amount), 0.00) FROM payments WHERE payment_status = 'Verified'");
        $paymentsPending = $this->queryCentavos($this->paymentPdo, "SELECT COALESCE(SUM(amount), 0.00) FROM payments WHERE payment_status = 'Pending'");
        $allocationsTotal = $this->queryCentavos($this->paymentPdo, 'SELECT COALESCE(SUM(allocated_amount), 0.00) FROM payment_allocations');

        $hasCreditLedger = array_key_exists('student_credit_ledger', $paymentCounts);
        $creditDeposits = $hasCreditLedger
            ? $this->queryCentavos($this->paymentPdo, "SELECT COALESCE(SUM(amount), 0.00) FROM student_credit_ledger WHERE entry_type = 'CREDIT_DEPOSIT'")
            : 0;
        $creditOutflows = $hasCreditLedger
            ? $this->queryCentavos($this->paymentPdo, "SELECT COALESCE(SUM(amount), 0.00) FROM student_credit_ledger WHERE entry_type IN ('CREDIT_APPLICATION','CREDIT_REFUND')")
            : 0;
        $creditNet = $creditDeposits - $creditOutflows;

        $cashSalesTotal = $this->queryCentavos($this->paymentPdo, 'SELECT COALESCE(SUM(total_amount), 0.00) FROM cash_sales');
        $cashSaleItemsTotal = $this->queryCentavos($this->paymentPdo, 'SELECT COALESCE(SUM(line_total), 0.00) FROM cash_sale_items');
        $cashSaleReversalsTotal = $this->queryCentavos($this->paymentPdo, 'SELECT COALESCE(SUM(refunded_line_total), 0.00) FROM cash_sale_line_reversals');
        $bankRowsTotal = $this->queryCentavos($this->paymentPdo, 'SELECT COALESCE(SUM(amount), 0.00) FROM bank_statement_rows');

        $orSeqs = [];
        foreach ($this->paymentPdo->query('SELECT sequence_key, next_number FROM official_receipt_sequences ORDER BY sequence_key ASC')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $orSeqs[(string) $r['sequence_key']] = (int) $r['next_number'];
        }

        $usersDigest = $this->computeUsersDigest();

        return [
            'captured_at_manila' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format(DateTimeInterface::ATOM),
            'core_table_counts' => $coreCounts,
            'payment_table_counts' => $paymentCounts,
            'financial_centavos' => [
                'billing_total_amount' => self::decimalToCentavos((string) ($billingRow['total_amount'] ?? '0.00')),
                'billing_discount_amount' => self::decimalToCentavos((string) ($billingRow['discount_amount'] ?? '0.00')),
                'billing_remaining_balance' => self::decimalToCentavos((string) ($billingRow['remaining_balance'] ?? '0.00')),
                'billing_items_amount' => self::decimalToCentavos((string) ($itemsRow['amount'] ?? '0.00')),
                'billing_items_paid_amount' => self::decimalToCentavos((string) ($itemsRow['paid_amount'] ?? '0.00')),
                'payments_all_amount' => $paymentsAll,
                'payments_verified_amount' => $paymentsVerified,
                'payments_pending_amount' => $paymentsPending,
                'payment_allocations_amount' => $allocationsTotal,
                'student_credit_deposits' => $creditDeposits,
                'student_credit_outflows' => $creditOutflows,
                'student_credit_net_balance' => $creditNet,
                'cash_sales_total' => $cashSalesTotal,
                'cash_sale_items_total' => $cashSaleItemsTotal,
                'cash_sale_reversals_total' => $cashSaleReversalsTotal,
                'bank_statement_rows_amount' => $bankRowsTotal,
            ],
            'official_receipt_sequences' => $orSeqs,
            'digests' => [
                'users_sha256' => $usersDigest,
            ],
        ];
    }

    /**
     * Centavo-exact cutover parity comparator. Fails on any ₱0.01 (1 centavo) financial delta,
     * row-count drop, OR sequence regression, or user digest mismatch.
     *
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     * @return array{parity_passed:bool,discrepancies:list<array<string,mixed>>}
     */
    public static function compareSnapshots(array $before, array $after): array
    {
        $discrepancies = [];

        foreach (['core_table_counts', 'payment_table_counts'] as $bucket) {
            $bMap = is_array($before[$bucket] ?? null) ? $before[$bucket] : [];
            $aMap = is_array($after[$bucket] ?? null) ? $after[$bucket] : [];
            $allTables = array_unique(array_merge(array_keys($bMap), array_keys($aMap)));
            sort($allTables, SORT_STRING);
            foreach ($allTables as $tbl) {
                $bv = (int) ($bMap[$tbl] ?? -1);
                $av = (int) ($aMap[$tbl] ?? -1);
                if ($bv !== $av) {
                    $discrepancies[] = [
                        'category' => $bucket,
                        'key' => $tbl,
                        'before' => $bv,
                        'after' => $av,
                        'delta' => $av - $bv,
                    ];
                }
            }
        }

        $bFin = is_array($before['financial_centavos'] ?? null) ? $before['financial_centavos'] : [];
        $aFin = is_array($after['financial_centavos'] ?? null) ? $after['financial_centavos'] : [];
        $allFinKeys = array_unique(array_merge(array_keys($bFin), array_keys($aFin)));
        sort($allFinKeys, SORT_STRING);
        foreach ($allFinKeys as $key) {
            $bv = (int) ($bFin[$key] ?? 0);
            $av = (int) ($aFin[$key] ?? 0);
            if ($bv !== $av) {
                $discrepancies[] = [
                    'category' => 'financial_centavos',
                    'key' => $key,
                    'before_centavos' => $bv,
                    'after_centavos' => $av,
                    'delta_centavos' => $av - $bv,
                ];
            }
        }

        $bOr = is_array($before['official_receipt_sequences'] ?? null) ? $before['official_receipt_sequences'] : [];
        $aOr = is_array($after['official_receipt_sequences'] ?? null) ? $after['official_receipt_sequences'] : [];
        foreach (array_unique(array_merge(array_keys($bOr), array_keys($aOr))) as $seqKey) {
            $bv = (int) ($bOr[$seqKey] ?? 0);
            $av = (int) ($aOr[$seqKey] ?? 0);
            if ($bv !== $av) {
                $discrepancies[] = [
                    'category' => 'official_receipt_sequences',
                    'key' => $seqKey,
                    'before' => $bv,
                    'after' => $av,
                ];
            }
        }

        $bDigest = (string) ($before['digests']['users_sha256'] ?? '');
        $aDigest = (string) ($after['digests']['users_sha256'] ?? '');
        if ($bDigest !== $aDigest) {
            $discrepancies[] = [
                'category' => 'digests',
                'key' => 'users_sha256',
                'before' => $bDigest,
                'after' => $aDigest,
            ];
        }

        return [
            'parity_passed' => $discrepancies === [],
            'discrepancies' => $discrepancies,
        ];
    }

    /** @return array<string,int> */
    private function captureTableCounts(PDO $pdo): array
    {
        $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $stmt = $pdo->prepare(
            "SELECT table_name FROM information_schema.tables
             WHERE table_schema = ? AND table_type = 'BASE TABLE'
             ORDER BY table_name ASC"
        );
        $stmt->execute([$dbName]);
        $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $counts = [];
        foreach ($tables as $tbl) {
            if (!is_string($tbl) || preg_match('/^[A-Za-z0-9_]+$/', $tbl) !== 1) {
                continue;
            }
            $counts[$tbl] = (int) $pdo->query("SELECT COUNT(*) FROM `{$tbl}`")->fetchColumn();
        }
        return $counts;
    }

    private function queryCentavos(PDO $pdo, string $sql): int
    {
        $val = (string) ($pdo->query($sql)->fetchColumn() ?: '0.00');
        return self::decimalToCentavos($val);
    }

    private static function decimalToCentavos(string $decimal): int
    {
        $clean = trim($decimal);
        if ($clean === '' || $clean === '0' || $clean === '0.00') {
            return 0;
        }
        $negative = str_starts_with($clean, '-');
        if ($negative) {
            $clean = substr($clean, 1);
        }
        $centavos = PaymentMoney::fromDecimalString($clean, 99999999999999)->toCentavos();
        return $negative ? -$centavos : $centavos;
    }

    private function computeUsersDigest(): string
    {
        $ctx = hash_init('sha256');
        $stmt = $this->corePdo->query(
            'SELECT id, username, email, role_key, status, password_hash FROM users ORDER BY id ASC'
        );
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            hash_update($ctx, implode('|', [
                (string) $row['id'],
                (string) $row['username'],
                (string) $row['email'],
                (string) $row['role_key'],
                (string) $row['status'],
                (string) $row['password_hash'],
            ]) . "\n");
        }
        return hash_final($ctx);
    }
}
