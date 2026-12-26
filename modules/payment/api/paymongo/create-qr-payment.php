<?php
/**
 * SMS 2 - API Endpoint: Create PayMongo online payment
 * Uses Payment Intents for QR Ph and Hosted Checkout for sandbox wallet/card methods.
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once __DIR__ . '/../../../../includes/authentication.php';
require_once __DIR__ . '/../../../../includes/security.php';

header('Content-Type: application/json');

$qrExpirySeconds = 10 * 60;
$qrExpiryMinutes = 10;
$paymentChannelLabels = ['card' => 'Visa', 'gcash' => 'GCash', 'maya' => 'Maya', 'qrph' => 'QRPh'];

$providerStage = 'bootstrap';
try {

// 1. Security Check
if (!isAuthenticated()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'AUTHENTICATION_REQUIRED']);
    exit;
}

if (getCurrentUserRoleKey() !== 'student' || !userCanAccessModule('student_portal')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'STUDENT_PORTAL_ACCESS_REQUIRED']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);

// 1.5 CSRF Validation
requireCsrfJson($input);

require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/paymongo/PayMongoService.php';
require_once __DIR__ . '/../../includes/PaymentValidationService.php';
require_once __DIR__ . '/../../includes/ConvenienceFeeService.php';
require_once __DIR__ . '/../../includes/PaymentChannelService.php';
require_once __DIR__ . '/../../includes/PaymentMoney.php';
require_once __DIR__ . '/../../includes/ServiceSettingsRepository.php';
require_once __DIR__ . '/../../includes/ledger/InProcessPaymentLedger.php';

// 1.6 Rate Limiting (5 requests per minute)
require_once __DIR__ . '/../../includes/PaymentRateLimiter.php';
$throttleKey = 'qr_checkout:user:' . (getCurrentUserId() ?? 'anon');
if (!PaymentRateLimiter::throttle($throttleKey, 5, 60)) {
    http_response_code(429);
    echo json_encode(['success' => false, 'error' => 'TOO_MANY_REQUESTS', 'message' => 'Too many requests. Please try again later.']);
    exit;
}

$submittedStudentId = $input['student_id'] ?? null;
$studentId = null;
$billingId = $input['billing_id'] ?? null;
$categoryId = $input['category_id'] ?? null;
$amount = $input['amount'] ?? 0;
$channel = $input['channel'] ?? '';
$allocationContext = $input['allocation_context'] ?? 'ENROLLMENT_PRIORITY';
$billingItemId = $input['billing_item_id'] ?? null;

// Resolve the student only from the authenticated user; request data is never
// authoritative for who owns the checkout.
$stmtStudent = $pdo->prepare('SELECT student_id, student_number FROM students WHERE user_id = :user_id LIMIT 1');
$stmtStudent->execute([':user_id' => (int) getCurrentUserId()]);
$studentRow = $stmtStudent->fetch(PDO::FETCH_ASSOC);
if (!$studentRow) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'STUDENT_PROFILE_NOT_FOUND']);
    exit;
}
$studentId = (int) $studentRow['student_id'];
if ($submittedStudentId !== null && $submittedStudentId !== ''
    && (string) $submittedStudentId !== (string) $studentId
    && strcasecmp((string) $submittedStudentId, (string) $studentRow['student_number']) !== 0) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'FORBIDDEN']);
    exit;
}

// Normalize target_id
if ($allocationContext === 'SPECIFIC_ITEM' && empty($billingItemId) && !empty($input['target_id'])) {
    $billingItemId = $input['target_id'];
}

if (!$studentId || !$billingId || !$amount || !isset($paymentChannelLabels[$channel])) {
    echo json_encode(['success' => false, 'error' => 'Missing required fields or invalid channel']);
    http_response_code(400);
    exit;
}

try {
    $providerStage = 'validation';
    $hasExpiryColumn = (bool) $pdo->query("SHOW COLUMNS FROM payments LIKE 'expires_at'")->fetch(PDO::FETCH_ASSOC);
    $hasEnvironmentColumn = (bool) $pdo->query("SHOW COLUMNS FROM payments LIKE 'gateway_environment'")->fetch(PDO::FETCH_ASSOC);
    $hasPaymentMethodColumn = (bool) $pdo->query("SHOW COLUMNS FROM payments LIKE 'payment_method_id'")->fetch(PDO::FETCH_ASSOC);
    if (!$hasExpiryColumn || !$hasEnvironmentColumn) {
        throw new RuntimeException('QR lifecycle database migration has not been applied.');
    }
    $pdo->beginTransaction();
    $dbLocked = true;

    // 1. Validate Payment Request
    $validationService = new PaymentValidationService($pdo);
    $validation = $validationService->validatePaymentRequest($studentId, $billingId, $amount, $channel, $allocationContext, $billingItemId);

    if (!$validation['valid']) {
        throw new Exception($validation['error']);
    }

    $providerStage = 'configuration';
    $payMongo = new PayMongoService();
    $channelService = new PaymentChannelService($pdo);
    $env = $channelService->getActiveEnvironment();

    // 2. DB Level Concurrency Lock (Stable parent record = students table)
    $stmtLock = $pdo->prepare("SELECT student_id FROM students WHERE student_id = ? FOR UPDATE");
    $stmtLock->execute([$studentId]);

    // 3. Check for a conflicting online attempt for this billing target. A
    // checkout session has no automatic expiry; it must be explicitly expired.
    $pendingExpiryFilter = 'AND (expires_at IS NULL OR expires_at > NOW())';
    if ($allocationContext === 'SPECIFIC_ITEM') {
        $stmtPending = $pdo->prepare("SELECT payment_id, reference_number, amount, payment_date FROM payments
            WHERE student_id = ? AND billing_id = ? AND allocation_context = 'SPECIFIC_ITEM'
            AND billing_item_id = ? AND payment_status = 'Pending'
            AND gateway_environment = ? {$pendingExpiryFilter} LIMIT 1");
        $stmtPending->execute([$studentId, $billingId, $billingItemId, $env]);
    } else {
        $stmtPending = $pdo->prepare("SELECT payment_id, reference_number, amount, payment_date FROM payments
            WHERE student_id = ? AND billing_id = ? AND allocation_context = 'ENROLLMENT_PRIORITY'
            AND payment_status = 'Pending' AND gateway_environment = ?
            {$pendingExpiryFilter} LIMIT 1");
        $stmtPending->execute([$studentId, $billingId, $env]);
    }
    if ($existingPending = $stmtPending->fetch(PDO::FETCH_ASSOC)) {
        $pdo->rollBack();
        $dbLocked = false;
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'error' => 'EXISTING_PENDING_PAYMENT',
            'message' => 'You already have an active payment attempt for this fee.',
            'pending_payment' => $existingPending,
        ]);
        exit;
    }

    // Fee Calculation (exact integer centavos via ConvenienceFeeService::calculateFeeExact)
    $rawAmount = is_string($amount)
        ? trim($amount)
        : (is_int($amount) ? $amount . '.00' : sprintf('%.2f', $amount));
    $amountMoney = PaymentMoney::fromDecimalString($rawAmount, PaymentMoney::maxCentavosForDecimal(10, 2));
    $amountDecimal = $amountMoney->toDecimalString();

    $feePolicyRepo = new ServiceSettingsRepository($pdo);
    $feePolicy = $feePolicyRepo->get(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy', 'absorb_by_school') ?? 'absorb_by_school';

    $feeService = new ConvenienceFeeService();
    $feeData = $feeService->calculateFeeExact($amountDecimal, $channel, $feePolicy);

    $checkoutTotal = $feeData['checkout_total'];
    $referenceNumber = 'PM-' . time() . '-' . random_int(1000, 9999);
    $description = "Payment for Billing ID #$billingId";

    // 4. Persist Placeholder Payment Attempt through the Ledger contract (S0-2d)
    $ledger = new InProcessPaymentLedger($pdo);
    $paymentId = $ledger->createPendingGatewayAttempt(new CreatePendingGatewayAttemptCommand(
        $studentId,
        (int) $billingId,
        $categoryId ? (int) $categoryId : null,
        (string) $allocationContext,
        $billingItemId ? (int) $billingItemId : null,
        $feeData['amount_applied'],
        $feeData['processing_fee'],
        $feeData['checkout_total'],
        $paymentChannelLabels[$channel],
        $referenceNumber,
        $env,
        $channel === 'qrph' ? $qrExpiryMinutes : null
    ));

    // Release unnecessary lock/transaction scope before calling PayMongo API
    $pdo->commit();
    $dbLocked = false;
    logActivity('online_payment_created', 'Started online payment ' . $referenceNumber . ' for PHP ' . LedgerMoney::formatCentavos($amountMoney->toCentavos()) . ' by ' . $channel, 'payment');

    // 5. Use the existing QR Payment Intent path for QR Ph. Sandbox wallet
    // and card methods use PayMongo Hosted Checkout; live mode is rejected by
    // PaymentChannelService before reaching this branch.
    if ($channel !== 'qrph') {
        $providerStage = 'create_checkout_session';
        $payMongoType = ['maya' => 'paymaya'][$channel] ?? $channel;
        $successUrl = BASE_URL . '/modules/student-portal/pages/payment-success.php?ref=' . rawurlencode($referenceNumber);
        $cancelUrl = BASE_URL . '/modules/student-portal/pages/payment-history.php?cancel=1';
        $session = $payMongo->createCheckoutSession(
            $checkoutTotal,
            $description,
            $referenceNumber,
            $successUrl,
            $cancelUrl,
            [$payMongoType],
            $referenceNumber
        );
        $sessionId = (string) ($session['data']['id'] ?? '');
        $checkoutUrl = (string) ($session['data']['attributes']['checkout_url'] ?? '');
        $checkoutUrlParts = $checkoutUrl !== '' ? parse_url($checkoutUrl) : false;
        if ($sessionId === '' || !is_array($checkoutUrlParts)
            || strtolower((string) ($checkoutUrlParts['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($checkoutUrlParts['host'] ?? '')) !== 'checkout.paymongo.com') {
            if (preg_match('/^cs_[A-Za-z0-9]+$/', $sessionId)) {
                try {
                    $payMongo->expireCheckoutSession($sessionId);
                } catch (Throwable $cleanupError) {
                    error_log('Invalid PayMongo checkout session cleanup failed: ' . get_class($cleanupError));
                }
            }
            throw new RuntimeException('PayMongo returned an invalid checkout session.');
        }
        $sessionIntentId = $session['data']['attributes']['payment_intent']['id']
            ?? $session['data']['attributes']['payment_intent_id']
            ?? null;
        try {
            $pdo->beginTransaction();
            $attachedRows = $ledger->changePendingStatus(new PendingStatusChangeCommand(
                PendingStatusChangeCommand::ATTACH_CHECKOUT_SESSION,
                (int) $paymentId,
                $sessionId,
                null,
                is_string($sessionIntentId) && $sessionIntentId !== '' ? $sessionIntentId : null
            ));
            if ($attachedRows !== 1) {
                throw new RuntimeException('Checkout session could not be attached to the payment attempt.');
            }
            $pdo->commit();
        } catch (Throwable $saveError) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            try {
                $payMongo->expireCheckoutSession($sessionId);
            } catch (Throwable $cleanupError) {
                error_log('Unattached PayMongo checkout session cleanup failed: ' . get_class($cleanupError));
            }
            throw $saveError;
        }
        echo json_encode([
            'success' => true,
            'checkout_url' => $checkoutUrl,
            'checkout_session_id' => $sessionId,
            'payment_id' => (int) $paymentId,
            'reference_number' => $referenceNumber,
            'amount' => $checkoutTotal,
            'status' => 'pending',
        ]);
        exit;
    }

    // QR Ph Payment Intent path.
    $providerStage = 'create_payment_intent';
    $intentRes = $payMongo->createPaymentIntent($checkoutTotal, $description, [
        'reference_number' => $referenceNumber
    ], $referenceNumber);

    $paymentIntentId = $intentRes['data']['id'] ?? null;
    $clientKey = $intentRes['data']['attributes']['client_key'] ?? null;

    if (!$paymentIntentId || !$clientKey) {
        throw new Exception("Failed to generate Payment Intent from PayMongo.");
    }

    $providerStage = 'create_qr_payment_method';
    $methodRes = $payMongo->createQrPaymentMethod($qrExpirySeconds);
    $paymentMethodId = $methodRes['data']['id'] ?? null;

    if (!$paymentMethodId) {
        throw new Exception("Failed to create QR Ph Payment Method.");
    }

    $providerStage = 'attach_payment_method';
    $attachRes = $payMongo->attachPaymentIntent($paymentIntentId, $paymentMethodId, $clientKey);
    $qrImage = $attachRes['data']['attributes']['next_action']['code']['image_url'] ?? null;

    if (!$qrImage) {
        throw new Exception("Failed to retrieve QR image from PayMongo attachment response.");
    }

    // 6. Update Payment Attempt with PayMongo Intent ID through the Ledger contract (S0-2d)
    $providerStage = 'save_payment_intent';
    $pdo->beginTransaction();
    $ledger->changePendingStatus(new PendingStatusChangeCommand(
        PendingStatusChangeCommand::ATTACH_QR_INTENT,
        (int) $paymentId,
        (string) $paymentIntentId,
        null,
        $hasPaymentMethodColumn ? (string) $paymentMethodId : null
    ));
    $pdo->commit();

    if ($hasExpiryColumn) {
        $stmtExpiry = $pdo->prepare('SELECT expires_at, UNIX_TIMESTAMP(expires_at) * 1000 AS expires_at_ms, UNIX_TIMESTAMP() * 1000 AS server_now_ms FROM payments WHERE payment_id = :payment_id');
        $stmtExpiry->execute([':payment_id' => $paymentId]);
        $expiryData = $stmtExpiry->fetch(PDO::FETCH_ASSOC);
        $expiresAt = $expiryData['expires_at'];
    }

    echo json_encode([
        'success' => true,
        'qr_image' => $qrImage,
        'payment_id' => (int) $paymentId,
        'payment_intent_id' => $paymentIntentId,
        'reference_number' => $referenceNumber,
        'amount' => $checkoutTotal,
        'expires_at' => $expiresAt,
        'expires_at_ms' => (int) $expiryData['expires_at_ms'],
        'server_now_ms' => (int) $expiryData['server_now_ms'],
        'fee_data' => $feeData,
        'status' => 'pending'
    ]);
} catch (Throwable $e) {
    if (isset($dbLocked) && $dbLocked && $pdo->inTransaction()) {
        $pdo->rollBack();
    } elseif (isset($paymentId)) {
        // If PayMongo or subsequent steps failed, safely mark the Pending placeholder as Failed via Ledger (S0-2d)
        try {
            $failLedger = $ledger ?? new InProcessPaymentLedger($pdo);
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }
            $failLedger->changePendingStatus(new PendingStatusChangeCommand(
                PendingStatusChangeCommand::MARK_INIT_FAILED,
                (int) $paymentId,
                null,
                null,
                null,
                'QR payment initialization failed at ' . $providerStage . '.'
            ));
            $pdo->commit();
        } catch (Throwable $innerE) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Secondary failure while recording the QR checkout error.');
        }
    }
    error_log("QR payment creation failed at stage [$providerStage].");
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'QR_PAYMENT_CREATION_FAILED',
        'message' => 'Unable to create the QR payment right now. Please try again.',
        'stage' => $providerStage
    ]);
}
} catch (Throwable $e) {
    error_log('QR payment endpoint bootstrap failed.');
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'QR_PAYMENT_BOOTSTRAP_FAILED',
        'message' => 'QR payment endpoint failed before payment initialization.',
        'stage' => $providerStage
    ]);
}
