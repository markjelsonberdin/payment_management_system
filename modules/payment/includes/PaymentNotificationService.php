<?php
declare(strict_types=1);

require_once __DIR__ . '/ledger/PaymentLedgerPosting.php';   // S0-2b: LedgerMoney (display text without float)
require_once __DIR__ . '/PaymentMoney.php';
require_once __DIR__ . '/StudentPortalWebhookService.php';

/** Writes idempotent student-facing payment success notices without affecting payment posting. */
final class PaymentNotificationService
{
    private readonly StudentPortalWebhookService $webhookService;

    public function __construct(
        private PDO $pdo,
        ?StudentPortalWebhookService $webhookService = null
    ) {
        $this->webhookService = $webhookService ?? new StudentPortalWebhookService();
    }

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
            $student = $this->pdo->prepare('SELECT * FROM students WHERE student_id = ? LIMIT 1');
            $student->execute([$studentId]);
            $studentRow = $student->fetch(PDO::FETCH_ASSOC);
            if (!is_array($studentRow)) {
                return;
            }
            $userId = (int) ($studentRow['user_id'] ?? 0);
            $studentNumber = trim((string) ($studentRow['student_number'] ?? ''));
            if ($userId <= 0 && $studentNumber === '') {
                return;
            }
            $channel = trim($channel) ?: 'Payment';
            $reference = trim($reference) ?: ('Payment #' . $paymentId);
            $amountText = is_string($amount)
                ? LedgerMoney::formatCentavos(LedgerMoney::storedToCentavos($amount))
                : LedgerMoney::formatCentavos(PaymentMoney::fromDecimalString(sprintf('%.2F', $amount))->toCentavos());
            $exactDecimal = is_string($amount)
                ? LedgerMoney::fromCentavos(LedgerMoney::storedToCentavos($amount))
                : sprintf('%.2F', $amount);
            $body = sprintf('%s payment of PHP %s was successfully posted. Reference: %s.', $channel, $amountText, $reference);
            if ($userId > 0) {
                $notice = $this->pdo->prepare('INSERT IGNORE INTO payment_notifications (recipient_user_id, event_key, title, body, target_url) VALUES (?, ?, ?, ?, ?)');
                $notice->execute([$userId, 'payment-success:' . $paymentId, 'Payment Successful', $body, '/modules/student-portal/pages/statement-of-account.php']);
                if ($notice->rowCount() === 0) {
                    return;
                }
            }

            if ($studentNumber !== '') {
                $this->webhookService->sendEvent(
                    StudentPortalWebhookService::EVENT_PAYMENT_VERIFIED,
                    [$studentNumber],
                    $body,
                    [
                        'payment_id' => $paymentId,
                        'amount' => $exactDecimal,
                        'channel' => $channel,
                        'reference_number' => $reference,
                    ],
                    StudentPortalWebhookService::deterministicUuid('payment-verified:' . $paymentId)
                );
            }
        } catch (Throwable $e) {
            error_log('Student payment notification failed: ' . $e->getMessage());
        }
    }

    /**
     * Writes an idempotent student bell notice and fires non-fatal `payment.concern_updated` webhook.
     */
    public function notifyStudentConcernUpdate(int $studentId, int $concernId, string $statusLabel, string $message): void
    {
        try {
            if ($studentId <= 0 || $concernId <= 0) {
                return;
            }
            $student = $this->pdo->prepare('SELECT * FROM students WHERE student_id = ? LIMIT 1');
            $student->execute([$studentId]);
            $studentRow = $student->fetch(PDO::FETCH_ASSOC);
            if (!is_array($studentRow)) {
                return;
            }
            $userId = (int) ($studentRow['user_id'] ?? 0);
            $studentNumber = trim((string) ($studentRow['student_number'] ?? ''));
            $cleanStatus = trim($statusLabel) !== '' ? trim($statusLabel) : 'Updated';
            $cleanMessage = trim($message) !== ''
                ? mb_substr(trim($message), 0, 500, 'UTF-8')
                : sprintf('Your payment concern #%d status was updated to %s.', $concernId, $cleanStatus);

            $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $cleanStatus) ?: 'updated');
            $slug = trim($slug, '-') ?: 'updated';
            $dedupeKey = $slug . ':' . substr(hash('sha256', $cleanMessage), 0, 10);

            if ($userId > 0) {
                $eventKey = mb_substr(
                    'concern-update:' . $concernId . ':' . $dedupeKey,
                    0,
                    120,
                    'UTF-8'
                );
                $title = mb_substr('Payment Concern #' . $concernId . ' — ' . $cleanStatus, 0, 140, 'UTF-8');
                $notice = $this->pdo->prepare(
                    'INSERT IGNORE INTO payment_notifications (recipient_user_id, event_key, title, body, target_url) VALUES (?, ?, ?, ?, ?)'
                );
                $notice->execute([
                    $userId,
                    $eventKey,
                    $title,
                    $cleanMessage,
                    '/modules/student-portal/pages/payment-concerns.php',
                ]);
                if ($notice->rowCount() === 0) {
                    return;
                }
            }

            if ($studentNumber !== '') {
                $this->webhookService->sendEvent(
                    StudentPortalWebhookService::EVENT_CONCERN_UPDATED,
                    [$studentNumber],
                    $cleanMessage,
                    [
                        'concern_id' => $concernId,
                        'status' => $cleanStatus,
                    ],
                    StudentPortalWebhookService::deterministicUuid('concern-update:' . $concernId . ':' . $dedupeKey)
                );
            }
        } catch (Throwable $e) {
            error_log('Student concern update notification failed: ' . $e->getMessage());
        }
    }

    /**
     * Writes an idempotent student bell notice and fires non-fatal `payment.credit_updated` webhook.
     */
    public function notifyStudentCreditUpdate(int $studentId, string $entryType, string $amountDecimal, string $message, ?int $requestId = null): void
    {
        try {
            if ($studentId <= 0) {
                return;
            }
            $student = $this->pdo->prepare('SELECT * FROM students WHERE student_id = ? LIMIT 1');
            $student->execute([$studentId]);
            $studentRow = $student->fetch(PDO::FETCH_ASSOC);
            if (!is_array($studentRow)) {
                return;
            }
            $userId = (int) ($studentRow['user_id'] ?? 0);
            $studentNumber = trim((string) ($studentRow['student_number'] ?? ''));
            $normalizedType = strtoupper(trim($entryType)) ?: 'CREDIT_UPDATE';
            $exactAmount = PaymentMoney::fromDecimalString($amountDecimal)->toDecimalString();
            $pesoAmount = PaymentMoney::formatPeso($exactAmount);
            $cleanMessage = trim($message) !== ''
                ? mb_substr(trim($message), 0, 500, 'UTF-8')
                : sprintf('Your student credit ledger was updated (%s: %s).', $normalizedType, $pesoAmount);

            $title = match ($normalizedType) {
                'CREDIT_APPLICATION' => 'Student Credit Applied',
                'CREDIT_REFUND' => 'Student Credit Refunded',
                'CREDIT_DEPOSIT' => 'Student Credit Added',
                default => 'Student Credit Updated',
            };

            $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $normalizedType) ?: 'credit');
            $slug = trim($slug, '-') ?: 'credit';
            $dedupeKey = $slug . ':' . substr(hash('sha256', $exactAmount . '|' . $cleanMessage), 0, 12);

            if ($userId > 0) {
                $eventKey = mb_substr(
                    'credit-update:' . $studentId . ':' . $dedupeKey,
                    0,
                    120,
                    'UTF-8'
                );
                $notice = $this->pdo->prepare(
                    'INSERT IGNORE INTO payment_notifications (recipient_user_id, event_key, title, body, target_url) VALUES (?, ?, ?, ?, ?)'
                );
                $notice->execute([
                    $userId,
                    $eventKey,
                    $title,
                    $cleanMessage,
                    '/modules/student-portal/pages/statement-of-account.php',
                ]);
                if ($notice->rowCount() === 0) {
                    return;
                }
            }

            if ($studentNumber !== '') {
                $seedScope = ($requestId !== null && $requestId > 0) ? (string) $requestId : ('s' . $studentId);
                $this->webhookService->sendEvent(
                    StudentPortalWebhookService::EVENT_CREDIT_UPDATED,
                    [$studentNumber],
                    $cleanMessage,
                    [
                        'entry_type' => $normalizedType,
                        'amount' => $exactAmount,
                    ],
                    StudentPortalWebhookService::deterministicUuid('credit-update:' . $seedScope . ':' . $dedupeKey)
                );
            }
        } catch (Throwable $e) {
            error_log('Student credit update notification failed: ' . $e->getMessage());
        }
    }

    public function notifySchoolSale(int $studentId, int $saleId, string|float $amount, string $reference): void
    {
        try {
            $student = $this->pdo->prepare('SELECT user_id FROM students WHERE student_id = ? LIMIT 1');
            $student->execute([$studentId]);
            $userId = (int) $student->fetchColumn();
            if ($userId <= 0 || $saleId <= 0) return;
            $decimal = is_string($amount) ? $amount : sprintf('%.2F', $amount);
            $amountText = LedgerMoney::formatCentavos(PaymentMoney::fromDecimalString($decimal)->toCentavos());
            $notice = $this->pdo->prepare('INSERT IGNORE INTO payment_notifications (recipient_user_id, event_key, title, body, target_url) VALUES (?, ?, ?, ?, ?)');
            $notice->execute([
                $userId,
                'school-sale:' . $saleId,
                'School Purchase Posted',
                sprintf('Your cash school purchase of PHP %s was successfully posted. Official Receipt: %s.', $amountText, $reference),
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

    /**
     * Resolves active accounting_manager user IDs from Core DB and writes idempotent
     * cross-portal notifications to Payment DB without throwing on failure.
     */
    public function notifyAccountingManagers(
        string $eventKeyPrefix,
        string $title,
        string $body,
        string $targetUrl,
        ?PDO $corePdo = null
    ): int {
        try {
            $prefix = trim($eventKeyPrefix);
            if ($prefix === '') {
                return 0;
            }
            $core = $corePdo ?? (function_exists('db') ? db() : null);
            if (!$core instanceof PDO) {
                return 0;
            }
            $stmt = $core->query("SELECT id FROM users WHERE role_key = 'accounting_manager' AND status = 'active' ORDER BY id ASC");
            $ids = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
            $sent = 0;
            foreach ($ids as $rawId) {
                $uid = (int) $rawId;
                if ($uid > 0 && $this->notifyStaffWorkflowDecision($uid, $prefix . ':u' . $uid, $title, $body, $targetUrl)) {
                    $sent++;
                }
            }
            return $sent;
        } catch (Throwable $e) {
            error_log('Accounting manager notification failed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Resolves active accounting_admin user IDs from Core DB and writes idempotent
     * administrative notifications (e.g., low-stock / out-of-stock alerts) without throwing.
     */
    public function notifyAccountingAdmins(
        string $eventKeyPrefix,
        string $title,
        string $body,
        string $targetUrl,
        ?PDO $corePdo = null
    ): int {
        try {
            $prefix = trim($eventKeyPrefix);
            if ($prefix === '') {
                return 0;
            }
            $core = $corePdo ?? (function_exists('db') ? db() : null);
            if (!$core instanceof PDO) {
                return 0;
            }
            $stmt = $core->query("SELECT id FROM users WHERE role_key = 'accounting_admin' AND status = 'active' ORDER BY id ASC");
            $ids = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
            $sent = 0;
            foreach ($ids as $rawId) {
                $uid = (int) $rawId;
                if ($uid > 0 && $this->notifyStaffWorkflowDecision($uid, $prefix . ':u' . $uid, $title, $body, $targetUrl)) {
                    $sent++;
                }
            }
            return $sent;
        } catch (Throwable $e) {
            error_log('Accounting admin notification failed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Writes an idempotent workflow decision notification to a single staff recipient.
     */
    public function notifyStaffWorkflowDecision(
        int $recipientUserId,
        string $eventKey,
        string $title,
        string $body,
        string $targetUrl
    ): bool {
        try {
            $trimmedKey = trim($eventKey);
            if ($recipientUserId <= 0 || $trimmedKey === '') {
                return false;
            }
            $notice = $this->pdo->prepare(
                'INSERT IGNORE INTO payment_notifications (recipient_user_id, event_key, title, body, target_url) VALUES (?, ?, ?, ?, ?)'
            );
            $notice->execute([
                $recipientUserId,
                mb_substr($trimmedKey, 0, 120, 'UTF-8'),
                mb_substr(trim($title), 0, 140, 'UTF-8'),
                mb_substr(trim($body), 0, 500, 'UTF-8'),
                mb_substr(trim($targetUrl), 0, 255, 'UTF-8'),
            ]);
            return $notice->rowCount() === 1;
        } catch (Throwable $e) {
            error_log('Staff workflow decision notification failed: ' . $e->getMessage());
            return false;
        }
    }
}
