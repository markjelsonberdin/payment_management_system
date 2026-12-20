<?php
declare(strict_types=1);

require_once __DIR__ . '/ledger/PaymentLedgerPosting.php';   // S0-2b: LedgerMoney (display text without float)

/** Writes idempotent student-facing payment success notices without affecting payment posting. */
final class PaymentNotificationService
{
    public function __construct(private PDO $pdo) {}

    /**
     * S0-2b: $amount is a DECIMAL string ("1500.00") from the Cashier and the webhook, formatted without float. The
     * float form stays only for the payment-concern caller until S0-2c moves it. Same text for the same amount.
     */
    public function notifyVerifiedPayment(int $studentId, int $paymentId, string|float $amount, string $channel, string $reference): void
    {
        try {
            if ($studentId <= 0 || $paymentId <= 0) {
                return;
            }
            $student = $this->pdo->prepare('SELECT user_id FROM students WHERE student_id = ? LIMIT 1');
            $student->execute([$studentId]);
            $userId = (int) $student->fetchColumn();
            if ($userId <= 0) {
                return;
            }
            $channel = trim($channel) ?: 'Payment';
            $reference = trim($reference) ?: ('Payment #' . $paymentId);
            $amountText = is_string($amount)
                ? LedgerMoney::formatCentavos(LedgerMoney::storedToCentavos($amount))
                : number_format($amount, 2);   // payment-concern caller only, until S0-2c
            $body = sprintf('%s payment of PHP %s was successfully posted. Reference: %s.', $channel, $amountText, $reference);
            $notice = $this->pdo->prepare('INSERT IGNORE INTO payment_notifications (recipient_user_id, event_key, title, body, target_url) VALUES (?, ?, ?, ?, ?)');
            $notice->execute([$userId, 'payment-success:' . $paymentId, 'Payment Successful', $body, '/modules/student-portal/pages/statement-of-account.php']);
        } catch (Throwable $e) {
            error_log('Student payment notification failed: ' . $e->getMessage());
        }
    }

    public function notifySchoolSale(int $studentId, int $saleId, float $amount, string $reference): void
    {
        try {
            $student = $this->pdo->prepare('SELECT user_id FROM students WHERE student_id = ? LIMIT 1');
            $student->execute([$studentId]);
            $userId = (int) $student->fetchColumn();
            if ($userId <= 0 || $saleId <= 0) return;
            $notice = $this->pdo->prepare('INSERT IGNORE INTO payment_notifications (recipient_user_id, event_key, title, body, target_url) VALUES (?, ?, ?, ?, ?)');
            $notice->execute([
                $userId,
                'school-sale:' . $saleId,
                'School Purchase Posted',
                sprintf('Your cash school purchase of PHP %s was successfully posted. Official Receipt: %s.', number_format($amount, 2), $reference),
                '/modules/student-portal/pages/statement-of-account.php',
            ]);
        } catch (Throwable $e) {
            error_log('Student school-sale notification failed: ' . $e->getMessage());
        }
    }

    /**
     * Phase 3C (Rule D.5): Idempotently notifies the currently assigned Accounting Staff member
     * when a newly imported AUB statement contains a possible transaction match for a Payment Concern.
     */
    public function notifyStaffBankMatchFound(int $staffUserId, int $concernId, int $statementId, string $message): void
    {
        try {
            if ($staffUserId <= 0 || $concernId <= 0 || $statementId <= 0) {
                return;
            }
            $notice = $this->pdo->prepare(
                'INSERT IGNORE INTO payment_notifications (recipient_user_id, event_key, title, body, target_url) VALUES (?, ?, ?, ?, ?)'
            );
            $notice->execute([
                $staffUserId,
                'bank-match:' . $statementId . ':' . $concernId,
                'AUB Bank Match Found — Concern #' . $concernId,
                mb_substr(trim($message), 0, 500),
                '/modules/payment/pages/accounting/payment-concern-portal.php',
            ]);
        } catch (Throwable $e) {
            error_log('Staff bank match notification failed: ' . $e->getMessage());
        }
    }
}
