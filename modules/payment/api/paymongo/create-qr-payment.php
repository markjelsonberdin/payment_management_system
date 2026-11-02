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

    // Fee Calculation
    $stmtFee = $pdo->query("SELECT setting_value FROM payment_gateway_settings WHERE setting_key = 'fee_policy'");
    $feePolicyRow = $stmtFee->fetch(PDO::FETCH_ASSOC);
    $feePolicy = $feePolicyRow ? $feePolicyRow['setting_value'] : 'absorb_by_school';

    $feeService = new ConvenienceFeeService();
    $feeData = $feeService->calculateFee((float)$amount, $channel, $feePolicy);
    
    $checkoutTotal = $feeData['checkout_total'];
    $referenceNumber = 'PM-' . time() . '-' . random_int(1000, 9999);
    $description = "Payment for Billing ID #$billingId";

    // 4. Persist Placeholder Payment Attempt (Draft)
    $expiryColumn = ', expires_at, gateway_environment';
    $expiryExpression = $channel === 'qrph' ? "DATE_ADD(NOW(), INTERVAL {$qrExpiryMinutes} MINUTE)" : 'NULL';
    $stmtInsert = $pdo->prepare("INSERT INTO payments
        (student_id, billing_id, category_id, allocation_context, billing_item_id, transaction_type, payment_method, amount, processing_fee, checkout_total, payment_channel, reference_number, payment_status, payment_date{$expiryColumn})
        VALUES
        (:student_id, :billing_id, :category_id, :allocation_context, :billing_item_id, 'Online', 'Online', :amount, :processing_fee, :checkout_total, :payment_channel, :reference_number, 'Pending', CURDATE(), {$expiryExpression}, :gateway_environment)");
    
    $insertParams = [
        ':student_id' => $studentId,
        ':billing_id' => $billingId,
        ':category_id' => $categoryId ?: null,
        ':allocation_context' => $allocationContext,
        ':billing_item_id' => $billingItemId ?: null,
        ':amount' => $feeData['amount_applied'],
        ':processing_fee' => $feeData['processing_fee'],
        ':checkout_total' => $feeData['checkout_total'],
        ':payment_channel' => $paymentChannelLabels[$channel],
        ':reference_number' => $referenceNumber,
        ':gateway_environment' => $env,
    ];
    $stmtInsert->execute($insertParams);
    
    $paymentId = $pdo->lastInsertId();

    // Release unnecessary lock/transaction scope before calling PayMongo API
    $pdo->commit();
    $dbLocked = false;
    logActivity('online_payment_created', 'Started online payment ' . $referenceNumber . ' for PHP ' . number_format((float) $amount, 2) . ' by ' . $channel, 'payment');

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
        $update = $pdo->prepare('UPDATE payments SET checkout_session_id = :session_id, payment_intent_id = :intent_id WHERE payment_id = :payment_id');
        try {
            $update->execute([':session_id' => $sessionId, ':intent_id' => $sessionIntentId, ':payment_id' => $paymentId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Checkout session could not be attached to the payment attempt.');
            }
        } catch (Throwable $saveError) {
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

    // 6. Update Payment Attempt with PayMongo Intent ID
    $providerStage = 'save_payment_intent';
    $paymentMethodAssignment = $hasPaymentMethodColumn ? ', payment_method_id = :payment_method_id' : '';
    $stmtUpdate = $pdo->prepare("UPDATE payments SET payment_intent_id = :payment_intent_id{$paymentMethodAssignment} WHERE payment_id = :payment_id");
    $updateParams = [
        ':payment_intent_id' => $paymentIntentId,
        ':payment_id' => $paymentId
    ];
    if ($hasPaymentMethodColumn) {
        $updateParams[':payment_method_id'] = $paymentMethodId;
    }
    $stmtUpdate->execute($updateParams);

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
        // If PayMongo or subsequent steps failed, safely mark the placeholder as Failed
        try {
            $stmtFail = $pdo->prepare("UPDATE payments SET payment_status = 'Failed', remarks = :remarks WHERE payment_id = :payment_id");
            $stmtFail->execute([
                ':remarks' => 'QR payment initialization failed at ' . $providerStage . '.',
                ':payment_id' => $paymentId
            ]);
        } catch (Throwable $innerE) {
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
