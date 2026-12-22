<?php
declare(strict_types=1);

// S0-2b2a (R-3): the receipt-number format now lives in this contract (PostPaymentCommand::RECEIPT_NUMBER_PATTERN).
// The contract depends on no caller; OfficialReceiptService (Collections & Cashier) refers to it instead.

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
 * S0-2a moved the PayMongo webhook (GATEWAY). S0-2b moves the Cashier walk-in (CASHIER). S0-2c moves the Accounting
 * Officer's payment concern Verify (CONCERN). create-qr-payment (S0-2d) and the frozen Student Portal (S0-2e) still
 * write directly for now.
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

    /**
     * S0-2d: records a new Pending online gateway payment attempt inside the caller's open transaction.
     * Returns the newly created payment_id.
     *
     * @throws LedgerPostingException
     */
    public function createPendingGatewayAttempt(CreatePendingGatewayAttemptCommand $command): int;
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

    /**
     * S0-2b: integer centavos -> display text with thousands separators, e.g. 123456 -> "1,234.56". The same text
     * number_format($amount, 2) gave for the same amount, without float (messages, audit text, notifications).
     */
    public static function formatCentavos(int $centavos): string
    {
        $sign = $centavos < 0 ? '-' : '';
        $abs = $centavos < 0 ? -$centavos : $centavos;
        $whole = (string) intdiv($abs, 100);
        $grouped = '';
        while (strlen($whole) > 3) {
            $grouped = ',' . substr($whole, -3) . $grouped;
            $whole = substr($whole, 0, -3);
        }
        return sprintf('%s%s%s.%02d', $sign, $whole, $grouped, $abs % 100);
    }
}

/**
 * S0-2b: which billing items a posting may pay. This is the start of G-A1.1: the contract now carries the selection
 * instead of a free-form context string.
 * S0-2b2a: SPECIFIC_ITEMS accepts one or more items of one billing (at most MAX_ITEMS), and the Ledger stores the
 * selection with the payment (payment_allocation_selections / payment_selection_items). FEE_GROUP stays refused until
 * S0-2b2b (snapshot order, FS-T14).
 *
 * No allocation logic lives here (S0-2a rule 4): toAllocationContext() only names the legacy context pair that
 * PaymentAllocationService::allocatePayment() already understands, and allocationItemIds() hands it the item list.
 */
final class AllocationSelection
{
    /** Enrollment items only, never tuition (allocation context ENROLLMENT_PRIORITY). */
    public const ENROLLMENT_PRIORITY = 'ENROLLMENT_PRIORITY';
    /** Every outstanding item, tuition included, in priority order (allocation context GENERAL_PRIORITY). */
    public const ALL_OUTSTANDING = 'ALL_OUTSTANDING';
    /** LEGACY: one fee_categories.category_id (CATEGORY_PRIORITY). Replaced by FEE_GROUP in S0-2b2 (SPEC-30 LD-2). */
    public const LEGACY_CATEGORY = 'LEGACY_CATEGORY';
    /** Named billing items of one billing, in the order the payer listed them (S0-2b2a: one or more). */
    public const SPECIFIC_ITEMS = 'SPECIFIC_ITEMS';
    /** A Fee Group from the billing snapshot. Not accepted until S0-2b2b. */
    public const FEE_GROUP = 'FEE_GROUP';
    /** S0-2b2a: the most billing items one SPECIFIC_ITEMS selection may list. */
    public const MAX_ITEMS = 50;

    private const TYPES = [self::ENROLLMENT_PRIORITY, self::ALL_OUTSTANDING, self::LEGACY_CATEGORY, self::SPECIFIC_ITEMS, self::FEE_GROUP];

    /** @var list<int> */
    public readonly array $billingItemIds;

    /**
     * @param int|null  $targetId       LEGACY_CATEGORY: the category id; FEE_GROUP: the Fee Group id; otherwise null
     * @param list<int> $billingItemIds SPECIFIC_ITEMS only
     */
    public function __construct(public readonly string $type, public readonly ?int $targetId = null, array $billingItemIds = [])
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'Unknown allocation selection.');
        }
        $needsTarget = in_array($type, [self::LEGACY_CATEGORY, self::FEE_GROUP], true);
        if ($needsTarget && ($targetId === null || $targetId <= 0)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'The allocation selection needs a valid target.');
        }
        if (!$needsTarget && $targetId !== null) {
            throw new LedgerPostingException('INVALID_COMMAND', 'This allocation selection takes no target.');
        }
        if ($type === self::SPECIFIC_ITEMS) {
            if ($billingItemIds === [] || !array_is_list($billingItemIds)) {
                throw new LedgerPostingException('INVALID_COMMAND', 'Select at least one billing item.');
            }
            foreach ($billingItemIds as $itemId) {
                if (!is_int($itemId) || $itemId <= 0) {
                    throw new LedgerPostingException('INVALID_COMMAND', 'A billing item id is not valid.');
                }
            }
            if (count(array_unique($billingItemIds)) !== count($billingItemIds)) {
                throw new LedgerPostingException('INVALID_COMMAND', 'A billing item is selected twice.');
            }
            if (count($billingItemIds) > self::MAX_ITEMS) {
                throw new LedgerPostingException('INVALID_COMMAND', 'Too many billing items are selected.');
            }
        } elseif ($billingItemIds !== []) {
            throw new LedgerPostingException('INVALID_COMMAND', 'Only a specific-items selection lists billing items.');
        }
        // The shape is valid. What is not supported yet is refused with its own code (S0-2b2b adds Fee Group).
        if ($type === self::FEE_GROUP) {
            throw new LedgerPostingException('SELECTION_NOT_SUPPORTED', 'Paying a Fee Group is not available yet.', 422);
        }
        $this->billingItemIds = $billingItemIds;
    }

    public static function enrollmentPriority(): self
    {
        return new self(self::ENROLLMENT_PRIORITY);
    }

    public static function allOutstanding(): self
    {
        return new self(self::ALL_OUTSTANDING);
    }

    public static function legacyCategory(int $categoryId): self
    {
        return new self(self::LEGACY_CATEGORY, $categoryId);
    }

    /** @param list<int> $billingItemIds */
    public static function specificItems(array $billingItemIds): self
    {
        return new self(self::SPECIFIC_ITEMS, null, $billingItemIds);
    }

    public static function feeGroup(int $feeGroupId): self
    {
        return new self(self::FEE_GROUP, $feeGroupId);
    }

    /**
     * The legacy (context, target id) pair for PaymentAllocationService::allocatePayment().
     * One item keeps the legacy single-item pair (SPECIFIC_ITEM, id), so that path behaves exactly as before.
     * Several items use the context SPECIFIC_ITEMS with no single target; the list comes from allocationItemIds().
     * @return array{0:string,1:?int}
     */
    public function toAllocationContext(): array
    {
        return match ($this->type) {
            self::ENROLLMENT_PRIORITY => ['ENROLLMENT_PRIORITY', null],
            self::ALL_OUTSTANDING => ['GENERAL_PRIORITY', null],
            self::LEGACY_CATEGORY => ['CATEGORY_PRIORITY', $this->targetId],
            self::SPECIFIC_ITEMS => count($this->billingItemIds) === 1
                ? ['SPECIFIC_ITEM', $this->billingItemIds[0]]
                : ['SPECIFIC_ITEMS', null],
        };
    }

    /**
     * S0-2b2a: the item list PaymentAllocationService::allocatePayment() needs for several specific items.
     * Empty for every other selection, and for a single item (it uses the legacy pair above).
     * @return list<int>
     */
    public function allocationItemIds(): array
    {
        return $this->type === self::SPECIFIC_ITEMS && count($this->billingItemIds) > 1 ? $this->billingItemIds : [];
    }

    /** S0-2b2a: the stored target of this selection (category for LEGACY_CATEGORY, Fee Group for FEE_GROUP). */
    public function categoryId(): ?int
    {
        return $this->type === self::LEGACY_CATEGORY ? $this->targetId : null;
    }

    public function feeCatalogGroupId(): ?int
    {
        return $this->type === self::FEE_GROUP ? $this->targetId : null;
    }
}

/**
 * S0-2b: the cash a Cashier received for a walk-in posting. The change is computed by the Ledger in integer
 * centavos (cash received - amount). Change-or-credit (SPEC-31 K-5) is a later task: any excess is change, as today.
 */
final class CashierTender
{
    /** Normalized DECIMAL string, e.g. "2000.00". */
    public readonly string $cashReceived;
    public readonly int $cashReceivedCentavos;

    public function __construct(string $cashReceived)
    {
        $this->cashReceivedCentavos = LedgerMoney::toCentavos($cashReceived, 'Cash received');
        $this->cashReceived = LedgerMoney::fromCentavos($this->cashReceivedCentavos);
    }
}

/**
 * S0-2c: the evidence an Accounting Officer reviewed before verifying a payment concern. Checked before any database
 * work. Only Bank Transfer (AUB HelloMoney Pay Bills or an AUB branch walk-in, SPEC-41 PC-7) can be posted as a
 * concern; any other channel is refused with the AC-41.26 message (owner decision C-5).
 */
final class ConcernEvidence
{
    public const CHANNEL_BANK_TRANSFER = 'Bank Transfer';
    public const UNSUPPORTED_CHANNEL_MESSAGE = 'Not a supported channel. Please pay online by QR Ph.';

    /**
     * @param string $bankReference   already trimmed and upper-cased by the caller; stored in payments.reference_number
     * @param string $transactionDate YYYY-MM-DD, a real calendar date; stored in payments.payment_date
     */
    public function __construct(
        public readonly int $concernId,
        public readonly string $bankReference,
        public readonly string $transactionDate,
        public readonly string $channel
    ) {
        if ($concernId <= 0) {
            throw new LedgerPostingException('INVALID_COMMAND', 'The payment concern id is not valid.');
        }
        if ($bankReference === '' || $bankReference !== strtoupper(trim($bankReference)) || !mb_check_encoding($bankReference, 'UTF-8')
            || preg_match('/[\x00-\x1F\x7F]/', $bankReference) || mb_strlen($bankReference, 'UTF-8') > 100) {
            throw new LedgerPostingException('INVALID_COMMAND', 'The bank reference is missing or malformed.');
        }
        if (!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $transactionDate, $d) || !checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
            throw new LedgerPostingException('INVALID_COMMAND', 'The transaction date is not a valid date.');
        }
        if ($channel !== self::CHANNEL_BANK_TRANSFER) {
            throw new LedgerPostingException('UNSUPPORTED_CHANNEL', self::UNSUPPORTED_CHANNEL_MESSAGE, 422);
        }
    }
}

/**
 * What a caller asks the Ledger to post. Built explicitly by the caller: never from $_POST or a raw page array.
 * The constructor refuses a bad command before any database work.
 */
final class PostPaymentCommand
{
    public const SOURCE_GATEWAY = 'GATEWAY';   // PayMongo webhook (S0-2a)
    public const SOURCE_CASHIER = 'CASHIER';   // Cashier walk-in (S0-2b)
    public const SOURCE_CONCERN = 'CONCERN';   // Accounting Officer's payment concern Verify (S0-2c)

    /**
     * S0-2b / S0-2b2a (R-3): the official receipt number OfficialReceiptService::consume() produces:
     * sprintf('%s-%06d', 'OR-' . date('Y'), n). The only key a CASHIER posting accepts (payments.reference_number).
     * OfficialReceiptService::RECEIPT_NUMBER_PATTERN refers to this constant; changing the OR format means changing
     * this pattern in the same change.
     */
    public const RECEIPT_NUMBER_PATTERN = '/^OR-[0-9]{4}-[0-9]{6}$/D';

    /**
     * S0-2b2a (B2-4, AC-30.09, AC-31.07): a CASHIER posting with ENROLLMENT_PRIORITY pays at least PHP 1,000.00, or
     * exactly the remaining enrollment balance when that is lower.
     */
    public const ENROLLMENT_MINIMUM_CENTAVOS = 100000;

    /** The amount as a normalized DECIMAL string, e.g. "1500.50". */
    public readonly string $amount;
    public readonly int $amountCentavos;

    /**
     * @param string      $idempotencyKey         GATEWAY: the payment attempt's reference number
     *                                            (payments.reference_number, UNIQUE). See the S0-2a report.
     *                                            CASHIER (S2B-2): the official receipt number the caller has just
     *                                            used (OfficialReceiptService::consume(), "OR-YYYY-NNNNNN"), stored
     *                                            in payments.reference_number (UNIQUE). See the S0-2b report.
     *                                            CONCERN (S0-2c, C-2): exactly "concern:{concern_id}", stored in the
     *                                            Ledger-owned payment_posting_keys (PRIMARY KEY). The bank reference
     *                                            stays in payments.reference_number. See the S0-2c report.
     * @param string      $amount                 Amount applied to the student balance, DECIMAL string
     * @param int|null    $providerTotalCentavos  GATEWAY: what PayMongo charged, in centavos (required). CASHIER, CONCERN: null
     * @param int|null    $actorUserId            Staff user id; null means the system (webhook). CASHIER: required.
     *                                            CONCERN: required (the verifying Accounting Officer)
     * @param AllocationSelection|null $selection CASHIER: required. CONCERN: required, ALL_OUTSTANDING (C-3).
     *                                            GATEWAY: null (the attempt's stored context is used)
     * @param CashierTender|null       $tender    CASHIER: required (cash received). GATEWAY, CONCERN: null
     * @param string|null $remarks                CASHIER: plain text, already trimmed by the caller. GATEWAY, CONCERN: null
     * @param ConcernEvidence|null     $concern   CONCERN: required (S0-2c). GATEWAY, CASHIER: null
     */
    public readonly string $idempotencyKey;

    public function __construct(
        public readonly string $source,
        ?string $idempotencyKey,
        public readonly int $studentId,
        public readonly int $billingId,
        string $amount,
        public readonly ?int $providerTotalCentavos = null,
        public readonly ?int $actorUserId = null,
        public readonly ?AllocationSelection $selection = null,
        public readonly ?CashierTender $tender = null,
        public readonly ?string $remarks = null,
        public readonly ?ConcernEvidence $concern = null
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
        // S0-2b: the gateway posts with the context stored on the attempt; it never sends its own.
        if ($source === self::SOURCE_GATEWAY && ($selection !== null || $tender !== null || $remarks !== null || $concern !== null)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A gateway posting takes no selection, tender, remarks or concern.');
        }
        if ($source === self::SOURCE_CASHIER) {
            $this->assertCashierCommand();
        }
        if ($source === self::SOURCE_CONCERN) {
            $this->assertConcernCommand();
        }
    }

    /** S0-2c: the rules of a payment concern posting, checked before any database work. */
    private function assertConcernCommand(): void
    {
        if ($this->concern === null) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A concern posting needs the reviewed concern evidence.');
        }
        if ($this->idempotencyKey !== 'concern:' . $this->concern->concernId) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A concern posting key must be concern:{concern_id}.');
        }
        if ($this->actorUserId === null || $this->actorUserId <= 0) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A concern posting needs the verifying Accounting Officer.');
        }
        if ($this->selection === null) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A concern posting needs an allocation selection.');
        }
        // C-3: a concern pays every unpaid item of the chosen billing (legacy priority order). The student's own fee
        // selection on the concern form is S0-2c2 (SPEC-30 LD-3, SPEC-41 G-41.3).
        if ($this->selection->type !== AllocationSelection::ALL_OUTSTANDING) {
            throw new LedgerPostingException('SELECTION_NOT_SUPPORTED', 'A concern posting pays all outstanding items until S0-2c2.', 422);
        }
        if ($this->providerTotalCentavos !== null || $this->tender !== null || $this->remarks !== null) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A concern posting takes no provider total, tender or remarks.');
        }
    }

    /** S0-2b: the rules of a Cashier walk-in posting, checked before any database work. */
    private function assertCashierCommand(): void
    {
        if ($this->selection === null || $this->tender === null) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A cashier posting needs an allocation selection and the cash received.');
        }
        if ($this->concern !== null) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A cashier posting takes no concern evidence.');
        }
        if ($this->actorUserId === null || $this->actorUserId <= 0) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A cashier posting needs the cashier account.');
        }
        // S2B-2: the key is the receipt number the cashier has just used, in the exact format that
        // OfficialReceiptService::consume() produces. Nothing else is accepted.
        if (!preg_match(self::RECEIPT_NUMBER_PATTERN, $this->idempotencyKey)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A cashier posting key must be an official receipt number.');
        }
        if ($this->providerTotalCentavos !== null) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A cashier posting has no provider total.');
        }
        if ($this->tender->cashReceivedCentavos < $this->amountCentavos) {
            throw new LedgerPostingException('INVALID_AMOUNT', 'Cash received cannot be less than the amount.');
        }
        // Remarks: plain text, the same rule as the cashier form (trimmed text that fits the TEXT column).
        $remarks = $this->remarks;
        if ($remarks !== null && ($remarks !== trim($remarks) || !mb_check_encoding($remarks, 'UTF-8') || strlen($remarks) > 65535)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'Remarks must be plain trimmed text.');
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
        public readonly bool $replayed,
        public readonly ?string $changeAmount = null,   // S0-2b: CASHIER only (DECIMAL string); null for GATEWAY
        // S0-2b2a: CASHIER replay: true = the stored selection was compared; false = the payment was posted before
        // S0-2b2a and has no selection row, so only the body was compared (B2-3). S0-2c: a CONCERN replay always
        // compares the stored selection (true). null = not a replay of a source that stores a selection.
        // Not part of toArray(), so the GATEWAY result and the first-result comparison are unchanged.
        public readonly ?bool $selectionCompared = null
    ) {
    }

    /** The comparable body of the result (everything except the replay flag). Unchanged for GATEWAY. */
    public function toArray(): array
    {
        $body = [
            'payment_id' => $this->paymentId,
            'reference_number' => $this->referenceNumber,
            'status' => $this->status,
            'amount' => $this->amount,
            'allocation_applied' => $this->allocationApplied,
            'allocations' => $this->allocations,
        ];
        if ($this->changeAmount !== null) {
            $body['change_amount'] = $this->changeAmount;
        }
        return $body;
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
    /** S0-2d: attach PayMongo checkout_session_id (and optional payment_intent_id) to a Pending attempt. */
    public const ATTACH_CHECKOUT_SESSION = 'ATTACH_CHECKOUT_SESSION';
    /** S0-2d: attach PayMongo QR payment_intent_id (and optional payment_method_id) to a Pending attempt. */
    public const ATTACH_QR_INTENT = 'ATTACH_QR_INTENT';
    /** S0-2d: mark a Pending attempt as Failed when provider initialization fails, with a safe remark. */
    public const MARK_INIT_FAILED = 'MARK_INIT_FAILED';
    /** S0-2e: student cancels a Pending payment attempt (Pending -> Cancelled). */
    public const MARK_CANCELLED = 'MARK_CANCELLED';
    /** S0-2e: expire a Pending payment attempt by id only when expires_at <= NOW(). */
    public const MARK_EXPIRED_IF_DUE = 'MARK_EXPIRED_IF_DUE';
    /** S0-2e: expire a Pending payment attempt by id (used when resume-payment sees past expiry). */
    public const MARK_EXPIRED_BY_ID = 'MARK_EXPIRED_BY_ID';
    /** S0-2e: replace an expired hosted checkout session on a still-Pending payment attempt. */
    public const REPLACE_CHECKOUT_SESSION = 'REPLACE_CHECKOUT_SESSION';

    public function __construct(
        public readonly string $change,
        public readonly ?int $paymentId = null,
        public readonly ?string $providerReference = null,
        public readonly ?string $environment = null,
        public readonly ?string $secondaryReference = null,
        public readonly ?string $remarks = null,
        public readonly ?string $replacementReference = null
    ) {
        $known = [
            self::MARK_FAILED,
            self::MARK_EXPIRED,
            self::NOTE_TEST_ATTEMPT_FAILED,
            self::ATTACH_PROVIDER_INTENT,
            self::ATTACH_CHECKOUT_SESSION,
            self::ATTACH_QR_INTENT,
            self::MARK_INIT_FAILED,
            self::MARK_CANCELLED,
            self::MARK_EXPIRED_IF_DUE,
            self::MARK_EXPIRED_BY_ID,
            self::REPLACE_CHECKOUT_SESSION,
        ];
        if (!in_array($change, $known, true)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'Unknown pending status change.');
        }
        $needsReference = !in_array($change, [
            self::NOTE_TEST_ATTEMPT_FAILED,
            self::MARK_INIT_FAILED,
            self::MARK_CANCELLED,
            self::MARK_EXPIRED_IF_DUE,
            self::MARK_EXPIRED_BY_ID,
        ], true);
        // Follow-up A: NULL, empty and whitespace-only references are refused before any database work.
        if ($needsReference && ($providerReference === null || trim($providerReference) === '')) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A provider reference is required.');
        }
        $needsPaymentId = in_array($change, [
            self::NOTE_TEST_ATTEMPT_FAILED,
            self::ATTACH_PROVIDER_INTENT,
            self::ATTACH_CHECKOUT_SESSION,
            self::ATTACH_QR_INTENT,
            self::MARK_INIT_FAILED,
            self::MARK_CANCELLED,
            self::MARK_EXPIRED_IF_DUE,
            self::MARK_EXPIRED_BY_ID,
            self::REPLACE_CHECKOUT_SESSION,
        ], true);
        if ($needsPaymentId && ($paymentId === null || $paymentId <= 0)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A payment id is required.');
        }
        if ($change === self::MARK_EXPIRED && !in_array($environment, ['test', 'live'], true)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'The event environment is required.');
        }
        if ($change === self::MARK_INIT_FAILED && ($remarks === null || trim($remarks) === '')) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A failure remark is required.');
        }
        if ($change === self::REPLACE_CHECKOUT_SESSION && ($replacementReference === null || trim($replacementReference) === '')) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A replacement reference number is required.');
        }
    }
}

/** S0-2d: validated command to create a Pending online gateway payment attempt through the Ledger. */
final class CreatePendingGatewayAttemptCommand
{
    public readonly string $amount;
    public readonly string $processingFee;
    public readonly string $checkoutTotal;

    public function __construct(
        public readonly int $studentId,
        public readonly int $billingId,
        public readonly ?int $categoryId,
        public readonly string $allocationContext,
        public readonly ?int $billingItemId,
        mixed $amount,
        mixed $processingFee,
        mixed $checkoutTotal,
        public readonly string $paymentChannel,
        public readonly string $referenceNumber,
        public readonly string $environment,
        public readonly ?int $qrExpiryMinutes = null
    ) {
        if ($studentId <= 0 || $billingId <= 0) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A valid student and billing are required.');
        }
        if (trim($referenceNumber) === '' || $referenceNumber !== trim($referenceNumber)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A non-empty reference number is required.');
        }
        if (trim($paymentChannel) === '') {
            throw new LedgerPostingException('INVALID_COMMAND', 'A payment channel label is required.');
        }
        if (!in_array($environment, ['test', 'live'], true)) {
            throw new LedgerPostingException('INVALID_COMMAND', 'Gateway environment must be test or live.');
        }
        if ($qrExpiryMinutes !== null && $qrExpiryMinutes <= 0) {
            throw new LedgerPostingException('INVALID_COMMAND', 'QR expiry minutes must be positive.');
        }
        $amountCentavos = LedgerMoney::toCentavos($amount, 'Payment amount');
        $feeCentavos = LedgerMoney::storedToCentavos($processingFee);
        $totalCentavos = LedgerMoney::toCentavos($checkoutTotal, 'Checkout total');
        if ($totalCentavos < $amountCentavos) {
            throw new LedgerPostingException('INVALID_AMOUNT', 'Checkout total cannot be less than payment amount.');
        }
        $this->amount = LedgerMoney::fromCentavos($amountCentavos);
        $this->processingFee = LedgerMoney::fromCentavos($feeCentavos);
        $this->checkoutTotal = LedgerMoney::fromCentavos($totalCentavos);
    }
}
