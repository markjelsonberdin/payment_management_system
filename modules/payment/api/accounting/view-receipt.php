<?php
/**
 * SMS 2 - Secure Receipt Viewer
 * Serves uploaded receipts securely by checking permissions based on concern_id.
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/database/db_connect.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentSecurityService.php';
require_once ROOT_PATH . '/modules/payment/includes/ocr/PrivateReceiptStorageService.php';

// Authentication
requireAuth();
$userId = getCurrentUserId();
$role = getCurrentUserRoleKey();

if (!isset($_GET['concern_id'])) {
    http_response_code(400);
    echo "Missing concern_id.";
    exit;
}

$concernId = (int)$_GET['concern_id'];

try {
    global $pdo;
    $securityService = new PaymentSecurityService($pdo);
    
    // If not admin/accounting, they must own the concern
    // ensurePaymentAccess will throw an exception if they are not allowed
    $securityService->ensurePaymentAccess($userId, $role, 'payment.concern.evidence.review', $concernId, 'concern');
    
    // Fetch concern to get the receipt path
    $stmt = $pdo->prepare("SELECT receipt_path FROM payment_concerns WHERE concern_id = ?");
    $stmt->execute([$concernId]);
    $concern = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$concern || empty($concern['receipt_path'])) {
        http_response_code(404);
        echo "Receipt not found.";
        exit;
    }
    
    $resolved = (new PrivateReceiptStorageService(null, $pdo))->read((string) $concern['receipt_path']);
    $mimeType = $resolved['mime'];
    
    logActivity('receipt_viewed', 'Opened receipt evidence for concern #' . $concernId, 'payment');

    $isDownload = (($_GET['download'] ?? '') === '1');
    $safeExt = preg_replace('/[^A-Za-z0-9._-]/', '', (string) ($resolved['extension'] ?? 'bin')) ?? 'bin';
    $safeExt = ltrim($safeExt, '.');
    if ($safeExt === '') {
        $safeExt = 'bin';
    }
    $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '', 'receipt_' . $concernId . '.' . $safeExt) ?? ('receipt_' . $concernId . '.bin');
    $disposition = $isDownload ? 'attachment' : 'inline';

    header('Content-Type: ' . $mimeType);
    header('Content-Length: ' . strlen($resolved['bytes']));
    // Provide a generic sanitized filename to hide actual DB/storage path
    header('Content-Disposition: ' . $disposition . '; filename="' . $safeFilename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    
    echo $resolved['bytes'];
    exit;

} catch (ReceiptStorageException $e) {
    http_response_code($e->getMessage() === 'RECEIPT_NOT_FOUND' ? 404 : 503);
    echo 'Receipt is unavailable.';
    exit;
} catch (Throwable $e) {
    smsLogAccessDenied('Receipt evidence for concern #' . $concernId);
    http_response_code(403);
    echo 'Access denied.';
    exit;
}
