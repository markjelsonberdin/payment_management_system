<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/bootstrap.php';

/**
 * Phase 4 (Academic Finance Service): OR-05 Bulk Billing Manager Approval State Machine.
 *
 * Enforces every Canonical Business Rule:
 * - Independent Accounting Manager Maker-Checker: `actor_id !== submitted_by` (403 SELF_APPROVAL_PROHIBITED).
 * - 7-Calendar-Day Approval Expiration: past `expires_at` transitions/blocks with 409 RUN_EXPIRED.
 * - Approval (`APPROVED_PENDING_POSTING`) is strictly separate from Posting (`POSTED`).
 * - Manager "Return for Correction" requires mandatory remarks and moves to `RETURNED_FOR_CORRECTION`
 *   (never permanently deletes or discards the run).
 * - Atomic ACID transaction: updates `ready_billing_runs`, appends immutable `ready_billing_events`,
 *   and publishes domain event (`billing.run.approved` / `billing.run.returned`) to `service_event_outbox`
 *   carrying `X-Correlation-Id`.
 */
final class AcademicFinanceApprovalService
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * @return array{run_id:int,status:string,decision:string,actor_id:int,correlation_id:string}
     */
    public function decideBulkBillingRun(
        int $runId,
        string $decision,
        int $actorId,
        string $actorName,
        string $remarks,
        string $correlationId
    ): array {
        $cleanDecision = strtolower(trim($decision));
        if (!in_array($cleanDecision, ['approve', 'return'], true)) {
            throw new GatewayRouteException('INVALID_DECISION', 'Decision must be either approve or return.', 422);
        }
        if ($actorId <= 0 || trim($actorName) === '') {
            throw new GatewayRouteException('INVALID_ACTOR', 'Authenticated Accounting Manager actor_id and actor_name are required.', 400);
        }
        $cleanRemarks = trim($remarks);
        if ($cleanDecision === 'return' && $cleanRemarks === '') {
            throw new GatewayRouteException('REMARKS_REQUIRED', 'Mandatory remarks are required when returning a Bulk Billing run for correction.', 422);
        }

        $cid = ServiceCorrelation::isValidUuidV4($correlationId)
            ? strtolower($correlationId)
            : ServiceCorrelation::generateUuidV4();

        $outbox = new ServiceEventOutbox($this->pdo);

        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare(
                'SELECT run_id, academic_term_id, revision_no, status, actor_id, submitted_by, expires_at,
                        CASE WHEN expires_at IS NOT NULL AND expires_at <= CURRENT_TIMESTAMP(6) THEN 1 ELSE 0 END AS is_expired
                 FROM ready_billing_runs
                 WHERE run_id = ?
                 FOR UPDATE'
            );
            $stmt->execute([$runId]);
            $run = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$run) {
                throw new GatewayRouteException('RUN_NOT_FOUND', "Bulk Billing Run #{$runId} was not found.", 404);
            }

            $currentStatus = (string) $run['status'];
            if (!in_array($currentStatus, ['SUBMITTED', 'RESUBMITTED'], true)) {
                throw new GatewayRouteException('RUN_NOT_AWAITING_APPROVAL', "Run #{$runId} is in status '{$currentStatus}' and cannot be decided.", 409);
            }

            $submitterId = (int) ($run['submitted_by'] ?? $run['actor_id'] ?? 0);
            if ($submitterId > 0 && $submitterId === $actorId) {
                throw new GatewayRouteException('SELF_APPROVAL_PROHIBITED', 'Maker-Checker rule: the Accounting Officer who submitted this run cannot approve or decide it.', 403);
            }

            if (((int) $run['is_expired']) === 1) {
                throw new GatewayRouteException('RUN_EXPIRED', 'This Bulk Billing approval request has expired after the 7-calendar-day approval window.', 409);
            }

            $termId = (int) $run['academic_term_id'];
            $revNo = (int) $run['revision_no'];

            if ($cleanDecision === 'approve') {
                $newStatus = 'APPROVED_PENDING_POSTING';
                $eventAction = 'RUN_APPROVED';
                $outboxEvent = 'billing.run.approved';

                $this->pdo->prepare(
                    "UPDATE ready_billing_runs
                     SET status = 'APPROVED_PENDING_POSTING',
                         approved_by = ?,
                         approved_by_name_snapshot = ?,
                         approved_at = CURRENT_TIMESTAMP(6)
                     WHERE run_id = ?"
                )->execute([$actorId, mb_substr(trim($actorName), 0, 160), $runId]);
            } else {
                $newStatus = 'RETURNED_FOR_CORRECTION';
                $eventAction = 'RUN_RETURNED';
                $outboxEvent = 'billing.run.returned';

                $this->pdo->prepare(
                    "UPDATE ready_billing_runs
                     SET status = 'RETURNED_FOR_CORRECTION',
                         returned_by = ?,
                         returned_at = CURRENT_TIMESTAMP(6),
                         return_remarks = ?
                     WHERE run_id = ?"
                )->execute([$actorId, mb_substr($cleanRemarks, 0, 1000), $runId]);
            }

            $metaJson = json_encode([
                'before_status' => $currentStatus,
                'after_status' => $newStatus,
                'revision_no' => $revNo,
                'actor_name' => trim($actorName),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            $this->pdo->prepare(
                'INSERT INTO ready_billing_events (run_id, assignment_id, academic_term_id, student_id, actor_id, action, metadata_json, reason, correlation_id)
                 VALUES (?, NULL, ?, NULL, ?, ?, ?, ?, ?)'
            )->execute([
                $runId,
                $termId,
                $actorId,
                $eventAction,
                $metaJson,
                $cleanRemarks !== '' ? mb_substr($cleanRemarks, 0, 500) : null,
                $cid,
            ]);

            $outbox->publish(
                ServiceEventOutbox::SERVICE_BILLING,
                $outboxEvent,
                "billing-run:{$runId}:rev:{$revNo}:{$cleanDecision}",
                'ready_billing_run',
                (string) $runId,
                [
                    'run_id' => $runId,
                    'academic_term_id' => $termId,
                    'revision_no' => $revNo,
                    'status' => $newStatus,
                    'actor_id' => $actorId,
                    'actor_name' => trim($actorName),
                    'remarks' => $cleanRemarks,
                ],
                $cid
            );

            if ($ownsTx) {
                $this->pdo->commit();
            }

            return [
                'run_id' => $runId,
                'status' => $newStatus,
                'decision' => $cleanDecision,
                'actor_id' => $actorId,
                'correlation_id' => $cid,
            ];
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
