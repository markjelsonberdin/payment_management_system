<?php
declare(strict_types=1);

require_once __DIR__ . '/ServiceEventOutbox.php';
require_once dirname(__DIR__) . '/billing/ready/ReadyBillingRepository.php';
require_once dirname(__DIR__, 4) . '/services/_shared/ServiceCorrelation.php';
require_once dirname(__DIR__, 4) . '/services/_shared/ServiceStructuredLogger.php';

/**
 * Phase 1 (P1-05 / Q-6): Idempotent Periodic Job Sweeps executed by `scripts/outbox-worker.php`.
 *
 * Eliminates OS cron, Redis, and RabbitMQ dependencies on HostForge by running lightweight,
 * idempotent MariaDB sweeps inside the existing outbox worker loop:
 *  1. 7-calendar-day Bulk Billing approval expiration (delegates to ReadyBillingRepository::expireOverdueRuns).
 *  2. 3-business-day Payment Concern SLA overdue alerting (respects paused WAITING_STUDENT / WAITING_BANK states
 *     and uses UNIQUE(source_service, idempotency_key) so concurrent workers never emit duplicate alerts).
 *  3. Dead-letter queue counter check for structured stderr alerting.
 */
final class OutboxPeriodicSweeps
{
    private readonly ServiceEventOutbox $outbox;
    private readonly ServiceStructuredLogger $logger;

    public function __construct(
        private readonly PDO $pdo,
        ?ServiceStructuredLogger $logger = null
    ) {
        $this->outbox = new ServiceEventOutbox($pdo);
        $this->logger = $logger ?? new ServiceStructuredLogger('sms2-outbox-worker');
    }

    /**
     * Runs all periodic operational sweeps idempotently.
     *
     * @return array{
     *   correlation_id:string,
     *   expired_billing_runs:int,
     *   overdue_concerns_detected:int,
     *   overdue_concern_alerts_published:int,
     *   dead_letter_count:int
     * }
     */
    public function runAll(?string $correlationId = null, ?string $nowIso = null): array
    {
        $cid = ($correlationId !== null && ServiceCorrelation::isValidUuidV4($correlationId))
            ? strtolower($correlationId)
            : ServiceCorrelation::generateUuidV4();

        $expiredRuns = $this->sweepExpiredBulkBillingRuns($cid);
        $concernSla = $this->sweepOverduePaymentConcerns($cid, $nowIso);
        $metrics = $this->outbox->metrics();
        $deadLetters = (int) ($metrics['dead_letter'] ?? 0);

        if ($deadLetters > 0) {
            $this->logger->warning('Outbox dead-letter queue requires operator inspection', $cid, [
                'dead_letter_count' => $deadLetters,
                'pending' => (int) ($metrics['pending'] ?? 0),
                'failed' => (int) ($metrics['failed'] ?? 0),
            ]);
        }

        return [
            'correlation_id' => $cid,
            'expired_billing_runs' => $expiredRuns,
            'overdue_concerns_detected' => $concernSla['detected'],
            'overdue_concern_alerts_published' => $concernSla['published'],
            'dead_letter_count' => $deadLetters,
        ];
    }

    public function sweepExpiredBulkBillingRuns(string $correlationId): int
    {
        try {
            $repo = new ReadyBillingRepository($this->pdo);
            return $repo->expireOverdueRuns(0, $correlationId);
        } catch (Throwable $e) {
            $this->logger->warning('Bulk billing expiration sweep skipped or failed', $correlationId, [
                'exception_class' => get_class($e),
                'message' => $e->getMessage(),
            ]);
            return 0;
        }
    }

    /**
     * Detects active, non-paused Payment Concerns whose 3-business-day SLA has elapsed
     * and publishes idempotent `audit.event_recorded` outbox alerts (at most once per concern + due date).
     *
     * @return array{detected:int,published:int}
     */
    public function sweepOverduePaymentConcerns(string $correlationId, ?string $nowIso = null): array
    {
        $tz = new DateTimeZone('Asia/Manila');
        $nowStr = ($nowIso !== null && trim($nowIso) !== '')
            ? (new DateTimeImmutable($nowIso, $tz))->format('Y-m-d H:i:s')
            : (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            "SELECT s.concern_id, s.sla_due_at, w.workflow_status, w.assigned_staff_id, w.concern_category
             FROM payment_concern_sla_tracking s
             INNER JOIN payment_concern_workflows w ON w.concern_id = s.concern_id
             WHERE s.completed_at IS NULL
               AND s.is_paused = 0
               AND s.sla_due_at <= ?
               AND w.workflow_status NOT IN ('Resolved', 'Rejected', 'Waiting for Student', 'Waiting for Bank Verification')
             ORDER BY s.sla_due_at ASC, s.concern_id ASC
             LIMIT 200"
        );
        $stmt->execute([$nowStr]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $detected = count($rows);
        $published = 0;

        foreach ($rows as $row) {
            $concernId = (int) $row['concern_id'];
            $dueAt = (string) $row['sla_due_at'];
            $dueDay = substr($dueAt, 0, 10);
            $idempotencyKey = 'concern-sla-overdue:' . $concernId . ':' . $dueDay;

            $pub = $this->outbox->publish(
                ServiceEventOutbox::SERVICE_EVIDENCE_OCR,
                ServiceEventOutbox::EVENT_AUDIT_RECORDED,
                $idempotencyKey,
                'payment_concern',
                (string) $concernId,
                [
                    'action' => 'payment_concern.sla_overdue',
                    'concern_id' => $concernId,
                    'workflow_status' => (string) $row['workflow_status'],
                    'concern_category' => (string) $row['concern_category'],
                    'assigned_staff_id' => $row['assigned_staff_id'] !== null ? (int) $row['assigned_staff_id'] : null,
                    'sla_due_at' => $dueAt,
                    'detected_at' => $nowStr,
                ],
                $correlationId
            );

            if ($pub['duplicate'] === false) {
                $published++;
            }
        }

        return [
            'detected' => $detected,
            'published' => $published,
        ];
    }
}
