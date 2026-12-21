<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/bootstrap.php';
require_once __DIR__ . '/../../../modules/payment/includes/ServiceSettingsRepository.php';
require_once __DIR__ . '/../../../modules/payment/includes/paymongo/PayMongoWebhookSecurityService.php';

/**
 * Phase 6 (Integration Service — PayMongo QR Ph, Manual-Only Vision OCR, AUB CSV, HMA/BCP Registrar).
 *
 * Security & Financial Invariants:
 * - Zero hardcoded API keys or webhook secrets (env vars + S0-6 service-owned config tables only).
 * - Zero PHP floating-point arithmetic (`PaymentMoney` integer centavos only).
 * - V-01 clean: zero direct writes to `payments` or `payment_allocations`.
 * - OCR stays disabled by default and strictly manual-trigger only (never final payment proof).
 */
final class IntegrationGatewayService
{
    private const MAX_CSV_BYTES = 5242880; // 5 MB

    private readonly ServiceSettingsRepository $settings;
    private readonly ServiceEventOutbox $outbox;

    public function __construct(private readonly PDO $pdo)
    {
        $this->settings = new ServiceSettingsRepository($pdo);
        $this->outbox = new ServiceEventOutbox($pdo);
    }

    /**
     * Returns safe operational integration status without ever exposing keys or secrets.
     *
     * @return array<string,mixed>
     */
    public function getIntegrationStatus(): array
    {
        $gwEnv = strtolower(trim((string) $this->settings->get(ServiceSettingsRepository::OWNER_PAYMENT_GATEWAY, 'gateway_environment', 'test')));
        $qrphEnabled = $this->settings->get(ServiceSettingsRepository::OWNER_PAYMENT_GATEWAY, 'qrph_enabled', '0') === '1';
        $ocrEnabled = $this->settings->get(ServiceSettingsRepository::OWNER_OCR_SERVICE, 'ocr_enabled', '0') === '1';
        $ocrLimit = (int) ($this->settings->get(ServiceSettingsRepository::OWNER_OCR_SERVICE, 'ocr_monthly_limit', '1000') ?? '1000');

        return [
            'paymongo' => [
                'environment' => in_array($gwEnv, ['test', 'live'], true) ? $gwEnv : 'test',
                'qrph_enabled' => $qrphEnabled,
                'webhook_secret_configured' => $gwEnv === 'live'
                    ? (trim((string) getenv('PAYMONGO_WHSEC_LIVE')) !== '')
                    : (trim((string) getenv('PAYMONGO_WHSEC_TEST')) !== ''),
            ],
            'ocr' => [
                'enabled' => $ocrEnabled,
                'manual_trigger_only' => true,
                'monthly_limit' => $ocrLimit,
            ],
            'aub_csv' => [
                'source_of_truth' => true,
                'max_file_bytes' => self::MAX_CSV_BYTES,
            ],
            'registrar_bridge' => [
                'read_model_table' => 'students',
                'preserves_historical_financials' => true,
            ],
        ];
    }

    /**
     * Verifies PayMongo webhook HMAC signature, deduplicates by `webhook_event_id`,
     * records verified receipt in `paymongo_transactions`, and publishes `gateway.webhook.verified`
     * to `service_event_outbox`.
     *
     * @return array<string,mixed>
     */
    public function ingestPayMongoWebhook(string $rawBody, string $signatureHeader, string $correlationId): array
    {
        if (trim($rawBody) === '') {
            throw new GatewayRouteException('EMPTY_WEBHOOK_BODY', 'Webhook request body cannot be empty.', 400);
        }

        try {
            $decoded = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new GatewayRouteException('INVALID_WEBHOOK_JSON', 'Webhook body must be valid JSON.', 400);
        }
        if (!is_array($decoded)) {
            throw new GatewayRouteException('INVALID_WEBHOOK_JSON', 'Webhook body must be a JSON object.', 400);
        }

        $livemode = (bool) ($decoded['data']['attributes']['livemode'] ?? false);
        $env = $livemode ? 'live' : 'test';

        try {
            $verifier = new PayMongoWebhookSecurityService($this->pdo, $env);
            $verifier->verifySignature($signatureHeader, $rawBody);
        } catch (Throwable) {
            throw new GatewayRouteException('WEBHOOK_SIGNATURE_INVALID', 'Webhook signature verification failed.', 401);
        }

        $eventId = trim((string) ($decoded['data']['id'] ?? ''));
        $eventType = trim((string) ($decoded['data']['attributes']['type'] ?? ''));
        if ($eventId === '' || $eventType === '') {
            throw new GatewayRouteException('INVALID_WEBHOOK_EVENT', 'Webhook payload requires event id and type.', 422);
        }

        $inner = is_array($decoded['data']['attributes']['data'] ?? null) ? $decoded['data']['attributes']['data'] : [];
        $innerAttrs = is_array($inner['attributes'] ?? null) ? $inner['attributes'] : [];
        $paymongoPaymentId = trim((string) ($inner['id'] ?? '')) ?: null;
        $paymentIntentId = trim((string) ($innerAttrs['payment_intent_id'] ?? '')) ?: null;
        $checkoutSessionId = trim((string) ($innerAttrs['checkout_session_id'] ?? '')) ?: null;
        $amountCentavos = max(0, (int) ($innerAttrs['amount'] ?? 0));
        $amountDecimal = PaymentMoney::fromCentavos($amountCentavos)->toDecimalString();

        $cid = ServiceCorrelation::isValidUuidV4($correlationId)
            ? strtolower($correlationId)
            : ServiceCorrelation::generateUuidV4();

        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $dupStmt = $this->pdo->prepare(
                'SELECT paymongo_transaction_id, processing_status FROM paymongo_transactions WHERE webhook_event_id = ? LIMIT 1 FOR UPDATE'
            );
            $dupStmt->execute([$eventId]);
            $existing = $dupStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                if ($ownsTx) {
                    $this->pdo->commit();
                }
                return [
                    'webhook_event_id' => $eventId,
                    'event_type' => $eventType,
                    'environment' => $env,
                    'signature_verified' => true,
                    'duplicate' => true,
                    'paymongo_transaction_id' => (int) $existing['paymongo_transaction_id'],
                    'processing_status' => (string) $existing['processing_status'],
                ];
            }

            $this->pdo->prepare(
                "INSERT INTO paymongo_transactions (
                    checkout_session_id, payment_intent_id, paymongo_payment_id, webhook_event_id,
                    event_type, amount, convenience_fee, total_charged, signature_verified, processing_status
                 ) VALUES (?, ?, ?, ?, ?, ?, '0.00', ?, 1, 'Received')"
            )->execute([
                $checkoutSessionId,
                $paymentIntentId,
                $paymongoPaymentId,
                $eventId,
                $eventType,
                $amountDecimal,
                $amountDecimal,
            ]);
            $txId = (int) $this->pdo->lastInsertId();

            $this->outbox->publish(
                ServiceEventOutbox::SERVICE_PAYMENT_LEDGER,
                'gateway.webhook.verified',
                'paymongo-webhook:' . $eventId,
                'paymongo_webhook',
                $eventId,
                [
                    'paymongo_transaction_id' => $txId,
                    'webhook_event_id' => $eventId,
                    'event_type' => $eventType,
                    'environment' => $env,
                    'payment_intent_id' => $paymentIntentId,
                    'paymongo_payment_id' => $paymongoPaymentId,
                    'amount' => $amountDecimal,
                ],
                $cid
            );

            if ($ownsTx) {
                $this->pdo->commit();
            }

            return [
                'webhook_event_id' => $eventId,
                'event_type' => $eventType,
                'environment' => $env,
                'signature_verified' => true,
                'duplicate' => false,
                'paymongo_transaction_id' => $txId,
                'processing_status' => 'Received',
                'amount' => $amountDecimal,
            ];
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Enqueues a strictly manual Google Cloud Vision OCR job into `service_event_outbox`.
     * Refuses disabled OCR and refuses any non-manual trigger.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function enqueueManualOcrScan(array $payload, string $correlationId): array
    {
        if (($payload['manual_trigger'] ?? false) !== true) {
            throw new GatewayRouteException(
                'OCR_MANUAL_TRIGGER_REQUIRED',
                'OCR is strictly manual-trigger only; automatic scanning on receipt upload is prohibited.',
                422
            );
        }

        $concernId = (int) ($payload['concern_id'] ?? 0);
        $actorUserId = (int) ($payload['actor_user_id'] ?? 0);
        $retry = ($payload['retry'] ?? false) === true;
        if ($concernId <= 0 || $actorUserId <= 0) {
            throw new GatewayRouteException('OCR_REQUEST_INVALID', 'concern_id and actor_user_id are required.', 400);
        }

        $enabled = $this->settings->get(ServiceSettingsRepository::OWNER_OCR_SERVICE, 'ocr_enabled', '0');
        if ($enabled !== '1') {
            throw new GatewayRouteException('OCR_DISABLED', 'Google Cloud Vision OCR is currently disabled by default in ocr_service_config.', 409);
        }

        $cid = ServiceCorrelation::isValidUuidV4($correlationId)
            ? strtolower($correlationId)
            : ServiceCorrelation::generateUuidV4();

        $idemKey = $retry
            ? "ocr-manual-retry:{$concernId}:{$cid}"
            : "ocr-manual:{$concernId}";

        $pub = $this->outbox->publish(
            ServiceEventOutbox::SERVICE_EVIDENCE_OCR,
            ServiceEventOutbox::EVENT_EVIDENCE_OCR_REQUESTED,
            $idemKey,
            'payment_concern',
            (string) $concernId,
            [
                'concern_id' => $concernId,
                'actor_user_id' => $actorUserId,
                'manual_trigger' => true,
                'retry' => $retry,
                'supporting_evidence_only' => true,
            ],
            $cid
        );

        return [
            'queued' => true,
            'duplicate' => $pub['duplicate'],
            'event_id' => $pub['event_id'],
            'concern_id' => $concernId,
            'manual_trigger' => true,
            'supporting_evidence_only' => true,
            'correlation_id' => $cid,
        ];
    }

    /**
     * Validates an AUB CSV upload (UTF-8, <= 5 MB, SHA-256 duplicate file rejection against `bank_statements`,
     * header validation, and exact integer-centavo row amount validation).
     *
     * @return array<string,mixed>
     */
    public function validateAubCsvUpload(string $filename, string $csvContent): array
    {
        $cleanName = trim($filename);
        if ($cleanName === '' || !str_ends_with(strtolower($cleanName), '.csv')) {
            throw new GatewayRouteException('INVALID_CSV_FILENAME', 'Uploaded statement must be a .csv file.', 422);
        }
        $bytes = strlen($csvContent);
        if ($bytes === 0 || $bytes > self::MAX_CSV_BYTES) {
            throw new GatewayRouteException('INVALID_CSV_SIZE', 'AUB CSV file must be non-empty and at most 5 MB.', 422);
        }
        if (!mb_check_encoding($csvContent, 'UTF-8')) {
            throw new GatewayRouteException('INVALID_CSV_ENCODING', 'AUB CSV file must be valid UTF-8.', 422);
        }

        $fileHash = hash('sha256', $csvContent);
        $dupStmt = $this->pdo->prepare('SELECT id, filename, uploaded_at FROM bank_statements WHERE file_hash = ? LIMIT 1');
        $dupStmt->execute([$fileHash]);
        $dup = $dupStmt->fetch(PDO::FETCH_ASSOC);
        if ($dup) {
            throw new GatewayRouteException(
                'DUPLICATE_STATEMENT_FILE',
                'Exact duplicate AUB statement file detected (SHA-256 matches an existing import).',
                409
            );
        }

        $cleanCsv = preg_replace('/^\xEF\xBB\xBF/', '', $csvContent) ?? $csvContent;
        $lines = preg_split('/\r\n|\r|\n/', trim($cleanCsv)) ?: [];
        if (count($lines) < 2) {
            throw new GatewayRouteException('EMPTY_CSV_ROWS', 'AUB CSV file must contain a header row and at least one transaction row.', 422);
        }

        $header = array_map(static fn($h): string => strtolower(trim((string) $h)), str_getcsv($lines[0], ',', '"', '\\'));
        $amountIdx = array_search('amount', $header, true);
        $dateIdx = array_search('date', $header, true);
        if ($amountIdx === false || $dateIdx === false) {
            throw new GatewayRouteException('INVALID_CSV_HEADERS', 'AUB CSV header must include Date and Amount columns.', 422);
        }

        $validRows = 0;
        $invalidRows = 0;
        $totalCentavos = 0;
        for ($i = 1; $i < count($lines); $i++) {
            if (trim($lines[$i]) === '') {
                continue;
            }
            $cols = str_getcsv($lines[$i], ',', '"', '\\');
            $rawDate = trim((string) ($cols[$dateIdx] ?? ''));
            $rawAmt = str_replace([',', 'PHP', '₱', ' '], '', trim((string) ($cols[$amountIdx] ?? '')));
            if ($rawDate === '' || $rawAmt === '') {
                $invalidRows++;
                continue;
            }
            try {
                $money = PaymentMoney::fromDecimalString($rawAmt);
                $totalCentavos += $money->toCentavos();
                $validRows++;
            } catch (Throwable) {
                $invalidRows++;
            }
        }

        if ($validRows === 0) {
            throw new GatewayRouteException('NO_VALID_CSV_ROWS', 'No valid bank transaction rows were found in the AUB CSV.', 422);
        }

        return [
            'filename' => $cleanName,
            'file_hash' => $fileHash,
            'size_bytes' => $bytes,
            'valid_rows' => $validRows,
            'invalid_rows' => $invalidRows,
            'total_centavos' => $totalCentavos,
            'total_amount' => PaymentMoney::fromCentavos($totalCentavos)->toDecimalString(),
        ];
    }

    /**
     * HMA / BCP Registrar Data Bridge Sync: upserts `students` read model while preserving
     * all historical financial tables untouched.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function syncRegistrarStudent(array $body, string $correlationId): array
    {
        $studentNumber = trim((string) ($body['student_number'] ?? ''));
        $fullName = trim((string) ($body['full_name'] ?? ''));
        $program = trim((string) ($body['program_code'] ?? $body['course'] ?? ''));
        $yearLevel = trim((string) ($body['year_level'] ?? ''));
        $status = trim((string) ($body['enrollment_status'] ?? 'Enrolled'));

        if ($studentNumber === '' || $fullName === '' || $program === '' || !in_array($yearLevel, ['1', '2', '3', '4'], true)) {
            throw new GatewayRouteException('INVALID_STUDENT_PAYLOAD', 'student_number, full_name, program_code, and valid year_level (1-4) are required.', 422);
        }
        if (!in_array($status, ['Enrolled', 'Not Enrolled', 'Graduated', 'Dropped'], true)) {
            throw new GatewayRouteException('INVALID_ENROLLMENT_STATUS', 'enrollment_status must be Enrolled, Not Enrolled, Graduated, or Dropped.', 422);
        }

        $cid = ServiceCorrelation::isValidUuidV4($correlationId)
            ? strtolower($correlationId)
            : ServiceCorrelation::generateUuidV4();

        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare('SELECT student_id FROM students WHERE student_number = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$studentNumber]);
            $existingId = $stmt->fetchColumn();

            if ($existingId !== false) {
                $studentId = (int) $existingId;
                $this->pdo->prepare(
                    'UPDATE students SET full_name = ?, course = ?, year_level = ?, status = ? WHERE student_id = ?'
                )->execute([$fullName, $program, $yearLevel, $status, $studentId]);
                $action = 'updated';
            } else {
                $userId = max(0, (int) ($body['user_id'] ?? 0));
                $this->pdo->prepare(
                    'INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (?, ?, ?, ?, ?, ?)'
                )->execute([$userId, $studentNumber, $fullName, $program, $yearLevel, $status]);
                $studentId = (int) $this->pdo->lastInsertId();
                $action = 'created';
            }

            $this->outbox->publish(
                ServiceEventOutbox::SERVICE_BILLING,
                'registrar.student.synced',
                "registrar-sync:{$studentNumber}:{$cid}",
                'student',
                (string) $studentId,
                [
                    'action' => $action,
                    'student_id' => $studentId,
                    'student_number' => $studentNumber,
                    'program_code' => $program,
                    'year_level' => $yearLevel,
                    'enrollment_status' => $status,
                ],
                $cid
            );

            if ($ownsTx) {
                $this->pdo->commit();
            }

            return [
                'action' => $action,
                'student_id' => $studentId,
                'student_number' => $studentNumber,
                'enrollment_status' => $status,
                'synced_at_utc' => gmdate('c'),
            ];
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
