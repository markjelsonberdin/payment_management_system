<?php
/**
 * SMS 2 - PayMongo Webhook Endpoint
 * 
 * Handles incoming webhooks from PayMongo and processes 
 * the automated payment verification and allocation securely.
 */

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/modules/payment/database/db_connect.php';
require_once ROOT_PATH . '/modules/payment/includes/paymongo/PayMongoWebhookSecurityService.php';
// S0-2a: the webhook no longer writes `payments` itself. Posting and Pending-only status changes go through
// the Ledger contract (BOUNDARY_VIOLATIONS V-01, DATA_OWNERSHIP_MATRIX R1). The Ledger runs inside this
// script's own transactions, so the transaction scope and the lock order are the same as before.
require_once ROOT_PATH . '/modules/payment/includes/ledger/InProcessPaymentLedger.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesCatalogMutationInfrastructure.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentNotificationService.php';

ini_set('display_errors', 0);
error_reporting(E_ALL);
header('Content-Type: application/json');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception("Invalid request method");
    }

    $rawPayload = file_get_contents('php://input');
    $signatureHeader = $_SERVER['HTTP_PAYMONGO_SIGNATURE'] ?? '';

    $payload = json_decode($rawPayload, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception("Invalid JSON payload");
    }

    // Select the signing secret from the event environment. The payload is
    // still untrusted until the matching signature is verified below.
    $payloadEnv = !empty(
        $payload['data']['attributes']['livemode']
        ?? $payload['data']['attributes']['data']['attributes']['livemode']
        ?? $payload['attributes']['livemode']
        ?? false
    ) ? 'live' : 'test';
    $securityService = new PayMongoWebhookSecurityService($pdo, $payloadEnv);
    $securityService->verifySignature($signatureHeader, $rawPayload);
    $activeMode = $payloadEnv;

    // PayMongo normally wraps the resource in an event envelope. Some
    // delivery views/retries can provide the payment resource directly.
    $eventType = $payload['data']['attributes']['type'] ?? '';
    $eventData = $payload['data']['attributes']['data'] ?? [];
    $webhookEventId = (string) ($payload['data']['id'] ?? '');
    if ($eventType === '' && ($payload['type'] ?? '') === 'payment') {
        $eventType = (($payload['attributes']['status'] ?? '') === 'paid')
            ? 'payment.paid'
            : 'payment.' . (string) ($payload['attributes']['status'] ?? 'unknown');
        $eventData = $payload;
    }
    
    // Handle different event types
    $isCheckoutSessionPaid = $eventType === 'checkout_session.payment.paid';
    if ($eventType === 'payment.paid') {
        $paymentIntentId = $eventData['attributes']['payment_intent_id'] ?? '';
        // PayMongo sends the amount in integer centavos. It stays an integer (no "/ 100" float any more).
        $paymongoAmount = $eventData['attributes']['amount'] ?? 0;
        $paymongoCurrency = $eventData['attributes']['currency'] ?? '';

        if (empty($paymentIntentId)) {
            // Fallback: check metadata if payment_intent_id is not directly exposed
            $paymentIntentId = $eventData['attributes']['metadata']['payment_intent_id'] ?? '';
        }
        
        if (empty($paymentIntentId)) throw new Exception("Missing payment_intent_id in payment.paid event");

        $stmt = $pdo->prepare("SELECT * FROM payments WHERE payment_intent_id = :pi_id");
        $stmt->execute([':pi_id' => $paymentIntentId]);
        $internalPayment = $stmt->fetch(PDO::FETCH_ASSOC);

    } elseif ($isCheckoutSessionPaid) {
        $sessionId = (string) ($eventData['id'] ?? '');
        $sessionAttributes = is_array($eventData['attributes'] ?? null) ? $eventData['attributes'] : [];
        $paidPayment = null;
        foreach (($sessionAttributes['payments'] ?? []) as $sessionPayment) {
            if (($sessionPayment['attributes']['status'] ?? '') === 'paid') {
                $paidPayment = $sessionPayment;
                break;
            }
        }
        if ($sessionId === '' || $paidPayment === null) {
            throw new Exception('Checkout Session event lacks a matching paid resource');
        }
        $paidAttributes = is_array($paidPayment['attributes'] ?? null) ? $paidPayment['attributes'] : [];
        if ((array_key_exists('livemode', $sessionAttributes)
                && (bool) $sessionAttributes['livemode'] !== ($payloadEnv === 'live'))
            || (array_key_exists('livemode', $paidAttributes)
                && (bool) $paidAttributes['livemode'] !== ($payloadEnv === 'live'))) {
            throw new Exception('Checkout Session resource environment does not match its signed event');
        }
        $paymentIntentId = (string) ($paidAttributes['payment_intent_id']
            ?? $sessionAttributes['payment_intent']['id']
            ?? '');
        $paymongoAmount = $paidAttributes['amount'] ?? 0;
        $paymongoCurrency = $paidAttributes['currency'] ?? '';
        $sourceType = (string) ($paidAttributes['source']['type'] ?? '');
        $stmt = $pdo->prepare('SELECT * FROM payments WHERE checkout_session_id = :session_id LIMIT 1');
        $stmt->execute([':session_id' => $sessionId]);
        $internalPayment = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$internalPayment) {
            throw new Exception('No internal payment record matches the Checkout Session');
        }
    } elseif ($eventType === 'payment.failed') {
        $paymentIntentId = $eventData['attributes']['payment_intent_id'] ?? '';
        if ($paymentIntentId) {
            // QR Ph sandbox can emit payment.failed as soon as a real wallet
            // rejects its test-only QR. That event must not stop an otherwise
            // valid QR before the configured expiry. QR expiry is enforced by
            // the status endpoint; a verified payment still uses payment.paid.
            // Other payment channels continue to treat payment.failed as final.
            $stmt = $pdo->prepare(
                "SELECT payment_id, payment_channel, gateway_environment
                 FROM payments
                 WHERE payment_intent_id = :pi_id
                 LIMIT 1"
            );
            $stmt->execute([':pi_id' => $paymentIntentId]);
            $failedPayment = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($failedPayment && (string) ($failedPayment['gateway_environment'] ?? '') !== $activeMode) {
                echo json_encode(['success' => true, 'message' => 'Payment failure event ignored for a different environment']);
                exit;
            }

            // S0-2a: each status write below is one statement, as before. The Ledger refuses to run without a
            // transaction, so it is wrapped in its own short transaction; the committed result is the same as
            // the old single auto-committed UPDATE. Only rows still Pending change (out-of-order safe).
            $ledger = new InProcessPaymentLedger($pdo);
            if ($activeMode === 'test' && $failedPayment
                && in_array((string) $failedPayment['payment_channel'], ['QRPh', 'GCash', 'Maya', 'Visa'], true)) {
                $pdo->beginTransaction();
                $ledger->changePendingStatus(new PendingStatusChangeCommand(
                    PendingStatusChangeCommand::NOTE_TEST_ATTEMPT_FAILED,
                    (int) $failedPayment['payment_id']
                ));
                $pdo->commit();
                echo json_encode(['success' => true, 'message' => 'Test payment attempt failure noted; checkout remains available for retry']);
                exit;
            }

            $pdo->beginTransaction();
            $ledger->changePendingStatus(new PendingStatusChangeCommand(
                PendingStatusChangeCommand::MARK_FAILED,
                null,
                (string) $paymentIntentId
            ));
            $pdo->commit();
        }
        echo json_encode(['success' => true, 'message' => 'Payment marked failed']);
        exit;

    } elseif (in_array($eventType, ['qrph.expired', 'qr.expired'], true)) {
        $paymentIntentId = $eventData['attributes']['payment_intent_id'] ?? $eventData['id'] ?? '';
        if ($paymentIntentId) {
            // S0-2a: same Pending-only expiry, same environment check, now inside the Ledger.
            $pdo->beginTransaction();
            (new InProcessPaymentLedger($pdo))->changePendingStatus(new PendingStatusChangeCommand(
                PendingStatusChangeCommand::MARK_EXPIRED,
                null,
                (string) $paymentIntentId,
                $activeMode
            ));
            $pdo->commit();
        }
        echo json_encode(['success' => true, 'message' => 'QR Ph expired noted']);
        exit;

    } else {
        echo json_encode(['success' => true, 'message' => 'Event ignored']);
        exit;
    }

    if (!$internalPayment) {
        throw new Exception("No internal payment record found");
    }

    if (strtoupper((string) $paymongoCurrency) !== 'PHP') {
        throw new Exception("Unsupported or missing payment currency");
    }

    // Payment verification, allocation, and webhook idempotency are one Payment DB transaction.
    $pdo->beginTransaction();

    // Re-read the record under a row lock. This prevents concurrent PayMongo
    // retries from observing the same Pending payment and allocating it twice.
    $stmtLockedPayment = $pdo->prepare('SELECT * FROM payments WHERE payment_id = :payment_id FOR UPDATE');
    $stmtLockedPayment->execute([':payment_id' => $internalPayment['payment_id']]);
    $internalPayment = $stmtLockedPayment->fetch(PDO::FETCH_ASSOC);

    if (!$internalPayment) {
        throw new Exception('Payment record disappeared before verification');
    }

    if ($internalPayment['payment_status'] === 'Verified') {
        $pdo->rollBack();
        echo json_encode(['success' => true, 'message' => 'Already verified']);
        exit;
    }
    if (!in_array($internalPayment['payment_status'], ['Pending', 'Expired'], true)) {
        throw new Exception('Payment record is in an unexpected state: ' . $internalPayment['payment_status']);
    }
    // S0-2a follow-up A: the reference number is the Ledger's idempotency key. An attempt without one (NULL or
    // blank; UNIQUE allows many NULLs) is refused here, before this request writes anything.
    if (trim((string) ($internalPayment['reference_number'] ?? '')) === '') {
        throw new Exception('Payment attempt has no reference number');
    }

    // A payment with no recorded environment cannot be confirmed by any webhook.
    if ((string) ($internalPayment['gateway_environment'] ?? '') !== $payloadEnv) {
        throw new Exception('Payment environment does not match webhook environment');
    }

    $storedChannel = (string) ($internalPayment['payment_channel'] ?? '');
    if ((string) ($internalPayment['transaction_type'] ?? '') !== 'Online') {
        throw new Exception('Payment is outside the online workflow');
    }
    if ($isCheckoutSessionPaid) {
        $expectedSourceByChannel = ['GCash' => 'gcash', 'Maya' => 'paymaya', 'Visa' => 'card'];
        if ($payloadEnv !== 'test'
            || ($internalPayment['gateway_environment'] ?? null) !== 'test'
            || !isset($expectedSourceByChannel[$storedChannel])
            || $sourceType !== $expectedSourceByChannel[$storedChannel]) {
            throw new Exception('Checkout Session is outside the allowed test payment workflow');
        }
        if (!hash_equals((string) ($internalPayment['checkout_session_id'] ?? ''), (string) ($eventData['id'] ?? ''))) {
            throw new Exception('Checkout Session ID does not match the pending payment');
        }
        $eventReference = (string) ($sessionAttributes['reference_number'] ?? '');
        if ($eventReference === '' || !hash_equals((string) ($internalPayment['reference_number'] ?? ''), $eventReference)) {
            throw new Exception('Checkout Session reference does not match the pending payment');
        }
        if ($paymentIntentId !== '') {
            // Hosted Checkout may create a fresh Payment Intent after a failed
            // attempt. The session ID and reference bind this event to the
            // internal attempt; store the latest intent after those checks.
            // S0-2a: same write, same point in the transaction, now done by the Ledger.
            (new InProcessPaymentLedger($pdo))->changePendingStatus(new PendingStatusChangeCommand(
                PendingStatusChangeCommand::ATTACH_PROVIDER_INTENT,
                (int) $internalPayment['payment_id'],
                (string) $paymentIntentId
            ));
            $internalPayment['payment_intent_id'] = $paymentIntentId;
        }
    } elseif (strcasecmp($storedChannel, 'QRPh') !== 0) {
        throw new Exception('Payment is outside the active QR Ph or test Checkout workflow');
    }

    if (empty($internalPayment['student_id']) || empty($internalPayment['billing_id'])) {
        throw new Exception('Payment record lacks required context (student_id/billing_id)');
    }

    // S0-2a: the authorized total is compared in integer centavos, exactly. The old float check
    // (abs(a - b) > 0.01) could let a 1-centavo difference through, depending on float rounding.
    $paymongoAmountCentavos = (is_int($paymongoAmount) || (is_string($paymongoAmount) && ctype_digit($paymongoAmount)))
        ? (int) $paymongoAmount
        : 0;
    $expectedTotalCentavos = $internalPayment['checkout_total'] !== null
        ? LedgerMoney::storedToCentavos((string) $internalPayment['checkout_total'])
        : -1;
    if ($paymongoAmountCentavos <= 0 || $paymongoAmountCentavos !== $expectedTotalCentavos) {
        throw new Exception('Amount mismatch between the PayMongo charge and the checkout_total of the payment attempt.');
    }

    // PayMongo event IDs are unique in Payment DB. The row lock remains the
    // fallback for resource-shaped deliveries which do not carry an event ID.
    if ($webhookEventId !== '') {
        $stmtEvent = $pdo->prepare(
            "INSERT IGNORE INTO paymongo_transactions
                (payment_id, checkout_session_id, payment_intent_id, webhook_event_id, event_type,
                 amount, convenience_fee, total_charged, signature_verified, processing_status)
             VALUES
                (:payment_id, :checkout_session_id, :payment_intent_id, :webhook_event_id, :event_type,
                 :amount, :convenience_fee, :total_charged, 1, 'Processing')"
        );
        $stmtEvent->execute([
            ':payment_id' => $internalPayment['payment_id'],
            ':checkout_session_id' => $internalPayment['checkout_session_id'] ?? null,
            ':payment_intent_id' => $internalPayment['payment_intent_id'] ?? null,
            ':webhook_event_id' => $webhookEventId,
            ':event_type' => $eventType,
            ':amount' => $internalPayment['amount'],
            ':convenience_fee' => $internalPayment['processing_fee'] ?? 0,
            ':total_charged' => $internalPayment['checkout_total'],
        ]);

        if ($stmtEvent->rowCount() !== 1) {
            $pdo->rollBack();
            echo json_encode(['success' => true, 'message' => 'Webhook event already processed']);
            exit;
        }
    }

    // Handle expiry/late-payment policy after authentication and validation.
    $paymentExpiresAt = !empty($internalPayment['expires_at'])
        ? $internalPayment['expires_at']
        : (!empty($internalPayment['created_at']) ? date('Y-m-d H:i:s', strtotime($internalPayment['created_at']) + 600) : null);
    if ($paymentExpiresAt !== null && time() > strtotime($paymentExpiresAt)) {
        error_log('Late PayMongo webhook reconciliation detected; payment was confirmed after expiry.');
    }

    // S0-2a: post through the Ledger, inside this same transaction. The Ledger sets the payment to Verified
    // and allocates it. As before, only an explicitly LIVE online attempt may affect production billing; a
    // TEST attempt stays a verified technical transaction without allocation. The idempotency key is the
    // attempt's reference number (payments.reference_number is UNIQUE): a second post of the same attempt
    // can only replay the first result, never post twice.
    $posting = (new InProcessPaymentLedger($pdo))->postPayment(new PostPaymentCommand(
        PostPaymentCommand::SOURCE_GATEWAY,
        $internalPayment['reference_number'] ?? null,   // NULL or blank is refused by the command (follow-up A)
        (int) $internalPayment['student_id'],
        (int) $internalPayment['billing_id'],
        (string) $internalPayment['amount'],          // DECIMAL string from MariaDB, never float
        $paymongoAmountCentavos
    ));
    if ($posting->replayed) {
        // Cannot normally happen: the Verified check above already answered under the same row lock.
        // Kept so a replay can never write a second audit row or notification.
        $pdo->rollBack();
        echo json_encode(['success' => true, 'message' => 'Already verified']);
        exit;
    }
    $shouldAllocate = $posting->allocationApplied;

    if ($webhookEventId !== '') {
        $stmtProcessed = $pdo->prepare(
            "UPDATE paymongo_transactions
             SET processing_status = 'Processed', processed_at = CURRENT_TIMESTAMP
             WHERE webhook_event_id = :webhook_event_id"
        );
        $stmtProcessed->execute([':webhook_event_id' => $webhookEventId]);
    }


    if ($shouldAllocate) {
        $auditCorrelationId = CatalogCorrelationId::generate();
        $auditRequest = [
            'payment_id' => (int) $internalPayment['payment_id'],
            'payment_intent_id' => (string) ($internalPayment['payment_intent_id'] ?? ''),
            'webhook_event_id' => $webhookEventId,
            'environment' => 'live',
        ];
        (new PaymentAuditOutboxService($pdo))->insertPending(
            $auditCorrelationId,
            CatalogCanonicalJson::fingerprint($auditRequest),
            [
                'action' => 'PAYMONGO_LIVE_PAYMENT_SETTLED',
                'module_key' => 'payment',
                'entity_type' => 'payment',
                'entity_id' => (int) $internalPayment['payment_id'],
                'detail' => 'Authenticated PayMongo QR Ph payment verified and allocated.',
                'before_state' => ['payment_status' => (string) $internalPayment['payment_status']],
                'after_state' => [
                    'payment_status' => 'Verified',
                    'allocation_applied' => true,
                    'environment' => 'live',
                    'channel' => 'QRPh',
                    // S0-2b (S0-2a decision 5): DECIMAL string from the stored value, never float.
                    'amount' => LedgerMoney::fromCentavos(LedgerMoney::storedToCentavos((string) $internalPayment['amount'])),
                ],
                'actor_user_name' => 'PayMongo Webhook',
                'actor_role_key' => 'payment_provider',
            ],
            ['payment_id' => (int) $internalPayment['payment_id'], 'settlement' => 'verified_and_allocated']
        );
    }

    $pdo->commit();
    if ($shouldAllocate) {
        (new PaymentNotificationService($pdo))->notifyVerifiedPayment(
            (int) $internalPayment['student_id'],
            (int) $internalPayment['payment_id'],
            LedgerMoney::fromCentavos(LedgerMoney::storedToCentavos((string) $internalPayment['amount'])),   // S0-2b: DECIMAL string
            (string) ($internalPayment['payment_channel'] ?? 'Online payment'),
            (string) ($internalPayment['reference_number'] ?? $internalPayment['checkout_session_id'] ?? '')
        );
    }
    echo json_encode([
        'success' => true,
        'message' => $shouldAllocate
            ? 'LIVE payment successfully verified and allocated'
            : 'Payment verified for audit; production allocation was not applied',
    ]);

} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('PayMongo webhook processing failed: ' . get_class($e));
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Webhook processing failed']);
}
