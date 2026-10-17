<?php
/**
 * SMS 2 - API Endpoint: PayMongo Channels Status
 * Returns locally persisted channel settings. Provider capability checks are
 * performed only by an explicit MIS Admin status refresh.
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once __DIR__ . '/../../../../includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/includes/PayMongoIntegrationSecurity.php';

header('Content-Type: application/json');

// Security Check
if (!isAuthenticated()) {
    http_response_code(401);
    echo json_encode(['error' => 'AUTHENTICATION_REQUIRED']);
    exit;
}
requireAuth();
try {
    $corePdo = db();
    if (!$corePdo) throw new RuntimeException('Core database unavailable.');
    PayMongoIntegrationSecurity::requireActiveMisActor($corePdo);
} catch (DomainException $e) {
    http_response_code(403);
    echo json_encode(['error' => 'ACTOR_SESSION_STALE']);
    exit;
} catch (Throwable $e) {
    error_log('PayMongo channel authorization failed: ' . get_class($e));
    http_response_code(503);
    echo json_encode(['error' => 'CHANNEL_STATUS_UNAVAILABLE']);
    exit;
}

require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/PaymentChannelService.php';

try {
    // Mode to check (defaults to active gateway_mode, but UI can pass ?mode=test to preview)
    $mode = $_GET['mode'] ?? null;
    
    // Load config (returns PayMongoConfig array with pk, sk, wh, mode)
    // Wait, paymongo.php loads the ACTIVE mode. If the UI wants to preview the other mode, 
    // it needs a way to fetch the secret key for that mode directly.
    // Let's use env_loader directly if a mode is explicitly requested.
    require_once __DIR__ . '/../../config/env_loader.php';
    payment_load_env(__DIR__ . '/../../.env');
    
    global $pdo;
    $channelService = new PaymentChannelService($pdo);
    
    $activeMode = $channelService->getActiveEnvironment();
    $targetMode = in_array($mode, ['test', 'live']) ? $mode : $activeMode;

    $adminSettings = $channelService->getAdminSettings($targetMode);
    $channelNames = $targetMode === 'live'
        ? ['qrph' => 'QR Ph']
        : ['card' => 'Card / Debit', 'gcash' => 'GCash', 'maya' => 'Maya', 'qrph' => 'QR Ph'];
    $statuses = [];
    foreach ($channelNames as $code => $label) {
        $policyAllowed = $targetMode !== 'live' || $code === 'qrph';
        $enabled = (bool) ($adminSettings[$code] ?? false);
        $statuses[$code] = [
            'name' => $label,
            'provider_active' => null,
            'admin_enabled' => $enabled,
            'policy_allowed' => $policyAllowed,
            'status' => $policyAllowed ? 'NOT_CHECKED' : 'POLICY_RESTRICTED',
            'message' => !$policyAllowed
                ? 'This payment method is not permitted in live mode.'
                : ($enabled ? 'Enabled in local configuration; provider status not checked.' : 'Disabled in local configuration; provider status not checked.'),
        ];
    }
    
    echo json_encode([
        'mode' => $targetMode,
        'channels' => $statuses
    ]);

} catch (Throwable $e) {
    error_log('PayMongo channel status lookup failed.');
    http_response_code(502);
    echo json_encode(['error' => 'CHANNEL_STATUS_UNAVAILABLE']);
}

