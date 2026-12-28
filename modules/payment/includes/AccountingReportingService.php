<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentMoney.php';
require_once __DIR__ . '/PaymentReportingScope.php';
require_once __DIR__ . '/AccountingReportingPeriod.php';

final class AccountingReportingService
{
    private ?array $tablePresence = null;

    public function __construct(private PDO $pdo) {}

    private function rows(string $sql, array $params = []): array
    {
        $q = $this->pdo->prepare($sql);
        $q->execute($params);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function centavos(string $sql, array $params = []): int
    {
        $q = $this->pdo->prepare($sql);
        $q->execute($params);
        $raw = $q->fetchColumn();
        if ($raw === false || $raw === null || $raw === '') {
            return 0;
        }
        return PaymentMoney::signedCentavosFromDecimal((string) $raw);
    }

    private function intCount(string $sql, array $params = []): int
    {
        $q = $this->pdo->prepare($sql);
        $q->execute($params);
        return (int) ($q->fetchColumn() ?: 0);
    }

    private function hasTable(string $table): bool
    {
        if ($this->tablePresence === null) {
            $this->tablePresence = [];
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $names = $this->pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
            } else {
                $names = $this->pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
            }
            foreach ($names as $name) {
                $this->tablePresence[strtolower((string) $name)] = true;
            }
        }
        return $this->tablePresence[strtolower($table)] ?? false;
    }

    public function filters(array $i): array
    {
        $ay = trim((string) ($i['academic_year'] ?? ''));
        $sem = (string) ($i['semester'] ?? '');
        if ($ay === '' || !in_array($sem, ['1st', '2nd', 'Summer'], true)) {
            $t = $this->rows('SELECT academic_year,semester FROM billing ORDER BY academic_year DESC,billing_id DESC LIMIT 1');
            $ay = $ay ?: ($t[0]['academic_year'] ?? '');
            $sem = in_array($sem, ['1st', '2nd', 'Summer'], true) ? $sem : ($t[0]['semester'] ?? '1st');
        }
        if ($ay === '') {
            throw new InvalidArgumentException('No academic billing cohort is available.');
        }
        $r = AccountingReportingPeriod::fromRequest($i);
        foreach (['payment_channel', 'payment_method', 'search'] as $key) {
            if (isset($i[$key]) && !is_string($i[$key]) && !is_int($i[$key])) {
                throw new InvalidArgumentException('A report filter is invalid.');
            }
        }
        $channel = trim((string) ($i['payment_channel'] ?? ''));
        $category = filter_var($i['fee_category'] ?? null, FILTER_VALIDATE_INT);
        $method = trim((string) ($i['payment_method'] ?? ''));
        $search = trim((string) ($i['search'] ?? ''));
        if (strlen($method) > 50 || strlen($search) > 100) {
            throw new InvalidArgumentException('A report filter is too long.');
        }
        return [
            'academic_year' => $ay,
            'semester' => $sem,
            'range' => $r,
            'payment_channel' => $channel ?: null,
            'payment_method' => $method ?: null,
            'search' => $search,
            'fee_category' => $category && $category > 0 ? $category : null,
        ];
    }

    private function base(array $f, array &$p): array
    {
        $p = [$f['academic_year'], $f['semester']];
        $join = ' FROM payment_allocations pa JOIN payments p ON p.payment_id=pa.payment_id JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id JOIN billing b ON b.billing_id=bi.billing_id JOIN fees f ON f.fee_id=bi.fee_id LEFT JOIN fee_categories fc ON fc.category_id=f.category_id ';
        $where = ' WHERE ' . PaymentReportingScope::officialCondition('p') . ' AND b.academic_year=? AND b.semester=?';
        if ($f['payment_channel']) {
            $where .= ' AND p.payment_channel=?';
            $p[] = $f['payment_channel'];
        }
        if ($f['payment_method']) {
            $where .= ' AND p.payment_method=?';
            $p[] = $f['payment_method'];
        }
        if ($f['search'] !== '') {
            $where .= ' AND (p.reference_number LIKE ? OR p.receipt_number LIKE ? OR EXISTS (SELECT 1 FROM students sr WHERE sr.student_id=p.student_id AND (sr.student_number LIKE ? OR sr.full_name LIKE ?)))';
            $like = '%' . $f['search'] . '%';
            array_push($p, $like, $like, $like, $like);
        }
        if ($f['fee_category']) {
            $where .= ' AND f.category_id=?';
            $p[] = $f['fee_category'];
        }
        return [$join, $where];
    }

    private function reversalsApplicableToFilter(array $f): bool
    {
        return $this->hasTable('billing_allocation_reversals')
            && $f['payment_channel'] === null
            && $f['payment_method'] === null
            && $f['search'] === '';
    }

    private function periodReversalsCentavos(array $f, DateTimeImmutable $start, DateTimeImmutable $end): int
    {
        if (!$this->reversalsApplicableToFilter($f)) {
            return 0;
        }
        $p = [$f['academic_year'], $f['semester'], AccountingReportingPeriod::sql($start), AccountingReportingPeriod::sql($end)];
        $sql = 'SELECT COALESCE(SUM(bar.reversed_amount),0)
                FROM billing_allocation_reversals bar
                JOIN billing b ON b.billing_id=bar.billing_id
                JOIN billing_items bi ON bi.billing_item_id=bar.billing_item_id
                JOIN fees f ON f.fee_id=bi.fee_id
                WHERE b.academic_year=? AND b.semester=? AND bar.effective_posted_at>=? AND bar.effective_posted_at<?';
        if ($f['fee_category']) {
            $sql .= ' AND f.category_id=?';
            $p[] = $f['fee_category'];
        }
        return $this->centavos($sql, $p);
    }

    private function cutoffReversalsCentavos(array $f, DateTimeImmutable $end): int
    {
        if (!$this->reversalsApplicableToFilter($f)) {
            return 0;
        }
        $p = [$f['academic_year'], $f['semester'], AccountingReportingPeriod::sql($end)];
        $sql = 'SELECT COALESCE(SUM(bar.reversed_amount),0)
                FROM billing_allocation_reversals bar
                JOIN billing b ON b.billing_id=bar.billing_id
                JOIN billing_items bi ON bi.billing_item_id=bar.billing_item_id
                JOIN fees f ON f.fee_id=bi.fee_id
                WHERE b.academic_year=? AND b.semester=? AND bar.effective_posted_at<?';
        if ($f['fee_category']) {
            $sql .= ' AND f.category_id=?';
            $p[] = $f['fee_category'];
        }
        return $this->centavos($sql, $p);
    }

    private function termCreditAppliedCentavos(array $f, DateTimeImmutable $end): int
    {
        if (!$this->hasTable('student_credit_ledger')) {
            return 0;
        }
        return $this->centavos(
            "SELECT COALESCE(SUM(scl.amount),0)
             FROM student_credit_ledger scl
             JOIN billing b ON b.billing_id=scl.applied_billing_id
             WHERE scl.entry_type='CREDIT_APPLICATION' AND scl.applied_billing_id IS NOT NULL
               AND b.academic_year=? AND b.semester=? AND scl.effective_posted_at<?",
            [$f['academic_year'], $f['semester'], AccountingReportingPeriod::sql($end)]
        );
    }

    private function collectionsCentavos(array $f, DateTimeImmutable $start, DateTimeImmutable $end, int &$reversalsOut = 0): int
    {
        $p = [];
        [$j, $w] = $this->base($f, $p);
        $p[] = AccountingReportingPeriod::sql($start);
        $p[] = AccountingReportingPeriod::sql($end);
        $validC = $this->centavos('SELECT COALESCE(SUM(pa.allocated_amount),0)' . $j . $w . ' AND p.verified_at>=? AND p.verified_at<?', $p);
        $reversalsOut = $this->periodReversalsCentavos($f, $start, $end);
        return $validC - $reversalsOut;
    }

    private function termCutoffCentavos(array $f, DateTimeImmutable $end): int
    {
        $p = [];
        [$j, $w] = $this->base($f, $p);
        $p[] = AccountingReportingPeriod::sql($end);
        $validC = $this->centavos('SELECT COALESCE(SUM(pa.allocated_amount),0)' . $j . $w . ' AND p.verified_at<?', $p);
        $revC = $this->cutoffReversalsCentavos($f, $end);
        return max(0, $validC - $revC);
    }

    public function report(array $i): array
    {
        return $this->reportNormalized($this->filters($i));
    }

    public function reportNormalized(array $f): array
    {
        return $this->withRecent($this->reportCoreNormalized($f), $this->recentCollectionsAll($f));
    }

    public function reportPageNormalized(array $f, int $page, int $pageSize): array
    {
        $total = $this->recentCollectionsCount($f);
        $pages = $total === 0 ? 0 : (int) ceil($total / $pageSize);
        $page = $pages === 0 ? 1 : min($page, $pages);
        $recent = $total === 0 ? [] : $this->recentCollectionsPage($f, $page, $pageSize);
        $d = $this->withRecent($this->reportCoreNormalized($f), $recent);
        $d['recent_collections_pagination'] = [
            'page' => $page,
            'page_size' => $pageSize,
            'total_records' => $total,
            'total_pages' => $pages,
            'has_previous' => $page > 1,
            'has_next' => $pages > 0 && $page < $pages,
        ];
        return $d;
    }

    private function reportCoreNormalized(array $f): array
    {
        $r = $f['range'];
        $snapshotRows = $this->rows(
            "SELECT COUNT(*) row_count,MAX(updated_at) latest_update,COALESCE(SUM(total_amount-COALESCE(discount_amount,0)),0) net_assessed_amount,COALESCE(SUM(CASE WHEN billing_status IN ('Unpaid','Partial') THEN remaining_balance ELSE 0 END),0) outstanding_balance FROM billing WHERE academic_year=? AND semester=?",
            [$f['academic_year'], $f['semester']]
        );
        $snapshot = $snapshotRows[0] ?? ['row_count' => 0, 'latest_update' => null, 'net_assessed_amount' => '0.00', 'outstanding_balance' => '0.00'];
        $netC = PaymentMoney::signedCentavosFromDecimal((string) ($snapshot['net_assessed_amount'] ?? '0.00'));
        $outC = PaymentMoney::signedCentavosFromDecimal((string) ($snapshot['outstanding_balance'] ?? '0.00'));

        // Set-based O(1)-query authoritative aggregation matching StudentBalanceReadModelService
        // whenever posted OR-03 adjustments, allocation reversals, or G-3 credit applications exist for the term.
        if ((int) ($snapshot['row_count'] ?? 0) > 0) {
            $termParams = [$f['academic_year'], $f['semester']];
            $adjByItem = [];
            if ($this->hasTable('billing_adjustments')) {
                $adjRows = $this->rows(
                    "SELECT ba.billing_item_id,
                            COALESCE(SUM(CASE WHEN ba.adjustment_type='DEBIT' THEN ba.amount ELSE 0 END),0) AS debit_amt,
                            COALESCE(SUM(CASE WHEN ba.adjustment_type='CREDIT' THEN ba.amount ELSE 0 END),0) AS credit_amt
                     FROM billing_adjustments ba
                     JOIN billing b ON b.billing_id=ba.billing_id
                     WHERE b.academic_year=? AND b.semester=?
                     GROUP BY ba.billing_item_id",
                    $termParams
                );
                foreach ($adjRows as $ar) {
                    $adjByItem[(int) $ar['billing_item_id']] = [
                        'debit' => PaymentMoney::signedCentavosFromDecimal((string) ($ar['debit_amt'] ?? '0.00')),
                        'credit' => PaymentMoney::signedCentavosFromDecimal((string) ($ar['credit_amt'] ?? '0.00')),
                    ];
                }
            }

            $revByItem = [];
            if ($this->hasTable('billing_allocation_reversals')) {
                $revRows = $this->rows(
                    'SELECT bar.billing_item_id, COALESCE(SUM(bar.reversed_amount),0) AS rev_amt
                     FROM billing_allocation_reversals bar
                     JOIN billing b ON b.billing_id=bar.billing_id
                     WHERE b.academic_year=? AND b.semester=?
                     GROUP BY bar.billing_item_id',
                    $termParams
                );
                foreach ($revRows as $rr) {
                    $revByItem[(int) $rr['billing_item_id']] = PaymentMoney::signedCentavosFromDecimal((string) ($rr['rev_amt'] ?? '0.00'));
                }
            }

            $credByItem = [];
            if ($this->hasTable('student_credit_ledger')) {
                $credRows = $this->rows(
                    "SELECT scl.applied_billing_item_id AS billing_item_id, COALESCE(SUM(scl.amount),0) AS cred_amt
                     FROM student_credit_ledger scl
                     JOIN billing b ON b.billing_id=scl.applied_billing_id
                     WHERE scl.entry_type='CREDIT_APPLICATION' AND scl.applied_billing_item_id IS NOT NULL
                       AND b.academic_year=? AND b.semester=?
                     GROUP BY scl.applied_billing_item_id",
                    $termParams
                );
                foreach ($credRows as $cr) {
                    $credByItem[(int) $cr['billing_item_id']] = PaymentMoney::signedCentavosFromDecimal((string) ($cr['cred_amt'] ?? '0.00'));
                }
            }

            if ($adjByItem !== [] || $revByItem !== [] || $credByItem !== []) {
                $billingDiscounts = [];
                foreach ($this->rows('SELECT billing_id, COALESCE(discount_amount,0) AS discount_amount FROM billing WHERE academic_year=? AND semester=?', $termParams) as $br) {
                    $billingDiscounts[(int) $br['billing_id']] = PaymentMoney::signedCentavosFromDecimal((string) ($br['discount_amount'] ?? '0.00'));
                }

                $allocByItem = [];
                $allocRows = $this->rows(
                    'SELECT pa.billing_item_id, COALESCE(SUM(pa.allocated_amount),0) AS alloc_amt
                     FROM payment_allocations pa
                     JOIN payments p ON p.payment_id=pa.payment_id
                     JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id
                     JOIN billing b ON b.billing_id=bi.billing_id
                     WHERE ' . PaymentReportingScope::officialCondition('p') . ' AND b.academic_year=? AND b.semester=?
                     GROUP BY pa.billing_item_id',
                    $termParams
                );
                foreach ($allocRows as $alr) {
                    $allocByItem[(int) $alr['billing_item_id']] = PaymentMoney::signedCentavosFromDecimal((string) ($alr['alloc_amt'] ?? '0.00'));
                }

                $perBilling = [];
                foreach ($billingDiscounts as $bid => $discC) {
                    $perBilling[$bid] = ['effective_items' => 0, 'net_alloc' => 0, 'credit_app' => 0, 'discount' => $discC];
                }
                $itemRows = $this->rows(
                    'SELECT bi.billing_item_id, bi.billing_id, bi.amount
                     FROM billing_items bi
                     JOIN billing b ON b.billing_id=bi.billing_id
                     WHERE b.academic_year=? AND b.semester=?',
                    $termParams
                );
                foreach ($itemRows as $ir) {
                    $iid = (int) $ir['billing_item_id'];
                    $bid = (int) $ir['billing_id'];
                    if (!isset($perBilling[$bid])) {
                        continue;
                    }
                    $origC = PaymentMoney::signedCentavosFromDecimal((string) ($ir['amount'] ?? '0.00'));
                    $debitC = $adjByItem[$iid]['debit'] ?? 0;
                    $creditC = $adjByItem[$iid]['credit'] ?? 0;
                    $itemEffC = max(0, $origC + $debitC - $creditC);
                    $validAllocC = $allocByItem[$iid] ?? 0;
                    $revC = $revByItem[$iid] ?? 0;
                    $itemNetAllocC = max(0, $validAllocC - $revC);
                    $itemCredAppC = $credByItem[$iid] ?? 0;

                    $perBilling[$bid]['effective_items'] += $itemEffC;
                    $perBilling[$bid]['net_alloc'] += $itemNetAllocC;
                    $perBilling[$bid]['credit_app'] += $itemCredAppC;
                }

                $authNetC = 0;
                $authOutC = 0;
                foreach ($perBilling as $bt) {
                    $billingEffC = max(0, $bt['effective_items'] - $bt['discount']);
                    $billingOutC = max(0, $billingEffC - $bt['net_alloc'] - $bt['credit_app']);
                    $authNetC += $billingEffC;
                    $authOutC += $billingOutC;
                }
                $netC = $authNetC;
                $outC = $authOutC;
            }
        }

        $periodReversalsC = 0;
        $currentC = $this->collectionsCentavos($f, $r['start_at'], $r['end_exclusive'], $periodReversalsC);
        $cutoffC = $this->termCutoffCentavos($f, $r['end_exclusive']);
        $creditAppliedC = $this->termCreditAppliedCentavos($f, $r['end_exclusive']);
        $settledCutoffC = $cutoffC + $creditAppliedC;
        $eff = $netC > 0 ? ($settledCutoffC * 100) / $netC : null;

        $countParams = [];
        [$countJoin, $countWhere] = $this->base($f, $countParams);
        $countParams[] = AccountingReportingPeriod::sql($r['start_at']);
        $countParams[] = AccountingReportingPeriod::sql($r['end_exclusive']);
        $paymentCount = $this->intCount('SELECT COUNT(DISTINCT p.payment_id)' . $countJoin . $countWhere . ' AND p.verified_at>=? AND p.verified_at<?', $countParams);
        $average = null;
        if ($paymentCount > 0) {
            $avgC = $currentC >= 0
                ? intdiv(($currentC * 2) + $paymentCount, $paymentCount * 2)
                : -intdiv(((-$currentC) * 2) + $paymentCount, $paymentCount * 2);
            $average = PaymentMoney::signedCentavosToDecimalString($avgC);
        }

        $p = [];
        [$j, $w] = $this->base($f, $p);
        $p[] = AccountingReportingPeriod::sql($r['start_at']);
        $p[] = AccountingReportingPeriod::sql($r['end_exclusive']);
        $rawCategories = $this->rows(
            "SELECT COALESCE(NULLIF(fc.category_name,''),'Unmapped') label,SUM(pa.allocated_amount) total" . $j . $w . " AND p.verified_at>=? AND p.verified_at<? GROUP BY COALESCE(NULLIF(fc.category_name,''),'Unmapped') ORDER BY total DESC",
            $p
        );
        $grossCatByLabel = [];
        foreach ($rawCategories as $catRow) {
            $grossCatByLabel[(string) $catRow['label']] = PaymentMoney::signedCentavosFromDecimal((string) ($catRow['total'] ?? '0.00'));
        }
        $catRevByLabel = [];
        if ($periodReversalsC > 0 && $this->reversalsApplicableToFilter($f)) {
            $rp = [$f['academic_year'], $f['semester'], AccountingReportingPeriod::sql($r['start_at']), AccountingReportingPeriod::sql($r['end_exclusive'])];
            $revCatSql = "SELECT COALESCE(NULLIF(fc.category_name,''),'Unmapped') label, SUM(bar.reversed_amount) total
                          FROM billing_allocation_reversals bar
                          JOIN billing b ON b.billing_id=bar.billing_id
                          JOIN billing_items bi ON bi.billing_item_id=bar.billing_item_id
                          JOIN fees f ON f.fee_id=bi.fee_id
                          LEFT JOIN fee_categories fc ON fc.category_id=f.category_id
                          WHERE b.academic_year=? AND b.semester=? AND bar.effective_posted_at>=? AND bar.effective_posted_at<?";
            if ($f['fee_category']) {
                $revCatSql .= ' AND f.category_id=?';
                $rp[] = $f['fee_category'];
            }
            $revCatSql .= " GROUP BY COALESCE(NULLIF(fc.category_name,''),'Unmapped')";
            foreach ($this->rows($revCatSql, $rp) as $rcRow) {
                $catRevByLabel[(string) $rcRow['label']] = PaymentMoney::signedCentavosFromDecimal((string) ($rcRow['total'] ?? '0.00'));
            }
        }
        $allCatLabels = array_values(array_unique(array_merge(array_keys($grossCatByLabel), array_keys($catRevByLabel))));
        $categories = [];
        foreach ($allCatLabels as $lbl) {
            $cVal = ($grossCatByLabel[$lbl] ?? 0) - ($catRevByLabel[$lbl] ?? 0);
            $categories[] = ['label' => $lbl, 'total' => PaymentMoney::signedCentavosToDecimalString($cVal)];
        }
        usort($categories, static fn(array $a, array $b): int => PaymentMoney::signedCentavosFromDecimal($b['total']) <=> PaymentMoney::signedCentavosFromDecimal($a['total']));

        $p = [];
        [$j, $w] = $this->base($f, $p);
        $p[] = AccountingReportingPeriod::sql($r['start_at']);
        $p[] = AccountingReportingPeriod::sql($r['end_exclusive']);
        $channels = array_map(static function (array $row): array {
            return [
                'label' => (string) $row['label'],
                'total' => PaymentMoney::signedCentavosToDecimalString(PaymentMoney::signedCentavosFromDecimal((string) ($row['total'] ?? '0.00'))),
            ];
        }, $this->rows('SELECT p.payment_channel label,SUM(pa.allocated_amount) total' . $j . $w . ' AND p.verified_at>=? AND p.verified_at<? GROUP BY p.payment_channel ORDER BY total DESC', $p));

        return [
            'timezone' => AccountingReportingPeriod::TIMEZONE,
            'scope' => [
                'academic_year' => $f['academic_year'],
                'semester' => $f['semester'],
                'period' => $r['period'],
                'period_month' => $r['period_month'],
                'period_year' => $r['period_year'],
                'period_label' => $r['period_label'],
                'start_at' => AccountingReportingPeriod::sql($r['start_at']),
                'end_exclusive' => AccountingReportingPeriod::sql($r['end_exclusive']),
                'payment_channel' => $f['payment_channel'],
                'payment_method' => $f['payment_method'],
                'search' => $f['search'],
                'fee_category' => $f['fee_category'],
            ],
            'section_status' => [
                'kpis' => 'ok',
                'fee_categories' => $categories ? 'ok' : 'no_data',
                'payment_channels' => $channels ? 'ok' : 'no_data',
            ],
            'kpis' => [
                'net_assessed_amount' => PaymentMoney::signedCentavosToDecimalString($netC),
                'outstanding_balance' => PaymentMoney::signedCentavosToDecimalString($outC),
                'assessment_record_count' => (int) $snapshot['row_count'],
                'assessment_updated_at' => $snapshot['latest_update'],
                'official_academic_collections' => PaymentMoney::signedCentavosToDecimalString($currentC),
                'allocation_reversals' => PaymentMoney::signedCentavosToDecimalString($periodReversalsC),
                'credit_applied' => PaymentMoney::signedCentavosToDecimalString($creditAppliedC),
                'verified_payment_count' => $paymentCount,
                'average_payment_amount' => $average,
                'term_to_date_collections' => PaymentMoney::signedCentavosToDecimalString($cutoffC),
                'collection_efficiency' => $eff,
                'snapshot_note' => 'Net Assessed Amount and Outstanding Balance are AY/Semester snapshots; category filters apply to collection sections only.',
            ],
            'fee_categories' => $categories,
            'payment_channels' => $channels,
            'trend' => [
                'labels' => [],
                'current' => [],
                'prior' => [],
                'comparison_label' => $r['comparison_label'],
            ],
            'integrity_warnings' => $eff !== null && $eff > 100 ? ['Collection Efficiency exceeds 100%.'] : [],
        ];
    }

    private function withRecent(array $d, array $recent): array
    {
        $d['recent_collections'] = $recent;
        $d['section_status']['recent_collections'] = $recent ? 'ok' : 'no_data';
        return $d;
    }

    private function recentCollectionsScope(array $f): array
    {
        $p = [];
        [$j, $w] = $this->base($f, $p);
        $p[] = AccountingReportingPeriod::sql($f['range']['start_at']);
        $p[] = AccountingReportingPeriod::sql($f['range']['end_exclusive']);
        return [$j . ' JOIN students s ON s.student_id=p.student_id ', $w . ' AND p.verified_at>=? AND p.verified_at<?', $p];
    }

    private function recentCollectionsSelect(): string
    {
        return 'SELECT p.payment_id,p.verified_at,p.receipt_number,p.reference_number,p.transaction_type,p.payment_channel,p.payment_method,p.payment_status,p.verified_by,MAX(b.academic_year) academic_year,MAX(b.semester) semester,MAX(s.student_number) student_number,MAX(s.full_name) full_name,GROUP_CONCAT(DISTINCT COALESCE(NULLIF(fc.category_name,\'\'),\'Unmapped\') ORDER BY COALESCE(NULLIF(fc.category_name,\'\'),\'Unmapped\') SEPARATOR \', \') allocation_breakdown,SUM(pa.allocated_amount) total_applied';
    }

    private function recentCollectionsGroupOrder(): string
    {
        return ' GROUP BY p.payment_id,p.verified_at,p.receipt_number,p.reference_number,p.transaction_type,p.payment_channel,p.payment_method,p.payment_status,p.verified_by ORDER BY p.verified_at DESC,p.payment_id DESC';
    }

    private function recentCollectionsAll(array $f): array
    {
        [$j, $w, $p] = $this->recentCollectionsScope($f);
        return $this->normalizeRecentRows($this->rows($this->recentCollectionsSelect() . $j . $w . $this->recentCollectionsGroupOrder(), $p));
    }

    private function recentCollectionsCount(array $f): int
    {
        [$j, $w, $p] = $this->recentCollectionsScope($f);
        return $this->intCount('SELECT COUNT(DISTINCT p.payment_id)' . $j . $w, $p);
    }

    private function recentCollectionsPage(array $f, int $page, int $pageSize): array
    {
        [$j, $w, $p] = $this->recentCollectionsScope($f);
        $q = $this->pdo->prepare($this->recentCollectionsSelect() . $j . $w . $this->recentCollectionsGroupOrder() . ' LIMIT ? OFFSET ?');
        $position = 1;
        foreach ($p as $value) {
            $q->bindValue($position++, $value);
        }
        $q->bindValue($position++, $pageSize, PDO::PARAM_INT);
        $q->bindValue($position, ($page - 1) * $pageSize, PDO::PARAM_INT);
        $q->execute();
        return $this->normalizeRecentRows($q->fetchAll(PDO::FETCH_ASSOC));
    }

    private function normalizeRecentRows(array $rows): array
    {
        foreach ($rows as &$row) {
            $row['total_applied'] = PaymentMoney::signedCentavosToDecimalString(
                PaymentMoney::signedCentavosFromDecimal((string) ($row['total_applied'] ?? '0.00'))
            );
        }
        unset($row);
        return $rows;
    }
}
