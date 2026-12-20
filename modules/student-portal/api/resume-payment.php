<?php
/**
 * SMS 2 - Resume Payment API
 * 
 * Handles the "Resume Payment" button from the student payment history.
 * - Validates student ownership of the payment.
 * - Checks PayMongo session status.
 * - Redirects to active session or creates a new one if expired.
 */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../payment/config/paymongo.php';
require_once __DIR__ . '/../../payment/includes/paymongo/PayMongoService.php';
require_once __DIR__ . '/../../payment/includes/PaymentValidationService.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../../payment/includes/PaymentSafeError.php';   // D-1c security fix (frozen module)
require_once __DIR__ . '/../../payment/includes/ledger/InProcessPaymentLedger.php'; // S0-2e / S0-8 boundary fix

// Force student login
requireAuth();
$role = getCurrentUserRoleKey();
if ($role !== 'student') {
    die("Unauthorized access.");
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrfVerify()) {
    header('Location: ../pages/payment-history.php');
    exit;
}

$studentUserId = $_SESSION['user_id'];
$paymentId = $_POST['id'] ?? null;

if (!$paymentId) {
    die("Invalid request. Missing payment ID.");
}

try {
    // 1. Establish connection to payment_db
    require_once __DIR__ . '/../../payment/database/db_connect.php';
    global $pdo;

    // 2. Fetch the payment and validate ownership in one query
    $stmt = $pdo->prepare("
        SELECT p.*, s.user_id 
        FROM payments p
        JOIN students s ON p.student_id = s.student_id
        WHERE p.payment_id = :payment_id
    ");
    $stmt->execute([':payment_id' => $paymentId]);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$payment) {
        die("Payment record not found.");
    }

    // 3. Security: Validate ownership
    if ($payment['user_id'] != $studentUserId) {
        die("Unauthorized access. This payment does not belong to your account.");
    }

    // 3.5. State Validation: Must be Pending
    if ($payment['payment_status'] !== 'Pending') {
        die("Only Pending payments can be resumed. Current status: " . htmlspecialchars($payment['payment_status']));
    }

    // 4. Validate internal payment status
    if ($payment['payment_status'] !== 'Pending') {
        echo "<script>alert('This payment is no longer pending (Current Status: " . htmlspecialchars($payment['payment_status']) . ").'); window.location.href='../pages/payment-history.php';</script>";
        exit;
    }

    if ($payment['payment_channel'] === 'QRPh') {
        $paymentIntentId = $payment['payment_intent_id'];
        if (!$paymentIntentId) {
            die("Invalid payment record: Missing payment intent reference.");
        }

        if (empty($payment['expires_at']) || strtotime($payment['expires_at']) <= time()) {
            $ledger = new InProcessPaymentLedger($pdo);
            $pdo->beginTransaction();
            try {
                $ledger->changePendingStatus(new PendingStatusChangeCommand(
                    PendingStatusChangeCommand::MARK_EXPIRED_BY_ID,
                    (int) $paymentId
                ));
                $pdo->commit();
            } catch (Throwable $expireErr) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $expireErr;
            }
            die("This QR payment has expired. Please start a new payment attempt.");
        }

        $payMongo = new PayMongoService();
        $intentData = $payMongo->getPaymentIntent($paymentIntentId);
        $payMongoStatus = $intentData['data']['attributes']['status'] ?? 'unknown';

        if ($payMongoStatus === 'succeeded') {
            echo "<script>alert('This payment is already paid.'); window.location.href='../pages/payment-history.php';</script>";
            exit;
        }

        $qrImage = $intentData['data']['attributes']['next_action']['code']['image_url'] ?? null;

        if (!$qrImage) {
            die("Failed to retrieve QR image from PayMongo attachment response.");
        }

        // Redirect to the dedicated UI page for QR display
        header("Location: ../pages/resume-qr.php?id=" . urlencode($paymentId));
        exit;
    }

    $checkoutSessionId = $payment['checkout_session_id'];
    if (!$checkoutSessionId) {
        die("Invalid payment record: Missing checkout session reference.");
    }

    // 5. Check PayMongo Session Status
    $payMongo = new PayMongoService();
    require_once __DIR__ . '/../../payment/includes/PaymentChannelService.php';
    $channelService = new PaymentChannelService($pdo);
    $env = $channelService->getActiveEnvironment();
    if (($payment['gateway_environment'] ?? null) !== $env || $env !== 'test') {
        throw new RuntimeException('This hosted checkout belongs to a different or unsupported payment environment.');
    }
    $sessionData = $payMongo->getCheckoutSession($checkoutSessionId);
    
    $payMongoStatus = $sessionData['data']['attributes']['status'] ?? 'unknown';
    $checkoutUrl = $sessionData['data']['attributes']['checkout_url'] ?? null;

    if ($payMongoStatus === 'active' && $checkoutUrl) {
        $checkoutParts = parse_url((string) $checkoutUrl);
        if (!is_array($checkoutParts)
            || strtolower((string) ($checkoutParts['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($checkoutParts['host'] ?? '')) !== 'checkout.paymongo.com') {
            throw new RuntimeException('PayMongo returned an invalid checkout URL.');
        }
        // Session is still active. Safely redirect back.
        header("Location: " . $checkoutUrl);
        exit;
    } else {
        if ($payMongoStatus !== 'expired') {
            throw new RuntimeException('PayMongo has not confirmed that this checkout session is expired.');
        }
        // Session has expired or is no longer active. We need to create a new checkout attempt.
        // We will reuse the internal `payment_id` but update its `checkout_session_id`.
        
        $amount = (float) $payment['amount'];
        $checkoutTotal = (float) ($payment['checkout_total'] ?? $payment['amount']);
        $description = "Resume Payment for Ref: " . $payment['reference_number'];
        $referenceNumber = $payment['reference_number'] . '_' . time(); // Append time to prevent idempotency collision on PayMongo side for the same reference if it strictly checks it.
        
        $successUrl = BASE_URL . "/modules/student-portal/pages/payment-success.php?ref=" . urlencode($referenceNumber);
        $cancelUrl = BASE_URL . "/modules/student-portal/pages/payment-history.php?cancel=1";
        
        // Reverse-map DB channel to internal code
        $reverseDbChannelMap = [
            'GCash' => 'gcash',
            'Maya' => 'maya',
            'Visa' => 'card',
        ];
        $internalCode = $reverseDbChannelMap[$payment['payment_channel']] ?? null;
        if ($internalCode === null) {
            throw new RuntimeException('This payment channel cannot be resumed through hosted checkout.');
        }

        // Revalidate the Payment against Current DB Rules (Phase 12 logic)
        $validationService = new PaymentValidationService($pdo);
        $validation = $validationService->validatePaymentRequest(
            $payment['student_id'], 
            $payment['billing_id'], 
            $amount, 
            $internalCode, 
            $payment['allocation_context'], 
            $payment['billing_item_id']
        );

        if (!$validation['valid']) {
            echo "<script>alert('Unable to resume this payment: " . addslashes($validation['error']) . "'); window.location.href='../pages/payment-history.php';</script>";
            exit;
        }

        if (!$channelService->isChannelAvailable($payMongo, $env, $internalCode)) {
            echo "<script>alert('Sorry, the payment method you originally chose is currently disabled. Please start a new payment.'); window.location.href='../pages/payment-history.php';</script>";
            exit;
        }

        // Map to exact PayMongo identifier
        $payMongoTypeMap = [
            'gcash' => 'gcash',
            'maya'  => 'paymaya',
            'card'  => 'card',
            'qrph'  => 'qrph'
        ];
        $pmType = $payMongoTypeMap[$internalCode] ?? $internalCode;

        $newSession = $payMongo->createCheckoutSession(
            $checkoutTotal,
            $description, 
            $referenceNumber, 
            $successUrl, 
            $cancelUrl, 
            [$pmType]
        );

        $newCheckoutSessionId = (string) ($newSession['data']['id'] ?? '');
        $newCheckoutUrl = (string) ($newSession['data']['attributes']['checkout_url'] ?? '');
        $newIntentId = $newSession['data']['attributes']['payment_intent']['id']
            ?? $newSession['data']['attributes']['payment_intent_id']
            ?? null;
        $newCheckoutParts = parse_url((string) $newCheckoutUrl);
        if ($newCheckoutSessionId === '' || !is_array($newCheckoutParts)
            || strtolower((string) ($newCheckoutParts['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($newCheckoutParts['host'] ?? '')) !== 'checkout.paymongo.com') {
            throw new RuntimeException('PayMongo returned an invalid checkout URL.');
        }

        // Update the internal Pending payment record through the Ledger contract (S0-2e / S0-8)
        $ledger = new InProcessPaymentLedger($pdo);
        $pdo->beginTransaction();
        try {
            $updated = $ledger->changePendingStatus(new PendingStatusChangeCommand(
                PendingStatusChangeCommand::REPLACE_CHECKOUT_SESSION,
                (int) $paymentId,
                $newCheckoutSessionId,
                null,
                is_string($newIntentId) && $newIntentId !== '' ? $newIntentId : null,
                null,
                $referenceNumber
            ));
            if ($updated !== 1) {
                throw new RuntimeException('Payment attempt is no longer Pending and cannot be resumed.');
            }
            $pdo->commit();
        } catch (Throwable $replaceErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $replaceErr;
        }

        // Redirect to the newly created checkout session
        header("Location: " . $newCheckoutUrl);
        exit;
    }

} catch (Throwable $e) {
    // D-1c: never the raw exception text (it can carry PayMongo or database details). Generic message with a
    // reference for the student; full detail in the server log under the same correlation id.
    die(PaymentSafeError::studentTextFailure($e, 'student-resume-payment', 'Error processing resume payment'));
}

