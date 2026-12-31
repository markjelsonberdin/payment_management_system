<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentMoney.php';
require_once __DIR__ . '/StudentBalanceReadModelService.php';
require_once __DIR__ . '/StudentPortalWebhookService.php';
require_once __DIR__ . '/outbox/ServiceEventOutbox.php';

/**
 * Unified New & Mid-Term Billing Student Notifier across all 3 channels:
 * 1. In-App Student Bell (`payment_notifications`)
 * 2. Real-Time Student Portal Webhook (`payment.billing_posted`)
 * 3. Branded Student Email (`includes/mail.php` `smsSendMail()`)
 *
 * Strictly zero-float (exact centavos via `PaymentMoney`), non-fatal, and offline-safe.
 * For bulk runs (`count > MAX_SYNC_BULK_STUDENTS`, default 3), immediately writes in-app
 * bells and enqueues `billing.notification_requested` into `service_event_outbox` so
 * `OutboxDispatcher` delivers webhooks and emails asynchronously without blocking HTTP.
 */
final class StudentBillingNotifier
{
    public const MAX_SYNC_BULK_STUDENTS = 3;
    private const DEFAULT_TARGET_URL = '/modules/student-portal/pages/statement-of-account.php';

    private readonly StudentPortalWebhookService $webhookService;
    private readonly ?PDO $corePdo;
    private ?PDO $lazyCorePdo = null;
    private readonly ?Closure $mailSender;

    /**
     * @param ?callable(string, string, string, string): array{ok:bool,error?:string} $mailSender
     */
    public function __construct(
        private readonly PDO $pdo,
        ?StudentPortalWebhookService $webhookService = null,
        ?PDO $corePdo = null,
        ?callable $mailSender = null
    ) {
        $this->webhookService = $webhookService ?? new StudentPortalWebhookService();
        $this->corePdo = $corePdo;
        $this->mailSender = $mailSender !== null ? Closure::fromCallable($mailSender) : null;
    }

    /**
     * Dispatches initial or mid-term billing notification for a single student.
     *
     * @param list<string> $feeNames
     * @param array{event_id?:?string,skip_webhook?:bool,skip_email?:bool} $context
     * @return array{
     *   bell_inserted:bool,
     *   bell_skipped:bool,
     *   event_key:string,
     *   webhook:array<string,mixed>,
     *   email:array<string,mixed>
     * }
     */
    public function notifyStudentBilling(
        int $studentId,
        int $billingId,
        string $termLabel,
        string $addedAmountDecimal,
        array $feeNames = [],
        bool $isMidTermAppend = false,
        ?string $remainingBalanceOverride = null,
        ?string $eventKeyOverride = null,
        bool $skipBellInsert = false,
        array $context = []
    ): array {
        $emptyResult = [
            'bell_inserted' => false,
            'bell_skipped' => true,
            'event_key' => '',
            'webhook' => ['sent' => false, 'skipped' => true, 'attempted' => false, 'reason' => 'invalid_student', 'error' => null],
            'email' => ['sent' => false, 'skipped' => true, 'attempted' => false, 'reason' => 'invalid_student', 'error' => null],
        ];

        try {
            if ($studentId <= 0 || $billingId <= 0) {
                return $emptyResult;
            }

            $student = $this->loadStudent($studentId);
            if ($student === null) {
                return $emptyResult;
            }

            $userId = (int) ($student['user_id'] ?? 0);
            $studentNumber = trim((string) ($student['student_number'] ?? ''));
            $studentName = trim((string) ($student['full_name'] ?? 'Student'));
            if ($studentName === '') {
                $studentName = 'Student';
            }

            $addedExact = self::normalizeDecimal($addedAmountDecimal);
            $addedPeso = PaymentMoney::formatPeso($addedExact);

            $resolvedTerm = trim($termLabel);
            $remainingExact = $this->resolveAuthoritativeRemaining($billingId, $remainingBalanceOverride, $addedExact, $resolvedTerm);
            $remainingPeso = PaymentMoney::formatPeso($remainingExact);
            if ($resolvedTerm === '') {
                $resolvedTerm = 'current term';
            }

            $cleanFees = self::cleanFeeNames($feeNames);
            $feeSummary = self::summarizeFeeNames($cleanFees);

            $title = $isMidTermAppend ? 'New Mid-Term Fee Added' : 'New Billing Assessment';
            $body = $this->buildMessageBody($isMidTermAppend, $resolvedTerm, $feeSummary, $addedPeso, $remainingPeso);
            $eventKey = $this->buildEventKey($billingId, $isMidTermAppend, $addedExact, $remainingExact, $cleanFees, $eventKeyOverride);

            // Channel 1: In-App Student Bell (`payment_notifications`)
            $bellInserted = false;
            $bellSkipped = $skipBellInsert;
            if (!$skipBellInsert && $userId > 0) {
                $bellInserted = $this->insertBellNotification($userId, $eventKey, $title, $body, self::DEFAULT_TARGET_URL);
                if (!$bellInserted && $this->bellNotificationExists($userId, $eventKey)) {
                    return [
                        'bell_inserted' => false,
                        'bell_skipped' => true,
                        'event_key' => $eventKey,
                        'webhook' => ['sent' => false, 'skipped' => true, 'attempted' => false, 'reason' => 'already_notified', 'error' => null],
                        'email' => ['sent' => false, 'skipped' => true, 'attempted' => false, 'reason' => 'already_notified', 'error' => null],
                    ];
                }
            }

            $eventId = isset($context['event_id']) && is_string($context['event_id']) && trim($context['event_id']) !== ''
                ? trim($context['event_id'])
                : null;
            $skipWebhook = !empty($context['skip_webhook']);
            $skipEmail = !empty($context['skip_email']);

            // Channel 2: Real-Time Student Portal Webhook (`payment.billing_posted`)
            if ($skipWebhook) {
                $webhookResult = ['sent' => false, 'skipped' => true, 'attempted' => false, 'reason' => 'channel_short_circuited', 'error' => null];
            } elseif ($studentNumber === '') {
                $webhookResult = ['sent' => false, 'skipped' => true, 'attempted' => false, 'reason' => 'missing_student_number', 'error' => null];
            } else {
                $webhookResult = $this->webhookService->emit(
                    StudentPortalWebhookService::EVENT_BILLING_POSTED,
                    [$studentNumber],
                    $body,
                    [
                        'billing_id' => $billingId,
                        'term' => $resolvedTerm,
                        'added_amount' => $addedExact,
                        'remaining_balance' => $remainingExact,
                        'is_mid_term' => $isMidTermAppend,
                        'fee_names' => $cleanFees,
                    ],
                    $eventId
                );
            }

            // Channel 3: Student Email via `includes/mail.php` (`smsSendMail`)
            if ($skipEmail) {
                $emailResult = ['sent' => false, 'skipped' => true, 'attempted' => false, 'reason' => 'channel_short_circuited', 'error' => null];
            } else {
                $emailResult = $this->sendBillingEmail(
                    $userId,
                    $studentName,
                    $resolvedTerm,
                    $cleanFees,
                    $feeSummary,
                    $addedPeso,
                    $remainingPeso,
                    $isMidTermAppend
                );
            }

            return [
                'bell_inserted' => $bellInserted,
                'bell_skipped' => $bellSkipped,
                'event_key' => $eventKey,
                'webhook' => $webhookResult,
                'email' => $emailResult,
            ];
        } catch (Throwable $e) {
            error_log('StudentBillingNotifier::notifyStudentBilling failed: ' . $e->getMessage());
            return [
                'bell_inserted' => false,
                'bell_skipped' => true,
                'event_key' => '',
                'webhook' => ['sent' => false, 'skipped' => false, 'attempted' => true, 'error' => $e->getMessage()],
                'email' => ['sent' => false, 'skipped' => false, 'attempted' => true, 'error' => $e->getMessage()],
            ];
        }
    }

    /**
     * Bulk-safe notification dispatcher for Ready-to-Bill runs.
     * - count <= $syncEmailLimit (default MAX_SYNC_BULK_STUDENTS = 3): synchronous Bell + Webhook + Email
     *   with per-channel failure short-circuiting so worst-case HTTP latency is bounded to a single timeout
     * - count >  $syncEmailLimit: immediate Bell + enqueue `billing.notification_requested` into `service_event_outbox`
     *
     * @param list<array<string,mixed>> $studentEntries
     * @return array{mode:string,total:int,bell_written:int,webhooks_sent:int,emails_sent:int,outbox_enqueued:int}
     */
    public function notifyBulkBilledStudents(
        array $studentEntries,
        int $runId,
        string $termLabel,
        int $syncEmailLimit = self::MAX_SYNC_BULK_STUDENTS
    ): array {
        $total = count($studentEntries);
        if ($total === 0) {
            return [
                'mode' => 'sync',
                'total' => 0,
                'bell_written' => 0,
                'webhooks_sent' => 0,
                'emails_sent' => 0,
                'outbox_enqueued' => 0,
            ];
        }

        $bellWritten = 0;
        $webhooksSent = 0;
        $emailsSent = 0;
        $outboxEnqueued = 0;

        if ($total <= max(1, $syncEmailLimit)) {
            $webhookChannelFailed = false;
            $emailChannelFailed = false;
            foreach ($studentEntries as $entry) {
                $sid = (int) ($entry['student_id'] ?? 0);
                $bid = (int) ($entry['billing_id'] ?? 0);
                if ($sid <= 0 || $bid <= 0) {
                    continue;
                }
                $added = (string) ($entry['added_amount'] ?? $entry['amount'] ?? '0.00');
                $remOverride = isset($entry['remaining_balance']) && is_string($entry['remaining_balance'])
                    ? $entry['remaining_balance']
                    : null;
                $fees = is_array($entry['fee_names'] ?? null) ? $entry['fee_names'] : [];
                $isMidTerm = !empty($entry['is_mid_term']);
                $eventKey = $runId > 0
                    ? "ready-run:{$runId}:student:{$sid}"
                    : null;

                $res = $this->notifyStudentBilling(
                    $sid,
                    $bid,
                    $termLabel,
                    $added,
                    $fees,
                    $isMidTerm,
                    $remOverride,
                    $eventKey,
                    false,
                    [
                        'skip_webhook' => $webhookChannelFailed,
                        'skip_email' => $emailChannelFailed,
                    ]
                );
                if ($res['bell_inserted']) {
                    $bellWritten++;
                }
                $whSent = !empty($res['webhook']['sent']);
                $whFailedOrSkipped = (!$whSent && !empty($res['webhook']['attempted'])) || $webhookChannelFailed;
                if ($whSent) {
                    $webhooksSent++;
                } elseif (!empty($res['webhook']['attempted'])) {
                    $webhookChannelFailed = true;
                }
                $emSent = !empty($res['email']['sent']);
                $emReason = (string) ($res['email']['reason'] ?? '');
                $emCoreUnavailable = ($emReason === 'core_db_unavailable' && $this->hasMailSenderOrSmtp());
                $emFailedOrSkipped = (!$emSent && (!empty($res['email']['attempted']) || $emCoreUnavailable)) || $emailChannelFailed;
                if ($emSent) {
                    $emailsSent++;
                } elseif (!empty($res['email']['attempted']) || $emCoreUnavailable) {
                    $emailChannelFailed = true;
                }

                // Reconcile any pre-enqueued atomic outbox row, or enqueue durable retry on channel failure/short-circuit (HIGH-01)
                $resolvedKey = ($res['event_key'] !== '') ? $res['event_key'] : ($eventKey ?? '');
                if ($resolvedKey !== '') {
                    $channelState = [
                        'webhook_done' => !$whFailedOrSkipped,
                        'email_done' => !$emFailedOrSkipped,
                    ];
                    if (!$whFailedOrSkipped && !$emFailedOrSkipped) {
                        $this->markMatchingOutboxDelivered($resolvedKey, 'sync-fast-path');
                    } else {
                        $enqueued = $this->upsertDurableRetryOutbox(
                            $sid,
                            $bid,
                            trim((string) ($entry['academic_year'] ?? '')),
                            trim((string) ($entry['semester'] ?? '')),
                            $termLabel,
                            $added,
                            $remOverride,
                            $fees,
                            $isMidTerm,
                            $runId,
                            $resolvedKey,
                            $channelState
                        );
                        if ($enqueued) {
                            $outboxEnqueued++;
                        }
                    }
                }
            }

            return [
                'mode' => 'sync',
                'total' => $total,
                'bell_written' => $bellWritten,
                'webhooks_sent' => $webhooksSent,
                'emails_sent' => $emailsSent,
                'outbox_enqueued' => $outboxEnqueued,
            ];
        }

        // Large bulk run (> $syncEmailLimit): write in-app bells immediately & enqueue outbox for async webhook + email
        $outbox = new ServiceEventOutbox($this->pdo);
        foreach ($studentEntries as $entry) {
            try {
                $sid = (int) ($entry['student_id'] ?? 0);
                $bid = (int) ($entry['billing_id'] ?? 0);
                if ($sid <= 0 || $bid <= 0) {
                    continue;
                }

                $student = $this->loadStudent($sid);
                $userId = (int) ($student['user_id'] ?? 0);
                $studentNumber = trim((string) ($entry['student_number'] ?? ($student['student_number'] ?? '')));

                $addedExact = self::normalizeDecimal((string) ($entry['added_amount'] ?? $entry['amount'] ?? '0.00'));
                $resolvedTerm = trim((string) ($entry['term_label'] ?? $termLabel));
                $remOverride = isset($entry['remaining_balance']) && is_string($entry['remaining_balance'])
                    ? $entry['remaining_balance']
                    : null;
                $remainingExact = $this->resolveAuthoritativeRemaining($bid, $remOverride, $addedExact, $resolvedTerm);
                if ($resolvedTerm === '') {
                    $resolvedTerm = 'current term';
                }

                $cleanFees = self::cleanFeeNames(is_array($entry['fee_names'] ?? null) ? $entry['fee_names'] : []);
                $feeSummary = self::summarizeFeeNames($cleanFees);
                $isMidTerm = !empty($entry['is_mid_term']);
                $eventKey = $runId > 0
                    ? "ready-run:{$runId}:student:{$sid}"
                    : $this->buildEventKey($bid, $isMidTerm, $addedExact, $remainingExact, $cleanFees, null);

                $title = $isMidTerm ? 'New Mid-Term Fee Added' : 'New Billing Assessment';
                $body = $this->buildMessageBody(
                    $isMidTerm,
                    $resolvedTerm,
                    $feeSummary,
                    PaymentMoney::formatPeso($addedExact),
                    PaymentMoney::formatPeso($remainingExact)
                );

                if ($userId > 0 && $this->insertBellNotification($userId, $eventKey, $title, $body, self::DEFAULT_TARGET_URL)) {
                    $bellWritten++;
                }

                $ay = trim((string) ($entry['academic_year'] ?? ''));
                $sem = trim((string) ($entry['semester'] ?? ''));
                if ($ay === '' && str_contains($resolvedTerm, ' ')) {
                    $parts = explode(' ', $resolvedTerm, 2);
                    $ay = trim($parts[0]);
                    $sem = trim($parts[1]);
                }

                $pub = $outbox->publish(
                    ServiceEventOutbox::SERVICE_BILLING,
                    ServiceEventOutbox::EVENT_BILLING_NOTIFICATION,
                    $eventKey,
                    'billing',
                    (string) $bid,
                    [
                        'student_id' => $sid,
                        'student_number' => $studentNumber,
                        'billing_id' => $bid,
                        'academic_year' => $ay,
                        'semester' => $sem,
                        'term_label' => $resolvedTerm,
                        'amount' => $addedExact,
                        'added_amount' => $addedExact,
                        'remaining_balance' => $remainingExact,
                        'fee_names' => $cleanFees,
                        'is_mid_term' => $isMidTerm,
                        'run_id' => $runId,
                        'event_key' => $eventKey,
                    ]
                );
                if (!$pub['duplicate']) {
                    $outboxEnqueued++;
                }
            } catch (Throwable $e) {
                error_log('StudentBillingNotifier bulk enqueue failed for entry: ' . $e->getMessage());
            }
        }

        return [
            'mode' => 'async_outbox',
            'total' => $total,
            'bell_written' => $bellWritten,
            'webhooks_sent' => 0,
            'emails_sent' => 0,
            'outbox_enqueued' => $outboxEnqueued,
        ];
    }

    /**
     * Collects posted (`Billed`, `added_item_count > 0`) assignments from a Ready-to-Bill run
     * (triggered on both `action = 'process'` and `action = 'approve'` with `auto_post = true`)
     * and dispatches bulk-safe student notifications.
     *
     * @return array{mode:string,total:int,bell_written:int,webhooks_sent:int,emails_sent:int,outbox_enqueued:int}
     */
    public static function notifyReadyBillingRun(
        PDO $pdo,
        int $runId,
        string $fallbackOperation = '',
        ?self $notifier = null,
        int $syncEmailLimit = self::MAX_SYNC_BULK_STUDENTS
    ): array {
        $empty = [
            'mode' => 'sync',
            'total' => 0,
            'bell_written' => 0,
            'webhooks_sent' => 0,
            'emails_sent' => 0,
            'outbox_enqueued' => 0,
        ];
        if ($runId <= 0) {
            return $empty;
        }

        $termStmt = $pdo->prepare(
            'SELECT ay.ay_code, t.semester_type, r.operation
             FROM ready_billing_runs r
             LEFT JOIN academic_terms t ON t.academic_term_id = r.academic_term_id
             LEFT JOIN academic_years ay ON ay.academic_year_id = t.academic_year_id
             WHERE r.run_id = ? LIMIT 1'
        );
        $termStmt->execute([$runId]);
        $runMeta = $termStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $ayCode = trim((string) ($runMeta['ay_code'] ?? ''));
        $semType = trim((string) ($runMeta['semester_type'] ?? ''));
        $termLabel = trim($ayCode . ' ' . $semType);
        $operation = trim((string) ($runMeta['operation'] ?? $fallbackOperation));
        $isAddMissing = ($operation === 'AddMissing');

        $aStmt = $pdo->prepare(
            "SELECT a.student_id, a.billing_id, a.result_json, s.student_number
             FROM ready_billing_assignments a
             JOIN students s ON s.student_id = a.student_id
             WHERE a.run_id = ? AND a.status = 'Billed' AND a.billing_id IS NOT NULL
             ORDER BY a.position_no ASC"
        );
        $aStmt->execute([$runId]);
        $studentEntries = [];
        foreach ($aStmt->fetchAll(PDO::FETCH_ASSOC) as $aRow) {
            $resDecoded = is_string($aRow['result_json'] ?? null) ? json_decode($aRow['result_json'], true) : null;
            if (!is_array($resDecoded) || (int) ($resDecoded['added_item_count'] ?? 0) <= 0) {
                continue;
            }
            $feeNames = [];
            foreach ($resDecoded['items'] ?? [] as $line) {
                if (!is_array($line)) {
                    continue;
                }
                $fn = trim((string) ($line['breakdown_name'] ?? $line['fee_name'] ?? ''));
                if ($fn !== '') {
                    $feeNames[] = $fn;
                }
            }
            $studentEntries[] = [
                'student_id' => (int) $aRow['student_id'],
                'student_number' => trim((string) ($aRow['student_number'] ?? '')),
                'billing_id' => (int) $aRow['billing_id'],
                'academic_year' => $ayCode,
                'semester' => $semType,
                'term_label' => $termLabel,
                'added_amount' => (string) ($resDecoded['amount'] ?? '0.00'),
                'remaining_balance' => isset($resDecoded['billing_summary']['remaining_balance'])
                    ? (string) $resDecoded['billing_summary']['remaining_balance']
                    : null,
                'fee_names' => $feeNames,
                'is_mid_term' => $isAddMissing,
            ];
        }

        if ($studentEntries === []) {
            return $empty;
        }

        return ($notifier ?? new self($pdo))->notifyBulkBilledStudents($studentEntries, $runId, $termLabel, $syncEmailLimit);
    }

    /** @return ?array<string,mixed> */
    private function loadStudent(int $studentId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM students WHERE student_id = ? LIMIT 1');
        $stmt->execute([$studentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function resolveAuthoritativeRemaining(
        int $billingId,
        ?string $override,
        string $fallbackAdded,
        string &$termLabel
    ): string {
        try {
            $summary = (new StudentBalanceReadModelService($this->pdo))->billingSummary($billingId);
            if (is_array($summary)) {
                if ($termLabel === '') {
                    $termLabel = trim((string) ($summary['academic_year'] ?? '') . ' ' . (string) ($summary['semester'] ?? ''));
                }
                if (isset($summary['outstanding_balance']) && is_string($summary['outstanding_balance'])) {
                    return self::normalizeDecimal($summary['outstanding_balance']);
                }
            }
        } catch (Throwable) {
            // Fall through to override or added amount when billing table is absent/synthetic.
        }

        if ($override !== null && trim($override) !== '') {
            return self::normalizeDecimal($override);
        }

        return $fallbackAdded;
    }

    private function insertBellNotification(
        int $userId,
        string $eventKey,
        string $title,
        string $body,
        string $targetUrl
    ): bool {
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql = $driver === 'sqlite'
                ? 'INSERT OR IGNORE INTO payment_notifications (recipient_user_id, event_key, title, body, target_url) VALUES (?, ?, ?, ?, ?)'
                : 'INSERT IGNORE INTO payment_notifications (recipient_user_id, event_key, title, body, target_url) VALUES (?, ?, ?, ?, ?)';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                $userId,
                mb_substr($eventKey, 0, 120, 'UTF-8'),
                mb_substr(trim($title), 0, 140, 'UTF-8'),
                mb_substr(trim($body), 0, 500, 'UTF-8'),
                mb_substr(trim($targetUrl), 0, 255, 'UTF-8'),
            ]);
            return $stmt->rowCount() === 1;
        } catch (Throwable $e) {
            error_log('StudentBillingNotifier bell insert failed: ' . $e->getMessage());
            return false;
        }
    }

    private function bellNotificationExists(int $userId, string $eventKey): bool
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM payment_notifications WHERE recipient_user_id = ? AND event_key = ? LIMIT 1'
            );
            $stmt->execute([$userId, mb_substr($eventKey, 0, 120, 'UTF-8')]);
            return (bool) $stmt->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param list<string> $cleanFees
     * @return array{sent:bool,skipped:bool,attempted:bool,reason?:string,to?:string,error:?string}
     */
    private function sendBillingEmail(
        int $userId,
        string $fallbackName,
        string $termText,
        array $cleanFees,
        string $feeSummary,
        string $addedPeso,
        string $remainingPeso,
        bool $isMidTermAppend
    ): array {
        try {
            if ($userId <= 0) {
                return ['sent' => false, 'skipped' => true, 'attempted' => false, 'reason' => 'missing_user_id', 'error' => null];
            }

            $core = $this->resolveCorePdo();
            if (!$core instanceof PDO) {
                return ['sent' => false, 'skipped' => true, 'attempted' => false, 'reason' => 'core_db_unavailable', 'error' => null];
            }

            $uStmt = $core->prepare("SELECT email, full_name FROM users WHERE id = ? AND status = 'active' LIMIT 1");
            $uStmt->execute([$userId]);
            $user = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($user)) {
                return ['sent' => false, 'skipped' => true, 'attempted' => false, 'reason' => 'user_not_found', 'error' => null];
            }

            $email = trim((string) ($user['email'] ?? ''));
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return ['sent' => false, 'skipped' => true, 'attempted' => false, 'reason' => 'missing_email', 'error' => null];
            }

            $recipientName = trim((string) ($user['full_name'] ?? ''));
            if ($recipientName === '') {
                $recipientName = $fallbackName;
            }

            if ($this->mailSender === null && !$this->isSmtpConfigured()) {
                return ['sent' => false, 'skipped' => true, 'attempted' => false, 'reason' => 'smtp_not_configured', 'error' => null];
            }

            $portalLink = self::resolvePortalLink();
            $heading = $isMidTermAppend ? 'New Mid-Term Fee Added' : 'New Billing Assessment';
            $subject = str_replace(["\r", "\n"], '', $heading . ' — ' . $termText);

            $safeName = htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8');
            $safeTerm = htmlspecialchars($termText, ENT_QUOTES, 'UTF-8');
            $safeAdded = htmlspecialchars($addedPeso, ENT_QUOTES, 'UTF-8');
            $safeRemaining = htmlspecialchars($remainingPeso, ENT_QUOTES, 'UTF-8');
            $safeUrl = htmlspecialchars($portalLink, ENT_QUOTES, 'UTF-8');
            $safeHeading = htmlspecialchars($heading, ENT_QUOTES, 'UTF-8');

            $feeHtmlBlock = '';
            $feeTextBlock = '';
            if ($cleanFees !== []) {
                $itemsHtml = '';
                foreach ($cleanFees as $fn) {
                    $itemsHtml .= '<li>' . htmlspecialchars($fn, ENT_QUOTES, 'UTF-8') . '</li>';
                }
                $feeHtmlBlock = '<p><strong>Billed Fee(s):</strong></p><ul>' . $itemsHtml . '</ul>';
                $feeTextBlock = "Billed Fee(s): " . ($feeSummary !== '' ? $feeSummary : implode(', ', $cleanFees)) . "\n";
            }

            $htmlBody = '<div style="font-family:Segoe UI,Arial,sans-serif;line-height:1.55;color:#0f172a;max-width:600px;">'
                . '<h2 style="margin:0 0 12px;color:#1e3a8a;">' . $safeHeading . '</h2>'
                . '<p>Hi ' . $safeName . ',</p>'
                . '<p>A ' . ($isMidTermAppend ? 'new mid-term fee' : 'new billing assessment')
                . ' has been posted to your student account for <strong>' . $safeTerm . '</strong>.</p>'
                . $feeHtmlBlock
                . '<table style="border-collapse:collapse;margin:14px 0;width:100%;">'
                . '<tr><td style="padding:6px 0;color:#475569;">Academic Term</td><td style="padding:6px 0;font-weight:600;text-align:right;">' . $safeTerm . '</td></tr>'
                . '<tr><td style="padding:6px 0;color:#475569;">Added Amount</td><td style="padding:6px 0;font-weight:700;text-align:right;">' . $safeAdded . '</td></tr>'
                . '<tr><td style="padding:6px 0;color:#475569;">Updated Remaining Balance</td><td style="padding:6px 0;font-weight:700;color:#1e3a8a;text-align:right;">' . $safeRemaining . '</td></tr>'
                . '</table>'
                . '<p><a href="' . $safeUrl . '" style="display:inline-block;padding:12px 18px;background:#294ecb;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:700;">View Statement &amp; Pay Online</a></p>'
                . '<p style="font-size:13px;color:#64748b;word-break:break-all;">Or open: ' . $safeUrl . '</p>'
                . '</div>';

            $textBody = "Hi {$recipientName},\n\n"
                . "{$heading} for {$termText}.\n\n"
                . $feeTextBlock
                . "Academic Term: {$termText}\n"
                . "Added Amount: {$addedPeso}\n"
                . "Updated Remaining Balance: {$remainingPeso}\n\n"
                . "View your statement and pay online:\n{$portalLink}\n";

            $mailRes = $this->dispatchMail($email, $subject, $htmlBody, $textBody);
            if (!empty($mailRes['ok'])) {
                return ['sent' => true, 'skipped' => false, 'attempted' => true, 'to' => $email, 'error' => null];
            }

            $err = (string) ($mailRes['error'] ?? 'Mail delivery failed');
            error_log('StudentBillingNotifier email delivery failed: ' . $err);
            return ['sent' => false, 'skipped' => false, 'attempted' => true, 'to' => $email, 'error' => $err];
        } catch (Throwable $e) {
            error_log('StudentBillingNotifier email error: ' . $e->getMessage());
            return ['sent' => false, 'skipped' => false, 'attempted' => true, 'error' => $e->getMessage()];
        }
    }

    /** @return array{ok:bool,error?:string} */
    private function dispatchMail(string $to, string $subject, string $htmlBody, string $textBody): array
    {
        if ($this->mailSender !== null) {
            $res = ($this->mailSender)($to, $subject, $htmlBody, $textBody);
            return is_array($res) ? $res : ['ok' => (bool) $res];
        }

        self::ensureMailHelperLoaded();
        if (!function_exists('smsSendMail')) {
            return ['ok' => false, 'error' => 'smsSendMail helper unavailable'];
        }

        return smsSendMail($to, $subject, $htmlBody, $textBody);
    }

    public function hasMailSenderOrSmtp(): bool
    {
        return $this->mailSender !== null || $this->isSmtpConfigured();
    }

    public function markMatchingOutboxDelivered(string $eventKey, string $workerId = 'http-fast-path'): void
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT event_id, status FROM service_event_outbox WHERE source_service = ? AND idempotency_key = ? LIMIT 1"
            );
            $stmt->execute([ServiceEventOutbox::SERVICE_BILLING, $eventKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && (string) $row['status'] !== 'Delivered') {
                (new ServiceEventOutbox($this->pdo))->markDelivered((int) $row['event_id'], $workerId, 'Delivered via synchronous fast-path');
            }
        } catch (Throwable) {
            // Non-fatal when service_event_outbox does not exist in isolated unit tests.
        }
    }

    /**
     * @param list<string> $feeNames
     * @param array{webhook_done:bool,email_done:bool} $channelState
     */
    public function upsertDurableRetryOutbox(
        int $studentId,
        int $billingId,
        string $ay,
        string $sem,
        string $termLabel,
        string $addedAmount,
        ?string $remainingBalance,
        array $feeNames,
        bool $isMidTerm,
        int $runId,
        string $eventKey,
        array $channelState
    ): bool {
        try {
            $outbox = new ServiceEventOutbox($this->pdo);
            $student = $this->loadStudent($studentId);
            $studentNumber = trim((string) ($student['student_number'] ?? ''));
            $addedExact = self::normalizeDecimal($addedAmount);
            $resolvedTerm = trim($termLabel);
            $remainingExact = $this->resolveAuthoritativeRemaining($billingId, $remainingBalance, $addedExact, $resolvedTerm);
            $payload = [
                'student_id' => $studentId,
                'student_number' => $studentNumber,
                'billing_id' => $billingId,
                'academic_year' => $ay,
                'semester' => $sem,
                'term_label' => $resolvedTerm !== '' ? $resolvedTerm : 'current term',
                'amount' => $addedExact,
                'added_amount' => $addedExact,
                'remaining_balance' => $remainingExact,
                'fee_names' => self::cleanFeeNames($feeNames),
                'is_mid_term' => $isMidTerm,
                'run_id' => $runId,
                'event_key' => $eventKey,
                '_channel_state' => $channelState,
            ];
            $pub = $outbox->publish(
                ServiceEventOutbox::SERVICE_BILLING,
                ServiceEventOutbox::EVENT_BILLING_NOTIFICATION,
                $eventKey,
                'billing',
                (string) $billingId,
                $payload
            );
            if ($pub['duplicate'] && (string) $pub['status'] !== 'Delivered') {
                $outbox->updatePayload((int) $pub['event_id'], $payload);
            }
            return !$pub['duplicate'];
        } catch (Throwable) {
            return false;
        }
    }

    public function isSmtpConfigured(): bool
    {
        self::ensureMailHelperLoaded();

        foreach ([
            getenv('SMS2_SMTP_HOST'),
            $_ENV['SMS2_SMTP_HOST'] ?? null,
            $_SERVER['SMS2_SMTP_HOST'] ?? null,
        ] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return true;
            }
        }

        if (function_exists('smsMailSetting')) {
            try {
                return trim(smsMailSetting('smtp_host', '')) !== '';
            } catch (Throwable) {
                return false;
            }
        }
        return false;
    }

    private static function ensureMailHelperLoaded(): void
    {
        if (function_exists('smsSendMail') && function_exists('smsMailSetting')) {
            return;
        }
        try {
            $mailHelper = dirname(__DIR__, 3) . '/includes/mail.php';
            if (is_file($mailHelper)) {
                require_once $mailHelper;
            }
        } catch (Throwable) {
            // Non-fatal when Core mail dependencies are unavailable in isolated contexts.
        }
    }

    private function resolveCorePdo(): ?PDO
    {
        if ($this->corePdo instanceof PDO) {
            return $this->corePdo;
        }
        if (function_exists('db')) {
            try {
                $core = db();
                return $core instanceof PDO ? $core : null;
            } catch (Throwable) {
                return null;
            }
        }
        if ($this->lazyCorePdo instanceof PDO) {
            return $this->lazyCorePdo;
        }
        $coreDsn = trim((string) (getenv('CORE_DB_DSN') ?: ''));
        if ($coreDsn !== '') {
            try {
                $this->lazyCorePdo = new PDO(
                    $coreDsn,
                    (string) (getenv('CORE_DB_USER') ?: ''),
                    (string) (getenv('CORE_DB_PASS') ?: ''),
                    [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES => false,
                    ]
                );
                return $this->lazyCorePdo;
            } catch (Throwable) {
                return null;
            }
        }
        return null;
    }

    private static function resolvePortalLink(): string
    {
        $portalUrl = trim((string) (getenv('STUDENT_PORTAL_URL') ?: ''));
        if ($portalUrl !== '' && !preg_match('/[\r\n]/', $portalUrl)) {
            $scheme = strtolower((string) parse_url($portalUrl, PHP_URL_SCHEME));
            if (in_array($scheme, ['http', 'https'], true) && filter_var($portalUrl, FILTER_VALIDATE_URL) !== false) {
                return rtrim($portalUrl, '/') . '/payment/index.php';
            }
        }
        $base = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '';
        return $base . '/modules/student-portal/pages/account-balance.php';
    }

    private function buildMessageBody(
        bool $isMidTermAppend,
        string $termText,
        string $feeSummary,
        string $addedPeso,
        string $remainingPeso
    ): string {
        if ($isMidTermAppend) {
            if ($feeSummary !== '') {
                return sprintf(
                    'New mid-term fee (%s) of %s was added for %s. Updated remaining balance: %s.',
                    $feeSummary,
                    $addedPeso,
                    $termText,
                    $remainingPeso
                );
            }
            return sprintf(
                'A new mid-term fee of %s was added for %s. Updated remaining balance: %s.',
                $addedPeso,
                $termText,
                $remainingPeso
            );
        }

        if ($feeSummary !== '') {
            return sprintf(
                'A new billing assessment for %s (%s) totaling %s has been posted. Remaining balance: %s.',
                $termText,
                $feeSummary,
                $addedPeso,
                $remainingPeso
            );
        }
        return sprintf(
            'A new billing assessment for %s totaling %s has been posted. Remaining balance: %s.',
            $termText,
            $addedPeso,
            $remainingPeso
        );
    }

    /** @param list<string> $cleanFees */
    private function buildEventKey(
        int $billingId,
        bool $isMidTermAppend,
        string $addedExact,
        string $remainingExact,
        array $cleanFees,
        ?string $override
    ): string {
        if ($override !== null && trim($override) !== '') {
            return mb_substr(trim($override), 0, 120, 'UTF-8');
        }
        if ($isMidTermAppend) {
            $sig = substr(hash('sha256', $addedExact . '|' . $remainingExact . '|' . implode('|', $cleanFees)), 0, 16);
            return 'billing-midterm:' . $billingId . ':' . $sig;
        }
        return 'billing-posted:' . $billingId;
    }

    /**
     * @param array<int,mixed> $feeNames
     * @return list<string>
     */
    private static function cleanFeeNames(array $feeNames): array
    {
        $seen = [];
        $out = [];
        foreach ($feeNames as $raw) {
            $name = trim((string) $raw);
            if ($name === '' || isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $out[] = $name;
        }
        return $out;
    }

    /** @param list<string> $cleanFees */
    private static function summarizeFeeNames(array $cleanFees): string
    {
        $count = count($cleanFees);
        if ($count === 0) {
            return '';
        }
        if ($count <= 3) {
            return implode(', ', $cleanFees);
        }
        $extra = $count - 3;
        return implode(', ', array_slice($cleanFees, 0, 3)) . ' and ' . $extra . ' more';
    }

    private static function normalizeDecimal(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '0.00';
        }
        $centavos = PaymentMoney::signedCentavosFromDecimal($trimmed);
        return PaymentMoney::fromCentavos(max(0, $centavos))->toDecimalString();
    }
}
