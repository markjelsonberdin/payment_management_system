<?php
declare(strict_types=1);

/**
 * Phase 3B: Payment Concern Staff Availability & Workload-Based Automatic Assignment Service.
 *
 * Implements docs/sms2-payment-concern-specification.md Sections 4 & 5:
 * - Statuses: Available, Busy, Offline.
 * - Accounting Staff control their own Available / Busy status.
 * - Accounting Admin can override staff availability with a mandatory reason.
 * - Logout or session expiration automatically sets staff to Offline while preserving all existing assignments.
 * - Only Available staff receive new automatic assignments (single available or lowest active workload).
 * - When no staff are Available, new concerns enter the Unassigned Queue; when a staff member becomes
 *   Available, the oldest eligible queued concern is automatically assigned via FIFO.
 */
final class PaymentConcernAvailabilityException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }
}

final class PaymentConcernAvailabilityService
{
    public const STATUS_AVAILABLE = 'Available';
    public const STATUS_BUSY = 'Busy';
    public const STATUS_OFFLINE = 'Offline';

    /** @var list<string> */
    public const ALL_STATUSES = [
        self::STATUS_AVAILABLE,
        self::STATUS_BUSY,
        self::STATUS_OFFLINE,
    ];

    /** @var list<string> */
    public const ACTIVE_CONCERN_STATUSES = [
        'Submitted',
        'Under Review',
        'Waiting for Student',
        'Waiting for Bank Verification',
        'Needs Manual Verification',
    ];

    public function __construct(private readonly PDO $pdo) {}

    /**
     * Self-toggle for Accounting Staff / Officer (Available, Busy, or Offline).
     * Selecting Offline unselects active duty status while preserving all existing assignments.
     * Becoming Available triggers automatic FIFO assignment from the Unassigned Queue.
     *
     * @return array<string,mixed>
     */
    public function setOwnStatus(
        int $staffUserId,
        string $staffName,
        string $roleKey,
        string $status,
        ?string $nowIso = null
    ): array {
        if ($staffUserId <= 0) {
            throw new PaymentConcernAvailabilityException('INVALID_STAFF', 'A valid authenticated staff member is required.', 400);
        }
        $normalizedRole = strtolower(trim($roleKey));
        if (!in_array($normalizedRole, ['accounting_officer'], true)) {
            throw new PaymentConcernAvailabilityException('FORBIDDEN_ROLE', 'Only Accounting Staff/Officers may toggle concern availability.', 403);
        }
        if (!in_array($status, self::ALL_STATUSES, true)) {
            throw new PaymentConcernAvailabilityException('INVALID_SELF_STATUS', 'Availability status must be Available, Busy, or Offline.', 422);
        }

        $now = $this->normalizeNow($nowIso);
        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->upsertAvailability($staffUserId, $staffName, $normalizedRole, $status, $staffUserId, false, null, $now);
            $fifoAssigned = null;
            if ($status === self::STATUS_AVAILABLE) {
                $fifoAssigned = $this->assignNextQueuedFifoInTx($staffUserId, $staffUserId, $now);
            }
            if ($ownsTx) {
                $this->pdo->commit();
            }
            return [
                'staff_user_id' => $staffUserId,
                'availability_status' => $status,
                'is_admin_override' => false,
                'fifo_assigned_concern' => $fifoAssigned,
            ];
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Accounting Admin override of any Accounting Staff member's availability status.
     *
     * @return array<string,mixed>
     */
    public function adminOverrideStatus(
        int $adminUserId,
        string $adminRoleKey,
        int $targetStaffUserId,
        string $targetStaffName,
        string $status,
        string $reason,
        ?string $nowIso = null
    ): array {
        if (strtolower(trim($adminRoleKey)) !== 'accounting_admin') {
            throw new PaymentConcernAvailabilityException('FORBIDDEN_OVERRIDE', 'Only Accounting Admin may override staff availability.', 403);
        }
        if ($adminUserId <= 0 || $targetStaffUserId <= 0) {
            throw new PaymentConcernAvailabilityException('INVALID_ACTOR', 'Valid admin and target staff IDs are required.', 400);
        }
        if (!in_array($status, self::ALL_STATUSES, true)) {
            throw new PaymentConcernAvailabilityException('INVALID_STATUS', 'Availability status must be Available, Busy, or Offline.', 422);
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new PaymentConcernAvailabilityException('OVERRIDE_REASON_REQUIRED', 'A mandatory override reason (1-255 characters) is required.', 422);
        }

        $now = $this->normalizeNow($nowIso);
        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->upsertAvailability($targetStaffUserId, $targetStaffName, 'accounting_officer', $status, $adminUserId, true, $reason, $now);
            $fifoAssigned = null;
            if ($status === self::STATUS_AVAILABLE) {
                $fifoAssigned = $this->assignNextQueuedFifoInTx($targetStaffUserId, $adminUserId, $now);
            }
            if ($ownsTx) {
                $this->pdo->commit();
            }
            return [
                'staff_user_id' => $targetStaffUserId,
                'availability_status' => $status,
                'is_admin_override' => true,
                'override_reason' => $reason,
                'updated_by' => $adminUserId,
                'fifo_assigned_concern' => $fifoAssigned,
            ];
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Automatically sets a staff member to Offline upon logout or session expiration.
     * Existing concern assignments remain untouched and are NEVER auto-transferred.
     *
     * @return array<string,mixed>
     */
    public function markOfflineOnSessionEnd(int $staffUserId, string $reason = 'session_end', ?string $nowIso = null): array
    {
        if ($staffUserId <= 0) {
            return ['updated' => false, 'staff_user_id' => $staffUserId];
        }
        $now = $this->normalizeNow($nowIso);
        $stmt = $this->pdo->prepare(
            "UPDATE payment_concern_staff_availability
             SET availability_status = 'Offline',
                 updated_by = ?,
                 is_admin_override = 0,
                 override_reason = ?,
                 last_status_change_at = ?
             WHERE staff_user_id = ?"
        );
        $stmt->execute([$staffUserId, mb_substr($reason, 0, 255), $now, $staffUserId]);
        return [
            'updated' => $stmt->rowCount() > 0,
            'staff_user_id' => $staffUserId,
            'availability_status' => self::STATUS_OFFLINE,
        ];
    }

    /**
     * Safe hook called from authentication logout / session timeout paths.
     */
    public static function markOfflineIfTableExists(?PDO $paymentPdo, int $staffUserId, string $reason = 'logout'): void
    {
        if (!$paymentPdo || $staffUserId <= 0) {
            return;
        }
        try {
            $check = $paymentPdo->query("SHOW TABLES LIKE 'payment_concern_staff_availability'");
            if (!$check || !$check->fetchColumn()) {
                return;
            }
            (new self($paymentPdo))->markOfflineOnSessionEnd($staffUserId, $reason);
        } catch (Throwable) {
            // Never block core logout/timeout if payment DB is unavailable.
        }
    }

    /**
     * Picks the automatic assignee according to Section 5 rules:
     * - 0 Available -> null (Unassigned Queue)
     * - 1 Available -> AUTO_SINGLE
     * - 2+ Available -> lowest active workload (tie-breaker: oldest status change, lowest user ID) -> AUTO_LOWEST_LOAD
     *
     * @return array{staff_user_id:int,staff_name:string,assignment_type:string,active_workload:int}|null
     */
    public function pickAutomaticAssignee(): ?array
    {
        $sql = "SELECT sa.staff_user_id,
                       sa.staff_name,
                       sa.last_status_change_at,
                       COUNT(pcw.concern_id) AS active_workload
                FROM payment_concern_staff_availability sa
                LEFT JOIN payment_concern_workflows pcw
                       ON pcw.assigned_staff_id = sa.staff_user_id
                      AND pcw.workflow_status IN ('Submitted','Under Review','Waiting for Student','Waiting for Bank Verification','Needs Manual Verification')
                WHERE sa.availability_status = 'Available'
                  AND sa.role_key = 'accounting_officer'
                GROUP BY sa.staff_user_id, sa.staff_name, sa.last_status_change_at
                ORDER BY active_workload ASC, sa.last_status_change_at ASC, sa.staff_user_id ASC";
        $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            return null;
        }
        $selected = $rows[0];
        return [
            'staff_user_id' => (int) $selected['staff_user_id'],
            'staff_name' => (string) $selected['staff_name'],
            'assignment_type' => count($rows) === 1 ? 'AUTO_SINGLE' : 'AUTO_LOWEST_LOAD',
            'active_workload' => (int) $selected['active_workload'],
        ];
    }

    /**
     * Lists all tracked staff with their current availability and active concern workload.
     *
     * @return list<array<string,mixed>>
     */
    public function listStaffAvailability(): array
    {
        $sql = "SELECT sa.staff_user_id,
                       sa.staff_name,
                       sa.role_key,
                       sa.availability_status,
                       sa.updated_by,
                       sa.is_admin_override,
                       sa.override_reason,
                       sa.last_status_change_at,
                       sa.last_session_activity_at,
                       COUNT(pcw.concern_id) AS active_workload
                FROM payment_concern_staff_availability sa
                LEFT JOIN payment_concern_workflows pcw
                       ON pcw.assigned_staff_id = sa.staff_user_id
                      AND pcw.workflow_status IN ('Submitted','Under Review','Waiting for Student','Waiting for Bank Verification','Needs Manual Verification')
                GROUP BY sa.staff_user_id, sa.staff_name, sa.role_key, sa.availability_status, sa.updated_by,
                         sa.is_admin_override, sa.override_reason, sa.last_status_change_at, sa.last_session_activity_at
                ORDER BY FIELD(sa.availability_status, 'Available', 'Busy', 'Offline'), active_workload ASC, sa.staff_user_id ASC";
        $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static function (array $row): array {
            return [
                'staff_user_id' => (int) $row['staff_user_id'],
                'staff_name' => (string) $row['staff_name'],
                'role_key' => (string) $row['role_key'],
                'availability_status' => (string) $row['availability_status'],
                'updated_by' => $row['updated_by'] !== null ? (int) $row['updated_by'] : null,
                'is_admin_override' => (int) $row['is_admin_override'] === 1,
                'override_reason' => $row['override_reason'] !== null ? (string) $row['override_reason'] : null,
                'last_status_change_at' => (string) $row['last_status_change_at'],
                'active_workload' => (int) $row['active_workload'],
            ];
        }, $rows);
    }

    /**
     * Returns oldest queued unassigned concern assigned to staff member inside an active transaction.
     *
     * @return array<string,mixed>|null
     */
    private function assignNextQueuedFifoInTx(int $staffUserId, int $actorUserId, string $now): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT concern_id, workflow_status, queued_at
             FROM payment_concern_workflows
             WHERE assigned_staff_id IS NULL
               AND workflow_status = 'Submitted'
             ORDER BY queued_at ASC, concern_id ASC
             LIMIT 1
             FOR UPDATE"
        );
        $stmt->execute();
        $queued = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$queued) {
            return null;
        }
        $concernId = (int) $queued['concern_id'];

        $this->pdo->prepare(
            "UPDATE payment_concern_workflows
             SET assigned_staff_id = ?,
                 workflow_status = 'Under Review',
                 queued_at = NULL
             WHERE concern_id = ?"
        )->execute([$staffUserId, $concernId]);

        $this->pdo->prepare(
            "INSERT INTO payment_concern_assignments (
                concern_id, previous_handler_id, new_handler_id, assignment_type, assigned_by, reason
             ) VALUES (?, NULL, ?, 'FIFO_WAKEUP', ?, 'Automatic FIFO assignment from Unassigned Queue when staff became Available')"
        )->execute([$concernId, $staffUserId, $actorUserId]);

        $this->pdo->prepare(
            "INSERT INTO payment_concern_timeline_events (
                concern_id, event_type, actor_user_id, actor_role, previous_status, new_status, summary, metadata_json
             ) VALUES (?, 'ASSIGNMENT_FIFO_WAKEUP', ?, 'system', 'Submitted', 'Under Review', ?, ?)"
        )->execute([
            $concernId,
            $actorUserId,
            'Automatically assigned from Unassigned Queue (FIFO) to Staff #' . $staffUserId . '.',
            json_encode([
                'new_handler_id' => $staffUserId,
                'queued_at' => $queued['queued_at'],
                'assigned_at' => $now,
            ], JSON_UNESCAPED_SLASHES),
        ]);

        return [
            'concern_id' => $concernId,
            'assigned_staff_id' => $staffUserId,
            'workflow_status' => 'Under Review',
            'assignment_type' => 'FIFO_WAKEUP',
        ];
    }

    private function upsertAvailability(
        int $staffUserId,
        string $staffName,
        string $roleKey,
        string $status,
        int $updatedBy,
        bool $isAdminOverride,
        ?string $overrideReason,
        string $now
    ): void {
        $name = mb_substr(trim($staffName) !== '' ? trim($staffName) : ('Staff #' . $staffUserId), 0, 150);
        $sql = "INSERT INTO payment_concern_staff_availability (
                    staff_user_id, staff_name, role_key, availability_status, updated_by,
                    is_admin_override, override_reason, last_status_change_at, last_session_activity_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    staff_name = VALUES(staff_name),
                    role_key = VALUES(role_key),
                    availability_status = VALUES(availability_status),
                    updated_by = VALUES(updated_by),
                    is_admin_override = VALUES(is_admin_override),
                    override_reason = VALUES(override_reason),
                    last_status_change_at = VALUES(last_status_change_at),
                    last_session_activity_at = VALUES(last_session_activity_at)";
        $this->pdo->prepare($sql)->execute([
            $staffUserId,
            $name,
            $roleKey,
            $status,
            $updatedBy,
            $isAdminOverride ? 1 : 0,
            $overrideReason,
            $now,
            $now,
        ]);
    }

    private function normalizeNow(?string $nowIso): string
    {
        $tz = new DateTimeZone('Asia/Manila');
        if ($nowIso !== null && trim($nowIso) !== '') {
            return (new DateTimeImmutable($nowIso, $tz))->format('Y-m-d H:i:s');
        }
        return (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');
    }
}
