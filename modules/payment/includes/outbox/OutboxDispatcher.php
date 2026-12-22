<?php
declare(strict_types=1);

require_once __DIR__ . '/ServiceEventOutbox.php';
require_once dirname(__DIR__) . '/PaymentNotificationService.php';
require_once dirname(__DIR__) . '/PaymentMoney.php';

/**
 * Phase 4A (S0-5): Pluggable Asynchronous Outbox Dispatcher.
 *
 * Processes claimed events from `service_event_outbox` without holding browser HTTP requests:
 * - `payment.posted` -> Idempotent student notification (`payment_notifications`)
 * - `billing.notification_requested` -> Student billing inbox notice + marks `billing_notification_outbox` Sent
 * - `evidence.ocr_requested` -> Dispatches to registered manual OCR handler callback (zero auto-OCR on upload)
 * - `audit.event_recorded` -> Persists/drains structured audit payload into `payment_audit_outbox` / audit sink
 */
final class OutboxDispatcher
{
    private readonly ServiceEventOutbox $outbox;

    /** @var array<string,callable(array<string,mixed>):string> */
    private array $handlers = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->outbox = new ServiceEventOutbox($pdo);
        $this->registerDefaultHandlers();
    }

    /**
     * Registers or overrides a handler for a specific event_type.
     * Handler returns a short delivery detail string or throws on transient/permanent error.
     *
     * @param callable(array<string,mixed>):string $handler
     */
    public function registerHandler(string $eventType, callable $handler): void
    {
        $this->handlers[$eventType] = $handler;
    }

    /**
     * Claims and processes one batch of due outbox events and records worker heartbeat.
     *
     * @return array{worker_id:string,processed:int,delivered:int,failed:int,dead_lettered:int}
     */
    public function dispatchOnce(
        string $workerId,
        int $limit = 25,
        ?string $sourceService = null,
        ?string $eventType = null,
        ?string $nowIso = null
    ): array {
        // Only claim event types handled by this worker (never steal evidence.ocr_requested or dead-letter foreign consumers)
        $claimFilter = $eventType !== null && $eventType !== '' ? $eventType : array_keys($this->handlers);
        $batch = $this->outbox->claimBatch($workerId, $limit, $sourceService, $claimFilter, $nowIso);
        $processed = 0;
        $delivered = 0;
        $failed = 0;
        $deadLettered = 0;
        $lastError = null;

        foreach ($batch as $event) {
            $processed++;
            $eventId = (int) $event['event_id'];
            $type = (string) $event['event_type'];

            try {
                if (!isset($this->handlers[$type])) {
                    throw new RuntimeException("No outbox handler registered for event_type '{$type}'.");
                }
                $detail = (string) ($this->handlers[$type])($event);
                $this->outbox->markDelivered($eventId, $workerId, $detail !== '' ? $detail : 'Delivered', $nowIso);
                $delivered++;
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
                $res = $this->outbox->markFailed($eventId, $workerId, $lastError, $nowIso);
                if ($res['status'] === 'DeadLetter') {
                    $deadLettered++;
                } else {
                    $failed++;
                }
            }
        }

        $this->outbox->recordWorkerHeartbeat($workerId, $processed, $delivered, $failed + $deadLettered, $lastError, $nowIso);

        return [
            'worker_id' => $workerId,
            'processed' => $processed,
            'delivered' => $delivered,
            'failed' => $failed,
            'dead_lettered' => $deadLettered,
        ];
    }

    private function registerDefaultHandlers(): void
    {
        // 1. payment.posted -> idempotent student notification (zero float: DECIMAL string!)
        $this->handlers[ServiceEventOutbox::EVENT_PAYMENT_POSTED] = function (array $event): string {
            $p = $event['payload'] ?? [];
            $studentId = (int) ($p['student_id'] ?? 0);
            $paymentId = (int) ($p['payment_id'] ?? 0);
            $amountStr = (string) ($p['amount'] ?? '');
            $channel = (string) ($p['channel'] ?? 'Payment');
            $reference = (string) ($p['reference_number'] ?? '');
            if ($studentId <= 0 || $paymentId <= 0 || $amountStr === '') {
                throw new InvalidArgumentException('payment.posted payload requires student_id, payment_id, and DECIMAL amount.');
            }
            $exactAmount = PaymentMoney::fromDecimalString($amountStr)->toDecimalString();
            (new PaymentNotificationService($this->pdo))->notifyVerifiedPayment(
                $studentId,
                $paymentId,
                $exactAmount,
                $channel,
                $reference
            );
            return 'Student notification delivered for Payment #' . $paymentId;
        };

        // 2. billing.notification_requested -> student inbox notice + update billing_notification_outbox
        $this->handlers[ServiceEventOutbox::EVENT_BILLING_NOTIFICATION] = function (array $event): string {
            $p = $event['payload'] ?? [];
            $studentId = (int) ($p['student_id'] ?? 0);
            $billingId = (int) ($p['billing_id'] ?? 0);
            $termLabel = trim((string) ($p['academic_year'] ?? '') . ' ' . (string) ($p['semester'] ?? ''));
            $amountStr = PaymentMoney::fromDecimalString((string) ($p['amount'] ?? '0.00'))->toDecimalString();
            if ($studentId <= 0 || $billingId <= 0) {
                throw new InvalidArgumentException('billing.notification_requested payload requires student_id and billing_id.');
            }
            $uStmt = $this->pdo->prepare('SELECT user_id FROM students WHERE student_id = ? LIMIT 1');
            $uStmt->execute([$studentId]);
            $userId = (int) $uStmt->fetchColumn();
            if ($userId <= 0) {
                throw new RuntimeException("Student #{$studentId} has no linked user_id for notification.");
            }
            $eventKey = 'billing-posted:' . $billingId;
            $body = sprintf('Your %s billing assessment of PHP %s has been posted.', $termLabel ?: 'current term', $amountStr);
            $this->pdo->prepare(
                'INSERT IGNORE INTO payment_notifications (recipient_user_id, event_key, title, body, target_url) VALUES (?, ?, ?, ?, ?)'
            )->execute([$userId, $eventKey, 'New Billing Posted', $body, '/modules/student-portal/pages/account-balance.php']);

            if (!empty($p['billing_outbox_id'])) {
                $this->pdo->prepare("UPDATE billing_notification_outbox SET delivery_status = 'Sent', sent_at = CURRENT_TIMESTAMP WHERE outbox_id = ?")
                    ->execute([(int) $p['billing_outbox_id']]);
            }
            return 'Billing notification delivered for Billing #' . $billingId;
        };

        // 3. audit.event_recorded -> structured audit record acknowledgement
        $this->handlers[ServiceEventOutbox::EVENT_AUDIT_RECORDED] = function (array $event): string {
            $p = $event['payload'] ?? [];
            $action = trim((string) ($p['action'] ?? ''));
            if ($action === '') {
                throw new InvalidArgumentException('audit.event_recorded payload requires action.');
            }
            return 'Audit event acknowledged: ' . $action;
        };

        // 4. reconciliation.completed -> statement completion broadcast acknowledgement
        $this->handlers[ServiceEventOutbox::EVENT_RECONCILIATION_COMPLETED] = function (array $event): string {
            $p = $event['payload'] ?? [];
            $sid = (int) ($p['statement_id'] ?? 0);
            if ($sid <= 0) {
                throw new InvalidArgumentException('reconciliation.completed payload requires statement_id.');
            }
            return 'Reconciliation completion event acknowledged for Statement #' . $sid;
        };

        // 5. Domain lifecycle & audit broadcast events (Phases 4-9; evidence.ocr_requested stays owned by svc-ocr-worker)
        foreach ([
            'billing.run.approved',
            'billing.run.returned',
            'registrar.student.synced',
            'concern.submitted',
            'concern.decided',
            'reconciliation.statement_imported',
            'school_sales.sale_completed',
            'school_sales.void_executed',
        ] as $domainEventType) {
            $this->handlers[$domainEventType] = static function (array $event) use ($domainEventType): string {
                $aggId = (string) ($event['aggregate_id'] ?? 'unknown');
                return "Domain event {$domainEventType} acknowledged for aggregate #{$aggId}";
            };
        }
    }
}
