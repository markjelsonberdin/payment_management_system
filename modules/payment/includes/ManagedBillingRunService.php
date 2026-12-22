<?php
declare(strict_types=1);

require_once __DIR__ . '/BillingStudentContextProvider.php';
require_once __DIR__ . '/RegistrarCohortClient.php';

final class ManagedBillingRunException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422, ?Throwable $previous = null)
    { parent::__construct($message, 0, $previous); }
}

/**
 * Legacy Managed Bulk Billing service — WRITE PATHS RETIRED (Phase 2C / S0-3 / V-10).
 * All active bulk billing and OR-05 Accounting Manager approvals run exclusively through ReadyBillingService
 * and PublishedScheduleBillingWriter (consuming PublishedFeeScheduleReader).
 * Read-only historical run inspection (detail / listRuns) remains available.
 */
final class ManagedBillingRunService
{
    public function __construct(private readonly PDO $pdo) {}

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function preview(array $input): array
    {
        throw new ManagedBillingRunException('LEGACY_BILLING_RETIRED', 'Legacy managed billing preview is retired. Use the canonical Ready to bill workspace.', 409);
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function createDraft(array $input, int $actorId, string $actorName = ''): array
    {
        throw new ManagedBillingRunException('LEGACY_BILLING_RETIRED', 'Legacy managed billing draft creation is retired. Use the canonical Ready to bill workspace.', 409);
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function reviseDraft(int $runId, array $input, int $actorId, string $actorName, string $reason, int $expectedRevision): array
    {
        throw new ManagedBillingRunException('LEGACY_BILLING_RETIRED', 'Legacy managed billing revision is retired. Use the canonical Ready to bill workspace.', 409);
    }

    /** @return array<string,mixed> */
    public function approve(int $runId, int $approverId): array
    {
        throw new ManagedBillingRunException('LEGACY_BILLING_RETIRED', 'Legacy managed billing approval is retired. Use the canonical Ready to bill OR-05 approval queue.', 409);
    }

    /** @return array<string,mixed> */
    public function processChunk(int $runId, int $actorId, int $batchSize = 50): array
    {
        throw new ManagedBillingRunException('LEGACY_BILLING_RETIRED', 'Legacy managed billing processing is retired. Use the canonical Ready to bill workspace.', 409);
    }

    /** @return array<string,mixed> */
    public function retry(int $runId): array
    {
        throw new ManagedBillingRunException('LEGACY_BILLING_RETIRED', 'Legacy managed billing retry is retired. Use the canonical Ready to bill workspace.', 409);
    }

    /** Read-only historical run detail. @return array<string,mixed> */
    public function detail(int $runId, int $page = 1, int $pageSize = 25, string $studentSearch = '', string $assignmentStatus = ''): array
    {
        $pageSize = $this->pageSize($pageSize, [25, 50, 100], 25);
        $page = max(1, $page);
        $q = $this->pdo->prepare('SELECT * FROM billing_runs WHERE run_id = ?');
        $q->execute([$runId]);
        $run = $q->fetch();
        if (!$run) throw new ManagedBillingRunException('RUN_NOT_FOUND', 'Managed billing run was not found.', 404);
        $f = $this->pdo->prepare('SELECT * FROM billing_run_fee_versions WHERE run_id = ? ORDER BY fee_version_id');
        $f->execute([$runId]);
        $where = ['run_id = ?'];
        $params = [$runId];
        $studentSearch = trim($studentSearch);
        if ($studentSearch !== '') {
            if (mb_strlen($studentSearch) > 100) throw new ManagedBillingRunException('FILTER_INVALID', 'Student search is too long.');
            $where[] = '(student_number LIKE ? OR student_full_name LIKE ?)';
            $params[] = '%' . $studentSearch . '%';
            $params[] = '%' . $studentSearch . '%';
        }
        $allowedStatuses = ['Pending', 'Processing', 'Added', 'PartiallyAdded', 'AlreadyAssessed', 'NoApplicableFees', 'ReviewRequired', 'Failed'];
        if ($assignmentStatus !== '') {
            if (!in_array($assignmentStatus, $allowedStatuses, true)) throw new ManagedBillingRunException('FILTER_INVALID', 'Assignment status filter is invalid.');
            $where[] = 'status = ?';
            $params[] = $assignmentStatus;
        }
        $sql = ' WHERE ' . implode(' AND ', $where);
        $c = $this->pdo->prepare('SELECT COUNT(*) FROM billing_run_assignments' . $sql);
        $c->execute($params);
        $total = (int)$c->fetchColumn();
        $offset = ($page - 1) * $pageSize;
        $a = $this->pdo->prepare('SELECT * FROM billing_run_assignments' . $sql . ' ORDER BY assignment_id LIMIT ? OFFSET ?');
        foreach ($params as $i => $value) $a->bindValue($i + 1, $value);
        $a->bindValue(count($params) + 1, $pageSize, PDO::PARAM_INT);
        $a->bindValue(count($params) + 2, $offset, PDO::PARAM_INT);
        $a->execute();
        return [
            'run' => $run,
            'fee_versions' => $f->fetchAll(),
            'assignments' => $a->fetchAll(),
            'assignment_pagination' => $this->pagination($page, $pageSize, $total),
            'assignment_filters' => ['student_search' => $studentSearch, 'status' => $assignmentStatus],
        ];
    }

    /** Read-only historical run list. @param array<string,mixed> $filters @return array<string,mixed> */
    public function listRuns(array $filters): array
    {
        $page = max(1, (int)($filters['page'] ?? 1));
        $size = $this->pageSize((int)($filters['page_size'] ?? 10), [10, 25, 50, 100], 10);
        $where = [];
        $params = [];
        $runId = (int)($filters['run_id'] ?? 0);
        if ($runId > 0) { $where[] = 'run_id = ?'; $params[] = $runId; }
        $ay = trim((string)($filters['academic_year'] ?? ''));
        if ($ay !== '') {
            if (!preg_match('/^\d{4}-\d{4}$/', $ay)) throw new ManagedBillingRunException('FILTER_INVALID', 'Academic year filter is invalid.');
            $where[] = 'academic_year = ?';
            $params[] = $ay;
        }
        $semester = (string)($filters['semester'] ?? '');
        if ($semester !== '') {
            if (!in_array($semester, ['1st', '2nd', 'Summer'], true)) throw new ManagedBillingRunException('FILTER_INVALID', 'Semester filter is invalid.');
            $where[] = 'semester = ?';
            $params[] = $semester;
        }
        $status = (string)($filters['status'] ?? '');
        $statuses = ['Draft', 'Approved', 'Running', 'Completed', 'CompletedWithExceptions', 'Failed'];
        if ($status !== '') {
            $selected = array_values(array_filter(array_map('trim', explode(',', $status)), static fn($value) => $value !== ''));
            if (!$selected || array_diff($selected, $statuses)) throw new ManagedBillingRunException('FILTER_INVALID', 'Run status filter is invalid.');
            $where[] = 'status IN (' . implode(',', array_fill(0, count($selected), '?')) . ')';
            array_push($params, ...$selected);
        }
        $sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM billing_runs' . $sql);
        $count->execute($params);
        $total = (int)$count->fetchColumn();
        $offset = ($page - 1) * $size;
        $q = $this->pdo->prepare('SELECT * FROM billing_runs' . $sql . ' ORDER BY run_id DESC LIMIT ? OFFSET ?');
        foreach ($params as $i => $v) $q->bindValue($i + 1, $v);
        $q->bindValue(count($params) + 1, $size, PDO::PARAM_INT);
        $q->bindValue(count($params) + 2, $offset, PDO::PARAM_INT);
        $q->execute();
        return ['runs' => $q->fetchAll(), 'pagination' => $this->pagination($page, $size, $total)];
    }

    /** @return array<string,mixed> */
    public function cohortBootstrap(): array
    {
        if (BillingStudentContextProviderFactory::developmentEnabled()) return ['source' => 'development', 'context' => null, 'cohorts' => []];
        $client = new RegistrarCohortClient();
        $context = $client->getActiveEnrollmentContext();
        return ['source' => 'registrar', 'context' => $context, 'cohorts' => $client->listAvailableCohorts($context)];
    }

    /** @return array<string,mixed> */
    public function cohortPreview(array $input): array
    {
        throw new ManagedBillingRunException('LEGACY_BILLING_RETIRED', 'Legacy managed cohort preview is retired. Use the canonical Ready to bill workspace.', 409);
    }

    private function pageSize(int $value, array $allowed, int $default): int { return in_array($value, $allowed, true) ? $value : $default; }
    /** @return array<string,int> */
    private function pagination(int $page, int $size, int $total): array { $pages = max(1, (int)ceil($total / $size)); return ['page' => min($page, $pages), 'page_size' => $size, 'total_rows' => $total, 'total_pages' => $pages]; }
}
