<?php
/**
 * Payment History & Ledger Service
 * Handles fetching of historical payments, official receipts, and ledger allocations.
 */
require_once __DIR__ . '/PaymentReportingScope.php';
require_once __DIR__ . '/AccountingReportingPeriod.php';
require_once __DIR__ . '/PaymentMoney.php';
require_once __DIR__ . '/StudentBalanceReadModelService.php';

class PaymentHistoryService {
    private $pdo;
    private ?int $walkInCashierId;
    private ?array $tablePresence = null;

    public const STATUSES = ['Pending', 'Verified', 'Rejected', 'Failed', 'Cancelled', 'Expired'];
    public const CHANNELS = ['Cash', 'GCash', 'Maya', 'Visa', 'Mastercard', 'Bank', 'PayMongo', 'QRPh'];
    public const DATE_RANGES = ['today', 'week', 'month', 'year'];
    public const SEMESTERS = ['1st', '2nd', 'Summer'];
    public const METHODS = ['Walk-in', 'Online', 'Bank Transfer'];

    private const SORT_COLUMNS = [
        'date' => 'recorded_at',
        'amount' => 'applied_amount',
        'status' => 'p.payment_status',
        'channel' => 'p.payment_channel',
        'reference' => 'p.reference_number',
        'student' => 's.full_name',
        'total' => 'COALESCE(p.checkout_total, p.amount)',
    ];

    public function __construct($pdo, ?int $walkInCashierId = null) {
        $this->pdo = $pdo;
        $this->walkInCashierId = $walkInCashierId;
    }

    /**
     * Retrieves summary statistics for the Payment Dashboard/Ledger.
     */
    public function getPaymentSummary(array $filters = []) {
        $filters = $this->normalizeFilters($filters);
        $official = PaymentReportingScope::officialCondition('p');
        [$where, $summaryParams] = $this->buildFilterClause($filters);
        $allocationJoin = $this->allocationJoin($filters);
        $stmt = $this->pdo->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN {$official} THEN COALESCE(a.applied_amount,0) ELSE 0 END), 0) AS total_collections,
                COUNT(p.payment_id) AS total_transactions,
                COALESCE(SUM(CASE WHEN p.payment_status = 'Pending' THEN 1 ELSE 0 END), 0) AS pending_transactions,
                COALESCE(SUM(CASE WHEN {$official} AND a.applied_amount > 0 THEN 1 ELSE 0 END), 0) AS successful_transactions,
                COALESCE(SUM(CASE WHEN {$this->needsReviewCondition()} THEN 1 ELSE 0 END), 0) AS review_transactions,
                COALESCE(SUM(CASE WHEN {$official} AND DATE(p.verified_at) = CURDATE() THEN COALESCE(a.applied_amount,0) ELSE 0 END), 0) AS today_collections
            FROM payments p
            JOIN students s ON s.student_id=p.student_id
            LEFT JOIN billing b ON b.billing_id=p.billing_id
            {$allocationJoin}
            WHERE {$where}
        ");
        $stmt->execute($summaryParams);
        $summary = $stmt->fetch(PDO::FETCH_ASSOC) ?: [
            'total_collections' => '0.00',
            'total_transactions' => 0,
            'pending_transactions' => 0,
            'successful_transactions' => 0,
            'review_transactions' => 0,
            'today_collections' => '0.00',
        ];
        $totalC = PaymentMoney::signedCentavosFromDecimal((string) ($summary['total_collections'] ?? '0.00'));
        $todayC = PaymentMoney::signedCentavosFromDecimal((string) ($summary['today_collections'] ?? '0.00'));
        if ($this->reversalsApplicable($filters)) {
            [$revWhere, $revParams] = $this->buildReversalFilterClause($filters);
            $revStmt = $this->pdo->prepare("
                SELECT
                    COALESCE(SUM(bar.reversed_amount), 0) AS total_reversed,
                    COALESCE(SUM(CASE WHEN DATE(bar.effective_posted_at) = CURDATE() THEN bar.reversed_amount ELSE 0 END), 0) AS today_reversed
                FROM billing_allocation_reversals bar
                JOIN students s ON s.student_id = bar.student_id
                LEFT JOIN billing b ON b.billing_id = bar.billing_id
                JOIN billing_items bi ON bi.billing_item_id = bar.billing_item_id
                JOIN fees f ON f.fee_id = bi.fee_id
                WHERE {$revWhere}
            ");
            $revStmt->execute($revParams);
            $revRow = $revStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $totalRevC = PaymentMoney::signedCentavosFromDecimal((string) ($revRow['total_reversed'] ?? '0.00'));
            $todayRevC = PaymentMoney::signedCentavosFromDecimal((string) ($revRow['today_reversed'] ?? '0.00'));
            $totalC = max(0, $totalC - $totalRevC);
            $todayC = max(0, $todayC - $todayRevC);
        }
        $summary['total_collections'] = PaymentMoney::signedCentavosToDecimalString($totalC);
        $summary['today_collections'] = PaymentMoney::signedCentavosToDecimalString($todayC);
        return $summary;
    }


    /**
     * Sanitize incoming filter values against supported schema enums.
     */
    public function normalizeFilters(array $filters): array {
        $status = (string) ($filters['status'] ?? '');
        $channel = (string) ($filters['channel'] ?? '');
        $dateRange = (string) ($filters['date_range'] ?? '');
        $processedBy = trim((string) ($filters['processed_by'] ?? ''));
        $categoryId = trim((string) ($filters['category_id'] ?? ''));

        return [
            'search' => trim((string) ($filters['search'] ?? '')),
            'status' => in_array($status, self::STATUSES, true) ? $status : '',
            'channel' => in_array($channel, self::CHANNELS, true) ? $channel : '',
            'date_range' => in_array($dateRange, self::DATE_RANGES, true) ? $dateRange : '',
            'processed_by' => ($processedBy !== '' && ctype_digit($processedBy)) ? $processedBy : '',
            'category_id' => ($categoryId !== '' && ctype_digit($categoryId)) ? $categoryId : '',
            'date_from' => self::validDate($filters['date_from'] ?? ''),
            'date_to' => self::validDate($filters['date_to'] ?? ''),
            'academic_year' => preg_match('/^\d{4}-\d{4}$/', (string) ($filters['academic_year'] ?? '')) ? (string) $filters['academic_year'] : '',
            'semester' => in_array((string) ($filters['semester'] ?? ''), self::SEMESTERS, true) ? (string) $filters['semester'] : '',
            'payment_method' => in_array((string) ($filters['payment_method'] ?? ''), self::METHODS, true) ? (string) $filters['payment_method'] : '',
            'review' => (string) ($filters['review'] ?? '') === '1' ? '1' : '',
        ];
    }

    private static function validDate(mixed $value): string {
        $text = is_string($value) ? trim($value) : '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        return $date && $date->format('Y-m-d') === $text ? $text : '';
    }

    /** Transactions per payment method. The method filter itself is left out, so every tab keeps its count. */
    public function getMethodCounts(array $filters): array {
        $filters = $this->normalizeFilters($filters);
        $filters['payment_method'] = '';
        [$whereSql, $params] = $this->buildFilterClause($filters);
        $stmt = $this->pdo->prepare("
            SELECT p.payment_method, COUNT(*) AS total
            FROM payments p
            JOIN students s ON p.student_id = s.student_id
            LEFT JOIN billing b ON p.billing_id = b.billing_id
            WHERE {$whereSql}
            GROUP BY p.payment_method
        ");
        $stmt->execute($params);
        return array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'total', 'payment_method'));
    }

    /** Official collections per fee category, for the same filters as the summary. */
    public function getCategoryTotals(array $filters): array {
        $filters = $this->normalizeFilters($filters);
        [$whereSql, $params] = $this->buildFilterClause($filters);
        $official = PaymentReportingScope::officialCondition('p');
        $category = (int) $filters['category_id'];
        $stmt = $this->pdo->prepare("
            SELECT COALESCE(NULLIF(fc.category_name, ''), 'Unmapped') AS label, SUM(pa.allocated_amount) AS total
            FROM payment_allocations pa
            JOIN payments p ON p.payment_id = pa.payment_id
            JOIN students s ON p.student_id = s.student_id
            LEFT JOIN billing b ON p.billing_id = b.billing_id
            JOIN billing_items bi ON bi.billing_item_id = pa.billing_item_id
            JOIN fees f ON f.fee_id = bi.fee_id
            LEFT JOIN fee_categories fc ON fc.category_id = f.category_id
            WHERE {$whereSql} AND {$official}" . ($category > 0 ? " AND f.category_id = {$category}" : '') . "
            GROUP BY label
            ORDER BY total DESC
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $revByLabel = [];
        if ($this->reversalsApplicable($filters)) {
            [$revWhere, $revParams] = $this->buildReversalFilterClause($filters);
            $revStmt = $this->pdo->prepare("
                SELECT COALESCE(NULLIF(fc.category_name, ''), 'Unmapped') AS label, SUM(bar.reversed_amount) AS total
                FROM billing_allocation_reversals bar
                JOIN students s ON s.student_id = bar.student_id
                LEFT JOIN billing b ON b.billing_id = bar.billing_id
                JOIN billing_items bi ON bi.billing_item_id = bar.billing_item_id
                JOIN fees f ON f.fee_id = bi.fee_id
                LEFT JOIN fee_categories fc ON fc.category_id = f.category_id
                WHERE {$revWhere}" . ($category > 0 ? " AND f.category_id = {$category}" : '') . "
                GROUP BY label
            ");
            $revStmt->execute($revParams);
            foreach ($revStmt->fetchAll(PDO::FETCH_ASSOC) as $rRow) {
                $revByLabel[(string) $rRow['label']] = PaymentMoney::signedCentavosFromDecimal((string) ($rRow['total'] ?? '0.00'));
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $label = (string) $row['label'];
            $netC = max(0, PaymentMoney::signedCentavosFromDecimal((string) ($row['total'] ?? '0.00')) - ($revByLabel[$label] ?? 0));
            $out[] = ['label' => $label, 'total' => PaymentMoney::signedCentavosToDecimalString($netC)];
        }
        usort($out, static fn(array $a, array $b): int => PaymentMoney::signedCentavosFromDecimal($b['total']) <=> PaymentMoney::signedCentavosFromDecimal($a['total']));
        return $out;
    }

    /** Choices for the report filters. */
    public function getFilterOptions(): array {
        return [
            'academic_years' => $this->pdo->query('SELECT DISTINCT academic_year FROM billing ORDER BY academic_year DESC')->fetchAll(PDO::FETCH_COLUMN),
            'categories' => $this->pdo->query('SELECT category_id, category_name FROM fee_categories ORDER BY category_name')->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    /** Pending or unrecorded, or verified but not posted. A verified test-mode payment is expected to stay unposted. */
    private function needsReviewCondition(): string {
        $official = PaymentReportingScope::officialCondition('p');
        return "(COALESCE(p.payment_status, '') IN ('Pending', '') OR (p.payment_status = 'Verified' AND COALESCE(p.gateway_environment, '') <> 'test' AND (COALESCE(({$official}), 0) = 0 OR NOT EXISTS (SELECT 1 FROM payment_allocations review_pa WHERE review_pa.payment_id = p.payment_id))))";
    }

    /**
     * Paginated payment list with dynamic filters and whitelist sorting.
     */
    public function getPaginatedPayments(array $filters, string $sortColumn = 'date', string $sortDir = 'DESC', int $limit = 15, int $offset = 0): array {
        $filters = $this->normalizeFilters($filters);
        [$whereSql, $params] = $this->buildFilterClause($filters);

        $orderBy = self::SORT_COLUMNS[$sortColumn] ?? self::SORT_COLUMNS['date'];
        $dir = strtoupper($sortDir) === 'ASC' ? 'ASC' : 'DESC';
        $limit = max(1, min(10000, $limit));
        $offset = max(0, $offset);
        $official = PaymentReportingScope::officialCondition('p');
        $allocationJoin = $this->allocationJoin($filters);

        $query = "
            SELECT
                CASE WHEN {$official} THEN COALESCE(a.applied_amount,0) ELSE NULL END AS applied_amount,
                COALESCE(a.applied_amount,0) AS allocated_amount,
                CASE WHEN {$official} THEN p.verified_at ELSE p.created_at END AS recorded_at,
                p.gateway_environment,
                p.payment_id, p.billing_id, p.verified_by, p.verified_at, p.receipt_number, p.remarks,
                p.reference_number, p.amount, p.processing_fee, p.checkout_total, p.cash_received, p.change_amount, p.category_id,
                p.checkout_session_id, p.payment_method, p.payment_status, p.payment_date,
                p.created_at, p.payment_channel, p.transaction_type,
                s.student_number, s.full_name, s.course, s.year_level, s.section,
                b.total_amount, b.discount_amount, b.remaining_balance, b.billing_status,
                b.billing_type, b.academic_year, b.semester
            FROM payments p
            JOIN students s ON p.student_id = s.student_id
            LEFT JOIN billing b ON p.billing_id = b.billing_id
            {$allocationJoin}
            WHERE {$whereSql}
            ORDER BY {$orderBy} {$dir}, p.payment_id DESC
            LIMIT {$limit} OFFSET {$offset}
        ";

        $stmt = $this->pdo->prepare($query);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $revByLabel = [];
        if ($this->reversalsApplicable($filters)) {
            [$revWhere, $revParams] = $this->buildReversalFilterClause($filters);
            $revStmt = $this->pdo->prepare("
                SELECT COALESCE(NULLIF(fc.category_name, ''), 'Unmapped') AS label, SUM(bar.reversed_amount) AS total
                FROM billing_allocation_reversals bar
                JOIN students s ON s.student_id = bar.student_id
                LEFT JOIN billing b ON b.billing_id = bar.billing_id
                JOIN billing_items bi ON bi.billing_item_id = bar.billing_item_id
                JOIN fees f ON f.fee_id = bi.fee_id
                LEFT JOIN fee_categories fc ON fc.category_id = f.category_id
                WHERE {$revWhere}" . ($category > 0 ? " AND f.category_id = {$category}" : '') . "
                GROUP BY label
            ");
            $revStmt->execute($revParams);
            foreach ($revStmt->fetchAll(PDO::FETCH_ASSOC) as $rRow) {
                $revByLabel[(string) $rRow['label']] = PaymentMoney::signedCentavosFromDecimal((string) ($rRow['total'] ?? '0.00'));
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $label = (string) $row['label'];
            $netC = max(0, PaymentMoney::signedCentavosFromDecimal((string) ($row['total'] ?? '0.00')) - ($revByLabel[$label] ?? 0));
            $out[] = ['label' => $label, 'total' => PaymentMoney::signedCentavosToDecimalString($netC)];
        }
        usort($out, static fn(array $a, array $b): int => PaymentMoney::signedCentavosFromDecimal($b['total']) <=> PaymentMoney::signedCentavosFromDecimal($a['total']));
        return $out;
    }

    /** Prepare a complete, deterministically ordered export cursor. */
    public function getExportCursor(array $filters, string $sortColumn = 'date', string $sortDir = 'DESC'): PDOStatement {
        $filters = $this->normalizeFilters($filters);
        [$whereSql, $params] = $this->buildFilterClause($filters);
        $orderBy = self::SORT_COLUMNS[$sortColumn] ?? self::SORT_COLUMNS['date'];
        $dir = strtoupper($sortDir) === 'ASC' ? 'ASC' : 'DESC';
        $official = PaymentReportingScope::officialCondition('p');
        $allocationJoin = $this->allocationJoin($filters);
        $sql = "
            SELECT
                CASE WHEN {$official} THEN COALESCE(a.applied_amount,0) ELSE NULL END AS applied_amount,
                COALESCE(a.applied_amount,0) AS allocated_amount,
                CASE WHEN {$official} THEN p.verified_at ELSE p.created_at END AS recorded_at,
                p.gateway_environment,
                p.payment_id, p.billing_id, p.verified_by, p.verified_at, p.receipt_number, p.remarks,
                p.reference_number, p.amount, p.processing_fee, p.checkout_total, p.cash_received, p.change_amount, p.category_id,
                p.checkout_session_id, p.payment_method, p.payment_status, p.payment_date,
                p.created_at, p.payment_channel, p.transaction_type,
                s.student_number, s.full_name, s.course,
                b.total_amount, b.discount_amount, b.remaining_balance, b.billing_status,
                b.billing_type, b.academic_year, b.semester
            FROM payments p
            JOIN students s ON p.student_id = s.student_id
            LEFT JOIN billing b ON p.billing_id = b.billing_id
            {$allocationJoin}
            WHERE {$whereSql}
            ORDER BY {$orderBy} {$dir}, p.payment_id {$dir}
        ";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public function getTotalPaymentsCount(array $filters): int {
        $filters = $this->normalizeFilters($filters);
        [$whereSql, $params] = $this->buildFilterClause($filters);

        $stmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM payments p
            JOIN students s ON p.student_id = s.student_id
            LEFT JOIN billing b ON p.billing_id = b.billing_id
            WHERE {$whereSql}
        ");
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Allocations grouped by payment_id for the current page.
     */
    public function getAllocationsByPaymentIds(array $paymentIds): array {
        $paymentIds = array_values(array_filter(array_map('intval', $paymentIds)));
        if (!$paymentIds) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($paymentIds), '?'));
        $stmt = $this->pdo->prepare("
            SELECT pa.payment_id, pa.allocated_amount, pa.allocated_at, bi.fee_name, f.category_id, fc.category_name
            FROM payment_allocations pa
            JOIN billing_items bi ON pa.billing_item_id = bi.billing_item_id
            LEFT JOIN fees f ON f.fee_id = bi.fee_id
            LEFT JOIN fee_categories fc ON fc.category_id = f.category_id
            WHERE pa.payment_id IN ({$placeholders})
            ORDER BY pa.allocated_at ASC
        ");
        $stmt->execute($paymentIds);

        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grouped[(int) $row['payment_id']][] = $row;
        }
        return $grouped;
    }

    /**
     * Authoritative opening / payments / closing snapshot per billing.
     * Hydrates from StudentBalanceReadModelService when OR-03 / G-3 ledger tables are installed.
     */
    public function getLedgerSummariesByBillingIds(array $billingIds): array {
        $billingIds = array_values(array_unique(array_filter(array_map('intval', $billingIds))));
        if (!$billingIds) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($billingIds), '?'));
        $useAuthoritative = $this->hasTable('billing_adjustments')
            || $this->hasTable('billing_allocation_reversals')
            || $this->hasTable('student_credit_ledger');

        $ledgers = [];
        if ($useAuthoritative) {
            $readModel = new StudentBalanceReadModelService($this->pdo);
            foreach ($billingIds as $bid) {
                $summary = $readModel->billingSummary($bid);
                if ($summary === null) {
                    continue;
                }
                $effectiveC = (int) $summary['effective_total_centavos'];
                $discountC = (int) $summary['discount_centavos'];
                $netAllocC = (int) $summary['net_allocated_centavos'];
                $creditAppC = (int) $summary['credit_applications_centavos'];
                $paidTotalC = $netAllocC + $creditAppC;
                $outstandingC = (int) $summary['outstanding_balance_centavos'];
                $ledgers[$bid] = [
                    'assessed_amount' => PaymentMoney::signedCentavosToDecimalString($effectiveC + $discountC),
                    'discount_amount' => PaymentMoney::signedCentavosToDecimalString($discountC),
                    'opening_balance' => PaymentMoney::signedCentavosToDecimalString($effectiveC),
                    'payments_total' => PaymentMoney::signedCentavosToDecimalString($paidTotalC),
                    'closing_balance' => PaymentMoney::signedCentavosToDecimalString($outstandingC),
                    'total_amount' => PaymentMoney::signedCentavosToDecimalString($effectiveC),
                    'remaining_balance' => PaymentMoney::signedCentavosToDecimalString($outstandingC),
                    'paid_amount' => PaymentMoney::signedCentavosToDecimalString($paidTotalC),
                    'net_allocated' => PaymentMoney::signedCentavosToDecimalString($netAllocC),
                    'credit_applications' => PaymentMoney::signedCentavosToDecimalString($creditAppC),
                    'debit_adjustments' => (string) $summary['debit_adjustments'],
                    'credit_adjustments' => (string) $summary['credit_adjustments'],
                    'billing_status' => (string) $summary['billing_status'],
                    'is_cashier_scoped' => $this->walkInCashierId !== null,
                    'available' => true,
                ];
            }

            if ($this->walkInCashierId !== null && $ledgers !== []) {
                foreach ($ledgers as &$entry) {
                    $entry['payments_total'] = '0.00';
                }
                unset($entry);
                $official = PaymentReportingScope::officialCondition('p');
                $payStmt = $this->pdo->prepare("
                    SELECT bi.billing_id, COALESCE(SUM(pa.allocated_amount), 0) AS payments_total
                    FROM payment_allocations pa
                    JOIN payments p ON p.payment_id=pa.payment_id
                    JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id
                    WHERE bi.billing_id IN ({$placeholders})
                      AND {$official}
                      AND p.transaction_type = 'Walk-in' AND p.verified_by = ?
                    GROUP BY bi.billing_id
                ");
                $payParams = array_merge($billingIds, [$this->walkInCashierId]);
                $payStmt->execute($payParams);
                foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $bid = (int) $row['billing_id'];
                    if (isset($ledgers[$bid])) {
                        $ledgers[$bid]['payments_total'] = PaymentMoney::signedCentavosToDecimalString(
                            PaymentMoney::signedCentavosFromDecimal((string) ($row['payments_total'] ?? '0.00'))
                        );
                    }
                }
            }
            return $ledgers;
        }

        $stmt = $this->pdo->prepare("
            SELECT
                billing_id,
                total_amount,
                COALESCE(discount_amount, 0) AS discount_amount,
                remaining_balance,
                billing_status
            FROM billing
            WHERE billing_id IN ({$placeholders})
        ");
        $stmt->execute($billingIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $totalCentavos = PaymentMoney::signedCentavosFromDecimal((string) ($row['total_amount'] ?? '0.00'));
            $discountCentavos = PaymentMoney::signedCentavosFromDecimal((string) ($row['discount_amount'] ?? '0.00'));
            $openingCentavos = $totalCentavos - $discountCentavos;
            $closingCentavos = PaymentMoney::signedCentavosFromDecimal((string) ($row['remaining_balance'] ?? '0.00'));
            $ledgers[(int) $row['billing_id']] = [
                'assessed_amount' => PaymentMoney::signedCentavosToDecimalString($totalCentavos),
                'discount_amount' => PaymentMoney::signedCentavosToDecimalString($discountCentavos),
                'opening_balance' => PaymentMoney::signedCentavosToDecimalString($openingCentavos),
                'payments_total' => '0.00',
                'closing_balance' => PaymentMoney::signedCentavosToDecimalString($closingCentavos),
                'total_amount' => PaymentMoney::signedCentavosToDecimalString($openingCentavos),
                'remaining_balance' => PaymentMoney::signedCentavosToDecimalString($closingCentavos),
                'paid_amount' => '0.00',
                'billing_status' => (string) ($row['billing_status'] ?? 'Unpaid'),
                'is_cashier_scoped' => $this->walkInCashierId !== null,
                'available' => true,
            ];
        }

        $official = PaymentReportingScope::officialCondition('p');
        $cashierScope = $this->walkInCashierId !== null ? " AND p.transaction_type = 'Walk-in' AND p.verified_by = ?" : '';
        $payStmt = $this->pdo->prepare("
            SELECT bi.billing_id, COALESCE(SUM(pa.allocated_amount), 0) AS payments_total
            FROM payment_allocations pa
            JOIN payments p ON p.payment_id=pa.payment_id
            JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id
            WHERE bi.billing_id IN ({$placeholders})
              AND {$official}
              {$cashierScope}
            GROUP BY bi.billing_id
        ");
        $payParams = $billingIds;
        if ($this->walkInCashierId !== null) {
            $payParams[] = $this->walkInCashierId;
        }
        $payStmt->execute($payParams);
        foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $bid = (int) $row['billing_id'];
            if (isset($ledgers[$bid])) {
                $paidDec = PaymentMoney::signedCentavosToDecimalString(
                    PaymentMoney::signedCentavosFromDecimal((string) ($row['payments_total'] ?? '0.00'))
                );
                $ledgers[$bid]['payments_total'] = $paidDec;
                $ledgers[$bid]['paid_amount'] = $paidDec;
            }
        }

        return $ledgers;
    }

    private function hasTable(string $table): bool {
        if ($this->tablePresence === null) {
            $this->tablePresence = [];
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $rows = $this->pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
            } else {
                $rows = $this->pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
            }
            foreach ($rows as $name) {
                $this->tablePresence[strtolower((string) $name)] = true;
            }
        }
        return $this->tablePresence[strtolower($table)] ?? false;
    }

    private function reversalsApplicable(array $filters): bool {
        if ($this->walkInCashierId !== null || !$this->hasTable('billing_allocation_reversals')) {
            return false;
        }
        if (($filters['status'] ?? '') !== '' && $filters['status'] !== 'Verified') {
            return false;
        }
        if (($filters['channel'] ?? '') !== '' || ($filters['payment_method'] ?? '') !== '' || ($filters['processed_by'] ?? '') !== '' || ($filters['review'] ?? '') === '1') {
            return false;
        }
        return true;
    }

    private function buildReversalFilterClause(array $filters): array {
        $where = ['1=1'];
        $params = [];
        if (($filters['search'] ?? '') !== '') {
            $where[] = '(s.student_number LIKE :rev_search OR s.full_name LIKE :rev_search)';
            $params[':rev_search'] = '%' . $filters['search'] . '%';
        }
        if (($filters['date_range'] ?? '') !== '') {
            $range = AccountingReportingPeriod::fromRequest(['period' => $filters['date_range']]);
            $where[] = 'bar.effective_posted_at >= :rev_range_start AND bar.effective_posted_at < :rev_range_end';
            $params[':rev_range_start'] = AccountingReportingPeriod::sql($range['start_at']);
            $params[':rev_range_end'] = AccountingReportingPeriod::sql($range['end_exclusive']);
        }
        if (($filters['date_from'] ?? '') !== '') {
            $where[] = 'bar.effective_posted_at >= :rev_date_from';
            $params[':rev_date_from'] = $filters['date_from'] . ' 00:00:00';
        }
        if (($filters['date_to'] ?? '') !== '') {
            $where[] = 'bar.effective_posted_at < :rev_date_to';
            $params[':rev_date_to'] = (new DateTimeImmutable($filters['date_to']))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        }
        if (($filters['academic_year'] ?? '') !== '') {
            $where[] = 'b.academic_year = :rev_ay';
            $params[':rev_ay'] = $filters['academic_year'];
        }
        if (($filters['semester'] ?? '') !== '') {
            $where[] = 'b.semester = :rev_sem';
            $params[':rev_sem'] = $filters['semester'];
        }
        if (($filters['category_id'] ?? '') !== '') {
            $where[] = 'f.category_id = :rev_cat';
            $params[':rev_cat'] = (int) $filters['category_id'];
        }
        return [implode(' AND ', $where), $params];
    }



    private function buildFilterClause(array $filters): array {
        $where = ['1=1'];
        $params = [];
        if ($this->walkInCashierId !== null) {
            $where[] = "p.transaction_type = 'Walk-in'";
            $where[] = 'p.verified_by = :cashier_scope_id';
            $params[':cashier_scope_id'] = $this->walkInCashierId;
        }

        if ($filters['search'] !== '') {
            $where[] = '(s.student_number LIKE :search OR s.full_name LIKE :search OR p.reference_number LIKE :search OR p.receipt_number LIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }

        if ($filters['status'] !== '') {
            $where[] = 'p.payment_status = :status';
            $params[':status'] = $filters['status'];
        }

        if ($filters['channel'] !== '') {
            $where[] = 'p.payment_channel = :channel';
            $params[':channel'] = $filters['channel'];
        }

        if ($filters['date_range'] !== '') {
            $range = AccountingReportingPeriod::fromRequest(['period' => $filters['date_range']]);
            $official = PaymentReportingScope::officialCondition('p');
            $eventTime = "CASE WHEN {$official} THEN p.verified_at ELSE p.created_at END";
            $where[] = "({$eventTime}) >= :range_start AND ({$eventTime}) < :range_end";
            $params[':range_start'] = AccountingReportingPeriod::sql($range['start_at']);
            $params[':range_end'] = AccountingReportingPeriod::sql($range['end_exclusive']);
        }

        $eventTime = '(CASE WHEN ' . PaymentReportingScope::officialCondition('p') . ' THEN p.verified_at ELSE p.created_at END)';
        if (($filters['date_from'] ?? '') !== '') {
            $where[] = "{$eventTime} >= :date_from";
            $params[':date_from'] = $filters['date_from'] . ' 00:00:00';
        }
        if (($filters['date_to'] ?? '') !== '') {
            $where[] = "{$eventTime} < :date_to";
            $params[':date_to'] = (new DateTimeImmutable($filters['date_to']))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        }
        if (($filters['academic_year'] ?? '') !== '') {
            $where[] = 'b.academic_year = :academic_year';
            $params[':academic_year'] = $filters['academic_year'];
        }
        if (($filters['semester'] ?? '') !== '') {
            $where[] = 'b.semester = :semester';
            $params[':semester'] = $filters['semester'];
        }
        if (($filters['payment_method'] ?? '') !== '') {
            $where[] = 'p.payment_method = :payment_method';
            $params[':payment_method'] = $filters['payment_method'];
        }
        if (($filters['review'] ?? '') === '1') {
            $where[] = $this->needsReviewCondition();
        }

        if ($filters['processed_by'] !== '') {
            $where[] = 'p.verified_by = :processed_by';
            $params[':processed_by'] = (int) $filters['processed_by'];
        }

        if ($filters['category_id'] !== '') {
            $where[] = 'EXISTS (SELECT 1 FROM payment_allocations pa2 JOIN billing_items bi2 ON bi2.billing_item_id = pa2.billing_item_id JOIN fees f2 ON f2.fee_id = bi2.fee_id WHERE pa2.payment_id = p.payment_id AND f2.category_id = :category_id)';
            $params[':category_id'] = (int) $filters['category_id'];
        }

        return [implode(' AND ', $where), $params];
    }

    /** One row per payment; category selection restricts applied amounts, not just membership. */
    private function allocationJoin(array $filters): string {
        $category = (int) ($filters['category_id'] ?? 0);
        $categoryWhere = $category > 0 ? 'WHERE f.category_id = ' . $category : '';
        return "LEFT JOIN (
            SELECT pa.payment_id, SUM(pa.allocated_amount) AS applied_amount
            FROM payment_allocations pa
            JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id
            JOIN fees f ON f.fee_id=bi.fee_id
            {$categoryWhere}
            GROUP BY pa.payment_id
        ) a ON a.payment_id=p.payment_id";
    }
}
