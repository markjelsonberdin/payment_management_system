<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/bootstrap.php';
require_once __DIR__ . '/../../../modules/payment/includes/FeeSchedulePublishedReader.php';

/**
 * Phase 4 (Academic Finance Service): Read-Model Service covering Fee Setup & Billing Management.
 *
 * Strictly zero PHP floating-point arithmetic: all monetary totals use exact `PaymentMoney`
 * integer centavos. Reuses `FeeSchedulePublishedReader` for FS-T11 byte-for-byte parity.
 */
final class AcademicFinanceReadService
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return list<array<string,mixed>> */
    public function listAcademicTerms(): array
    {
        $sql = "SELECT
                    t.academic_term_id,
                    t.academic_year_id,
                    y.ay_code,
                    t.semester_type,
                    t.term_name,
                    t.start_date,
                    t.end_date,
                    t.status,
                    t.opened_at,
                    t.closed_at,
                    t.archived_at,
                    (SELECT COUNT(*) FROM fee_group_versions v WHERE v.academic_term_id = t.academic_term_id AND v.status = 'Active') AS active_version_count,
                    (SELECT COUNT(*) FROM fee_group_versions v WHERE v.academic_term_id = t.academic_term_id AND v.status = 'Draft') AS draft_version_count
                FROM academic_terms t
                INNER JOIN academic_years y ON y.academic_year_id = t.academic_year_id
                ORDER BY y.start_date DESC, FIELD(t.semester_type, '1st', '2nd', 'Summer'), t.academic_term_id DESC
                LIMIT 100";
        $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['academic_term_id'] = (int) $r['academic_term_id'];
            $r['academic_year_id'] = (int) $r['academic_year_id'];
            $r['active_version_count'] = (int) $r['active_version_count'];
            $r['draft_version_count'] = (int) $r['draft_version_count'];
        }
        unset($r);
        return $rows;
    }

    /** @return array<string,mixed> */
    public function publishedScheduleForTerm(int $academicTermId): array
    {
        return (new FeeSchedulePublishedReader($this->pdo))->publishedSchedule($academicTermId);
    }

    /** @return list<array<string,mixed>> */
    public function listFeeGroups(?string $statusFilter = null): array
    {
        $sql = "SELECT
                    g.fee_catalog_group_id,
                    g.category_code,
                    g.group_code,
                    g.group_name,
                    g.description,
                    g.allocation_priority,
                    g.excluded_from_enrollment_priority,
                    g.status,
                    (SELECT COUNT(*) FROM fee_group_versions v WHERE v.fee_catalog_group_id = g.fee_catalog_group_id AND v.status = 'Active') AS active_versions,
                    (SELECT COUNT(*) FROM fee_group_versions v WHERE v.fee_catalog_group_id = g.fee_catalog_group_id AND v.status = 'Draft') AS draft_versions
                FROM fee_catalog_groups g";
        $params = [];
        if ($statusFilter !== null && in_array($statusFilter, ['Active', 'Archived'], true)) {
            $sql .= ' WHERE g.status = ?';
            $params[] = $statusFilter;
        }
        $sql .= ' ORDER BY g.category_code ASC, COALESCE(g.allocation_priority, 9999) ASC, g.group_name ASC LIMIT 200';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['fee_catalog_group_id'] = (int) $r['fee_catalog_group_id'];
            $r['allocation_priority'] = $r['allocation_priority'] !== null ? (int) $r['allocation_priority'] : null;
            $r['excluded_from_enrollment_priority'] = ((int) $r['excluded_from_enrollment_priority']) === 1;
            $r['active_versions'] = (int) $r['active_versions'];
            $r['draft_versions'] = (int) $r['draft_versions'];
        }
        unset($r);
        return $rows;
    }

    /** @return list<array<string,mixed>> */
    public function listBulkBillingRuns(?string $status = null, ?int $termId = null, int $limit = 50): array
    {
        $where = [];
        $params = [];
        if ($status !== null && trim($status) !== '') {
            $where[] = 'r.status = ?';
            $params[] = trim($status);
        }
        if ($termId !== null && $termId > 0) {
            $where[] = 'r.academic_term_id = ?';
            $params[] = $termId;
        }
        $limit = max(1, min(200, $limit));
        $sql = "SELECT
                    r.run_id,
                    r.academic_term_id,
                    t.term_name,
                    y.ay_code,
                    r.operation,
                    r.revision_no,
                    r.status,
                    r.submitted_by,
                    r.submitted_by_name_snapshot,
                    r.submitted_at,
                    r.expires_at,
                    r.approved_by,
                    r.approved_by_name_snapshot,
                    r.approved_at,
                    r.returned_by,
                    r.returned_at,
                    r.return_remarks,
                    CASE WHEN r.status IN ('SUBMITTED','RESUBMITTED') AND r.expires_at IS NOT NULL AND r.expires_at <= CURRENT_TIMESTAMP(6) THEN 1 ELSE 0 END AS is_expired,
                    r.created_at
                FROM ready_billing_runs r
                INNER JOIN academic_terms t ON t.academic_term_id = r.academic_term_id
                INNER JOIN academic_years y ON y.academic_year_id = t.academic_year_id";
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY r.run_id DESC LIMIT ' . $limit;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['run_id'] = (int) $r['run_id'];
            $r['academic_term_id'] = (int) $r['academic_term_id'];
            $r['revision_no'] = (int) $r['revision_no'];
            $r['submitted_by'] = $r['submitted_by'] !== null ? (int) $r['submitted_by'] : null;
            $r['approved_by'] = $r['approved_by'] !== null ? (int) $r['approved_by'] : null;
            $r['is_expired'] = ((int) $r['is_expired']) === 1;
        }
        unset($r);
        return $rows;
    }

    /** @return array<string,mixed> */
    public function getBulkBillingRunDetail(int $runId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.run_id, r.academic_term_id, t.term_name, y.ay_code, r.operation, r.revision_no,
                    r.status, r.actor_id, r.submitted_by, r.submitted_by_name_snapshot, r.submitted_at,
                    r.expires_at, r.approved_by, r.approved_by_name_snapshot, r.approved_at,
                    r.returned_by, r.returned_at, r.return_remarks, r.created_at, r.completed_at
             FROM ready_billing_runs r
             INNER JOIN academic_terms t ON t.academic_term_id = r.academic_term_id
             INNER JOIN academic_years y ON y.academic_year_id = t.academic_year_id
             WHERE r.run_id = ?
             LIMIT 1"
        );
        $stmt->execute([$runId]);
        $run = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$run) {
            throw new GatewayRouteException('RUN_NOT_FOUND', "Bulk Billing Run #{$runId} was not found.", 404);
        }

        $revStmt = $this->pdo->prepare(
            'SELECT revision_id, revision_no, manifest_hash, submitted_by, submitted_by_name_snapshot, submitted_at, expires_at, remarks, correlation_id
             FROM ready_billing_run_revisions
             WHERE run_id = ?
             ORDER BY revision_no DESC'
        );
        $revStmt->execute([$runId]);

        $outStmt = $this->pdo->prepare(
            'SELECT status, COUNT(*) AS cnt FROM ready_billing_assignments WHERE run_id = ? GROUP BY status'
        );
        $outStmt->execute([$runId]);
        $outcomes = [];
        foreach ($outStmt->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $outcomes[(string) $o['status']] = (int) $o['cnt'];
        }

        $run['run_id'] = (int) $run['run_id'];
        $run['academic_term_id'] = (int) $run['academic_term_id'];
        $run['revision_no'] = (int) $run['revision_no'];

        return [
            'run' => $run,
            'revisions' => $revStmt->fetchAll(PDO::FETCH_ASSOC),
            'assignment_outcomes' => $outcomes,
        ];
    }

    /**
     * Resolves a student by canonical Registrar `student_number` (S-2) and returns term assessments,
     * breakdown items, exact centavo totals, and lifetime One-Time fee ledger records.
     *
     * @return array<string,mixed>
     */
    public function getStudentAssessments(string $studentNumber): array
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, $studentNumber);
        $studentId = $student['student_id'];

        $bStmt = $this->pdo->prepare(
            "SELECT billing_id, billing_type, academic_year, semester, academic_term_id,
                    total_amount, discount_amount, remaining_balance, billing_status, created_at
             FROM billing
             WHERE student_id = ?
             ORDER BY billing_id DESC"
        );
        $bStmt->execute([$studentId]);
        $billings = $bStmt->fetchAll(PDO::FETCH_ASSOC);

        $iStmt = $this->pdo->prepare(
            "SELECT billing_item_id, billing_id, fee_id, fee_group_version_id, category_code_snapshot,
                    group_name_snapshot, behavior_snapshot, fee_name, amount, paid_amount, remaining_amount, status
             FROM billing_items
             WHERE billing_id IN (SELECT billing_id FROM billing WHERE student_id = ?)
             ORDER BY billing_id DESC, billing_item_id ASC"
        );
        $iStmt->execute([$studentId]);
        $itemsByBilling = [];
        foreach ($iStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $bid = (int) $item['billing_id'];
            $itemsByBilling[$bid][] = $item;
        }

        $assessedCentavos = 0;
        $discountCentavos = 0;
        $remainingCentavos = 0;
        foreach ($billings as &$b) {
            $bid = (int) $b['billing_id'];
            $b['billing_id'] = $bid;
            $assessedCentavos += PaymentMoney::fromDecimalString((string) $b['total_amount'])->toCentavos();
            $discountCentavos += PaymentMoney::fromDecimalString((string) $b['discount_amount'])->toCentavos();
            $remainingCentavos += PaymentMoney::fromDecimalString((string) $b['remaining_balance'])->toCentavos();
            $b['items'] = $itemsByBilling[$bid] ?? [];
        }
        unset($b);

        $otStmt = $this->pdo->prepare(
            "SELECT ledger_entry_id, fee_id, entry_type, billing_item_id, created_at
             FROM one_time_fee_ledger
             WHERE student_id = ?
             ORDER BY ledger_entry_id ASC"
        );
        $otStmt->execute([$studentId]);

        return [
            'student' => $student,
            'totals' => [
                'assessed_centavos' => $assessedCentavos,
                'assessed_amount' => PaymentMoney::fromCentavos($assessedCentavos)->toDecimalString(),
                'discount_centavos' => $discountCentavos,
                'discount_amount' => PaymentMoney::fromCentavos($discountCentavos)->toDecimalString(),
                'remaining_centavos' => $remainingCentavos,
                'remaining_amount' => PaymentMoney::fromCentavos($remainingCentavos)->toDecimalString(),
            ],
            'assessments' => $billings,
            'one_time_fee_ledger' => $otStmt->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    /** @return list<array<string,mixed>> */
    public function listCorrectionRequests(?string $status = null, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $sql = "SELECT
                    correction_request_id, billing_item_id, billing_id, student_id, correction_type,
                    fee_name_snapshot, original_amount, requested_amount, requested_delta,
                    reason, status, requested_by, requested_by_name, approved_by, approved_by_name,
                    decision_reason, correlation_id, created_at, decided_at
                FROM billing_correction_requests";
        $params = [];
        if ($status !== null && trim($status) !== '') {
            $sql .= ' WHERE status = ?';
            $params[] = trim($status);
        }
        $sql .= ' ORDER BY correction_request_id DESC LIMIT ' . $limit;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
