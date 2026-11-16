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
require_once ROOT_PATH . '/modules/payment/includes/PaymentAllocationService.php';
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
        $paymongoAmount = $eventData['attributes']['amount'] ?? 0;
        $paymongoAmountDec = $paymongoAmount / 100;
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
        $paymongoAmountDec = $paymongoAmount / 100;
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

            if ($activeMode === 'test' && $failedPayment
                && in_array((string) $failedPayment['payment_channel'], ['QRPh', 'GCash', 'Maya', 'Visa'], true)) {
                $stmt = $pdo->prepare(
                    "UPDATE payments
                     SET remarks = CASE
                         WHEN COALESCE(remarks, '') LIKE '%[PayMongo test attempt failed]%' THEN remarks
                         ELSE CONCAT(COALESCE(remarks, ''), ' [PayMongo test attempt failed]')
                     END
                     WHERE payment_id = :payment_id
                       AND payment_status = 'Pending'"
                );
                $stmt->execute([':payment_id' => $failedPayment['payment_id']]);
                echo json_encode(['success' => true, 'message' => 'Test payment attempt failure noted; checkout remains available for retry']);
                exit;
            }

            $stmt = $pdo->prepare("UPDATE payments SET payment_status = 'Failed' WHERE payment_intent_id = :pi_id AND payment_status = 'Pending'");
            $stmt->execute([':pi_id' => $paymentIntentId]);
        }
        echo json_encode(['success' => true, 'message' => 'Payment marked failed']);
        exit;

    } elseif (in_array($eventType, ['qrph.expired', 'qr.expired'], true)) {
        $paymentIntentId = $eventData['attributes']['payment_intent_id'] ?? $eventData['id'] ?? '';
        if ($paymentIntentId) {
            $hasPaymentMethodColumn = (bool) $pdo->query("SHOW COLUMNS FROM payments LIKE 'payment_method_id'")->fetch(PDO::FETCH_ASSOC);
            $statusColumn = $pdo->query("SHOW COLUMNS FROM payments LIKE 'payment_status'")->fetch(PDO::FETCH_ASSOC);
            $supportsExpiredState = stripos((string) ($statusColumn['Type'] ?? ''), "'Expired'") !== false;
            $expiryLookup = $hasPaymentMethodColumn
                ? '(payment_intent_id = :pi_id OR payment_method_id = :pi_id)'
                : 'payment_intent_id = :pi_id';
            $expiryStatusAssignment = $supportsExpiredState ? "payment_status = 'Expired'," : '';
            $stmt = $pdo->prepare(
                "UPDATE payments
                 SET {$expiryStatusAssignment}
                     remarks = CASE
                         WHEN COALESCE(remarks, '') LIKE '%[QR Expired]%' THEN remarks
                         ELSE CONCAT(COALESCE(remarks,''), ' [QR Expired]')
                     END
                 WHERE {$expiryLookup}
                   AND gateway_environment = :event_environment
                   AND payment_status = 'Pending'"
            );
            $stmt->execute([':pi_id' => $paymentIntentId, ':event_environment' => $activeMode]);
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
            $stmtIntent = $pdo->prepare('UPDATE payments SET payment_intent_id = :intent_id WHERE payment_id = :payment_id');
            $stmtIntent->execute([':intent_id' => $paymentIntentId, ':payment_id' => $internalPayment['payment_id']]);
            $internalPayment['payment_intent_id'] = $paymentIntentId;
        }
    } elseif (strcasecmp($storedChannel, 'QRPh') !== 0) {
        throw new Exception('Payment is outside the active QR Ph or test Checkout workflow');
    }

    if (empty($internalPayment['student_id']) || empty($internalPayment['billing_id'])) {
        throw new Exception('Payment record lacks required context (student_id/billing_id)');
    }

    $expectedTotal = (float) $internalPayment['checkout_total'];
    if (abs($expectedTotal - $paymongoAmountDec) > 0.01) {
        throw new Exception("Amount mismatch. Expected: $expectedTotal, Actual: $paymongoAmountDec");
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

    $stmtUpdate = $pdo->prepare("
        UPDATE payments 
        SET payment_status = 'Verified', verified_at = CURRENT_TIMESTAMP 
        WHERE payment_id = :pid
    ");
    $stmtUpdate->execute([':pid' => $internalPayment['payment_id']]);

    // Only an explicitly LIVE online attempt may affect production billing.
    // TEST remains a verified technical transaction, while legacy/unknown
    // attempts are retained for manual reconciliation without allocation.
    $shouldAllocate = ($internalPayment['gateway_environment'] ?? null) === 'live';
    if ($shouldAllocate) {
        $allocationService = new PaymentAllocationService($pdo);
        $allocationService->allocatePayment(
            $internalPayment['payment_id'],
            $internalPayment['student_id'],
            $internalPayment['billing_id'],
            (float) $internalPayment['amount'],
            $internalPayment['allocation_context'],
            $internalPayment['billing_item_id']
        );
    }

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
                    'amount' => (float) $internalPayment['amount'],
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
            (float) $internalPayment['amount'],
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
