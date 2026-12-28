<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentMoney.php';
require_once __DIR__ . '/SchoolSalesInventoryService.php';

final class SchoolSalesClosingException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}

/**
 * SS-BR-11 & SS-BR-12: School Sales Daily Cash Closing, Independent Reconciliation & Separated Reporting.
 *
 * Authoritative formulas (exact integer centavos via PaymentMoney — zero PHP floats):
 * - Expected Cash = Opening Cash + Cash Sales - Approved Cash Refunds
 * - Variance = Actual Cash - Expected Cash
 *
 * Workflow:
 * 1. Cashier opens shift with Opening Cash.
 * 2. Cashier counts physical cash and submits Daily Cash Closing (mandatory remarks if Variance != 0).
 * 3. Accounting Officer independently verifies (cannot self-verify) -> VERIFIED or DISCREPANCY_ESCALATED.
 * 4. Accounting Manager resolves escalated discrepancy (never mutates completed cash sales).
 */
final class SchoolSalesDailyClosingService
{
    private const MAX_CENTAVOS = 999999999999; // DECIMAL(12,2)

    public function __construct(private readonly PDO $pdo) {}

    public function openShift(string $businessDate, int $cashierId, string $openingCashDecimal, ?string $correlationId = null): array
    {
        $date = self::validateDate($businessDate);
        if ($cashierId <= 0) throw new SchoolSalesClosingException('CASHIER_INVALID', 'Valid cashier account required.', 403);
        try {
            $opening = PaymentMoney::fromDecimalString(trim($openingCashDecimal), self::MAX_CENTAVOS);
        } catch (Throwable) {
            throw new SchoolSalesClosingException('OPENING_CASH_INVALID', 'Opening cash must be a non-negative amount with up to two decimals.');
        }

        $cid = $correlationId !== null && $correlationId !== '' ? $correlationId : self::uuidV4();
        $this->pdo->beginTransaction();
        try {
            $exists = $this->pdo->prepare('SELECT closing_id FROM school_sales_daily_closings WHERE business_date = ? AND cashier_user_id = ? LIMIT 1');
            $exists->execute([$date, $cashierId]);
            if ($exists->fetchColumn()) {
                throw new SchoolSalesClosingException('CLOSING_ALREADY_OPEN', 'A daily cash closing shift already exists for this cashier and date.', 409);
            }
            $this->pdo->prepare(
                "INSERT INTO school_sales_daily_closings (business_date, cashier_user_id, opening_cash, expected_cash, status, correlation_id)
                 VALUES (?, ?, ?, ?, 'OPEN', ?)"
            )->execute([$date, $cashierId, $opening->toDecimalString(), $opening->toDecimalString(), $cid]);
            $closingId = (int)$this->pdo->lastInsertId();
            $this->appendEvent($closingId, 'SHIFT_OPENED', null, 'OPEN', ['opening_cash' => $opening->toDecimalString()], null, $cashierId, $cid);
            $row = $this->detail($closingId);
            $this->pdo->commit();
            return $row;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof SchoolSalesClosingException) throw $e;
            throw new SchoolSalesClosingException('SHIFT_OPEN_FAILED', 'Could not open daily cash closing shift.', 500, $e);
        }
    }

    public function submitClosing(int $closingId, int $cashierId, string $actualCashDecimal, string $cashierRemarks = '', ?string $correlationId = null): array
    {
        if ($closingId <= 0 || $cashierId <= 0) throw new SchoolSalesClosingException('VALIDATION_FAILED', 'Valid closing and cashier required.');
        try {
            $actual = PaymentMoney::fromDecimalString(trim($actualCashDecimal), self::MAX_CENTAVOS);
        } catch (Throwable) {
            throw new SchoolSalesClosingException('ACTUAL_CASH_INVALID', 'Actual cash count must be a non-negative amount with up to two decimals.');
        }
        $remarks = trim($cashierRemarks);
        if (mb_strlen($remarks) > 500) throw new SchoolSalesClosingException('REMARKS_TOO_LONG', 'Cashier remarks must not exceed 500 characters.');

        $cid = $correlationId !== null && $correlationId !== '' ? $correlationId : self::uuidV4();
        $this->pdo->beginTransaction();
        try {
            $row = $this->lockClosing($closingId);
            if ((int)$row['cashier_user_id'] !== $cashierId) {
                throw new SchoolSalesClosingException('CLOSING_OWNER_MISMATCH', 'Only the shift owner cashier may submit this daily closing.', 403);
            }
            if ($row['status'] !== 'OPEN') {
                throw new SchoolSalesClosingException('CLOSING_NOT_OPEN', 'Only an OPEN daily closing shift can be submitted.', 409);
            }

            $totals = $this->computeDayTotalsCentavos((string)$row['business_date'], $cashierId);
            $openingC = PaymentMoney::fromDecimalString((string)$row['opening_cash'], self::MAX_CENTAVOS)->toCentavos();
            $salesC = $totals['cash_sales_centavos'];
            $refundsC = $totals['approved_refunds_centavos'];
            // SS-BR-11: Expected Cash = Opening Cash + Cash Sales - Approved Cash Refunds
            $expectedC = $openingC + $salesC - $refundsC;
            $actualC = $actual->toCentavos();
            // SS-BR-11: Variance = Actual Cash - Expected Cash
            $varianceC = $actualC - $expectedC;

            if ($varianceC !== 0 && $remarks === '') {
                throw new SchoolSalesClosingException('VARIANCE_REMARKS_REQUIRED', 'Documented explanation is mandatory whenever actual cash differs from expected cash.', 422);
            }

            $salesDec = PaymentMoney::fromCentavos($salesC, self::MAX_CENTAVOS)->toDecimalString();
            $refundsDec = PaymentMoney::fromCentavos($refundsC, self::MAX_CENTAVOS)->toDecimalString();
            $expectedDec = self::signedDecimal($expectedC);
            $actualDec = $actual->toDecimalString();
            $varianceDec = self::signedDecimal($varianceC);

            $this->pdo->prepare(
                "UPDATE school_sales_daily_closings
                 SET cash_sales_total = ?, approved_refunds_total = ?, expected_cash = ?,
                     actual_cash = ?, variance_amount = ?, cashier_remarks = ?,
                     status = 'SUBMITTED', submitted_at = CURRENT_TIMESTAMP(6)
                 WHERE closing_id = ?"
            )->execute([$salesDec, $refundsDec, $expectedDec, $actualDec, $varianceDec, $remarks !== '' ? $remarks : null, $closingId]);

            $this->appendEvent(
                $closingId,
                'CLOSING_SUBMITTED',
                'OPEN',
                'SUBMITTED',
                [
                    'opening_cash' => (string)$row['opening_cash'],
                    'cash_sales_total' => $salesDec,
                    'approved_refunds_total' => $refundsDec,
                    'expected_cash' => $expectedDec,
                    'actual_cash' => $actualDec,
                    'variance_amount' => $varianceDec,
                ],
                $remarks !== '' ? $remarks : null,
                $cashierId,
                $cid
            );
            $updated = $this->detail($closingId);
            $this->pdo->commit();
            return $updated;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof SchoolSalesClosingException) throw $e;
            throw new SchoolSalesClosingException('CLOSING_SUBMIT_FAILED', 'Could not submit daily cash closing.', 500, $e);
        }
    }

    /**
     * SS-BR-11: Accounting Officer independent verification (or escalation of unresolved discrepancy to Accounting Manager).
     */
    public function verifyClosing(int $closingId, int $officerId, string $remarks, bool $escalateToManager = false, ?string $correlationId = null): array
    {
        if ($closingId <= 0 || $officerId <= 0) throw new SchoolSalesClosingException('VALIDATION_FAILED', 'Valid closing and Accounting Officer required.');
        $cleanRemarks = trim($remarks);
        if ($cleanRemarks === '' || mb_strlen($cleanRemarks) > 500) {
            throw new SchoolSalesClosingException('VERIFICATION_REMARKS_REQUIRED', 'Verification or escalation remarks (1 to 500 characters) are required.');
        }

        $cid = $correlationId !== null && $correlationId !== '' ? $correlationId : self::uuidV4();
        $this->pdo->beginTransaction();
        try {
            $row = $this->lockClosing($closingId);
            if ((int)$row['cashier_user_id'] === $officerId) {
                throw new SchoolSalesClosingException('SELF_VERIFICATION_FORBIDDEN', 'Cashier cannot independently verify their own daily cash closing.', 403);
            }
            if ($row['status'] !== 'SUBMITTED') {
                throw new SchoolSalesClosingException('CLOSING_NOT_SUBMITTED', 'Only SUBMITTED daily cash closings can be verified or escalated.', 409);
            }

            if ($escalateToManager) {
                $this->pdo->prepare(
                    "UPDATE school_sales_daily_closings
                     SET status = 'DISCREPANCY_ESCALATED', verified_by = ?, verified_at = CURRENT_TIMESTAMP(6),
                         verification_remarks = ?, escalated_by = ?, escalated_at = CURRENT_TIMESTAMP(6), escalation_reason = ?
                     WHERE closing_id = ?"
                )->execute([$officerId, $cleanRemarks, $officerId, $cleanRemarks, $closingId]);
                $this->appendEvent($closingId, 'DISCREPANCY_ESCALATED', 'SUBMITTED', 'DISCREPANCY_ESCALATED', ['variance_amount' => $row['variance_amount']], $cleanRemarks, $officerId, $cid);
            } else {
                $this->pdo->prepare(
                    "UPDATE school_sales_daily_closings
                     SET status = 'VERIFIED', verified_by = ?, verified_at = CURRENT_TIMESTAMP(6), verification_remarks = ?
                     WHERE closing_id = ?"
                )->execute([$officerId, $cleanRemarks, $closingId]);
                $this->appendEvent($closingId, 'CLOSING_VERIFIED', 'SUBMITTED', 'VERIFIED', ['variance_amount' => $row['variance_amount']], $cleanRemarks, $officerId, $cid);
            }

            $updated = $this->detail($closingId);
            $this->pdo->commit();
            return $updated;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof SchoolSalesClosingException) throw $e;
            throw new SchoolSalesClosingException('CLOSING_VERIFY_FAILED', 'Could not record independent cash verification.', 500, $e);
        }
    }

    /**
     * SS-BR-11: Accounting Manager resolves an escalated cash reconciliation discrepancy without altering sales records.
     */
    public function resolveEscalatedDiscrepancy(int $closingId, int $managerId, string $resolutionRemarks, ?string $correlationId = null): array
    {
        if ($closingId <= 0 || $managerId <= 0) throw new SchoolSalesClosingException('VALIDATION_FAILED', 'Valid closing and Accounting Manager required.');
        $clean = trim($resolutionRemarks);
        if ($clean === '' || mb_strlen($clean) > 500) {
            throw new SchoolSalesClosingException('RESOLUTION_REMARKS_REQUIRED', 'Mandatory Manager resolution remarks are required.');
        }

        $cid = $correlationId !== null && $correlationId !== '' ? $correlationId : self::uuidV4();
        $this->pdo->beginTransaction();
        try {
            $row = $this->lockClosing($closingId);
            if ((int)$row['cashier_user_id'] === $managerId) {
                throw new SchoolSalesClosingException('SELF_RESOLUTION_FORBIDDEN', 'Manager cannot resolve their own cashier shift discrepancy.', 403);
            }
            if ($row['status'] !== 'DISCREPANCY_ESCALATED') {
                throw new SchoolSalesClosingException('CLOSING_NOT_ESCALATED', 'Only escalated discrepancies can be resolved by Accounting Manager.', 409);
            }

            $this->pdo->prepare(
                "UPDATE school_sales_daily_closings
                 SET status = 'RESOLVED', resolved_by = ?, resolved_at = CURRENT_TIMESTAMP(6), resolution_remarks = ?
                 WHERE closing_id = ?"
            )->execute([$managerId, $clean, $closingId]);
            $this->appendEvent($closingId, 'DISCREPANCY_RESOLVED', 'DISCREPANCY_ESCALATED', 'RESOLVED', ['variance_amount' => $row['variance_amount']], $clean, $managerId, $cid);

            $updated = $this->detail($closingId);
            $this->pdo->commit();
            return $updated;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof SchoolSalesClosingException) throw $e;
            throw new SchoolSalesClosingException('CLOSING_RESOLVE_FAILED', 'Could not record Manager discrepancy resolution.', 500, $e);
        }
    }

    /**
     * SS-BR-12: Separated School Sales, Inventory & Cash Reconciliation Report (100% distinct from Tuition/Assessment).
     */
    public function salesAndReconciliationReport(string $startDate, string $endDate): array
    {
        $start = self::validateDate($startDate) . ' 00:00:00';
        $end = self::validateDate($endDate) . ' 23:59:59';

        // 1. Daily sales & Cashier summaries (Cash-Only School Sales)
        $salesQ = $this->pdo->prepare(
            "SELECT DATE(sold_at) AS sale_date, cashier_id, total_amount
             FROM cash_sales
             WHERE sale_status = 'Completed' AND sold_at >= ? AND sold_at <= ?
             ORDER BY sold_at ASC"
        );
        $salesQ->execute([$start, $end]);
        $dailyCentavos = [];
        $cashierCentavos = [];
        $grossSalesCentavos = 0;
        $salesCount = 0;
        foreach ($salesQ->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $c = PaymentMoney::fromDecimalString((string)$r['total_amount'], self::MAX_CENTAVOS)->toCentavos();
            $grossSalesCentavos += $c;
            $salesCount++;
            $d = (string)$r['sale_date'];
            $dailyCentavos[$d] = ($dailyCentavos[$d] ?? 0) + $c;
            $cid = (int)$r['cashier_id'];
            $cashierCentavos[$cid] = ($cashierCentavos[$cid] ?? 0) + $c;
        }

        // 2. Product & Category breakdown
        $itemQ = $this->pdo->prepare(
            "SELECT csi.category_name_snapshot, csi.item_name_snapshot, csi.quantity, csi.line_total
             FROM cash_sale_items csi
             JOIN cash_sales cs ON cs.cash_sale_id = csi.cash_sale_id
             WHERE cs.sale_status = 'Completed' AND cs.sold_at >= ? AND cs.sold_at <= ?"
        );
        $itemQ->execute([$start, $end]);
        $byCategory = [];
        $byProduct = [];
        foreach ($itemQ->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $c = PaymentMoney::fromDecimalString((string)$r['line_total'], self::MAX_CENTAVOS)->toCentavos();
            $qty = (int)$r['quantity'];
            $cat = (string)$r['category_name_snapshot'];
            $prod = (string)$r['item_name_snapshot'];
            if (!isset($byCategory[$cat])) $byCategory[$cat] = ['category' => $cat, 'quantity' => 0, 'centavos' => 0];
            $byCategory[$cat]['quantity'] += $qty;
            $byCategory[$cat]['centavos'] += $c;
            if (!isset($byProduct[$prod])) $byProduct[$prod] = ['product' => $prod, 'category' => $cat, 'quantity' => 0, 'centavos' => 0];
            $byProduct[$prod]['quantity'] += $qty;
            $byProduct[$prod]['centavos'] += $c;
        }

        // 3. Approved cash refunds/voids summary
        $refundCentavos = 0;
        $refundCount = 0;
        if ($this->hasTable('cashier_sale_voids')) {
            $refQ = $this->pdo->prepare(
                "SELECT refund_total FROM cashier_sale_voids WHERE status = 'Completed' AND completed_at >= ? AND completed_at <= ?"
            );
            $refQ->execute([$start, $end]);
            foreach ($refQ->fetchAll(PDO::FETCH_COLUMN) as $amt) {
                $refundCentavos += PaymentMoney::fromDecimalString((string)$amt, self::MAX_CENTAVOS)->toCentavos();
                $refundCount++;
            }
        }

        // 4. Daily cash closings & discrepancies
        $closings = [];
        $discrepancies = [];
        if ($this->hasTable('school_sales_daily_closings')) {
            $clQ = $this->pdo->prepare('SELECT * FROM school_sales_daily_closings WHERE business_date >= ? AND business_date <= ? ORDER BY business_date DESC, closing_id DESC');
            $clQ->execute([$startDate, $endDate]);
            $closings = $clQ->fetchAll(PDO::FETCH_ASSOC);
            foreach ($closings as $cl) {
                if ($cl['variance_amount'] !== null && (string)$cl['variance_amount'] !== '0.00') {
                    $discrepancies[] = $cl;
                }
            }
        }

        // 5. Inventory availability & low-stock alerts
        $invSvc = new SchoolSalesInventoryService($this->pdo);
        $lowStock = $invSvc->inventoryTableInstalled() ? $invSvc->stockOverview(true) : [];

        return [
            'revenue_stream' => 'SCHOOL_SALES_ONLY',
            'excludes_academic_tuition_and_fees' => true,
            'period' => ['start_date' => $startDate, 'end_date' => $endDate, 'timezone' => 'Asia/Manila'],
            'summary' => [
                'completed_sales_count' => $salesCount,
                'gross_cash_sales' => PaymentMoney::fromCentavos($grossSalesCentavos, self::MAX_CENTAVOS)->toDecimalString(),
                'approved_refunds_count' => $refundCount,
                'approved_cash_refunds' => PaymentMoney::fromCentavos($refundCentavos, self::MAX_CENTAVOS)->toDecimalString(),
                'net_school_sales_cash' => self::signedDecimal($grossSalesCentavos - $refundCentavos),
            ],
            'daily_summary' => array_map(
                static fn(string $d, int $c): array => ['date' => $d, 'cash_sales' => PaymentMoney::fromCentavos($c, self::MAX_CENTAVOS)->toDecimalString()],
                array_keys($dailyCentavos),
                array_values($dailyCentavos)
            ),
            'category_breakdown' => array_values(array_map(
                static fn(array $x): array => ['category' => $x['category'], 'quantity' => $x['quantity'], 'sales_total' => PaymentMoney::fromCentavos($x['centavos'], self::MAX_CENTAVOS)->toDecimalString()],
                $byCategory
            )),
            'product_breakdown' => array_values(array_map(
                static fn(array $x): array => ['product' => $x['product'], 'category' => $x['category'], 'quantity' => $x['quantity'], 'sales_total' => PaymentMoney::fromCentavos($x['centavos'], self::MAX_CENTAVOS)->toDecimalString()],
                $byProduct
            )),
            'cashier_summary' => array_map(
                static fn(int $id, int $c): array => ['cashier_user_id' => $id, 'cash_sales' => PaymentMoney::fromCentavos($c, self::MAX_CENTAVOS)->toDecimalString()],
                array_keys($cashierCentavos),
                array_values($cashierCentavos)
            ),
            'low_stock_alerts' => $lowStock,
            'daily_closings' => $closings,
            'cash_discrepancies' => $discrepancies,
        ];
    }

    public function detail(int $closingId, ?int $restrictToCashierId = null): array
    {
        $q = $this->pdo->prepare('SELECT * FROM school_sales_daily_closings WHERE closing_id = ?');
        $q->execute([$closingId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new SchoolSalesClosingException('CLOSING_NOT_FOUND', 'Daily cash closing not found.', 404);
        if ($restrictToCashierId !== null && (int)$row['cashier_user_id'] !== $restrictToCashierId) {
            throw new SchoolSalesClosingException('CLOSING_OWNER_MISMATCH', 'Cashiers may only view their own daily cash closings.', 403);
        }
        $row = $this->enrichOpenRow($row);
        $ev = $this->pdo->prepare('SELECT * FROM school_sales_closing_events WHERE closing_id = ? ORDER BY closing_event_id ASC');
        $ev->execute([$closingId]);
        $row['events'] = $ev->fetchAll(PDO::FETCH_ASSOC);
        return $row;
    }

    public function listClosings(?string $status = null, int $limit = 50, ?int $cashierUserId = null): array
    {
        $limit = max(1, min(200, $limit));
        $params = [];
        $clauses = [];
        if ($status !== null && trim($status) !== '') {
            $clauses[] = 'status = ?';
            $params[] = trim($status);
        }
        if ($cashierUserId !== null) {
            $clauses[] = 'cashier_user_id = ?';
            $params[] = $cashierUserId;
        }
        $where = $clauses !== [] ? (' WHERE ' . implode(' AND ', $clauses)) : '';
        $q = $this->pdo->prepare("SELECT * FROM school_sales_daily_closings{$where} ORDER BY business_date DESC, closing_id DESC LIMIT {$limit}");
        $q->execute($params);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn(array $row): array => $this->enrichOpenRow($row), $rows);
    }

    private function enrichOpenRow(array $row): array
    {
        if (($row['status'] ?? '') !== 'OPEN') {
            return $row;
        }
        $totals = $this->computeDayTotalsCentavos((string)$row['business_date'], (int)$row['cashier_user_id']);
        $openingC = PaymentMoney::fromDecimalString((string)$row['opening_cash'], self::MAX_CENTAVOS)->toCentavos();
        $salesC = $totals['cash_sales_centavos'];
        $refundsC = $totals['approved_refunds_centavos'];
        $expectedC = $openingC + $salesC - $refundsC;

        $salesDec = PaymentMoney::fromCentavos($salesC, self::MAX_CENTAVOS)->toDecimalString();
        $refundsDec = PaymentMoney::fromCentavos($refundsC, self::MAX_CENTAVOS)->toDecimalString();
        $expectedDec = PaymentMoney::signedCentavosToDecimalString($expectedC);

        $row['live_cash_sales_total'] = $salesDec;
        $row['live_approved_refunds_total'] = $refundsDec;
        $row['live_expected_cash'] = $expectedDec;
        $row['cash_sales_total'] = $salesDec;
        $row['approved_refunds_total'] = $refundsDec;
        $row['expected_cash'] = $expectedDec;
        return $row;
    }

    public function listRecentDecisions(int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));
        $q = $this->pdo->query(
            "SELECT * FROM school_sales_daily_closings
             WHERE status = 'RESOLVED'
             ORDER BY COALESCE(resolved_at, updated_at, created_at) DESC, closing_id DESC
             LIMIT " . $limit
        );
        return $q ? $q->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    private function computeDayTotalsCentavos(string $businessDate, int $cashierId): array
    {
        $start = $businessDate . ' 00:00:00';
        $end = $businessDate . ' 23:59:59';
        $q = $this->pdo->prepare("SELECT total_amount FROM cash_sales WHERE cashier_id = ? AND sale_status = 'Completed' AND sold_at >= ? AND sold_at <= ?");
        $q->execute([$cashierId, $start, $end]);
        $sales = 0;
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $amt) {
            $sales += PaymentMoney::fromDecimalString((string)$amt, self::MAX_CENTAVOS)->toCentavos();
        }
        $refunds = 0;
        if ($this->hasTable('cashier_sale_voids')) {
            $rq = $this->pdo->prepare("SELECT refund_total FROM cashier_sale_voids WHERE cashier_user_id = ? AND status = 'Completed' AND completed_at >= ? AND completed_at <= ?");
            $rq->execute([$cashierId, $start, $end]);
            foreach ($rq->fetchAll(PDO::FETCH_COLUMN) as $amt) {
                $refunds += PaymentMoney::fromDecimalString((string)$amt, self::MAX_CENTAVOS)->toCentavos();
            }
        }
        return ['cash_sales_centavos' => $sales, 'approved_refunds_centavos' => $refunds];
    }

    private function lockClosing(int $closingId): array
    {
        $sql = 'SELECT * FROM school_sales_daily_closings WHERE closing_id = ?';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') $sql .= ' FOR UPDATE';
        $q = $this->pdo->prepare($sql);
        $q->execute([$closingId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new SchoolSalesClosingException('CLOSING_NOT_FOUND', 'Daily cash closing not found.', 404);
        return $row;
    }

    private function appendEvent(int $closingId, string $type, ?string $before, string $after, array $meta, ?string $remarks, int $actorId, string $cid): void
    {
        $this->pdo->prepare(
            'INSERT INTO school_sales_closing_events (closing_id, event_type, before_status, after_status, metadata_json, remarks, actor_user_id, correlation_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$closingId, $type, $before, $after, json_encode($meta, JSON_THROW_ON_ERROR), $remarks, $actorId, $cid]);
    }

    private function hasTable(string $table): bool
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return (bool)$this->pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=" . $this->pdo->quote($table))->fetchColumn();
        }
        $q = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $q->execute([$table]);
        return (bool)$q->fetchColumn();
    }

    private static function validateDate(string $date): string
    {
        $d = trim($date);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
            throw new SchoolSalesClosingException('BUSINESS_DATE_INVALID', 'Business date must use YYYY-MM-DD format.');
        }
        return $d;
    }

    private static function signedDecimal(int $centavos): string
    {
        $prefix = $centavos < 0 ? '-' : '';
        return $prefix . PaymentMoney::fromCentavos(abs($centavos), self::MAX_CENTAVOS)->toDecimalString();
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
