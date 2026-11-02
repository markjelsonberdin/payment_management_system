<?php
/**
 * SMS 2 - API Endpoint: PayMongo Channels Status
 * Returns locally persisted channel settings. Provider capability checks are
 * performed only by an explicit MIS Admin status refresh.
 */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    define('SMS_PASSIVE_REQUEST', true);
}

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

    $paymongoConfig = require __DIR__ . '/../../config/paymongo.php';
    $expectedWebhookUrl = rtrim((string) BASE_URL, '/') . '/modules/payment/api/paymongo/webhook.php';
    $metaStmt = $pdo->query("SELECT setting_key, setting_value FROM payment_gateway_settings WHERE setting_key IN ('paymongo_last_test_status','paymongo_last_successful_test','paymongo_last_failed_test','paymongo_last_config_update')");
    $meta = $metaStmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $configurationFingerprint = hash('sha256', implode("\0", [
        (string) ($paymongoConfig['env'] ?? $activeMode), (string) ($paymongoConfig['public_key'] ?? ''),
        (string) ($paymongoConfig['secret_key'] ?? ''), (string) ($paymongoConfig['webhook_secret'] ?? ''),
        $expectedWebhookUrl, (string) ($meta['paymongo_last_config_update'] ?? ''),
        (string) ($meta['paymongo_last_test_status'] ?? ''), (string) ($meta['paymongo_last_successful_test'] ?? ''),
        (string) ($meta['paymongo_last_failed_test'] ?? ''),
    ]));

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
            'test_only' => $targetMode === 'test',
            'verification_source' => 'none',
            'status' => !$policyAllowed ? 'POLICY_RESTRICTED' : (!$enabled ? 'DISABLED_BY_CONFIGURATION' : ($targetMode === 'test' ? 'TEST_ONLY_UNVERIFIED' : 'UNVERIFIED')),
            'message' => !$policyAllowed
                ? 'This payment method is not permitted in live mode.'
                : (!$enabled ? 'Disabled in local configuration.' : ($targetMode === 'test' ? 'Enabled for test mode only; provider capability is unverified.' : 'Enabled locally; live provider capability is unverified.')),
        ];
    }

    $statusCache = $_SESSION['paymongo_status_cache'] ?? null;
    $lastAttempt = $_SESSION['paymongo_status_last_attempt'] ?? null;
    $cacheAge = is_array($statusCache) ? max(0, time() - (int) ($statusCache['timestamp'] ?? 0)) : PHP_INT_MAX;
    $sameModeCache = is_array($statusCache)
        && is_array($statusCache['data'] ?? null)
        && hash_equals((string) ($statusCache['configuration_fingerprint'] ?? ''), $configurationFingerprint)
        && ($statusCache['data']['environment'] ?? null) === $targetMode
        && $cacheAge <= 300;
    $newerFailedCheck = is_array($lastAttempt)
        && hash_equals((string) ($lastAttempt['configuration_fingerprint'] ?? ''), $configurationFingerprint)
        && empty($lastAttempt['success'])
        && (int) ($lastAttempt['timestamp'] ?? 0) > (int) ($statusCache['timestamp'] ?? 0);
    if ($sameModeCache && !$newerFailedCheck) {
        foreach (($statusCache['data']['channels']['items'] ?? []) as $item) {
            $code = (string) ($item['code'] ?? '');
            if (!isset($statuses[$code])) continue;
            $statuses[$code] = array_replace($statuses[$code], [
                'provider_active' => $item['provider_active'] ?? null,
                'status' => $item['status'] ?? 'UNVERIFIED',
                'verification_source' => $item['verification_source'] ?? 'cached_provider_check',
                'verified_at' => $statusCache['data']['verification']['checked_at'] ?? null,
                'verification_age_seconds' => $cacheAge,
                'verification_stale' => $cacheAge > 300,
                'available_to_students' => !empty($item['available_to_students']),
                'message' => (string) ($item['message'] ?? 'Channel capability is unverified.'),
            ]);
        }
    }
    
    echo json_encode([
        'mode' => $targetMode,
        'status_source' => $sameModeCache && !$newerFailedCheck ? 'cached_provider_check' : 'local_configuration',
        'cache_age_seconds' => $sameModeCache && !$newerFailedCheck ? $cacheAge : null,
        'channels' => $statuses
    ]);

} catch (Throwable $e) {
    error_log('PayMongo channel status lookup failed.');
    http_response_code(502);
    echo json_encode(['error' => 'CHANNEL_STATUS_UNAVAILABLE']);
}

