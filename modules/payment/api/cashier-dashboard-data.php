<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../database/db_connect.php';
require_once __DIR__ . '/../includes/PaymentReportingScope.php';
require_once __DIR__ . '/../includes/CashierReportingPeriod.php';
require_once __DIR__ . '/../includes/PaymentMoney.php';
header('Content-Type: application/json; charset=utf-8');
requireAuth();
requirePaymentPermission('payment.cashier_dashboard');

$cashierId = (int) getCurrentUserId();
$period = $_GET['period'] ?? 'today';
try {
    if (!is_string($period)) {
        throw new InvalidArgumentException('Invalid period.');
    }
    $range = CashierReportingPeriod::resolve($period, null, $_GET['period_month'] ?? null, $_GET['period_year'] ?? null);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'invalid_period', 'message' => 'The selected reporting period is invalid.']);
    exit;
}
$period = $range['period'];

function cashierTableExists(PDO $pdo, string $table): bool
{
    static $cache = [];
    $key = spl_object_id($pdo) . ':' . $table;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
            $stmt->execute([$table]);
            return $cache[$key] = (bool) $stmt->fetchColumn();
        }
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $stmt->execute([$table]);
        return $cache[$key] = (bool) $stmt->fetchColumn();
    } catch (Throwable) {
        return $cache[$key] = false;
    }
}

function cashierScalarCentavos(PDO $pdo, string $sql, array $params): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $raw = $stmt->fetchColumn();
    if ($raw === false || $raw === null || $raw === '') {
        return 0;
    }
    return PaymentMoney::signedCentavosFromDecimal((string) $raw);
}

function cashierCount(PDO $pdo, string $sql, array $params): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int) ($stmt->fetchColumn() ?: 0);
}

function cashierTrend(
    PDO $pdo,
    int $cashierId,
    string $period,
    DateTimeImmutable $start,
    DateTimeImmutable $endExclusive,
    string $official,
    string $saleVoidJoin,
    string $saleNetExpr
): array {
    [$template, $unit, $labelFormat] = CashierReportingPeriod::bucket($period);
    $academicGroup = sprintf($template, 'p.verified_at');
    $saleGroup = sprintf($template, 'cs.sold_at');
    $startSql = CashierReportingPeriod::sql($start);
    $endSql = CashierReportingPeriod::sql($endExclusive);
    $allocationJoin = 'LEFT JOIN (SELECT payment_id, SUM(allocated_amount) allocated_total FROM payment_allocations GROUP BY payment_id) academic_alloc ON academic_alloc.payment_id=p.payment_id';
    $queries = [
        [
            "SELECT {$academicGroup} point, COALESCE(SUM(academic_alloc.allocated_total), 0) total
             FROM payments p {$allocationJoin}
             WHERE p.transaction_type='Walk-in' AND p.payment_method='Walk-in' AND p.payment_channel='Cash'
               AND p.verified_by=? AND p.verified_at IS NOT NULL AND {$official}
               AND p.verified_at>=? AND p.verified_at<?
             GROUP BY {$academicGroup}",
            [$cashierId, $startSql, $endSql],
        ],
        [
            "SELECT {$saleGroup} point, COALESCE(SUM({$saleNetExpr}), 0) total
             FROM cash_sales cs {$saleVoidJoin}
             WHERE cs.cashier_id=? AND cs.sale_status='Completed' AND cs.sold_at>=? AND cs.sold_at<?
             GROUP BY {$saleGroup}",
            [$cashierId, $startSql, $endSql],
        ],
    ];
    $centavosByPoint = [];
    foreach ($queries as [$sql, $params]) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $point = (string) $row['point'];
            $centavosByPoint[$point] = ($centavosByPoint[$point] ?? 0)
                + PaymentMoney::signedCentavosFromDecimal((string) ($row['total'] ?? '0.00'));
        }
    }

    $cursor = match ($unit) {
        'hour' => $start->setTime((int) $start->format('H'), 0, 0),
        'month' => $start->modify('first day of this month')->setTime(0, 0, 0),
        default => $start->setTime(0, 0, 0),
    };
    $labels = [];
    $values = [];
    $totalCentavos = 0;
    while ($cursor < $endExclusive) {
        $key = $cursor->format('Y-m-d H:i:s');
        $c = (int) ($centavosByPoint[$key] ?? 0);
        $totalCentavos += $c;
        $labels[] = $cursor->format($labelFormat);
        $values[] = PaymentMoney::signedCentavosToDecimalString($c);
        $cursor = $cursor->modify('+1 ' . $unit);
    }
    return ['labels' => $labels, 'values' => $values, 'total_centavos' => $totalCentavos];
}

try {
    $official = PaymentReportingScope::officialCondition('p');
    $hasVoids = cashierTableExists($pdo, 'cashier_sale_voids') && cashierTableExists($pdo, 'cash_sale_line_reversals');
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
        ? 'GREATEST(cs.total_amount - COALESCE(sale_voids.refunded_total, 0.00), 0.00)'
        : 'cs.total_amount';

    $availablePeriodYears = [];
    try {
        $yearSql = "SELECT DISTINCT report_year FROM (
          SELECT YEAR(p.verified_at) report_year FROM payments p WHERE p.transaction_type='Walk-in' AND p.payment_method='Walk-in' AND p.payment_channel='Cash' AND p.verified_by=? AND p.verified_at IS NOT NULL AND {$official}
          UNION
          SELECT YEAR(cs.sold_at) report_year FROM cash_sales cs WHERE cs.cashier_id=? AND cs.sale_status='Completed'
        ) reporting_years WHERE report_year IS NOT NULL ORDER BY report_year DESC";
        $yearStmt = $pdo->prepare($yearSql);
        $yearStmt->execute([$cashierId, $cashierId]);
        $availablePeriodYears = array_map('intval', $yearStmt->fetchAll(PDO::FETCH_COLUMN));
        $currentReportYear = (int) (new DateTimeImmutable('now', new DateTimeZone(CashierReportingPeriod::TIMEZONE)))->format('Y');
        if (!in_array($currentReportYear, $availablePeriodYears, true)) {
            $availablePeriodYears[] = $currentReportYear;
        }
        rsort($availablePeriodYears, SORT_NUMERIC);
    } catch (Throwable $e) {
        error_log('Cashier dashboard reporting years: ' . $e->getMessage());
    }

    $currentStart = CashierReportingPeriod::sql($range['current_start']);
    $currentEnd = CashierReportingPeriod::sql($range['current_end_exclusive']);
    $priorStart = CashierReportingPeriod::sql($range['prior_start']);
    $priorEnd = CashierReportingPeriod::sql($range['prior_end_exclusive']);

    $allocationJoin = 'LEFT JOIN (SELECT payment_id, SUM(allocated_amount) allocated_total FROM payment_allocations GROUP BY payment_id) academic_alloc ON academic_alloc.payment_id=p.payment_id';
    $academicSql = "SELECT COALESCE(SUM(academic_alloc.allocated_total), 0) FROM payments p {$allocationJoin} WHERE p.transaction_type='Walk-in' AND p.payment_method='Walk-in' AND p.payment_channel='Cash' AND p.verified_by=? AND p.verified_at IS NOT NULL AND {$official} AND p.verified_at>=? AND p.verified_at<?";
    // Canonical net school sales (matching AccountingReportingPageService::schoolSales()):
    // deducts executed OR-04 voids linked to completed cash sales so KPIs == Categories == Recent Transactions.
    $salesSql = "SELECT COALESCE(SUM({$saleNetExpr}), 0) FROM cash_sales cs {$saleVoidJoin} WHERE cs.cashier_id=? AND cs.sale_status='Completed' AND cs.sold_at>=? AND cs.sold_at<?";
    $salesCountSql = "SELECT COUNT(*) FROM cash_sales cs WHERE cs.cashier_id=? AND cs.sale_status='Completed' AND cs.sold_at>=? AND cs.sold_at<?";

    $academicCentavos = cashierScalarCentavos($pdo, $academicSql, [$cashierId, $currentStart, $currentEnd]);
    $salesCentavos = cashierScalarCentavos($pdo, $salesSql, [$cashierId, $currentStart, $currentEnd]);
    $academicPriorCentavos = cashierScalarCentavos($pdo, $academicSql, [$cashierId, $priorStart, $priorEnd]);
    $salesPriorCentavos = cashierScalarCentavos($pdo, $salesSql, [$cashierId, $priorStart, $priorEnd]);

    $academicCount = cashierCount($pdo, str_replace('COALESCE(SUM(academic_alloc.allocated_total), 0)', 'COUNT(DISTINCT p.payment_id)', $academicSql), [$cashierId, $currentStart, $currentEnd]);
    $saleCount = cashierCount($pdo, $salesCountSql, [$cashierId, $currentStart, $currentEnd]);
    $mismatchSql = "SELECT COUNT(*) FROM payments p {$allocationJoin} WHERE p.transaction_type='Walk-in' AND p.payment_method='Walk-in' AND p.payment_channel='Cash' AND p.verified_by=? AND p.verified_at IS NOT NULL AND {$official} AND p.verified_at>=? AND p.verified_at<? AND (academic_alloc.payment_id IS NULL OR p.amount<>COALESCE(academic_alloc.allocated_total,0))";
    $allocationMismatchCount = cashierCount($pdo, $mismatchSql, [$cashierId, $currentStart, $currentEnd]);

    // Match the canonical Accounting definition (aligned with OR-03 adjustments,
    // allocation reversals & G-3 credit applications): (net official term-to-date
    // academic allocations + posted credit applications) divided by the active term's
    // effective net assessed amount. School sales are excluded.
    $collectionEfficiency = null;
    $collectionEfficiencyTerm = null;
    $collectionEfficiencyStatus = 'no_data';
    try {
        $activeTerm = null;
        if (cashierTableExists($pdo, 'academic_terms') && cashierTableExists($pdo, 'academic_years')) {
            $openStmt = $pdo->query(
                "SELECT ay.ay_code AS academic_year, t.semester_type AS semester
                 FROM academic_terms t
                 JOIN academic_years ay ON ay.academic_year_id = t.academic_year_id
                 WHERE t.status = 'OPEN'
                 ORDER BY t.academic_term_id DESC
                 LIMIT 1"
            );
            $openCandidate = $openStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($openCandidate) {
                $hasOpenBillings = cashierCount(
                    $pdo,
                    'SELECT COUNT(*) FROM billing WHERE academic_year=? AND semester=?',
                    [(string) $openCandidate['academic_year'], (string) $openCandidate['semester']]
                );
                if ($hasOpenBillings > 0) {
                    $activeTerm = $openCandidate;
                }
            }
        }
        if (!$activeTerm) {
            $termStmt = $pdo->query('SELECT academic_year,semester FROM billing ORDER BY academic_year DESC,billing_id DESC LIMIT 1');
            $activeTerm = $termStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if ($activeTerm) {
            $activeAcademicYear = (string) $activeTerm['academic_year'];
            $activeSemester = (string) $activeTerm['semester'];
            $assessedCentavos = cashierScalarCentavos(
                $pdo,
                'SELECT COALESCE(SUM(total_amount-COALESCE(discount_amount,0)),0) FROM billing WHERE academic_year=? AND semester=?',
                [$activeAcademicYear, $activeSemester]
            );
            if (cashierTableExists($pdo, 'billing_adjustments')) {
                $debitAdjCentavos = cashierScalarCentavos(
                    $pdo,
                    "SELECT COALESCE(SUM(ba.amount),0) FROM billing_adjustments ba JOIN billing b ON b.billing_id=ba.billing_id WHERE ba.adjustment_type='DEBIT' AND b.academic_year=? AND b.semester=?",
                    [$activeAcademicYear, $activeSemester]
                );
                $creditAdjCentavos = cashierScalarCentavos(
                    $pdo,
                    "SELECT COALESCE(SUM(ba.amount),0) FROM billing_adjustments ba JOIN billing b ON b.billing_id=ba.billing_id WHERE ba.adjustment_type='CREDIT' AND b.academic_year=? AND b.semester=?",
                    [$activeAcademicYear, $activeSemester]
                );
                $assessedCentavos = max(0, $assessedCentavos + $debitAdjCentavos - $creditAdjCentavos);
            }
            $validAllocCentavos = cashierScalarCentavos(
                $pdo,
                "SELECT COALESCE(SUM(pa.allocated_amount),0) FROM payment_allocations pa JOIN payments p ON p.payment_id=pa.payment_id JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id JOIN billing b ON b.billing_id=bi.billing_id WHERE {$official} AND b.academic_year=? AND b.semester=? AND p.verified_at IS NOT NULL AND p.verified_at<?",
                [$activeAcademicYear, $activeSemester, $currentEnd]
            );
            $reversalsCentavos = 0;
            if (cashierTableExists($pdo, 'billing_allocation_reversals')) {
                $reversalsCentavos = cashierScalarCentavos(
                    $pdo,
                    'SELECT COALESCE(SUM(bar.reversed_amount),0) FROM billing_allocation_reversals bar JOIN billing b ON b.billing_id=bar.billing_id WHERE b.academic_year=? AND b.semester=? AND bar.effective_posted_at<?',
                    [$activeAcademicYear, $activeSemester, $currentEnd]
                );
            }
            $creditAppliedCentavos = 0;
            if (cashierTableExists($pdo, 'student_credit_ledger')) {
                $creditAppliedCentavos = cashierScalarCentavos(
                    $pdo,
                    "SELECT COALESCE(SUM(scl.amount),0) FROM student_credit_ledger scl JOIN billing b ON b.billing_id=scl.applied_billing_id WHERE scl.entry_type='CREDIT_APPLICATION' AND scl.applied_billing_id IS NOT NULL AND b.academic_year=? AND b.semester=? AND scl.effective_posted_at<?",
                    [$activeAcademicYear, $activeSemester, $currentEnd]
                );
            }
            $termCollectionsCentavos = max(0, $validAllocCentavos - $reversalsCentavos) + $creditAppliedCentavos;
            if ($assessedCentavos > 0) {
                $basisPoints = intdiv(($termCollectionsCentavos * 10000) + intdiv($assessedCentavos, 2), $assessedCentavos);
                $collectionEfficiency = sprintf('%d.%02d', intdiv($basisPoints, 100), $basisPoints % 100);
                $collectionEfficiencyStatus = 'ok';
            }
            $collectionEfficiencyTerm = ['academic_year' => $activeAcademicYear, 'semester' => $activeSemester];
        }
    } catch (Throwable $e) {
        error_log('Cashier dashboard collection efficiency: ' . $e->getMessage());
        $collectionEfficiencyStatus = 'error';
    }

    $receipts = 0;
    $receiptTrackingAvailable = true;
    try {
        $receiptSql = "SELECT COUNT(*) FROM (
          SELECT p.payment_id record_id,MIN(e.rendered_at) first_render FROM payments p JOIN cashier_receipt_print_events e ON e.record_type='payment' AND e.record_id=p.payment_id
           WHERE p.transaction_type='Walk-in' AND p.payment_method='Walk-in' AND p.payment_channel='Cash' AND p.verified_by=? AND p.verified_at IS NOT NULL AND {$official} GROUP BY p.payment_id
          UNION ALL
          SELECT cs.cash_sale_id,MIN(e.rendered_at) FROM cash_sales cs JOIN cashier_receipt_print_events e ON e.record_type='cash_sale' AND e.record_id=cs.cash_sale_id
           WHERE cs.cashier_id=? AND cs.sale_status='Completed' GROUP BY cs.cash_sale_id
        ) originals WHERE first_render>=? AND first_render<?";
        $receipts = cashierCount($pdo, $receiptSql, [$cashierId, $cashierId, $currentStart, $currentEnd]);
    } catch (Throwable $e) {
        error_log('Cashier dashboard receipt tracking: ' . $e->getMessage());
        $receiptTrackingAvailable = false;
    }

    $optionalErrors = [];
    try {
        $categoryStmt = $pdo->prepare("SELECT COALESCE(NULLIF(fc.category_name,''),'Unmapped category') label,COALESCE(SUM(pa.allocated_amount),0) total FROM payments p JOIN payment_allocations pa ON pa.payment_id=p.payment_id JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id JOIN fees f ON f.fee_id=bi.fee_id LEFT JOIN fee_categories fc ON fc.category_id=f.category_id WHERE p.transaction_type='Walk-in' AND p.payment_method='Walk-in' AND p.payment_channel='Cash' AND p.verified_by=? AND p.verified_at IS NOT NULL AND {$official} AND p.verified_at>=? AND p.verified_at<? GROUP BY COALESCE(NULLIF(fc.category_name,''),'Unmapped category') ORDER BY total DESC, label");
        $categoryStmt->execute([$cashierId, $currentStart, $currentEnd]);
        $academicCategories = array_map(static function (array $row): array {
            return [
                'label' => (string) $row['label'],
                'total' => PaymentMoney::signedCentavosToDecimalString(PaymentMoney::signedCentavosFromDecimal((string) ($row['total'] ?? '0.00'))),
            ];
        }, $categoryStmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable $e) {
        error_log('Cashier dashboard academic categories: ' . $e->getMessage());
        $academicCategories = [];
        $optionalErrors['academic_categories'] = 'error';
    }

    try {
        if ($hasVoids) {
            $saleCategorySql = "SELECT li.category_name_snapshot label,
                   COALESCE(SUM(GREATEST(li.line_total - COALESCE(rev.refunded_total, 0.00), 0.00)), 0.00) total,
                   COALESCE(SUM(GREATEST(li.quantity - COALESCE(rev.refunded_qty, 0), 0)), 0) quantity
                FROM cash_sale_items li
                JOIN cash_sales cs ON cs.cash_sale_id = li.cash_sale_id
                LEFT JOIN (
                    SELECT r.original_cash_sale_line_id,
                           SUM(r.refunded_line_total) AS refunded_total,
                           SUM(r.quantity_snapshot) AS refunded_qty
                    FROM cash_sale_line_reversals r
                    JOIN cashier_sale_voids v ON v.cashier_sale_void_id = r.cashier_sale_void_id
                    WHERE v.status = 'Completed'
                    GROUP BY r.original_cash_sale_line_id
                ) rev ON rev.original_cash_sale_line_id = li.cash_sale_line_id
                WHERE cs.cashier_id=? AND cs.sale_status='Completed' AND cs.sold_at>=? AND cs.sold_at<?
                GROUP BY li.category_name_snapshot
                HAVING COALESCE(SUM(GREATEST(li.line_total - COALESCE(rev.refunded_total, 0.00), 0.00)), 0.00) > 0
                ORDER BY total DESC, li.category_name_snapshot";
        } else {
            $saleCategorySql = "SELECT li.category_name_snapshot label,
                   COALESCE(SUM(li.line_total), 0.00) total,
                   COALESCE(SUM(li.quantity), 0) quantity
                FROM cash_sale_items li
                JOIN cash_sales cs ON cs.cash_sale_id = li.cash_sale_id
                WHERE cs.cashier_id=? AND cs.sale_status='Completed' AND cs.sold_at>=? AND cs.sold_at<?
                GROUP BY li.category_name_snapshot
                HAVING COALESCE(SUM(li.line_total), 0.00) > 0
                ORDER BY total DESC, li.category_name_snapshot";
        }
        $saleCategoryStmt = $pdo->prepare($saleCategorySql);
        $saleCategoryStmt->execute([$cashierId, $currentStart, $currentEnd]);
        $saleCategories = array_map(static function (array $row): array {
            return [
                'label' => (string) $row['label'],
                'total' => PaymentMoney::signedCentavosToDecimalString(PaymentMoney::signedCentavosFromDecimal((string) ($row['total'] ?? '0.00'))),
                'quantity' => (int) ($row['quantity'] ?? 0),
            ];
        }, $saleCategoryStmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable $e) {
        error_log('Cashier dashboard sales categories: ' . $e->getMessage());
        $saleCategories = [];
        $optionalErrors['sale_categories'] = 'error';
    }

    $recentSaleNetSql = $hasVoids
        ? 'GREATEST(cs.total_amount - COALESCE(MAX(sale_voids.refunded_total), 0.00), 0.00)'
        : 'cs.total_amount';
    $recentSaleRefundedSql = $hasVoids
        ? 'COALESCE(MAX(sale_voids.refunded_total), 0.00)'
        : '0.00';
    $recentSaleStatusSql = $hasVoids
        ? "CASE
             WHEN COALESCE(MAX(sale_voids.refunded_total), 0.00) <= 0 THEN 'Completed'
             WHEN GREATEST(cs.total_amount - COALESCE(MAX(sale_voids.refunded_total), 0.00), 0.00) <= 0 THEN 'Voided / Refunded'
             ELSE 'Partially Refunded'
           END"
        : "cs.sale_status";

    $recentSql = "SELECT * FROM (
      SELECT p.verified_at happened_at, p.payment_id record_id, 'Academic Payment' transaction_type,
             COALESCE(p.receipt_number, p.reference_number) receipt, s.student_number, s.full_name,
             COALESCE(aa.allocated_total, 0.00) total, COALESCE(aa.allocated_total, 0.00) gross_total,
             0.00 refunded_total, 'Verified' status, aa.details, p.amount header_amount,
             (p.amount - COALESCE(aa.allocated_total, 0.00)) amount_difference,
             IF(aa.payment_id IS NULL OR p.amount <> COALESCE(aa.allocated_total, 0.00), 1, 0) allocation_mismatch
      FROM payments p
      JOIN students s ON s.student_id = p.student_id
      LEFT JOIN (
          SELECT pa.payment_id, SUM(pa.allocated_amount) allocated_total,
                 CONVERT(GROUP_CONCAT(DISTINCT fc.category_name ORDER BY fc.category_name SEPARATOR ', ') USING utf8mb4) COLLATE utf8mb4_general_ci details
          FROM payment_allocations pa
          LEFT JOIN billing_items bi ON bi.billing_item_id = pa.billing_item_id
          LEFT JOIN fees f ON f.fee_id = bi.fee_id
          LEFT JOIN fee_categories fc ON fc.category_id = f.category_id
          GROUP BY pa.payment_id
      ) aa ON aa.payment_id = p.payment_id
      WHERE p.transaction_type='Walk-in' AND p.payment_method='Walk-in' AND p.payment_channel='Cash'
        AND p.verified_by=? AND p.verified_at IS NOT NULL AND {$official}
        AND p.verified_at>=? AND p.verified_at<?
      UNION ALL
      SELECT cs.sold_at, cs.cash_sale_id, 'School Sale', cs.receipt_number, s.student_number, s.full_name,
             {$recentSaleNetSql}, cs.total_amount, {$recentSaleRefundedSql}, {$recentSaleStatusSql},
             CONVERT(GROUP_CONCAT(csi.item_name_snapshot ORDER BY csi.cash_sale_line_id SEPARATOR ', ') USING utf8mb4) COLLATE utf8mb4_general_ci,
             cs.total_amount, 0.00, 0
      FROM cash_sales cs
      JOIN students s ON s.student_id = cs.student_id
      JOIN cash_sale_items csi ON csi.cash_sale_id = cs.cash_sale_id
      {$saleVoidJoin}
      WHERE cs.cashier_id=? AND cs.sale_status='Completed' AND cs.sold_at>=? AND cs.sold_at<?
      GROUP BY cs.cash_sale_id
    ) recent ORDER BY happened_at DESC LIMIT 10";

    try {
        $recentStmt = $pdo->prepare($recentSql);
        $recentStmt->execute([$cashierId, $currentStart, $currentEnd, $cashierId, $currentStart, $currentEnd]);
        $recentTransactions = array_map(static function (array $row): array {
            $row['total'] = PaymentMoney::signedCentavosToDecimalString(PaymentMoney::signedCentavosFromDecimal((string) ($row['total'] ?? '0.00')));
            $row['gross_total'] = PaymentMoney::signedCentavosToDecimalString(PaymentMoney::signedCentavosFromDecimal((string) ($row['gross_total'] ?? '0.00')));
            $row['refunded_total'] = PaymentMoney::signedCentavosToDecimalString(PaymentMoney::signedCentavosFromDecimal((string) ($row['refunded_total'] ?? '0.00')));
            $row['header_amount'] = PaymentMoney::signedCentavosToDecimalString(PaymentMoney::signedCentavosFromDecimal((string) ($row['header_amount'] ?? '0.00')));
            $row['amount_difference'] = PaymentMoney::signedCentavosToDecimalString(PaymentMoney::signedCentavosFromDecimal((string) ($row['amount_difference'] ?? '0.00')));
            $row['allocation_mismatch'] = (int) ($row['allocation_mismatch'] ?? 0);
            return $row;
        }, $recentStmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable $e) {
        error_log('Cashier dashboard recent activity: ' . $e->getMessage());
        $recentTransactions = [];
        $optionalErrors['recent_transactions'] = 'error';
    }

    $missingVerifiedAt = cashierCount($pdo, "SELECT COUNT(*) FROM payments p WHERE p.transaction_type='Walk-in' AND p.payment_method='Walk-in' AND p.payment_channel='Cash' AND p.payment_status='Verified' AND p.verified_by=? AND p.verified_at IS NULL", [$cashierId]);

    $currentTrend = cashierTrend($pdo, $cashierId, $period, $range['current_start'], $range['current_end_exclusive'], $official, $saleVoidJoin, $saleNetExpr);
    $priorTrend = cashierTrend($pdo, $cashierId, $period, $range['prior_start'], $range['prior_end_exclusive'], $official, $saleVoidJoin, $saleNetExpr);
    $trendHasData = ($currentTrend['total_centavos'] ?? 0) > 0;
    unset($currentTrend['total_centavos'], $priorTrend['total_centavos']);
    $priorTrend['values'] = array_slice(array_pad($priorTrend['values'], count($currentTrend['labels']), '0.00'), 0, count($currentTrend['labels']));

    $sections = array_replace([
        'kpis' => 'ok',
        'trend' => $trendHasData ? 'ok' : 'no_data',
        'academic_categories' => $academicCategories ? 'ok' : 'no_data',
        'sale_categories' => $saleCategories ? 'ok' : 'no_data',
        'recent_transactions' => $recentTransactions ? 'ok' : 'no_data',
        'receipts' => $receiptTrackingAvailable ? 'ok' : 'error',
        'collection_efficiency' => $collectionEfficiencyStatus,
    ], $optionalErrors);
    $hasPartial = !empty($optionalErrors) || !$receiptTrackingAvailable || $collectionEfficiencyStatus === 'error';

    $academicDec = PaymentMoney::signedCentavosToDecimalString($academicCentavos);
    $salesDec = PaymentMoney::signedCentavosToDecimalString($salesCentavos);
    $totalCashDec = PaymentMoney::signedCentavosToDecimalString($academicCentavos + $salesCentavos);
    $academicPriorDec = PaymentMoney::signedCentavosToDecimalString($academicPriorCentavos);
    $salesPriorDec = PaymentMoney::signedCentavosToDecimalString($salesPriorCentavos);
    $totalPriorDec = PaymentMoney::signedCentavosToDecimalString($academicPriorCentavos + $salesPriorCentavos);

    echo json_encode([
        'ok' => true,
        'partial' => $hasPartial,
        'period' => $period,
        'period_label' => $range['period_label'],
        'period_month' => $range['period_month'],
        'period_year' => $range['period_year'],
        'available_period_years' => $availablePeriodYears,
        'timezone' => $range['timezone'],
        'comparison_label' => $range['comparison_label'],
        'generated_at' => (new DateTimeImmutable('now', new DateTimeZone(CashierReportingPeriod::TIMEZONE)))->format(DATE_ATOM),
        'section_status' => $sections,
        'range' => ['start_at' => $currentStart, 'end_exclusive' => $currentEnd, 'prior_start_at' => $priorStart, 'prior_end_exclusive' => $priorEnd],
        'kpis' => ['academic' => $academicDec, 'sales' => $salesDec, 'total_cash' => $totalCashDec, 'transactions' => $academicCount + $saleCount, 'receipts' => $receipts],
        'collection_efficiency' => ['percentage' => $collectionEfficiency, 'term' => $collectionEfficiencyTerm, 'status' => $collectionEfficiencyStatus],
        'comparison' => [
            'academic' => ['current' => $academicDec, 'prior' => $academicPriorDec],
            'sales' => ['current' => $salesDec, 'prior' => $salesPriorDec],
            'total' => ['current' => $totalCashDec, 'prior' => $totalPriorDec],
        ],
        'trend' => ['current' => $currentTrend, 'prior' => $priorTrend],
        'academic_categories' => $academicCategories,
        'sale_categories' => $saleCategories,
        'recent_transactions' => $recentTransactions,
        'data_integrity' => ['verified_walkins_missing_verified_at' => $missingVerifiedAt, 'allocation_mismatch_count' => $allocationMismatchCount],
    ]);
} catch (Throwable $e) {
    error_log('Cashier dashboard error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Cashier dashboard data is unavailable. Verify the payment and school-sales setup.']);
}
