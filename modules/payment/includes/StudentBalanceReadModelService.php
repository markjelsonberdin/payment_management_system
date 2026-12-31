<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentMoney.php';
require_once __DIR__ . '/PaymentReportingScope.php';
require_once __DIR__ . '/StudentCreditLedgerService.php';

/**
 * Authoritative Exact-Centavo Student Balance & Historical As-Of Read Model (OR-03 §3, §9 & Billing §16, §18, §23).
 *
 * Canonical equations (integer centavos via PaymentMoney — zero PHP floats):
 * - Effective Item Billing = max(0, Original Billing + Posted Debit Adjustments - Posted Credit Adjustments)
 * - Net Payment Allocations = max(0, Valid Official Verified Allocations - Posted Allocation Reversals)
 * - Item Outstanding = max(0, Effective Item Billing - Net Payment Allocations - Posted Credit Applications)
 * - Billing Outstanding = max(0, sum(Item Effective) - Historical Discount - sum(Net Payment Allocations) - sum(Credit Applications))
 * - Available Student Credit = max(0, Posted Credit Deposits - Posted Credit Applications - Posted Refunds)
 *
 * Pending or ApprovedPendingPosting OR-03 requests NEVER alter financial outputs until Posted.
 * Historical As-Of Reporting evaluates every ledger record strictly at or before the selected Asia/Manila cutoff.
 */
final class StudentBalanceReadModelService
{
    private const MAX_CENTAVOS = 999999999999; // DECIMAL(12,2)

    private ?array $tablePresence = null;

    public function __construct(private readonly PDO $pdo) {}

    /**
     * Authoritative balance & item breakdown for a single billing (current or historical As-Of Asia/Manila).
     */
    public function billingSummary(int $billingId, ?string $asOfManila = null): ?array
    {
        $cutoff = StudentCreditLedgerService::normalizeCutoff($asOfManila);
        $params = [$billingId];
        $sql = 'SELECT b.billing_id, b.student_id, b.academic_term_id, b.academic_year, b.semester, b.billing_type,
                       b.total_amount, b.discount_amount, b.remaining_balance, b.billing_status, b.created_at,
                       s.student_number, s.full_name
                FROM billing b
                JOIN students s ON s.student_id = b.student_id
                WHERE b.billing_id = ?';
        if ($cutoff !== null) {
            $sql .= ' AND b.created_at <= ?';
            $params[] = $cutoff;
        }
        $q = $this->pdo->prepare($sql);
        $q->execute($params);
        $billing = $q->fetch(PDO::FETCH_ASSOC);
        if (!$billing) return null;

        return $this->hydrateBilling($billing, $cutoff);
    }

    /**
     * Section 18: Student Account summary displaying:
     * - All eligible billed terms separately (old balances remain attached to their original AY & Semester)
     * - Outstanding balance per term
     * - Consolidated outstanding balance across terms
     * - Student Credit separately (never netted as a negative invoice)
     * - Clear CURRENT vs HISTORICAL_AS_OF mode + Asia/Manila cutoff
     */
    public function studentAccountSummary(int $studentId, ?string $asOfManila = null): array
    {
        $cutoff = StudentCreditLedgerService::normalizeCutoff($asOfManila);
        $params = [$studentId];
        $sql = 'SELECT b.billing_id, b.student_id, b.academic_term_id, b.academic_year, b.semester, b.billing_type,
                       b.total_amount, b.discount_amount, b.remaining_balance, b.billing_status, b.created_at,
                       s.student_number, s.full_name
                FROM billing b
                JOIN students s ON s.student_id = b.student_id
                WHERE b.student_id = ?';
        if ($cutoff !== null) {
            $sql .= ' AND b.created_at <= ?';
            $params[] = $cutoff;
        }
        $sql .= ' ORDER BY b.academic_year ASC, FIELD(b.semester, \'1st\', \'2nd\', \'Summer\'), b.billing_id ASC';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $sql = str_replace("FIELD(b.semester, '1st', '2nd', 'Summer'), ", 'b.semester ASC, ', $sql);
        }
        $q = $this->pdo->prepare($sql);
        $q->execute($params);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);

        $terms = [];
        $consolidatedEffective = 0;
        $consolidatedPaid = 0;
        $consolidatedCreditApplied = 0;
        $consolidatedOutstanding = 0;

        foreach ($rows as $row) {
            $hydrated = $this->hydrateBilling($row, $cutoff);
            $terms[] = $hydrated;
            $consolidatedEffective += $hydrated['effective_total_centavos'];
            $consolidatedPaid += $hydrated['net_allocated_centavos'];
            $consolidatedCreditApplied += $hydrated['credit_applications_centavos'];
            $consolidatedOutstanding += $hydrated['outstanding_balance_centavos'];
        }

        $credit = $this->hasTable('student_credit_ledger')
            ? (new StudentCreditLedgerService($this->pdo))->studentCreditBalance($studentId, $cutoff)
            : [
                'student_id' => $studentId,
                'available_credit_centavos' => 0,
                'available_credit' => '0.00',
                'deposits_total' => '0.00',
                'applications_total' => '0.00',
                'refunds_total' => '0.00',
                'never_auto_expires' => true,
                'entries' => [],
            ];

        return [
            'student_id' => $studentId,
            'position_mode' => $cutoff === null ? 'CURRENT' : 'HISTORICAL_AS_OF',
            'as_of_cutoff' => $cutoff,
            'timezone' => 'Asia/Manila',
            'terms' => $terms,
            'open_terms' => array_values(array_filter($terms, static fn(array $t): bool => $t['outstanding_balance_centavos'] > 0)),
            'consolidated_effective_centavos' => $consolidatedEffective,
            'consolidated_effective' => PaymentMoney::fromCentavos($consolidatedEffective, self::MAX_CENTAVOS)->toDecimalString(),
            'consolidated_paid_centavos' => $consolidatedPaid,
            'consolidated_paid' => PaymentMoney::fromCentavos($consolidatedPaid, self::MAX_CENTAVOS)->toDecimalString(),
            'consolidated_credit_applied_centavos' => $consolidatedCreditApplied,
            'consolidated_credit_applied' => PaymentMoney::fromCentavos($consolidatedCreditApplied, self::MAX_CENTAVOS)->toDecimalString(),
            'consolidated_outstanding_centavos' => $consolidatedOutstanding,
            'consolidated_outstanding' => PaymentMoney::fromCentavos($consolidatedOutstanding, self::MAX_CENTAVOS)->toDecimalString(),
            'student_credit' => [
                'available_credit_centavos' => $credit['available_credit_centavos'],
                'available_credit' => $credit['available_credit'],
                'never_auto_expires' => true,
            ],
        ];
    }

    /**
     * Section 23: Historical As-Of Financial Position Report (Asia/Manila).
     * Reconstructs total assessed, posted adjustments, official verified collections, outstanding receivables,
     * and available Student Credit strictly as of the selected date/time cutoff.
     */
    public function historicalAsOfReport(string $asOfManila, ?string $academicYear = null, ?string $semester = null): array
    {
        $cutoff = StudentCreditLedgerService::normalizeCutoff($asOfManila);
        if ($cutoff === null) {
            throw new StudentCreditException('AS_OF_DATE_REQUIRED', 'An explicit As-Of date/time cutoff is required for historical reporting.', 422);
        }

        $where = ['b.created_at <= ?'];
        $params = [$cutoff];
        if ($academicYear !== null && trim($academicYear) !== '') {
            $where[] = 'b.academic_year = ?';
            $params[] = trim($academicYear);
        }
        if ($semester !== null && trim($semester) !== '') {
            $where[] = 'b.semester = ?';
            $params[] = trim($semester);
        }

        $q = $this->pdo->prepare(
            'SELECT b.billing_id, b.student_id, b.academic_term_id, b.academic_year, b.semester, b.billing_type,
                    b.total_amount, b.discount_amount, b.remaining_balance, b.billing_status, b.created_at,
                    s.student_number, s.full_name
             FROM billing b
             JOIN students s ON s.student_id = b.student_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY b.billing_id ASC'
        );
        $q->execute($params);
        $billings = $q->fetchAll(PDO::FETCH_ASSOC);

        $grossOriginal = 0;
        $totalDebits = 0;
        $totalCredits = 0;
        $totalDiscounts = 0;
        $totalEffective = 0;
        $totalOfficialCollections = 0;
        $totalAllocationReversals = 0;
        $totalNetAllocated = 0;
        $totalCreditApplied = 0;
        $totalOutstanding = 0;

        foreach ($billings as $b) {
            $h = $this->hydrateBilling($b, $cutoff);
            $grossOriginal += $h['original_gross_centavos'];
            $totalDebits += $h['debit_adjustments_centavos'];
            $totalCredits += $h['credit_adjustments_centavos'];
            $totalDiscounts += $h['discount_centavos'];
            $totalEffective += $h['effective_total_centavos'];
            $totalOfficialCollections += $h['valid_allocations_centavos'];
            $totalAllocationReversals += $h['allocation_reversals_centavos'];
            $totalNetAllocated += $h['net_allocated_centavos'];
            $totalCreditApplied += $h['credit_applications_centavos'];
            $totalOutstanding += $h['outstanding_balance_centavos'];
        }

        $creditSummary = $this->hasTable('student_credit_ledger')
            ? (new StudentCreditLedgerService($this->pdo))->agingAndUnclaimedReport($cutoff)
            : ['total_available_credit_centavos' => 0, 'total_available_credit' => '0.00', 'student_count' => 0];

        return [
            'position_mode' => 'HISTORICAL_AS_OF',
            'as_of_cutoff' => $cutoff,
            'timezone' => 'Asia/Manila',
            'filters' => ['academic_year' => $academicYear, 'semester' => $semester],
            'billing_count' => count($billings),
            'original_gross_centavos' => $grossOriginal,
            'original_gross' => PaymentMoney::fromCentavos($grossOriginal, self::MAX_CENTAVOS)->toDecimalString(),
            'posted_debit_adjustments_centavos' => $totalDebits,
            'posted_debit_adjustments' => PaymentMoney::fromCentavos($totalDebits, self::MAX_CENTAVOS)->toDecimalString(),
            'posted_credit_adjustments_centavos' => $totalCredits,
            'posted_credit_adjustments' => PaymentMoney::fromCentavos($totalCredits, self::MAX_CENTAVOS)->toDecimalString(),
            'historical_discounts_centavos' => $totalDiscounts,
            'historical_discounts' => PaymentMoney::fromCentavos($totalDiscounts, self::MAX_CENTAVOS)->toDecimalString(),
            'effective_assessed_centavos' => $totalEffective,
            'effective_assessed' => PaymentMoney::fromCentavos($totalEffective, self::MAX_CENTAVOS)->toDecimalString(),
            'official_verified_allocations_centavos' => $totalOfficialCollections,
            'official_verified_allocations' => PaymentMoney::fromCentavos($totalOfficialCollections, self::MAX_CENTAVOS)->toDecimalString(),
            'posted_allocation_reversals_centavos' => $totalAllocationReversals,
            'posted_allocation_reversals' => PaymentMoney::fromCentavos($totalAllocationReversals, self::MAX_CENTAVOS)->toDecimalString(),
            'net_allocated_collections_centavos' => $totalNetAllocated,
            'net_allocated_collections' => PaymentMoney::fromCentavos($totalNetAllocated, self::MAX_CENTAVOS)->toDecimalString(),
            'posted_credit_applications_centavos' => $totalCreditApplied,
            'posted_credit_applications' => PaymentMoney::fromCentavos($totalCreditApplied, self::MAX_CENTAVOS)->toDecimalString(),
            'outstanding_receivables_centavos' => $totalOutstanding,
            'outstanding_receivables' => PaymentMoney::fromCentavos($totalOutstanding, self::MAX_CENTAVOS)->toDecimalString(),
            'available_student_credit_centavos' => $creditSummary['total_available_credit_centavos'],
            'available_student_credit' => $creditSummary['total_available_credit'],
            'students_with_credit' => $creditSummary['student_count'],
        ];
    }

    private function hydrateBilling(array $billing, ?string $cutoff): array
    {
        $billingId = (int)$billing['billing_id'];
        $itemSql = 'SELECT billing_item_id, fee_id, fee_name, amount, paid_amount, remaining_amount, status, source_context, added_at
                    FROM billing_items
                    WHERE billing_id = ?';
        $itemParams = [$billingId];
        if ($cutoff !== null) {
            $itemSql .= ' AND (added_at IS NULL OR added_at <= ?)';
            $itemParams[] = $cutoff;
        }
        $itemSql .= ' ORDER BY billing_item_id ASC';
        $q = $this->pdo->prepare($itemSql);
        $q->execute($itemParams);
        $itemsRaw = $q->fetchAll(PDO::FETCH_ASSOC);

        $adjustmentsByItem = $this->loadPostedAdjustments($billingId, $cutoff);
        $allocationsByItem = $this->loadValidAllocations($billingId, $cutoff);
        $reversalsByItem = $this->loadAllocationReversals($billingId, $cutoff);
        $creditAppsByItem = $this->loadCreditApplications($billingId, $cutoff);
        $pendingByItem = $this->loadPendingCorrections($billingId);

        $origGrossSum = 0;
        $debitSum = 0;
        $creditSum = 0;
        $effectiveItemsSum = 0;
        $validAllocSum = 0;
        $reversalSum = 0;
        $netAllocSum = 0;
        $creditAppSum = 0;
        $clampedItemsOutstandingSum = 0;
        $items = [];

        foreach ($itemsRaw as $ir) {
            $iid = (int)$ir['billing_item_id'];
            $orig = PaymentMoney::fromDecimalString((string)$ir['amount'], self::MAX_CENTAVOS)->toCentavos();
            $adjInfo = $adjustmentsByItem[$iid] ?? ['debit' => 0, 'credit' => 0, 'rows' => []];
            $debit = $adjInfo['debit'];
            $credit = $adjInfo['credit'];
            $effective = max(0, $orig + $debit - $credit);

            $validAlloc = $allocationsByItem[$iid] ?? 0;
            $reversed = $reversalsByItem[$iid] ?? 0;
            $netAlloc = max(0, $validAlloc - $reversed);
            $creditApp = $creditAppsByItem[$iid] ?? 0;
            $outstanding = max(0, $effective - $netAlloc - $creditApp);
            $status = $outstanding === 0 && $effective >= 0 ? 'Paid' : (($netAlloc + $creditApp) > 0 ? 'Partial' : 'Unpaid');

            $origGrossSum += $orig;
            $debitSum += $debit;
            $creditSum += $credit;
            $effectiveItemsSum += $effective;
            $validAllocSum += $validAlloc;
            $reversalSum += $reversed;
            $netAllocSum += $netAlloc;
            $creditAppSum += $creditApp;
            $clampedItemsOutstandingSum += $outstanding;

            $items[] = [
                'billing_item_id' => $iid,
                'fee_id' => $ir['fee_id'] === null ? null : (int)$ir['fee_id'],
                'fee_name' => (string)$ir['fee_name'],
                'original_amount_centavos' => $orig,
                'original_amount' => PaymentMoney::fromCentavos($orig, self::MAX_CENTAVOS)->toDecimalString(),
                'debit_adjustments_centavos' => $debit,
                'debit_adjustments' => PaymentMoney::fromCentavos($debit, self::MAX_CENTAVOS)->toDecimalString(),
                'credit_adjustments_centavos' => $credit,
                'credit_adjustments' => PaymentMoney::fromCentavos($credit, self::MAX_CENTAVOS)->toDecimalString(),
                'effective_amount_centavos' => $effective,
                'effective_amount' => PaymentMoney::fromCentavos($effective, self::MAX_CENTAVOS)->toDecimalString(),
                'valid_allocations_centavos' => $validAlloc,
                'valid_allocations' => PaymentMoney::fromCentavos($validAlloc, self::MAX_CENTAVOS)->toDecimalString(),
                'allocation_reversals_centavos' => $reversed,
                'allocation_reversals' => PaymentMoney::fromCentavos($reversed, self::MAX_CENTAVOS)->toDecimalString(),
                'net_allocated_centavos' => $netAlloc,
                'net_allocated' => PaymentMoney::fromCentavos($netAlloc, self::MAX_CENTAVOS)->toDecimalString(),
                'credit_applications_centavos' => $creditApp,
                'credit_applications' => PaymentMoney::fromCentavos($creditApp, self::MAX_CENTAVOS)->toDecimalString(),
                'outstanding_centavos' => $outstanding,
                'outstanding' => PaymentMoney::fromCentavos($outstanding, self::MAX_CENTAVOS)->toDecimalString(),
                'status' => $status,
                'posted_adjustments' => $adjInfo['rows'],
                'pending_corrections' => $pendingByItem[$iid] ?? [],
            ];
        }

        // Historical discount is preserved and applied ONCE at billing header level (never double-subtracted).
        // Summing clamped per-item outstanding balances prevents an item-level over-application from
        // silently zeroing out unrelated unpaid items on the same billing.
        $discount = PaymentMoney::fromDecimalString((string)($billing['discount_amount'] ?? '0.00'), self::MAX_CENTAVOS)->toCentavos();
        $effectiveTotal = max(0, $effectiveItemsSum - $discount);
        $billingOutstanding = max(0, $clampedItemsOutstandingSum - $discount);
        $billingStatus = $billingOutstanding === 0 ? 'Paid' : (($netAllocSum + $creditAppSum) > 0 ? 'Partial' : 'Unpaid');

        return [
            'billing_id' => $billingId,
            'student_id' => (int)$billing['student_id'],
            'student_number' => (string)$billing['student_number'],
            'full_name' => (string)$billing['full_name'],
            'academic_term_id' => $billing['academic_term_id'] === null ? null : (int)$billing['academic_term_id'],
            'academic_year' => (string)$billing['academic_year'],
            'semester' => (string)$billing['semester'],
            'billing_type' => (string)$billing['billing_type'],
            'position_mode' => $cutoff === null ? 'CURRENT' : 'HISTORICAL_AS_OF',
            'as_of_cutoff' => $cutoff,
            'timezone' => 'Asia/Manila',
            'original_gross_centavos' => $origGrossSum,
            'original_gross' => PaymentMoney::fromCentavos($origGrossSum, self::MAX_CENTAVOS)->toDecimalString(),
            'debit_adjustments_centavos' => $debitSum,
            'debit_adjustments' => PaymentMoney::fromCentavos($debitSum, self::MAX_CENTAVOS)->toDecimalString(),
            'credit_adjustments_centavos' => $creditSum,
            'credit_adjustments' => PaymentMoney::fromCentavos($creditSum, self::MAX_CENTAVOS)->toDecimalString(),
            'discount_centavos' => $discount,
            'discount_amount' => PaymentMoney::fromCentavos($discount, self::MAX_CENTAVOS)->toDecimalString(),
            'effective_total_centavos' => $effectiveTotal,
            'effective_total' => PaymentMoney::fromCentavos($effectiveTotal, self::MAX_CENTAVOS)->toDecimalString(),
            'valid_allocations_centavos' => $validAllocSum,
            'valid_allocations' => PaymentMoney::fromCentavos($validAllocSum, self::MAX_CENTAVOS)->toDecimalString(),
            'allocation_reversals_centavos' => $reversalSum,
            'allocation_reversals' => PaymentMoney::fromCentavos($reversalSum, self::MAX_CENTAVOS)->toDecimalString(),
            'net_allocated_centavos' => $netAllocSum,
            'net_allocated' => PaymentMoney::fromCentavos($netAllocSum, self::MAX_CENTAVOS)->toDecimalString(),
            'credit_applications_centavos' => $creditAppSum,
            'credit_applications' => PaymentMoney::fromCentavos($creditAppSum, self::MAX_CENTAVOS)->toDecimalString(),
            'outstanding_balance_centavos' => $billingOutstanding,
            'outstanding_balance' => PaymentMoney::fromCentavos($billingOutstanding, self::MAX_CENTAVOS)->toDecimalString(),
            'billing_status' => $billingStatus,
            'items' => $items,
        ];
    }

    private function loadPostedAdjustments(int $billingId, ?string $cutoff): array
    {
        if (!$this->hasTable('billing_adjustments')) return [];
        $sql = 'SELECT adjustment_id, billing_item_id, adjustment_type, amount, business_reference, evidence_reference, reason, requested_by, approved_by, effective_posted_at
                FROM billing_adjustments WHERE billing_id = ?';
        $params = [$billingId];
        if ($cutoff !== null) { $sql .= ' AND effective_posted_at <= ?'; $params[] = $cutoff; }
        $sql .= ' ORDER BY effective_posted_at ASC, adjustment_id ASC';
        $q = $this->pdo->prepare($sql);
        $q->execute($params);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $iid = (int)$r['billing_item_id'];
            if (!isset($out[$iid])) $out[$iid] = ['debit' => 0, 'credit' => 0, 'rows' => []];
            $c = PaymentMoney::fromDecimalString((string)$r['amount'], self::MAX_CENTAVOS)->toCentavos();
            if ($r['adjustment_type'] === 'DEBIT') $out[$iid]['debit'] += $c;
            else $out[$iid]['credit'] += $c;
            $out[$iid]['rows'][] = $r;
        }
        return $out;
    }

    private function loadValidAllocations(int $billingId, ?string $cutoff): array
    {
        if (!$this->hasTable('payment_allocations') || !$this->hasTable('payments')) return [];
        $official = PaymentReportingScope::officialCondition('p');
        $sql = "SELECT pa.billing_item_id, pa.allocated_amount
                FROM payment_allocations pa
                JOIN billing_items bi ON bi.billing_item_id = pa.billing_item_id
                JOIN payments p ON p.payment_id = pa.payment_id
                WHERE bi.billing_id = ? AND {$official}";
        $params = [$billingId];
        if ($cutoff !== null) {
            $sql .= ' AND COALESCE(p.verified_at, p.created_at) <= ?';
            $params[] = $cutoff;
        }
        $q = $this->pdo->prepare($sql);
        $q->execute($params);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $iid = (int)$r['billing_item_id'];
            $out[$iid] = ($out[$iid] ?? 0) + PaymentMoney::fromDecimalString((string)$r['allocated_amount'], self::MAX_CENTAVOS)->toCentavos();
        }
        return $out;
    }

    private function loadAllocationReversals(int $billingId, ?string $cutoff): array
    {
        if (!$this->hasTable('billing_allocation_reversals')) return [];
        $sql = 'SELECT billing_item_id, reversed_amount FROM billing_allocation_reversals WHERE billing_id = ?';
        $params = [$billingId];
        if ($cutoff !== null) { $sql .= ' AND effective_posted_at <= ?'; $params[] = $cutoff; }
        $q = $this->pdo->prepare($sql);
        $q->execute($params);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $iid = (int)$r['billing_item_id'];
            $out[$iid] = ($out[$iid] ?? 0) + PaymentMoney::fromDecimalString((string)$r['reversed_amount'], self::MAX_CENTAVOS)->toCentavos();
        }
        return $out;
    }

    private function loadCreditApplications(int $billingId, ?string $cutoff): array
    {
        if (!$this->hasTable('student_credit_ledger')) return [];
        $sql = "SELECT applied_billing_item_id, amount FROM student_credit_ledger
                WHERE entry_type = 'CREDIT_APPLICATION' AND applied_billing_id = ? AND applied_billing_item_id IS NOT NULL";
        $params = [$billingId];
        if ($cutoff !== null) { $sql .= ' AND effective_posted_at <= ?'; $params[] = $cutoff; }
        $q = $this->pdo->prepare($sql);
        $q->execute($params);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $iid = (int)$r['applied_billing_item_id'];
            $out[$iid] = ($out[$iid] ?? 0) + PaymentMoney::fromDecimalString((string)$r['amount'], self::MAX_CENTAVOS)->toCentavos();
        }
        return $out;
    }

    private function loadPendingCorrections(int $billingId): array
    {
        if (!$this->hasTable('billing_correction_requests')) return [];
        $q = $this->pdo->prepare(
            "SELECT correction_request_id, billing_item_id, status, requested_amount, requested_delta, reason, created_at
             FROM billing_correction_requests
             WHERE billing_id = ? AND status IN ('PendingManagerReview','ApprovedPendingPosting')
             ORDER BY correction_request_id ASC"
        );
        $q->execute([$billingId]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['billing_item_id']][] = $r;
        }
        return $out;
    }

    private function hasTable(string $table): bool
    {
        if ($this->tablePresence === null) {
            $this->tablePresence = [];
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $rows = $this->pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
            } else {
                $rows = $this->pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
            }
            foreach ($rows as $name) $this->tablePresence[strtolower((string)$name)] = true;
        }
        return $this->tablePresence[strtolower($table)] ?? false;
    }
}
