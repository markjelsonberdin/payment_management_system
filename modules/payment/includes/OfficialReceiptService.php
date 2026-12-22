<?php

/**
 * Allocates immutable, database-backed official receipt (OR) numbers.
 *
 * D-1b (2026-11-16): the OR sequence row is the FIRST lock of every posting transaction that issues a
 * receipt (cashier walk-in payment, school-item sale). Documented lock order for all money postings:
 *
 *     OR sequence  ->  cashier idempotency claim  ->  billing  ->  billing items  ->  payments / allocations
 *
 * Why first: on MariaDB 11.8 (innodb_snapshot_isolation ON) a plain read before this lock opens the
 * transaction snapshot, and the OR row is changed by every other posting, so the lock would fail with error
 * 1020. Locking it first also makes two cashiers post one after the other instead of failing.
 *
 * No number is taken outside the transaction: lock() only locks and reads; consume() advances the sequence
 * inside the same transaction. If anything later fails, the rollback also undoes consume(): no number is
 * used and no gap is left.
 */
require_once __DIR__ . '/ledger/PaymentLedgerPosting.php';   // S0-2b2a (R-3): the receipt-number format lives in the Ledger contract

class OfficialReceiptService
{
    /**
     * The receipt number consume() produces: sprintf('%s-%06d', 'OR-' . date('Y'), n). S0-2b2a (R-3): the pattern is
     * defined once, in the Ledger contract (PostPaymentCommand::RECEIPT_NUMBER_PATTERN), which accepts only this format
     * as the key of a Cashier posting. Changing the OR format means changing that pattern in the same change.
     */
    public const RECEIPT_NUMBER_PATTERN = PostPaymentCommand::RECEIPT_NUMBER_PATTERN;

    private ?string $lockedKey = null;
    private ?int $lockedNumber = null;

    public function __construct(private PDO $pdo) {}

    /**
     * Make sure this year's sequence row exists, BEFORE the posting transaction starts (autocommit). This uses no
     * number (a new row starts at 1). Without it, the first two postings of a year would both find no row,
     * both insert it, and deadlock on the gap lock (seen in the D-1b race test). Inside a caller's transaction it
     * does nothing; lock() still creates the row if it is missing.
     */
    public function ensureSequence(): void
    {
        if ($this->pdo->inTransaction()) {
            return;
        }
        $this->pdo->prepare('INSERT IGNORE INTO official_receipt_sequences (sequence_key, next_number) VALUES (?, 1)')->execute(['OR-' . date('Y')]);
    }

    /** Must be called inside the caller's open transaction, before any plain read. Returns the next number (not yet used). */
    public function lock(): int
    {
        if (!$this->pdo->inTransaction()) {
            throw new LogicException('The OR sequence can only be locked inside a transaction.');
        }
        $key = 'OR-' . date('Y');
        $select = $this->pdo->prepare('SELECT next_number FROM official_receipt_sequences WHERE sequence_key = ? FOR UPDATE');
        $select->execute([$key]);
        $number = $select->fetchColumn();
        if ($number === false) {
            // First receipt of the year only. INSERT IGNORE is not run every time: on an existing row it takes a
            // shared lock, and two postings upgrading shared locks to the FOR UPDATE lock would deadlock.
            $this->pdo->prepare('INSERT IGNORE INTO official_receipt_sequences (sequence_key, next_number) VALUES (?, 1)')->execute([$key]);
            $select->execute([$key]);
            $number = $select->fetchColumn();
        }
        $number = (int) $number;
        if ($number < 1) {
            throw new RuntimeException('Unable to reserve an official receipt number.');
        }
        $this->lockedKey = $key;
        $this->lockedNumber = $number;
        return $number;
    }

    /** Uses the locked number: advances the sequence inside the same transaction and returns the OR text. */
    public function consume(): string
    {
        if ($this->lockedKey === null || $this->lockedNumber === null || !$this->pdo->inTransaction()) {
            throw new LogicException('Lock the OR sequence in this transaction before using a number.');
        }
        $update = $this->pdo->prepare('UPDATE official_receipt_sequences SET next_number = ? WHERE sequence_key = ? AND next_number = ?');
        $update->execute([$this->lockedNumber + 1, $this->lockedKey, $this->lockedNumber]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Unable to reserve an official receipt number.');
        }
        $receipt = sprintf('%s-%06d', $this->lockedKey, $this->lockedNumber);
        $this->lockedKey = null;
        $this->lockedNumber = null;
        return $receipt;
    }

    /** Lock and use in one call. Must be called inside the caller's open transaction (kept for other callers). */
    public function reserve(): string
    {
        $this->lock();
        return $this->consume();
    }
}
