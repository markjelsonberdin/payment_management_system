<?php
declare(strict_types=1);

/**
 * Phase 4A (S0-5 / Closes V-08, V-12): Durable Per-Service Transactional Outbox.
 *
 * Guarantees at-least-once asynchronous delivery across microservice boundaries:
 * - Events are published atomically inside the owning service's DB transaction.
 * - Idempotency enforced by UNIQUE(source_service, idempotency_key).
 * - Workers claim pending events safely (FOR UPDATE SKIP LOCKED on MariaDB 10.6+/11.8.8,
 *   with safe FOR UPDATE fallback on 10.4).
 * - Failures schedule exponential retry backoff (30s * 2^(attempt-1)) and transition to
 *   DeadLetter once max_attempts is reached.
 * - Every delivery attempt is appended to immutable `service_event_delivery_log`.
 */
final class ServiceEventOutbox
{
    public const SERVICE_PAYMENT_LEDGER = 'payment_ledger';
    public const SERVICE_BILLING = 'billing';
    public const SERVICE_EVIDENCE_OCR = 'evidence_ocr';
    public const SERVICE_BANK_RECONCILIATION = 'bank_reconciliation';
    public const SERVICE_SCHOOL_SALES = 'school_sales';
    public const SERVICE_FEE_CATALOGUE = 'fee_catalogue';

    /** @var list<string> */
    public const VALID_SERVICES = [
        self::SERVICE_PAYMENT_LEDGER,
        self::SERVICE_BILLING,
        self::SERVICE_EVIDENCE_OCR,
        self::SERVICE_BANK_RECONCILIATION,
        self::SERVICE_SCHOOL_SALES,
        self::SERVICE_FEE_CATALOGUE,
    ];

    public const EVENT_PAYMENT_POSTED = 'payment.posted';
    public const EVENT_BILLING_NOTIFICATION = 'billing.notification_requested';
    public const EVENT_EVIDENCE_OCR_REQUESTED = 'evidence.ocr_requested';
    public const EVENT_AUDIT_RECORDED = 'audit.event_recorded';
    public const EVENT_RECONCILIATION_COMPLETED = 'reconciliation.completed';

    public function __construct(private readonly PDO $pdo) {}

    /**
     * Publishes an event idempotently. Safe to call inside an active caller transaction.
     *
     * @param array<string,mixed> $payload
     * @return array{event_id:int,event_uuid:string,duplicate:bool,status:string}
     */
    public function publish(
        string $sourceService,
        string $eventType,
        string $idempotencyKey,
        string $aggregateType,
        string $aggregateId,
        array $payload,
        ?string $correlationId = null,
        int $maxAttempts = 5
    ): array {
        if (!in_array($sourceService, self::VALID_SERVICES, true)) {
            throw new InvalidArgumentException("Invalid outbox source_service '{$sourceService}'.");
        }
        $eventType = trim($eventType);
        $idempotencyKey = trim($idempotencyKey);
        if ($eventType === '' || $idempotencyKey === '') {
            throw new InvalidArgumentException('event_type and idempotency_key are required.');
        }

        $uuid = self::uuidV4();
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $maxAttempts = max(1, min(20, $maxAttempts));

        $stmt = $this->pdo->prepare(
            "INSERT IGNORE INTO service_event_outbox (
                event_uuid, source_service, event_type, idempotency_key, correlation_id,
                aggregate_type, aggregate_id, payload_json, status, max_attempts
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Pending', ?)"
        );
        $stmt->execute([
            $uuid,
            $sourceService,
            $eventType,
            $idempotencyKey,
            $correlationId,
            $aggregateType,
            $aggregateId,
            $json,
            $maxAttempts,
        ]);

        if ($stmt->rowCount() === 1) {
            return [
                'event_id' => (int) $this->pdo->lastInsertId(),
                'event_uuid' => $uuid,
                'duplicate' => false,
                'status' => 'Pending',
            ];
        }

        $existing = $this->pdo->prepare(
            'SELECT event_id, event_uuid, status FROM service_event_outbox WHERE source_service = ? AND idempotency_key = ? LIMIT 1'
        );
        $existing->execute([$sourceService, $idempotencyKey]);
        $row = $existing->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Outbox publish failed to resolve idempotent event row.');
        }

        return [
            'event_id' => (int) $row['event_id'],
            'event_uuid' => (string) $row['event_uuid'],
            'duplicate' => true,
            'status' => (string) $row['status'],
        ];
    }

    /**
     * Atomically claims a batch of due Pending/Failed events (and reclaims stale Claimed leases > 5 min)
     * for processing by a CLI worker.
     *
     * @param string|list<string>|null $eventType Optional single event_type or allow-list of event_types
     * @return list<array<string,mixed>>
     */
    public function claimBatch(
        string $workerId,
        int $limit = 25,
        ?string $sourceService = null,
        string|array|null $eventType = null,
        ?string $nowIso = null
    ): array {
        $workerId = mb_substr(trim($workerId) !== '' ? trim($workerId) : 'worker-default', 0, 100);
        $limit = max(1, min(200, $limit));
        $nowStr = $this->normalizeNow($nowIso);
        $lockClause = $this->supportsSkipLocked() ? 'FOR UPDATE SKIP LOCKED' : 'FOR UPDATE';

        $where = [
            "((status IN ('Pending','Failed') AND next_attempt_at <= ?) OR (status = 'Claimed' AND claimed_at <= DATE_SUB(?, INTERVAL 5 MINUTE)))",
        ];
        $params = [$nowStr, $nowStr];
        if ($sourceService !== null && $sourceService !== '') {
            $where[] = 'source_service = ?';
            $params[] = $sourceService;
        }
        if (is_array($eventType)) {
            $filtered = array_values(array_filter(array_map('strval', $eventType), static fn(string $t): bool => $t !== ''));
            if ($filtered === []) {
                return [];
            }
            $where[] = 'event_type IN (' . implode(',', array_fill(0, count($filtered), '?')) . ')';
            array_push($params, ...$filtered);
        } elseif ($eventType !== null && $eventType !== '') {
            $where[] = 'event_type = ?';
            $params[] = $eventType;
        }
        $whereSql = implode(' AND ', $where);

        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $sql = "SELECT * FROM service_event_outbox WHERE {$whereSql} ORDER BY next_attempt_at ASC, event_id ASC LIMIT {$limit} {$lockClause}";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if ($rows !== []) {
                $claimStmt = $this->pdo->prepare(
                    "UPDATE service_event_outbox
                     SET status = 'Claimed',
                         attempt_count = attempt_count + 1,
                         claimed_by = ?,
                         claimed_at = ?
                     WHERE event_id = ?"
                );
                foreach ($rows as &$r) {
                    $claimStmt->execute([$workerId, $nowStr, (int) $r['event_id']]);
                    $r['status'] = 'Claimed';
                    $r['attempt_count'] = (int) $r['attempt_count'] + 1;
                    $r['claimed_by'] = $workerId;
                    $r['claimed_at'] = $nowStr;
                    $decoded = json_decode((string) $r['payload_json'], true);
                    $r['payload'] = is_array($decoded) ? $decoded : [];
                }
                unset($r);
            }

            if ($ownsTx) {
                $this->pdo->commit();
            }
            return $rows;
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function updatePayload(int $eventId, array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->pdo->prepare('UPDATE service_event_outbox SET payload_json = ? WHERE event_id = ?')
            ->execute([$json, $eventId]);
    }

    public function markDelivered(int $eventId, string $workerId, string $detail = 'Delivered', ?string $nowIso = null): void
    {
        $nowStr = $this->normalizeNow($nowIso);
        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $q = $this->pdo->prepare('SELECT attempt_count FROM service_event_outbox WHERE event_id = ? FOR UPDATE');
            $q->execute([$eventId]);
            $attempts = (int) $q->fetchColumn();

            $this->pdo->prepare(
                "UPDATE service_event_outbox
                 SET status = 'Delivered', delivered_at = ?, last_error = NULL
                 WHERE event_id = ?"
            )->execute([$nowStr, $eventId]);

            $this->pdo->prepare(
                "INSERT INTO service_event_delivery_log (event_id, attempt_number, worker_id, outcome, detail)
                 VALUES (?, ?, ?, 'Delivered', ?)"
            )->execute([$eventId, max(1, $attempts), mb_substr($workerId, 0, 100), mb_substr($detail, 0, 500)]);

            if ($ownsTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Marks an event attempt failed, scheduling exponential backoff or DeadLetter if max_attempts reached.
     *
     * @return array{event_id:int,status:string,attempt_count:int,next_attempt_at:?string}
     */
    public function markFailed(int $eventId, string $workerId, string $errorMessage, ?string $nowIso = null): array
    {
        $nowDt = $this->parseNow($nowIso);
        $err = mb_substr(trim($errorMessage) !== '' ? trim($errorMessage) : 'Delivery failed', 0, 500);

        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $q = $this->pdo->prepare('SELECT attempt_count, max_attempts FROM service_event_outbox WHERE event_id = ? FOR UPDATE');
            $q->execute([$eventId]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new RuntimeException("Outbox event #{$eventId} not found.");
            }
            $attempts = max(1, (int) $row['attempt_count']);
            $maxAttempts = max(1, (int) $row['max_attempts']);

            if ($attempts >= $maxAttempts) {
                $newStatus = 'DeadLetter';
                $nextAttempt = null;
                $outcome = 'DeadLettered';
                $this->pdo->prepare(
                    "UPDATE service_event_outbox
                     SET status = 'DeadLetter', last_error = ?, claimed_by = NULL
                     WHERE event_id = ?"
                )->execute([$err, $eventId]);
            } else {
                $newStatus = 'Failed';
                $backoffSeconds = min(3600, 30 * (2 ** ($attempts - 1)));
                $nextAttempt = $nowDt->modify('+' . $backoffSeconds . ' seconds')->format('Y-m-d H:i:s');
                $outcome = 'RetryScheduled';
                $this->pdo->prepare(
                    "UPDATE service_event_outbox
                     SET status = 'Failed', next_attempt_at = ?, last_error = ?, claimed_by = NULL
                     WHERE event_id = ?"
                )->execute([$nextAttempt, $err, $eventId]);
            }

            $this->pdo->prepare(
                "INSERT INTO service_event_delivery_log (event_id, attempt_number, worker_id, outcome, detail)
                 VALUES (?, ?, ?, ?, ?)"
            )->execute([$eventId, $attempts, mb_substr($workerId, 0, 100), $outcome, $err]);

            if ($ownsTx) {
                $this->pdo->commit();
            }

            return [
                'event_id' => $eventId,
                'status' => $newStatus,
                'attempt_count' => $attempts,
                'next_attempt_at' => $nextAttempt,
            ];
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Requeues a DeadLetter event for another delivery cycle.
     */
    public function requeueDeadLetter(int $eventId, string $workerId, string $reason, ?string $nowIso = null): bool
    {
        $nowStr = $this->normalizeNow($nowIso);
        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $upd = $this->pdo->prepare(
                "UPDATE service_event_outbox
                 SET status = 'Pending', attempt_count = 0, next_attempt_at = ?, claimed_by = NULL, claimed_at = NULL, last_error = NULL
                 WHERE event_id = ? AND status = 'DeadLetter'"
            );
            $upd->execute([$nowStr, $eventId]);
            if ($upd->rowCount() !== 1) {
                if ($ownsTx) {
                    $this->pdo->rollBack();
                }
                return false;
            }
            $this->pdo->prepare(
                "INSERT INTO service_event_delivery_log (event_id, attempt_number, worker_id, outcome, detail)
                 VALUES (?, 0, ?, 'Requeued', ?)"
            )->execute([$eventId, mb_substr($workerId, 0, 100), mb_substr(trim($reason) ?: 'Requeued dead-letter event', 0, 500)]);

            if ($ownsTx) {
                $this->pdo->commit();
            }
            return true;
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function recordWorkerHeartbeat(
        string $workerName,
        int $processed,
        int $delivered,
        int $failed,
        ?string $lastError = null,
        ?string $nowIso = null
    ): void {
        $nowStr = $this->normalizeNow($nowIso);
        $sql = "INSERT INTO service_worker_heartbeats (
                    worker_name, last_heartbeat_at, last_batch_processed, last_batch_delivered, last_batch_failed, last_error
                ) VALUES (?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    last_heartbeat_at = VALUES(last_heartbeat_at),
                    last_batch_processed = VALUES(last_batch_processed),
                    last_batch_delivered = VALUES(last_batch_delivered),
                    last_batch_failed = VALUES(last_batch_failed),
                    last_error = VALUES(last_error)";
        $this->pdo->prepare($sql)->execute([
            mb_substr($workerName, 0, 80),
            $nowStr,
            max(0, $processed),
            max(0, $delivered),
            max(0, $failed),
            $lastError !== null ? mb_substr($lastError, 0, 500) : null,
        ]);
    }

    /**
     * Returns operational outbox health metrics (non-PII, safe for /health.php?mode=ready).
     *
     * @return array{pending:int,claimed:int,failed:int,dead_letter:int,delivered:int,oldest_pending_seconds:int}
     */
    public function metrics(): array
    {
        $row = $this->pdo->query(
            "SELECT
                SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END) AS pending_cnt,
                SUM(CASE WHEN status = 'Claimed' THEN 1 ELSE 0 END) AS claimed_cnt,
                SUM(CASE WHEN status = 'Failed' THEN 1 ELSE 0 END) AS failed_cnt,
                SUM(CASE WHEN status = 'DeadLetter' THEN 1 ELSE 0 END) AS dead_cnt,
                SUM(CASE WHEN status = 'Delivered' THEN 1 ELSE 0 END) AS delivered_cnt,
                COALESCE(MAX(CASE WHEN status IN ('Pending','Failed') THEN TIMESTAMPDIFF(SECOND, created_at, NOW()) ELSE 0 END), 0) AS oldest_sec
             FROM service_event_outbox"
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'pending' => (int) ($row['pending_cnt'] ?? 0),
            'claimed' => (int) ($row['claimed_cnt'] ?? 0),
            'failed' => (int) ($row['failed_cnt'] ?? 0),
            'dead_letter' => (int) ($row['dead_cnt'] ?? 0),
            'delivered' => (int) ($row['delivered_cnt'] ?? 0),
            'oldest_pending_seconds' => max(0, (int) ($row['oldest_sec'] ?? 0)),
        ];
    }

    private function supportsSkipLocked(): bool
    {
        try {
            $ver = (string) $this->pdo->query('SELECT VERSION()')->fetchColumn();
            if (preg_match('/^(\d+)\.(\d+)/', $ver, $m)) {
                $num = ((int) $m[1]) * 100 + (int) $m[2];
                return $num >= 1006;
            }
        } catch (Throwable) {
        }
        return false;
    }

    private function parseNow(?string $nowIso): DateTimeImmutable
    {
        $tz = new DateTimeZone('Asia/Manila');
        if ($nowIso !== null && trim($nowIso) !== '') {
            return new DateTimeImmutable($nowIso, $tz);
        }
        return new DateTimeImmutable('now', $tz);
    }

    private function normalizeNow(?string $nowIso): string
    {
        return $this->parseNow($nowIso)->format('Y-m-d H:i:s');
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
