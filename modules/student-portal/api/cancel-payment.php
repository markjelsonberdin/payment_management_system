<?php
/**
 * SMS 2 - Cancel Payment API
 * 
 * Safely cancels a Pending payment transaction.
 */
require_once __DIR__ . '/../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/security.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentSafeError.php';   // D-1c security fix (frozen module)
require_once ROOT_PATH . '/modules/payment/includes/ledger/InProcessPaymentLedger.php'; // S0-2e / S0-8 boundary fix

header('Content-Type: application/json');

// Force student login
requireAuth();
if (getCurrentUserRoleKey() !== 'student') {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'FORBIDDEN', 'message' => 'Unauthorized access.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'METHOD_NOT_ALLOWED']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);

// CSRF Validation
requireCsrfJson($input);

$paymentId = $input['payment_id'] ?? null;
if (!$paymentId) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'MISSING_REQUIRED_FIELDS', 'message' => 'Payment ID is required.']);
    exit;
}

try {
    require_once __DIR__ . '/../../payment/database/db_connect.php';
    global $pdo;

    // A hosted checkout remains payable until PayMongo confirms it expired.
    // Expire the sandbox session before changing its local state; if it is paid
    // or processing, leave the local payment pending for webhook reconciliation.
    if (preg_match('/^\d+$/', (string) $paymentId)) {
        $preflight = $pdo->prepare(
            'SELECT p.checkout_session_id, p.gateway_environment, p.payment_status, s.user_id
             FROM payments p JOIN students s ON p.student_id = s.student_id
             WHERE p.payment_id = :payment_id LIMIT 1'
        );
        $preflight->execute([':payment_id' => $paymentId]);
        $preflightPayment = $preflight->fetch(PDO::FETCH_ASSOC);
        if ($preflightPayment && (int) $preflightPayment['user_id'] === (int) getCurrentUserId()
            && $preflightPayment['payment_status'] === 'Pending'
            && !empty($preflightPayment['checkout_session_id'])) {
            if (($preflightPayment['gateway_environment'] ?? '') !== 'test') {
                http_response_code(409);
                echo json_encode(['success' => false, 'error' => 'CHECKOUT_ENVIRONMENT_UNSUPPORTED', 'message' => 'This hosted checkout cannot be cancelled through this test-only flow.']);
                exit;
            }
            require_once __DIR__ . '/../../payment/includes/paymongo/PayMongoService.php';
            require_once __DIR__ . '/../../payment/config/env_loader.php';
            payment_load_env(__DIR__ . '/../../payment/.env');
            $testSecret = (string) getenv('PAYMONGO_SK_TEST');
            if ($testSecret === '') {
                throw new RuntimeException('Sandbox checkout credentials are unavailable.');
            }
            $payMongo = new PayMongoService($testSecret);
            try {
                $expiredSession = $payMongo->expireCheckoutSession((string) $preflightPayment['checkout_session_id']);
                $confirmedExpired = ($expiredSession['data']['attributes']['status'] ?? '') === 'expired';
            } catch (Throwable $expireError) {
                $sessionState = $payMongo->getCheckoutSession((string) $preflightPayment['checkout_session_id']);
                $confirmedExpired = ($sessionState['data']['attributes']['status'] ?? '') === 'expired';
                if (!$confirmedExpired) {
                    http_response_code(409);
                    echo json_encode(['success' => false, 'error' => 'CHECKOUT_NOT_EXPIRED', 'message' => 'PayMongo has not confirmed that this checkout is expired. It may be paid or processing.']);
                    exit;
                }
            }
            if (!$confirmedExpired) {
                http_response_code(409);
                echo json_encode(['success' => false, 'error' => 'CHECKOUT_NOT_EXPIRED', 'message' => 'PayMongo has not confirmed that this checkout is expired.']);
                exit;
            }
        }
    }

    $pdo->beginTransaction();

    // Lock the attempt so cancellation cannot overwrite a concurrent paid webhook.
    $stmt = $pdo->prepare("
        SELECT p.*, s.user_id 
        FROM payments p
        JOIN students s ON p.student_id = s.student_id
        WHERE p.payment_id = :payment_id
        FOR UPDATE
    ");
    $stmt->execute([':payment_id' => $paymentId]);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$payment) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'NOT_FOUND', 'message' => 'Payment record not found.']);
        exit;
    }

    // Security: Validate ownership
    if ($payment['user_id'] != getCurrentUserId()) {
        $pdo->rollBack();
        smsLogAccessDenied('Another student payment');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'FORBIDDEN', 'message' => 'Unauthorized object access.']);
        exit;
    }

    // State Validation
    if ($payment['payment_status'] !== 'Pending') {
        $pdo->rollBack();
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'INVALID_STATE', 'message' => 'Only Pending payments can be cancelled.']);
        exit;
    }

    // Cancel the payment through the Ledger contract (S0-2e / S0-8)
    $ledger = new InProcessPaymentLedger($pdo);
    $changed = $ledger->changePendingStatus(new PendingStatusChangeCommand(
        PendingStatusChangeCommand::MARK_CANCELLED,
        (int) $paymentId
    ));

    if ($changed !== 1) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['success' => false, 'error' => 'STATE_CHANGED', 'message' => 'Payment state changed before cancellation.']);
        exit;
    }

    $pdo->commit();
    logActivity('online_payment_cancelled', 'Cancelled pending online payment #' . (int) $paymentId, 'payment');

    echo json_encode(['success' => true, 'message' => 'Payment cancelled successfully.']);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // D-1c: same 500 / SERVER_ERROR as before, but never the raw exception text: generic message with a
    // reference for the student, full detail in the server log under the same correlation id.
    $failure = PaymentSafeError::studentJsonFailure($e, 'student-cancel-payment');
    http_response_code($failure['status']);
    echo json_encode($failure['body']);
}
