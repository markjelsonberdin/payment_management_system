<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentMoney.php';

/** Read-only operational dashboard for Accounting Officers. Deliberately contains no collection or receivables analytics. */
final class AccountingOfficerDashboardService
{
    private const OUTCOMES = ['Added', 'PartiallyAdded', 'AlreadyAssessed', 'NoApplicableFees', 'ReviewRequired', 'Failed', 'Pending', 'Processing'];
    /** @var array<string,bool> */
    private array $tableCache = [];

    public function __construct(private readonly PDO $pdo) {}

    /** @return array<string,mixed> */
    public function load(array $input, ?int $actorUserId = null): array
    {
        $terms = $this->terms();
        $requestedYear = trim((string) ($input['academic_year'] ?? ''));
        $requestedSem = trim((string) ($input['semester'] ?? ''));

        if ($requestedYear === '' && $requestedSem === '' && !empty($terms)) {
            $year = (string) $terms[0]['academic_year'];
            $semester = (string) $terms[0]['semester'];
        } else {
            if ($requestedYear !== '') {
                $year = $requestedYear;
            } else {
                $matchedYear = '';
                foreach ($terms as $t) {
                    if ($requestedSem !== '' && $t['semester'] === $requestedSem) {
                        $matchedYear = (string) $t['academic_year'];
                        break;
                    }
                }
                if ($matchedYear !== '') {
                    $year = $matchedYear;
                } elseif (!empty($terms)) {
                    $year = (string) $terms[0]['academic_year'];
                } else {
                    $curY = (int) date('Y');
                    $year = $curY . '-' . ($curY + 1);
                }
            }

            if ($requestedSem !== '') {
                $semester = $requestedSem;
            } else {
                $matchedSem = '';
                foreach ($terms as $t) {
                    if ($t['academic_year'] === $year) {
                        $matchedSem = (string) $t['semester'];
                        break;
                    }
                }
                $semester = $matchedSem !== '' ? $matchedSem : (string) ($terms[0]['semester'] ?? '1st');
            }
        }

        if (!preg_match('/^\d{4}-\d{4}$/', $year) || !in_array($semester, ['1st', '2nd', 'Summer'], true)) {
            throw new InvalidArgumentException('Select a valid academic year and semester.');
        }

        if (empty($terms)) {
            $terms[] = ['academic_year' => $year, 'semester' => $semester];
        }

        $scope = [$year, $semester];
        $termId = $this->resolveAcademicTermId($year, $semester);

        $outcomes = $this->outcomes($scope, $termId);
        $workQueue = $this->workQueue($scope, $termId);
        $attention = $this->attention($scope, $termId, $workQueue);

        return [
            'ok' => true,
            'scope' => ['academic_year' => $year, 'semester' => $semester, 'academic_term_id' => $termId],
            'filter_options' => ['terms' => $terms],
            'kpis' => $this->kpis($scope, $termId),
            'assessment_trend' => $this->assessmentTrend($scope, $termId),
            'work_queue' => $workQueue,
            'outcomes' => $outcomes['raw'],
            'outcomes_summary' => $outcomes['summary'],
            'attention' => $attention,
            'recent_activity' => $this->recentActivity($scope, $termId),
            'my_summary' => $this->mySummary($scope, $termId, $actorUserId),
        ];
    }

    private function hasTable(string $table): bool
    {
        if (array_key_exists($table, $this->tableCache)) {
            return $this->tableCache[$table];
        }
        try {
            $st = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
            $st->execute([$table]);
            return $this->tableCache[$table] = (bool) $st->fetchColumn();
        } catch (Throwable) {
            return $this->tableCache[$table] = false;
        }
    }

    private function resolveAcademicTermId(string $year, string $semester): ?int
    {
        if (!$this->hasTable('academic_terms') || !$this->hasTable('academic_years')) {
            return null;
        }
        $st = $this->pdo->prepare(
            'SELECT t.academic_term_id
             FROM academic_terms t
             INNER JOIN academic_years y ON y.academic_year_id = t.academic_year_id
             WHERE y.ay_code = ? AND t.semester_type = ?
             ORDER BY FIELD(t.status, \'OPEN\', \'UPCOMING\', \'CLOSED\', \'ARCHIVED\'), t.academic_term_id DESC
             LIMIT 1'
        );
        $st->execute([$year, $semester]);
        $val = $st->fetchColumn();
        return $val !== false ? (int) $val : null;
    }

    /** @return list<array<string,string>> */
    private function terms(): array
    {
        $found = [];
        if ($this->hasTable('academic_terms') && $this->hasTable('academic_years')) {
            $rows = $this->pdo->query(
                "SELECT y.ay_code AS academic_year,
                        t.semester_type AS semester,
                        MIN(FIELD(t.status, 'OPEN', 'UPCOMING', 'CLOSED')) AS status_rank
                 FROM academic_terms t
                 INNER JOIN academic_years y ON y.academic_year_id = t.academic_year_id
                 WHERE t.status <> 'ARCHIVED'
                 GROUP BY y.ay_code, t.semester_type"
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $ay = trim((string) ($row['academic_year'] ?? ''));
                $sem = trim((string) ($row['semester'] ?? ''));
                $rank = (int) ($row['status_rank'] ?? 3);
                if ($rank <= 0) {
                    $rank = 3;
                }
                if ($ay !== '' && in_array($sem, ['1st', '2nd', 'Summer'], true)) {
                    $found[$ay . '|' . $sem] = [
                        'academic_year' => $ay,
                        'semester' => $sem,
                        '_rank' => $rank,
                    ];
                }
            }
        }
        foreach (['billing_runs', 'fee_versions', 'billing'] as $table) {
            if (!$this->hasTable($table)) {
                continue;
            }
            foreach ($this->pdo->query("SELECT academic_year, semester FROM {$table} GROUP BY academic_year, semester")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $ay = trim((string) ($row['academic_year'] ?? ''));
                $sem = trim((string) ($row['semester'] ?? ''));
                $key = $ay . '|' . $sem;
                if ($ay !== '' && in_array($sem, ['1st', '2nd', 'Summer'], true) && !isset($found[$key])) {
                    $found[$key] = ['academic_year' => $ay, 'semester' => $sem, '_rank' => 4];
                }
            }
        }
        $terms = array_values($found);
        $semOrder = ['1st' => 1, '2nd' => 2, 'Summer' => 3];
        usort($terms, static function (array $a, array $b) use ($semOrder): int {
            if ($a['_rank'] !== $b['_rank']) {
                return $a['_rank'] <=> $b['_rank'];
            }
            if ($a['academic_year'] !== $b['academic_year']) {
                return strcmp($b['academic_year'], $a['academic_year']);
            }
            return ($semOrder[$b['semester']] ?? 0) <=> ($semOrder[$a['semester']] ?? 0);
        });
        return array_map(
            static fn (array $t): array => ['academic_year' => $t['academic_year'], 'semester' => $t['semester']],
            $terms
        );
    }

    /** Unified open concern counts shared by kpis() and attention() so both panels always reconcile.
     *  @return array{open:int,waiting_bank:int}
     */
    private function countOpenConcerns(): array
    {
        $hasConcerns = $this->hasTable('payment_concerns');
        $hasWorkflows = $this->hasTable('payment_concern_workflows');
        $open = 0;
        $waitingBank = 0;

        if ($hasConcerns && $hasWorkflows) {
            $open = (int) $this->pdo->query(
                "SELECT COUNT(*)
                 FROM payment_concerns pc
                 LEFT JOIN payment_concern_workflows w ON w.concern_id = pc.concern_id
                 WHERE (w.concern_id IS NOT NULL AND w.workflow_status NOT IN ('Resolved','Rejected'))
                    OR (w.concern_id IS NULL AND pc.verification_status IN ('Pending','On Hold'))"
            )->fetchColumn();
            $waitingBank = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM payment_concern_workflows WHERE workflow_status IN ('Waiting for Bank Verification','Needs Manual Verification')"
            )->fetchColumn();
        } elseif ($hasWorkflows) {
            $open = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM payment_concern_workflows WHERE workflow_status NOT IN ('Resolved','Rejected')"
            )->fetchColumn();
            $waitingBank = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM payment_concern_workflows WHERE workflow_status IN ('Waiting for Bank Verification','Needs Manual Verification')"
            )->fetchColumn();
        } elseif ($hasConcerns) {
            $open = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM payment_concerns WHERE verification_status IN ('Pending','On Hold')"
            )->fetchColumn();
        }

        return ['open' => $open, 'waiting_bank' => $waitingBank];
    }

    private function canonicalBulkStatus(string $status): string
    {
        return match ($status) {
            'Approved' => 'APPROVED_PENDING_POSTING',
            'Failed', 'CompletedWithExceptions' => 'POSTING_FAILED',
            'Draft', 'Running' => 'DRAFT',
            'Completed' => 'POSTED',
            default => $status,
        };
    }

    /** @param list<string> $scope @return array<string,int> */
    private function kpis(array $scope, ?int $termId): array
    {
        $activeFees = 0;
        if ($termId !== null && $this->hasTable('fee_group_versions')) {
            $st = $this->pdo->prepare("SELECT COUNT(*) FROM fee_group_versions WHERE academic_term_id = ? AND status = 'Active'");
            $st->execute([$termId]);
            $activeFees = (int) $st->fetchColumn();
        }
        if ($activeFees === 0 && $this->hasTable('fee_versions') && $this->hasTable('fees')) {
            $fees = $this->pdo->prepare("SELECT COUNT(*) FROM fee_versions v JOIN fees f ON f.fee_id = v.fee_id WHERE v.academic_year = ? AND v.semester = ? AND v.effective_status = 'Active' AND v.amount > 0 AND COALESCE(f.identity_status, f.status) = 'Active'");
            $fees->execute($scope);
            $activeFees = (int) $fees->fetchColumn();
        }

        $approvedRuns = 0;
        $approvedThisWeek = 0;
        $runsFailed = 0;
        $runsDraftReview = 0;

        if ($termId !== null && $this->hasTable('ready_billing_runs')) {
            $st = $this->pdo->prepare(
                "SELECT
                    SUM(CASE WHEN status IN ('APPROVED_PENDING_POSTING','POSTED','Completed') THEN 1 ELSE 0 END) AS approved_cnt,
                    SUM(CASE WHEN status IN ('APPROVED_PENDING_POSTING','POSTED','Completed') AND approved_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS approved_week,
                    SUM(CASE WHEN status IN ('POSTING_FAILED','CompletedWithExceptions') THEN 1 ELSE 0 END) AS failed_cnt,
                    SUM(CASE WHEN status IN ('DRAFT','RETURNED_FOR_CORRECTION','Running') THEN 1 ELSE 0 END) AS draft_cnt
                 FROM ready_billing_runs
                 WHERE academic_term_id = ?"
            );
            $st->execute([$termId]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $approvedRuns += (int) ($row['approved_cnt'] ?? 0);
            $approvedThisWeek += (int) ($row['approved_week'] ?? 0);
            $runsFailed += (int) ($row['failed_cnt'] ?? 0);
            $runsDraftReview += (int) ($row['draft_cnt'] ?? 0);
        }

        if ($this->hasTable('billing_runs')) {
            $st = $this->pdo->prepare(
                "SELECT
                    SUM(CASE WHEN status IN ('Approved','Completed') THEN 1 ELSE 0 END) AS approved_cnt,
                    SUM(CASE WHEN status IN ('Approved','Completed') AND approved_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS approved_week,
                    SUM(CASE WHEN status IN ('Failed','CompletedWithExceptions') THEN 1 ELSE 0 END) AS failed_cnt,
                    SUM(CASE WHEN status IN ('Running','Draft') THEN 1 ELSE 0 END) AS draft_cnt
                 FROM billing_runs
                 WHERE academic_year = ? AND semester = ?"
            );
            $st->execute($scope);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $approvedRuns += (int) ($row['approved_cnt'] ?? 0);
            $approvedThisWeek += (int) ($row['approved_week'] ?? 0);
            $runsFailed += (int) ($row['failed_cnt'] ?? 0);
            $runsDraftReview += (int) ($row['draft_cnt'] ?? 0);
        }

        $concernCounts = $this->countOpenConcerns();
        $pendingConcerns = $concernCounts['open'];
        $concernsWaitingBank = $concernCounts['waiting_bank'];

        return [
            'active_fees' => $activeFees,
            'approved_runs' => $approvedRuns,
            'approved_runs_this_week' => $approvedThisWeek,
            'runs_needing_action' => $runsFailed + $runsDraftReview,
            'runs_failed_count' => $runsFailed,
            'runs_draft_review_count' => $runsDraftReview,
            'pending_concerns' => $pendingConcerns,
            'concerns_waiting_bank' => $concernsWaitingBank,
        ];
    }

    /** @param list<string> $scope @return array{labels:list<string>,values:list<int>,bulk:list<int>,individual:list<int>} */
    private function assessmentTrend(array $scope, ?int $termId): array
    {
        $indivMap = [];
        $bulkMap = [];

        if ($this->hasTable('billing')) {
            $notBulkParts = [];
            if ($this->hasTable('ready_billing_assignments')) {
                $notBulkParts[] = "NOT EXISTS (SELECT 1 FROM ready_billing_assignments rba WHERE rba.billing_id = b.billing_id AND rba.status = 'Billed')";
            }
            if ($this->hasTable('billing_run_assignments')) {
                $notBulkParts[] = "NOT EXISTS (SELECT 1 FROM billing_run_assignments bra WHERE bra.billing_id = b.billing_id AND bra.status IN ('Added','PartiallyAdded'))";
            }
            $notBulkSql = $notBulkParts !== [] ? (' AND ' . implode(' AND ', $notBulkParts)) : '';
            if ($termId !== null) {
                $termSql = '(b.academic_term_id = ? OR (b.academic_term_id IS NULL AND b.academic_year = ? AND b.semester = ?))';
                $termParams = [$termId, $scope[0], $scope[1]];
            } else {
                $termSql = '(b.academic_year = ? AND b.semester = ?)';
                $termParams = [$scope[0], $scope[1]];
            }
            $q = $this->pdo->prepare(
                "SELECT DATE(b.created_at) AS day, COUNT(*) AS total
                 FROM billing b
                 WHERE b.billing_type IN ('Assessment','Enrollment')
                   AND {$termSql}
                   AND b.created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
                   {$notBulkSql}
                 GROUP BY DATE(b.created_at)"
            );
            $q->execute($termParams);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $indivMap[(string) $row['day']] = (int) $row['total'];
            }
        }

        if ($termId !== null && $this->hasTable('ready_billing_assignments') && $this->hasTable('ready_billing_runs')) {
            $q = $this->pdo->prepare(
                "SELECT DATE(a.updated_at) AS day, COUNT(*) AS total
                 FROM ready_billing_assignments a
                 INNER JOIN ready_billing_runs r ON r.run_id = a.run_id
                 WHERE r.academic_term_id = ?
                   AND a.status = 'Billed'
                   AND a.updated_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
                 GROUP BY DATE(a.updated_at)"
            );
            $q->execute([$termId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $day = (string) $row['day'];
                $bulkMap[$day] = ($bulkMap[$day] ?? 0) + (int) $row['total'];
            }
        }

        if ($this->hasTable('billing_run_assignments') && $this->hasTable('billing_runs')) {
            $q = $this->pdo->prepare(
                "SELECT DATE(a.updated_at) AS day, COUNT(*) AS total
                 FROM billing_run_assignments a
                 INNER JOIN billing_runs r ON r.run_id = a.run_id
                 WHERE r.academic_year = ? AND r.semester = ?
                   AND a.status IN ('Added','PartiallyAdded')
                   AND a.updated_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
                 GROUP BY DATE(a.updated_at)"
            );
            $q->execute($scope);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $day = (string) $row['day'];
                $bulkMap[$day] = ($bulkMap[$day] ?? 0) + (int) $row['total'];
            }
        }

        $labels = [];
        $values = [];
        $bulk = [];
        $individual = [];
        for ($i = 6; $i >= 0; $i--) {
            $ts = strtotime("-{$i} days");
            $day = date('Y-m-d', $ts);
            $labels[] = date('D', $ts) . ' · ' . date('M j', $ts);
            $bCnt = $bulkMap[$day] ?? 0;
            $iCnt = $indivMap[$day] ?? 0;
            $bulk[] = $bCnt;
            $individual[] = $iCnt;
            $values[] = $bCnt + $iCnt;
        }

        return ['labels' => $labels, 'values' => $values, 'bulk' => $bulk, 'individual' => $individual];
    }

    /** @param list<string> $scope @return list<array<string,mixed>> */
    private function workQueue(array $scope, ?int $termId): array
    {
        $rows = [];

        if ($termId !== null && $this->hasTable('ready_billing_runs') && $this->hasTable('ready_billing_assignments')) {
            $st = $this->pdo->prepare(
                "SELECT r.run_id, r.status, r.operation, r.created_at,
                        COUNT(a.assignment_id) AS student_count,
                        SUM(CASE WHEN a.status IN ('NeedsAttention','Held','Returned') THEN 1 ELSE 0 END) AS failed_count
                 FROM ready_billing_runs r
                 LEFT JOIN ready_billing_assignments a ON a.run_id = r.run_id
                 WHERE r.academic_term_id = ?
                   AND r.status NOT IN ('CANCELLED','EXPIRED')
                 GROUP BY r.run_id, r.status, r.operation, r.created_at
                 ORDER BY FIELD(r.status,'POSTING_FAILED','RETURNED_FOR_CORRECTION','CompletedWithExceptions','APPROVED_PENDING_POSTING','Running','SUBMITTED','RESUBMITTED','DRAFT','POSTED','Completed'), r.run_id DESC
                 LIMIT 15"
            );
            $st->execute([$termId]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $yrPart = substr($scope[0], 0, 4);
                $rows[] = [
                    'source' => 'ready',
                    'run_id' => (int) $r['run_id'],
                    'run_code' => sprintf('RUN-%s-%03d', $yrPart, (int) $r['run_id']),
                    'academic_year' => $scope[0],
                    'semester' => $scope[1],
                    'cohort_label' => (string) $r['operation'] . ' Batch',
                    'student_count' => (int) $r['student_count'],
                    'failed_count' => (int) $r['failed_count'],
                    'status' => (string) $r['status'],
                    'canonical_status' => $this->canonicalBulkStatus((string) $r['status']),
                ];
            }
        }

        if ($this->hasTable('billing_runs') && $this->hasTable('billing_run_assignments')) {
            $hasCohort = $this->pdo->query("SHOW COLUMNS FROM billing_run_assignments LIKE 'program_code'")->fetchAll() !== [];
            $cohort = $hasCohort
                ? "COUNT(DISTINCT CONCAT(a.program_code,'|',a.year_level)) context_count, MIN(a.program_code) program_code, MIN(a.year_level) year_level"
                : "0 context_count, NULL program_code, NULL year_level";
            $q = $this->pdo->prepare(
                "SELECT r.run_id, r.academic_year, r.semester, r.status, r.projected_student_count,
                        COUNT(a.assignment_id) assignment_count,
                        SUM(CASE WHEN a.status IN ('Failed','ReviewRequired') THEN 1 ELSE 0 END) AS failed_count,
                        {$cohort}
                 FROM billing_runs r
                 LEFT JOIN billing_run_assignments a ON a.run_id = r.run_id
                 WHERE r.academic_year = ? AND r.semester = ?
                   AND r.status IN ('Draft','Approved','Running','CompletedWithExceptions','Failed','Completed')
                 GROUP BY r.run_id
                 ORDER BY FIELD(r.status,'Failed','CompletedWithExceptions','Running','Approved','Draft','Completed'), r.run_id DESC
                 LIMIT 15"
            );
            $q->execute($scope);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $yrPart = substr((string) $row['academic_year'], 0, 4);
                $cohortLabel = (int) $row['context_count'] === 1
                    ? trim((string) $row['program_code']) . ' — Year ' . trim((string) $row['year_level'])
                    : 'Mixed Cohort';
                $rows[] = [
                    'source' => 'legacy',
                    'run_id' => (int) $row['run_id'],
                    'run_code' => sprintf('RUN-%s-%03d', $yrPart, (int) $row['run_id']),
                    'academic_year' => (string) $row['academic_year'],
                    'semester' => (string) $row['semester'],
                    'cohort_label' => $cohortLabel,
                    'student_count' => (int) ($row['assignment_count'] ?: $row['projected_student_count']),
                    'failed_count' => (int) ($row['failed_count'] ?? 0),
                    'status' => (string) $row['status'],
                    'canonical_status' => $this->canonicalBulkStatus((string) $row['status']),
                ];
            }
        }

        return array_slice($rows, 0, 15);
    }

    /** @param list<string> $scope @return array{raw:list<array{label:string,count:int}>,summary:array<string,int>} */
    private function outcomes(array $scope, ?int $termId): array
    {
        $map = [];
        if ($this->hasTable('billing_run_assignments') && $this->hasTable('billing_runs')) {
            $q = $this->pdo->prepare(
                "SELECT a.status, COUNT(*) AS cnt
                 FROM billing_run_assignments a
                 JOIN billing_runs r ON r.run_id = a.run_id
                 WHERE r.academic_year = ? AND r.semester = ?
                 GROUP BY a.status"
            );
            $q->execute($scope);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $map[(string) $row['status']] = (int) $row['cnt'];
            }
        }

        $readyAssigned = 0;
        $readySkipped = 0;
        $readyFailed = 0;
        if ($termId !== null && $this->hasTable('ready_billing_assignments') && $this->hasTable('ready_billing_runs')) {
            $q = $this->pdo->prepare(
                "SELECT a.status, COUNT(*) AS cnt
                 FROM ready_billing_assignments a
                 JOIN ready_billing_runs r ON r.run_id = a.run_id
                 WHERE r.academic_term_id = ?
                 GROUP BY a.status"
            );
            $q->execute([$termId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $st = (string) $row['status'];
                $cnt = (int) $row['cnt'];
                if ($st === 'Billed') {
                    $readyAssigned += $cnt;
                } elseif ($st === 'NoChange') {
                    $readySkipped += $cnt;
                } elseif (in_array($st, ['NeedsAttention', 'Held', 'Returned'], true)) {
                    $readyFailed += $cnt;
                }
            }
        }

        $out = [];
        foreach (self::OUTCOMES as $status) {
            $out[] = ['label' => $status, 'count' => $map[$status] ?? 0];
        }

        $assigned = ($map['Added'] ?? 0) + ($map['PartiallyAdded'] ?? 0) + $readyAssigned;
        $skipped = ($map['AlreadyAssessed'] ?? 0) + ($map['NoApplicableFees'] ?? 0) + $readySkipped;
        $failed = ($map['Failed'] ?? 0) + ($map['ReviewRequired'] ?? 0) + $readyFailed;
        $total = $assigned + $skipped + $failed;

        $assignedPct = $total > 0 ? (int) round(($assigned * 100) / $total) : 0;
        $skippedPct = $total > 0 ? (int) round(($skipped * 100) / $total) : 0;
        $failedPct = $total > 0 ? max(0, 100 - $assignedPct - $skippedPct) : 0;

        return [
            'raw' => $out,
            'summary' => [
                'total' => $total,
                'assigned' => $assigned,
                'skipped' => $skipped,
                'failed' => $failed,
                'assigned_pct' => $assignedPct,
                'skipped_pct' => $skippedPct,
                'failed_pct' => $failedPct,
            ],
        ];
    }

    /** @param list<string> $scope @param list<array<string,mixed>> $workQueue @return array<string,mixed> */
    private function attention(array $scope, ?int $termId, array $workQueue): array
    {
        $failed = 0;
        $review = 0;
        if ($this->hasTable('billing_run_assignments') && $this->hasTable('billing_runs')) {
            $q = $this->pdo->prepare(
                "SELECT a.status, COUNT(*) AS cnt
                 FROM billing_run_assignments a
                 JOIN billing_runs r ON r.run_id = a.run_id
                 WHERE r.academic_year = ? AND r.semester = ? AND a.status IN ('Failed','ReviewRequired')
                 GROUP BY a.status"
            );
            $q->execute($scope);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($row['status'] === 'Failed') {
                    $failed += (int) $row['cnt'];
                } else {
                    $review += (int) $row['cnt'];
                }
            }
        }

        if ($termId !== null && $this->hasTable('ready_billing_assignments') && $this->hasTable('ready_billing_runs')) {
            $q = $this->pdo->prepare(
                "SELECT COUNT(*) FROM ready_billing_assignments a
                 JOIN ready_billing_runs r ON r.run_id = a.run_id
                 WHERE r.academic_term_id = ? AND a.status IN ('NeedsAttention','Held','Returned')"
            );
            $q->execute([$termId]);
            $review += (int) $q->fetchColumn();
        }

        $concernCounts = $this->countOpenConcerns();
        $pendingConcerns = $concernCounts['open'];

        $unmatchedAub = $this->hasTable('bank_statement_rows')
            ? (int) $this->pdo->query("SELECT COUNT(*) FROM bank_statement_rows WHERE status NOT IN ('Matched','Not Applicable','Ignored')")->fetchColumn()
            : 0;

        $items = [];
        foreach ($workQueue as $run) {
            $canonStatus = $this->canonicalBulkStatus((string) $run['status']);
            if (in_array($run['status'], ['Failed', 'POSTING_FAILED', 'CompletedWithExceptions', 'RETURNED_FOR_CORRECTION'], true)) {
                $items[] = [
                    'tone' => 'error',
                    'title' => $run['run_code'] . ': ' . ($run['failed_count'] > 0 ? $run['failed_count'] . ' Student Exception(s)' : str_replace('_', ' ', $canonStatus)),
                    'subtitle' => $run['cohort_label'] . ' · ' . number_format((int) $run['student_count']) . ' student(s)',
                    'target' => 'bulk',
                    'run_id' => $run['run_id'],
                    'bulk_status' => $canonStatus,
                ];
            } elseif (in_array($run['status'], ['Draft', 'DRAFT', 'SUBMITTED', 'RESUBMITTED'], true)) {
                $items[] = [
                    'tone' => 'info',
                    'title' => $run['run_code'] . ': Awaiting Review / Posting',
                    'subtitle' => $run['cohort_label'] . ' · ' . number_format((int) $run['student_count']) . ' student(s) staged',
                    'target' => 'bulk',
                    'run_id' => $run['run_id'],
                    'bulk_status' => $canonStatus,
                ];
            }
        }
        if ($unmatchedAub > 0) {
            $items[] = [
                'tone' => 'error',
                'title' => number_format($unmatchedAub) . ' Unmatched AUB Bank Row(s)',
                'subtitle' => 'Review pending exceptions in AUB Bank Reconciliation',
                'target' => 'aub',
            ];
        }
        if ($pendingConcerns > 0) {
            $items[] = [
                'tone' => 'info',
                'title' => number_format($pendingConcerns) . ' Open Payment Concern(s)',
                'subtitle' => 'Pending verification or bank match follow-up',
                'target' => 'concerns',
            ];
        }

        return [
            'failed_assignments' => $failed,
            'review_required' => $review,
            'pending_concerns' => $pendingConcerns,
            'unmatched_aub_rows' => $unmatchedAub,
            'items' => array_slice($items, 0, 5),
            'total_items' => count($items),
        ];
    }

    /** @param list<string> $scope @return list<array<string,string>> */
    private function recentActivity(array $scope, ?int $termId): array
    {
        $events = [];
        $add = static function (array &$events, string $at, string $type, string $detail, string $tone): void {
            if ($at !== '') {
                $events[] = ['occurred_at' => $at, 'type' => $type, 'detail' => $detail, 'tone' => $tone];
            }
        };

        if ($termId !== null && $this->hasTable('ready_billing_runs')) {
            $q = $this->pdo->prepare("SELECT run_id, created_at, approved_at, completed_at, status FROM ready_billing_runs WHERE academic_term_id = ? ORDER BY run_id DESC LIMIT 8");
            $q->execute([$termId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $code = 'RUN #' . $r['run_id'];
                $add($events, (string) $r['created_at'], 'Bulk run created', "{$code} created ({$r['status']}).", 'primary');
                if (!empty($r['approved_at'])) {
                    $add($events, (string) $r['approved_at'], 'Bulk run approved', "{$code} approved by Accounting Manager.", 'success');
                }
                if (!empty($r['completed_at'])) {
                    $add($events, (string) $r['completed_at'], 'Bulk run completed', "{$code} finalized as {$r['status']}.", 'success');
                }
            }
        }

        if ($this->hasTable('billing_runs')) {
            $q = $this->pdo->prepare("SELECT run_id, created_at, approved_at, completed_at, status FROM billing_runs WHERE academic_year = ? AND semester = ? ORDER BY updated_at DESC LIMIT 8");
            $q->execute($scope);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $add($events, (string) $r['created_at'], 'Bulk run created', 'Run #' . $r['run_id'] . ' created.', 'primary');
                $add($events, (string) ($r['approved_at'] ?? ''), 'Bulk run approved', 'Run #' . $r['run_id'] . ' marked Approved.', 'success');
                $add($events, (string) ($r['completed_at'] ?? ''), 'Bulk run completed', 'Run #' . $r['run_id'] . ' ' . $r['status'] . '.', 'info');
            }
        }

        if ($this->hasTable('managed_assessment_headers')) {
            $q = $this->pdo->prepare("SELECT managed_header_id, created_at FROM managed_assessment_headers WHERE academic_year = ? AND semester = ? ORDER BY created_at DESC LIMIT 6");
            $q->execute($scope);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $add($events, (string) $r['created_at'], 'Individual assessment', 'Created managed assessment #' . $r['managed_header_id'] . '.', 'primary');
            }
        }

        if ($this->hasTable('payment_concerns')) {
            foreach ($this->pdo->query("SELECT concern_id, reviewed_at, verification_status FROM payment_concerns WHERE reviewed_at IS NOT NULL ORDER BY reviewed_at DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $add($events, (string) $r['reviewed_at'], 'Payment concern', 'Concern #PC-' . $r['concern_id'] . ' marked ' . $r['verification_status'] . '.', 'info');
            }
        }

        if ($this->hasTable('bank_statements')) {
            foreach ($this->pdo->query("SELECT id, uploaded_at, filename, status FROM bank_statements ORDER BY uploaded_at DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $add($events, (string) $r['uploaded_at'], 'AUB statement import', 'Statement #' . $r['id'] . ' (' . $r['status'] . ') — ' . $r['filename'], 'info');
            }
        }

        usort($events, static fn ($a, $b) => strcmp($b['occurred_at'], $a['occurred_at']));
        return array_slice($events, 0, 8);
    }

    /** @param list<string> $scope @return array<string,mixed> */
    private function mySummary(array $scope, ?int $termId, ?int $actorUserId): array
    {
        $myRuns = 0;
        $assessedStudents = 0;
        $totalMoney = PaymentMoney::zero();

        if ($actorUserId !== null && $actorUserId > 0) {
            if ($termId !== null && $this->hasTable('ready_billing_runs') && $this->hasTable('ready_billing_assignments')) {
                $st = $this->pdo->prepare(
                    "SELECT COUNT(DISTINCT r.run_id) AS run_cnt,
                            COUNT(DISTINCT CASE WHEN a.status = 'Billed' THEN a.student_id END) AS student_cnt
                     FROM ready_billing_runs r
                     LEFT JOIN ready_billing_assignments a ON a.run_id = r.run_id
                     WHERE r.academic_term_id = ? AND r.actor_id = ?"
                );
                $st->execute([$termId, $actorUserId]);
                $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
                $myRuns += (int) ($row['run_cnt'] ?? 0);
                $assessedStudents += (int) ($row['student_cnt'] ?? 0);

                if ($this->hasTable('billing')) {
                    $bStmt = $this->pdo->prepare(
                        "SELECT b.total_amount
                         FROM billing b
                         INNER JOIN ready_billing_assignments a ON a.billing_id = b.billing_id
                         INNER JOIN ready_billing_runs r ON r.run_id = a.run_id
                         WHERE r.academic_term_id = ? AND r.actor_id = ? AND a.status = 'Billed'"
                    );
                    $bStmt->execute([$termId, $actorUserId]);
                    foreach ($bStmt->fetchAll(PDO::FETCH_COLUMN) as $amt) {
                        $str = trim((string) $amt);
                        if ($str !== '' && preg_match('/^\d+(?:\.\d{1,2})?$/', $str)) {
                            $totalMoney = $totalMoney->add(PaymentMoney::fromDecimalString($str));
                        }
                    }
                }
            }

            if ($this->hasTable('billing_runs')) {
                $st = $this->pdo->prepare(
                    "SELECT run_id, actual_added_student_count, actual_partially_added_student_count, actual_added_amount
                     FROM billing_runs
                     WHERE academic_year = ? AND semester = ? AND initiated_by = ?"
                );
                $st->execute([$scope[0], $scope[1], $actorUserId]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $myRuns++;
                    $assessedStudents += (int) ($r['actual_added_student_count'] ?? 0) + (int) ($r['actual_partially_added_student_count'] ?? 0);
                    $amt = trim((string) ($r['actual_added_amount'] ?? '0.00'));
                    if ($amt !== '' && preg_match('/^\d+(?:\.\d{1,2})?$/', $amt)) {
                        $totalMoney = $totalMoney->add(PaymentMoney::fromDecimalString($amt));
                    }
                }
            }
        }

        $decimal = $totalMoney->toDecimalString();
        [$whole, $frac] = explode('.', $decimal);
        $formatted = '₱' . preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) . '.' . $frac;

        return [
            'my_runs' => $myRuns,
            'assessed_students' => $assessedStudents,
            'assessed_total_centavos' => $totalMoney->toCentavos(),
            'assessed_total_decimal' => $decimal,
            'assessed_total_display' => $formatted,
        ];
    }
}
