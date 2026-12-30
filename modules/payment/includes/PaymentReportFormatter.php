<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentMoney.php';

/**
 * Shared exact-centavo formatting & metadata helpers for Excel (.xlsx) and PDF (.pdf) reports.
 * Zero PHP float casts on money — guarantees identical figures across Excel and PDF exports.
 */
final class PaymentReportFormatter
{
    public static function decimal(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }
        return PaymentMoney::signedCentavosToDecimalString(PaymentMoney::signedCentavosFromDecimal($value));
    }

    public static function centavos(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        return PaymentMoney::signedCentavosFromDecimal($value);
    }

    /** Formats centavos as ASCII-safe "PHP 1,234.56" (for PDF Helvetica) or "-PHP 1,234.56". */
    public static function phpCurrencyFromCentavos(int $centavos): string
    {
        $neg = $centavos < 0;
        $abs = abs($centavos);
        $pesos = intdiv($abs, 100);
        $rem = $abs % 100;
        $formatted = number_format($pesos, 0, '.', ',') . '.' . str_pad((string) $rem, 2, '0', STR_PAD_LEFT);
        return ($neg ? '-PHP ' : 'PHP ') . $formatted;
    }

    public static function phpCurrency(mixed $decimal): string
    {
        return self::phpCurrencyFromCentavos(self::centavos($decimal));
    }

    /** Compute integer-centavo percentage string (e.g. "37.8%") without float money drift. */
    public static function percentOf(int $partCentavos, int $totalCentavos): string
    {
        if ($totalCentavos <= 0) {
            return '0.0%';
        }
        $tenths = intdiv(($partCentavos * 1000) + intdiv($totalCentavos, 2), $totalCentavos);
        return intdiv($tenths, 10) . '.' . abs($tenths % 10) . '%';
    }

    /**
     * Resolve human-readable staff full names from Core DB `users` table for verified_by / cashier_id columns.
     *
     * @param list<int> $userIds
     * @return array<int, string>
     */
    public static function resolveCoreUserNames(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        try {
            if (!function_exists('db')) {
                return [];
            }
            $core = db();
            if (!$core instanceof PDO) {
                return [];
            }
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $core->prepare("SELECT id, full_name FROM users WHERE id IN ({$ph})");
            $stmt->execute($ids);
            $map = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $map[(int) $row['id']] = (string) $row['full_name'];
            }
            return $map;
        } catch (Throwable $e) {
            error_log('PaymentReportFormatter resolveCoreUserNames: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Build clean human-readable filter scope label pairs for report headers.
     *
     * @param array<string, mixed> $filters
     * @return list<array{0:string,1:string}>
     */
    public static function describeHistoryFilters(array $filters, string $categoryName = ''): array
    {
        $dateDesc = 'All Dates';
        if (!empty($filters['date_range'])) {
            $dateDesc = match ((string) $filters['date_range']) {
                'today' => 'Today (PHT)',
                'week' => 'This Week (PHT)',
                'month' => 'This Month (PHT)',
                'year' => 'This Year (PHT)',
                default => (string) $filters['date_range'],
            };
        } elseif (!empty($filters['date_from']) || !empty($filters['date_to'])) {
            $from = (string) ($filters['date_from'] ?: 'Beginning');
            $to = (string) ($filters['date_to'] ?: 'Today');
            $dateDesc = $from . ' to ' . $to;
        }

        $termParts = [];
        if (!empty($filters['academic_year'])) {
            $termParts[] = 'A.Y. ' . (string) $filters['academic_year'];
        }
        if (!empty($filters['semester'])) {
            $termParts[] = (string) $filters['semester'] . ' Semester';
        }
        $termDesc = $termParts !== [] ? implode(' | ', $termParts) : 'All Academic Terms';

        $statusDesc = !empty($filters['review'])
            ? 'For Reconciliation (Needs Review)'
            : (!empty($filters['status']) ? (string) $filters['status'] : 'All Statuses');

        $channelDesc = !empty($filters['channel'])
            ? (string) $filters['channel']
            : (!empty($filters['payment_method']) ? (string) $filters['payment_method'] : 'All Channels');

        $catDesc = $categoryName !== ''
            ? $categoryName
            : (!empty($filters['category_id']) ? ('Category #' . (int) $filters['category_id']) : 'All Fee Categories');

        $searchDesc = trim((string) ($filters['search'] ?? '')) !== ''
            ? trim((string) $filters['search'])
            : 'None';

        return [
            ['Reporting Period', $dateDesc],
            ['Academic Term', $termDesc],
            ['Payment Channel', $channelDesc],
            ['Transaction Status', $statusDesc],
            ['Fee Category', $catDesc],
            ['Search Keyword', $searchDesc],
        ];
    }

    /**
     * Format canonical payment status label matching the on-screen Collection Report.
     */
    public static function collectionStatusLabel(array $pay): string
    {
        $status = (string) ($pay['payment_status'] ?? '');
        $appliedC = ($pay['applied_amount'] !== null && $pay['applied_amount'] !== '')
            ? self::centavos($pay['applied_amount'])
            : 0;
        $allocatedC = ($pay['allocated_amount'] !== null && $pay['allocated_amount'] !== '')
            ? self::centavos($pay['allocated_amount'])
            : 0;
        if ($status === 'Verified') {
            if ($appliedC > 0) {
                return 'Verified & Posted';
            }
            if ((string) ($pay['gateway_environment'] ?? '') === 'test') {
                return 'Verified (Test Mode)';
            }
            return $allocatedC > 0 ? 'Verified (Not Official)' : 'Verified (Not Posted)';
        }
        return $status !== '' ? $status : 'Not Recorded';
    }
}
