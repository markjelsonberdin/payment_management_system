<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentMoney.php';

final class StudentCreditException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}

/**
 * G-3 Append-Only Student Credit Ledger Service (Payment & Ledger owned).
 *
 * Rules (docs/sms2-billing-process.md §18–§19 & OR-03 Technical Specification §3):
 * - Student Credit is strictly separate from outstanding billing balances.
 * - Student Credit NEVER automatically expires or forfeits.
 * - Credit is NEVER automatically applied to unrelated or later bills.
 * - Credit applications and refunds always require independent approval (approved_by <> actor_user_id).
 * - All arithmetic uses exact integer centavos via PaymentMoney (zero PHP floats).
 */
final class StudentCreditLedgerService
{
    private const MAX_CENTAVOS = 999999999999; // DECIMAL(12,2)

    public function __construct(private readonly PDO $pdo) {}

    /**
     * Record an immutable CREDIT_DEPOSIT (e.g., verified overpayment or OR-03 excess-payment transfer).
     * Participates in caller's transaction when one is already active; otherwise manages its own transaction.
     */
    public function recordDeposit(
        int $studentId,
        int $amountCentavos,
        string $sourceType,
        string $referenceNumber,
        string $reason,
        int $actorId,
        string $idempotencyKey,
        array $links = [],
        ?string $correlationId = null
    ): array {
        if ($studentId <= 0 || $actorId <= 0) {
            throw new StudentCreditException('CREDIT_ACTOR_INVALID', 'A valid student and actor are required.');
        }
        if ($amountCentavos <= 0 || $amountCentavos > self::MAX_CENTAVOS) {
            throw new StudentCreditException('CREDIT_AMOUNT_INVALID', 'Credit deposit amount must be positive.');
        }
        if (!in_array($sourceType, ['OVERPAYMENT', 'OR03_ADJUSTMENT', 'MANUAL_AUTHORIZED'], true)) {
            throw new StudentCreditException('CREDIT_SOURCE_INVALID', 'Invalid credit deposit source type.');
        }
        $referenceNumber = trim($referenceNumber);
        $reason = trim($reason);
        $idempotencyKey = trim($idempotencyKey);
        if ($referenceNumber === '' || mb_strlen($referenceNumber) > 120) {
            throw new StudentCreditException('CREDIT_REFERENCE_REQUIRED', 'A valid reference number is required.');
        }
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new StudentCreditException('CREDIT_REASON_REQUIRED', 'A valid credit reason is required.');
        }
        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 128) {
            throw new StudentCreditException('CREDIT_IDEMPOTENCY_REQUIRED', 'A valid idempotency key is required.');
        }

        $manageTx = !$this->pdo->inTransaction();
        if ($manageTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $existing = $this->findByIdempotencyKey($idempotencyKey);
            if ($existing !== null) {
                if ($manageTx) $this->pdo->commit();
                $existing['replayed'] = true;
                return $existing;
            }

            $this->assertStudentExistsLocked($studentId);
            $money = PaymentMoney::fromCentavos($amountCentavos, self::MAX_CENTAVOS);
            $cid = $correlationId !== null && $correlationId !== '' ? $correlationId : self::uuidV4();

            $insert = $this->pdo->prepare(
                "INSERT INTO student_credit_ledger (
                    idempotency_key, student_id, entry_type, source_type, amount,
                    source_billing_id, source_billing_item_id, source_payment_id, source_adjustment_id,
                    applied_billing_id, applied_billing_item_id,
                    reference_number, reason, actor_user_id, approved_by, correlation_id
                ) VALUES (?, ?, 'CREDIT_DEPOSIT', ?, ?, ?, ?, ?, ?, NULL, NULL, ?, ?, ?, ?, ?)"
            );
            $insert->execute([
                $idempotencyKey,
                $studentId,
                $sourceType,
                $money->toDecimalString(),
                $links['source_billing_id'] ?? null,
                $links['source_billing_item_id'] ?? null,
                $links['source_payment_id'] ?? null,
                $links['source_adjustment_id'] ?? null,
                $referenceNumber,
                $reason,
                $actorId,
                $links['approved_by'] ?? null,
                $cid,
            ]);
            $entryId = (int)$this->pdo->lastInsertId();
            $entry = $this->findById($entryId);
            if ($manageTx) $this->pdo->commit();
            $entry['replayed'] = false;
            return $entry;
        } catch (Throwable $e) {
            if ($manageTx && $this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof StudentCreditException) throw $e;
            if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                $existing = $this->findByIdempotencyKey($idempotencyKey);
                if ($existing !== null) {
                    $existing['replayed'] = true;
                    return $existing;
                }
            }
            throw new StudentCreditException('CREDIT_DEPOSIT_FAILED', 'Student credit deposit could not be recorded.', 500, $e);
        }
    }

    /**
     * Record an explicitly authorized CREDIT_APPLICATION (never automatic; requires distinct approver).
     */
    public function recordAuthorizedApplication(
        int $studentId,
        int $amountCentavos,
        int $appliedBillingId,
        ?int $appliedBillingItemId,
        string $referenceNumber,
        string $reason,
        int $actorId,
        int $approvedBy,
        string $idempotencyKey,
        ?string $correlationId = null
    ): array {
        return $this->recordOutflow(
            'CREDIT_APPLICATION',
            'MANUAL_AUTHORIZED',
            $studentId,
            $amountCentavos,
            $referenceNumber,
            $reason,
            $actorId,
            $approvedBy,
            $idempotencyKey,
            ['applied_billing_id' => $appliedBillingId, 'applied_billing_item_id' => $appliedBillingItemId],
            $correlationId
        );
    }

    /**
     * Record an executed CREDIT_REFUND under the separate authorized refund workflow.
     */
    public function recordExecutedRefund(
        int $studentId,
        int $amountCentavos,
        string $referenceNumber,
        string $reason,
        int $actorId,
        int $approvedBy,
        string $idempotencyKey,
        ?int $sourcePaymentId = null,
        ?string $correlationId = null
    ): array {
        return $this->recordOutflow(
            'CREDIT_REFUND',
            'REFUND_WORKFLOW',
            $studentId,
            $amountCentavos,
            $referenceNumber,
            $reason,
            $actorId,
            $approvedBy,
            $idempotencyKey,
            ['source_payment_id' => $sourcePaymentId],
            $correlationId
        );
    }

    private function recordOutflow(
        string $entryType,
        string $sourceType,
        int $studentId,
        int $amountCentavos,
        string $referenceNumber,
        string $reason,
        int $actorId,
        int $approvedBy,
        string $idempotencyKey,
        array $links,
        ?string $correlationId
    ): array {
        if ($studentId <= 0 || $actorId <= 0 || $approvedBy <= 0) {
            throw new StudentCreditException('CREDIT_ACTOR_INVALID', 'Valid student, actor, and approver IDs are required.');
        }
        if ($actorId === $approvedBy) {
            throw new StudentCreditException('CREDIT_MAKER_CANNOT_APPROVE', 'Maker-Checker violation: actor cannot approve their own credit application or refund.', 403);
        }
        if ($amountCentavos <= 0 || $amountCentavos > self::MAX_CENTAVOS) {
            throw new StudentCreditException('CREDIT_AMOUNT_INVALID', 'Amount must be positive.');
        }
        $referenceNumber = trim($referenceNumber);
        $reason = trim($reason);
        $idempotencyKey = trim($idempotencyKey);
        if ($referenceNumber === '' || mb_strlen($referenceNumber) > 120) {
            throw new StudentCreditException('CREDIT_REFERENCE_REQUIRED', 'A valid reference number is required.');
        }
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new StudentCreditException('CREDIT_REASON_REQUIRED', 'A mandatory reason is required.');
        }
        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 128) {
            throw new StudentCreditException('CREDIT_IDEMPOTENCY_REQUIRED', 'A valid idempotency key is required.');
        }

        $manageTx = !$this->pdo->inTransaction();
        if ($manageTx) $this->pdo->beginTransaction();
        try {
            $existing = $this->findByIdempotencyKey($idempotencyKey);
            if ($existing !== null) {
                if ($manageTx) $this->pdo->commit();
                $existing['replayed'] = true;
                return $existing;
            }
            $this->assertStudentExistsLocked($studentId);
            $balance = $this->studentCreditBalance($studentId, null, true);
            if ($amountCentavos > $balance['available_credit_centavos']) {
                throw new StudentCreditException('INSUFFICIENT_STUDENT_CREDIT', 'Requested amount exceeds available Student Credit.', 409);
            }
            $money = PaymentMoney::fromCentavos($amountCentavos, self::MAX_CENTAVOS);
            $cid = $correlationId !== null && $correlationId !== '' ? $correlationId : self::uuidV4();
            $insert = $this->pdo->prepare(
                'INSERT INTO student_credit_ledger (
                    idempotency_key, student_id, entry_type, source_type, amount,
                    source_billing_id, source_billing_item_id, source_payment_id, source_adjustment_id,
                    applied_billing_id, applied_billing_item_id,
                    reference_number, reason, actor_user_id, approved_by, correlation_id
                ) VALUES (?, ?, ?, ?, ?, NULL, NULL, ?, NULL, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $idempotencyKey,
                $studentId,
                $entryType,
                $sourceType,
                $money->toDecimalString(),
                $links['source_payment_id'] ?? null,
                $links['applied_billing_id'] ?? null,
                $links['applied_billing_item_id'] ?? null,
                $referenceNumber,
                $reason,
                $actorId,
                $approvedBy,
                $cid,
            ]);
            $entryId = (int)$this->pdo->lastInsertId();
            $entry = $this->findById($entryId);
            if ($manageTx) $this->pdo->commit();
            $entry['replayed'] = false;
            return $entry;
        } catch (Throwable $e) {
            if ($manageTx && $this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof StudentCreditException) throw $e;
            throw new StudentCreditException('CREDIT_OUTFLOW_FAILED', 'Student credit transaction could not be recorded.', 500, $e);
        }
    }

    /**
     * Exact integer-centavo Student Credit balance as of current time or selected Asia/Manila cutoff.
     * Student Credit never automatically expires.
     */
    public function studentCreditBalance(int $studentId, ?string $asOfManila = null, bool $forUpdate = false): array
    {
        $sql = 'SELECT credit_entry_id, idempotency_key, entry_type, source_type, amount, source_billing_id, source_billing_item_id, source_payment_id, source_adjustment_id, applied_billing_id, applied_billing_item_id, reference_number, reason, actor_user_id, approved_by, effective_posted_at, correlation_id
                FROM student_credit_ledger
                WHERE student_id = ?';
        $params = [$studentId];
        $cutoff = self::normalizeCutoff($asOfManila);
        if ($cutoff !== null) {
            $sql .= ' AND effective_posted_at <= ?';
            $params[] = $cutoff;
        }
        $sql .= ' ORDER BY effective_posted_at ASC, credit_entry_id ASC';
        if ($forUpdate && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            $sql .= ' FOR UPDATE';
        }
        $q = $this->pdo->prepare($sql);
        $q->execute($params);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);

        $deposits = 0;
        $applications = 0;
        $refunds = 0;
        foreach ($rows as $row) {
            $c = PaymentMoney::fromDecimalString((string)$row['amount'], self::MAX_CENTAVOS)->toCentavos();
            if ($row['entry_type'] === 'CREDIT_DEPOSIT') $deposits += $c;
            elseif ($row['entry_type'] === 'CREDIT_APPLICATION') $applications += $c;
            elseif ($row['entry_type'] === 'CREDIT_REFUND') $refunds += $c;
        }
        $available = max(0, $deposits - $applications - $refunds);

        return [
            'student_id' => $studentId,
            'deposits_centavos' => $deposits,
            'deposits_total' => PaymentMoney::fromCentavos($deposits, self::MAX_CENTAVOS)->toDecimalString(),
            'applications_centavos' => $applications,
            'applications_total' => PaymentMoney::fromCentavos($applications, self::MAX_CENTAVOS)->toDecimalString(),
            'refunds_centavos' => $refunds,
            'refunds_total' => PaymentMoney::fromCentavos($refunds, self::MAX_CENTAVOS)->toDecimalString(),
            'available_credit_centavos' => $available,
            'available_credit' => PaymentMoney::fromCentavos($available, self::MAX_CENTAVOS)->toDecimalString(),
            'never_auto_expires' => true,
            'as_of_cutoff' => $cutoff,
            'timezone' => 'Asia/Manila',
            'entries' => $rows,
        ];
    }

    /**
     * Section 19: Student Credit aging report & unclaimed credit monitoring (never auto-expires).
     * Uses FIFO consumption of deposits by applications/refunds to determine exact age of remaining credit.
     */
    public function agingAndUnclaimedReport(?string $asOfManila = null, int $unclaimedThresholdDays = 90): array
    {
        $tz = new DateTimeZone('Asia/Manila');
        $cutoff = self::normalizeCutoff($asOfManila);
        $refDt = $cutoff !== null ? new DateTimeImmutable($cutoff, $tz) : new DateTimeImmutable('now', $tz);
        $cutoffSql = $cutoff ?? $refDt->format('Y-m-d H:i:s.u');

        $q = $this->pdo->prepare(
            'SELECT l.credit_entry_id, l.student_id, s.student_number, s.full_name, l.entry_type, l.source_type, l.amount, l.effective_posted_at, l.reference_number
             FROM student_credit_ledger l
             JOIN students s ON s.student_id = l.student_id
             WHERE l.effective_posted_at <= ?
             ORDER BY l.student_id ASC, l.effective_posted_at ASC, l.credit_entry_id ASC'
        );
        $q->execute([$cutoffSql]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);

        $byStudent = [];
        foreach ($rows as $row) {
            $sid = (int)$row['student_id'];
            if (!isset($byStudent[$sid])) {
                $byStudent[$sid] = [
                    'student_id' => $sid,
                    'student_number' => (string)$row['student_number'],
                    'full_name' => (string)$row['full_name'],
                    'deposits' => [],
                    'outflow_centavos' => 0,
                ];
            }
            $c = PaymentMoney::fromDecimalString((string)$row['amount'], self::MAX_CENTAVOS)->toCentavos();
            if ($row['entry_type'] === 'CREDIT_DEPOSIT') {
                $byStudent[$sid]['deposits'][] = ['centavos' => $c, 'posted_at' => (string)$row['effective_posted_at'], 'reference' => (string)$row['reference_number']];
            } else {
                $byStudent[$sid]['outflow_centavos'] += $c;
            }
        }

        $buckets = ['0_30' => 0, '31_60' => 0, '61_90' => 0, '91_180' => 0, 'over_180' => 0];
        $students = [];
        $unclaimed = [];
        $totalCentavos = 0;

        foreach ($byStudent as $s) {
            $outflow = $s['outflow_centavos'];
            $remainingTranches = [];
            foreach ($s['deposits'] as $dep) {
                if ($outflow >= $dep['centavos']) {
                    $outflow -= $dep['centavos'];
                    continue;
                }
                $rem = $dep['centavos'] - $outflow;
                $outflow = 0;
                $depDt = new DateTimeImmutable($dep['posted_at'], $tz);
                $ageDays = max(0, (int)floor(($refDt->getTimestamp() - $depDt->getTimestamp()) / 86400));
                $bucket = $ageDays <= 30 ? '0_30' : ($ageDays <= 60 ? '31_60' : ($ageDays <= 90 ? '61_90' : ($ageDays <= 180 ? '91_180' : 'over_180')));
                $buckets[$bucket] += $rem;
                $remainingTranches[] = ['centavos' => $rem, 'age_days' => $ageDays, 'posted_at' => $dep['posted_at'], 'bucket' => $bucket];
            }
            if ($remainingTranches === []) continue;

            $available = array_sum(array_column($remainingTranches, 'centavos'));
            $oldestDays = max(array_column($remainingTranches, 'age_days'));
            $oldestPostedAt = $remainingTranches[0]['posted_at'];
            $totalCentavos += $available;

            $item = [
                'student_id' => $s['student_id'],
                'student_number' => $s['student_number'],
                'full_name' => $s['full_name'],
                'available_credit_centavos' => $available,
                'available_credit' => PaymentMoney::fromCentavos($available, self::MAX_CENTAVOS)->toDecimalString(),
                'oldest_credit_posted_at' => $oldestPostedAt,
                'oldest_age_days' => $oldestDays,
                'is_unclaimed' => $oldestDays >= $unclaimedThresholdDays,
                'never_auto_expires' => true,
            ];
            $students[] = $item;
            if ($item['is_unclaimed']) $unclaimed[] = $item;
        }

        $formattedBuckets = [];
        foreach ($buckets as $k => $c) {
            $formattedBuckets[$k] = [
                'centavos' => $c,
                'amount' => PaymentMoney::fromCentavos($c, self::MAX_CENTAVOS)->toDecimalString(),
            ];
        }

        return [
            'as_of_cutoff' => $cutoffSql,
            'timezone' => 'Asia/Manila',
            'unclaimed_threshold_days' => $unclaimedThresholdDays,
            'never_auto_expires' => true,
            'total_available_credit_centavos' => $totalCentavos,
            'total_available_credit' => PaymentMoney::fromCentavos($totalCentavos, self::MAX_CENTAVOS)->toDecimalString(),
            'student_count' => count($students),
            'unclaimed_count' => count($unclaimed),
            'aging_buckets' => $formattedBuckets,
            'students' => $students,
            'unclaimed_credits' => $unclaimed,
        ];
    }

    public static function normalizeCutoff(?string $asOfManila): ?string
    {
        if ($asOfManila === null || trim($asOfManila) === '') return null;
        $tz = new DateTimeZone('Asia/Manila');
        try {
            $dt = new DateTimeImmutable(trim($asOfManila), $tz);
        } catch (Throwable) {
            throw new StudentCreditException('AS_OF_DATE_INVALID', 'Invalid As-Of date/time cutoff.', 422);
        }
        return $dt->setTimezone($tz)->format('Y-m-d H:i:s.u');
    }

    private function assertStudentExistsLocked(int $studentId): void
    {
        $sql = 'SELECT student_id FROM students WHERE student_id = ?';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') $sql .= ' FOR UPDATE';
        $q = $this->pdo->prepare($sql);
        $q->execute([$studentId]);
        if (!$q->fetchColumn()) {
            throw new StudentCreditException('STUDENT_NOT_FOUND', 'Student was not found.', 404);
        }
    }

    private function findByIdempotencyKey(string $key): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM student_credit_ledger WHERE idempotency_key = ?');
        $q->execute([$key]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function findById(int $id): array
    {
        $q = $this->pdo->prepare('SELECT * FROM student_credit_ledger WHERE credit_entry_id = ?');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new StudentCreditException('CREDIT_ENTRY_NOT_FOUND', 'Credit entry not found.', 404);
        return $row;
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }
}
