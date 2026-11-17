<?php
declare(strict_types=1);

/*
 * S0-2a: the Ledger posting contract (in-process).
 *
 * WHY THIS EXISTS
 *   Today four contexts write the `payments` table directly (BOUNDARY_VIOLATIONS.md V-01), each with its own
 *   status and idempotency rules. The approved rule is that only the Ledger writes `payments` and
 *   `payment_allocations` (DATA_OWNERSHIP_MATRIX.md R1). So callers stop writing SQL and hand the Ledger an
 *   explicit command instead. Later, when the Ledger is extracted, the same interface gets an HTTP client
 *   (POST /internal/v1/ledger/payments) and the callers do not change.
 *
 * RULES EVERY IMPLEMENTATION KEEPS
 *   1. It runs inside the CALLER's open transaction. It never begins, commits or rolls back, so the
 *      transaction and the D-1b lock order stay exactly as they are today. No open transaction = refused.
 *   2. Money is a DECIMAL string or integer centavos. Never float.
 *   3. A posted payment is never changed again (append-only financial history, ADR-001 rule 4).
 *   4. Allocation goes through PaymentAllocationService only. The Ledger does not copy its logic.
 *
 * S0-2a moves only ONE caller: the PayMongo webhook. Cashier (S0-2b), payment concerns (S0-2c),
 * create-qr-payment (S0-2d) and the frozen Student Portal (S0-2e) still write directly for now.
 */

interface PaymentLedgerPosting
{
    /**
     * Posts a payment once per idempotency key.
     *  - First call: the payment is posted (and allocated when allowed) and the result is returned.
     *  - Replay (same key, same body): the FIRST result is returned with replayed = true. Nothing is written.
     *  - Same key, different body: LedgerPostingException IDEMPOTENCY_CONFLICT (HTTP 409 at an API boundary).
     *
     * @throws LedgerPostingException
     */
    public function postPayment(PostPaymentCommand $command): LedgerPostingResult;

    /**
     * Moves a payment attempt that is still Pending to Failed or Expired, or notes a failed test attempt.
     * Only Pending rows are touched, so a late or out-of-order provider event can never undo a posted payment.
     *
     * @return int the number of payment rows changed (0 = nothing was still Pending, which is not an error)
     * @throws LedgerPostingException
     */
    public function changePendingStatus(PendingStatusChangeCommand $command): int;
}

/** A refused Ledger command. $errorCode is stable (callers and tests match on it); the message is safe to log. */
final class LedgerPostingException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422
    ) {
        parent::__construct($message);
    }
}

/** Money helpers: DECIMAL string <-> integer centavos. No float anywhere. */
final class LedgerMoney
{
    /** Largest value a DECIMAL(10,2) column holds. */
    public const MAX_CENTAVOS = 9999999999;

    /**
     * "1500", "1500.5" and "1500.50" are accepted. Zero, negatives, more than 2 decimals, spaces, signs,
     * exponents and non-strings are refused.
     */
    public static function toCentavos(mixed $amount, string $label = 'Amount'): int
    {
        // A float is refused on purpose: 0.1 + 0.2 style rounding must never reach a financial record.
        if (!is_string($amount) || !preg_match('/^(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,2}))?$/', $amount, $m)) {
            throw new LedgerPostingException('INVALID_AMOUNT', $label . ' must be a decimal string with at most two decimal places.');
        }
        $centavos = ((int) $m[1]) * 100 + (int) str_pad($m[2] ?? '', 2, '0');
        if ($centavos <= 0 || $centavos > self::MAX_CENTAVOS) {
            throw new LedgerPostingException('INVALID_AMOUNT', $label . ' must be greater than zero.');
        }
        return $centavos;
    }

    /** DECIMAL value read from MariaDB (always a string through PDO) -> centavos. Zero is allowed here. */
    public static function storedToCentavos(mixed $stored): int
    {
        $value = is_string($stored) ? trim($stored) : '';
        if (!preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?$/', $value, $m)) {
            throw new LedgerPostingException('STORED_AMOUNT_INVALID', 'A stored amount is not a valid decimal.', 500);
        }
        return ((int) $m[1]) * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    public static function fromCentavos(int $centavos): string
    {
        return sprintf('%d.%02d', intdiv($centavos, 100), $centavos % 100);
    }
}

/**
 * What a caller asks the Ledger to post. Built explicitly by the caller: never from $_POST or a raw page array.
 * The constructor refuses a bad command before any database work.
 */
final class PostPaymentCommand
{
    public const SOURCE_GATEWAY = 'GATEWAY';   // PayMongo webhook (S0-2a)
    public const SOURCE_CASHIER = 'CASHIER';   // S0-2b: not accepted yet
    public const SOURCE_CONCERN = 'CONCERN';   // S0-2c: not accepted yet

    /** The amount as a normalized DECIMAL string, e.g. "1500.50". */
    public readonly string $amount;
    public readonly int $amountCentavos;

    /**
     * @param string      $idempotencyKey         GATEWAY: the payment attempt's reference number
     *                                            (payments.reference_number, UNIQUE). See the S0-2a report.
     * @param string      $amount                 Amount applied to the student balance, DECIMAL string
     * @param int|null    $providerTotalCentavos  GATEWAY: what PayMongo charged, in centavos (required)
     * @param int|null    $actorUserId            Staff user id; null means the system (webhook)
     */
    public readonly string $idempotencyKey;

    public function __construct(
        public readonly string $source,
        ?string $idempotencyKey,
        public readonly int $studentId,
        public readonly int $billingId,
        string $amount,
        public readonly ?int $providerTotalCentavos = null,
        public readonly ?int $actorUserId = null
    ) {
        if (!in_array($source, [self::SOURCE_GATEWAY, self::SOURCE_CASHIER, self::SOURCE_CONCERN], true)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'Unknown posting source.');
        }
        // Follow-up A: a NULL, empty or whitespace-only key is refused here, before any database work. MariaDB lets
        // a UNIQUE column hold many NULLs, so a payment without a reference would have no idempotency at all.
        // The key also needs the character set and length of payments.reference_number (VARCHAR 100).
        if ($idempotencyKey === null || trim($idempotencyKey) === '' || !preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $idempotencyKey)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'The idempotency key is missing or malformed.');
        }
        $this->idempotencyKey = $idempotencyKey;
        if ($studentId <= 0 || $billingId <= 0) {
            throw new LedgerPostingException('INVALID_COMMAND', 'Student and billing are required.');
        }
        $this->amountCentavos = LedgerMoney::toCentavos($amount);
        $this->amount = LedgerMoney::fromCentavos($this->amountCentavos);
        if ($source === self::SOURCE_GATEWAY
            && ($providerTotalCentavos === null || $providerTotalCentavos <= 0 || $providerTotalCentavos > LedgerMoney::MAX_CENTAVOS)) {
            throw new LedgerPostingException('INVALID_AMOUNT', 'The provider total is required for a gateway posting.');
        }
    }
}

/** What postPayment returns. On a replay it is rebuilt from the posted rows, so it equals the first result. */
final class LedgerPostingResult
{
    /** @param list<array{billing_item_id:int,amount:string}> $allocations */
    public function __construct(
        public readonly int $paymentId,
        public readonly string $referenceNumber,
        public readonly string $status,
        public readonly string $amount,
        public readonly bool $allocationApplied,
        public readonly array $allocations,
        public readonly bool $replayed
    ) {
    }

    /** The comparable body of the result (everything except the replay flag). */
    public function toArray(): array
    {
        return [
            'payment_id' => $this->paymentId,
            'reference_number' => $this->referenceNumber,
            'status' => $this->status,
            'amount' => $this->amount,
            'allocation_applied' => $this->allocationApplied,
            'allocations' => $this->allocations,
        ];
    }
}

/** A Pending-only status change. Each change names how its payment row is found. */
final class PendingStatusChangeCommand
{
    /** payment.failed (final): Pending -> Failed, found by the PayMongo payment intent id. */
    public const MARK_FAILED = 'MARK_FAILED';
    /** qrph.expired / qr.expired: Pending -> Expired (+ remark), found by intent or QR method id, same environment. */
    public const MARK_EXPIRED = 'MARK_EXPIRED';
    /** payment.failed in test mode for a wallet QR: remark only, the attempt stays Pending for a retry. */
    public const NOTE_TEST_ATTEMPT_FAILED = 'NOTE_TEST_ATTEMPT_FAILED';
    /**
     * Test hosted Checkout: store the newest PayMongo payment intent on the open attempt (Pending or Expired),
     * found by payment id. Called inside the posting transaction, at the same point as before S0-2a.
     */
    public const ATTACH_PROVIDER_INTENT = 'ATTACH_PROVIDER_INTENT';

    public function __construct(
        public readonly string $change,
        public readonly ?int $paymentId = null,
        public readonly ?string $providerReference = null,
        public readonly ?string $environment = null
    ) {
        $known = [self::MARK_FAILED, self::MARK_EXPIRED, self::NOTE_TEST_ATTEMPT_FAILED, self::ATTACH_PROVIDER_INTENT];
        if (!in_array($change, $known, true)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'Unknown pending status change.');
        }
        $needsReference = $change !== self::NOTE_TEST_ATTEMPT_FAILED;
        // Follow-up A: NULL, empty and whitespace-only references are refused before any database work.
        if ($needsReference && ($providerReference === null || trim($providerReference) === '')) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A provider reference is required.');
        }
        $needsPaymentId = in_array($change, [self::NOTE_TEST_ATTEMPT_FAILED, self::ATTACH_PROVIDER_INTENT], true);
        if ($needsPaymentId && ($paymentId === null || $paymentId <= 0)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A payment id is required.');
        }
        if ($change === self::MARK_EXPIRED && !in_array($environment, ['test', 'live'], true)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'The event environment is required.');
        }
    }
}
