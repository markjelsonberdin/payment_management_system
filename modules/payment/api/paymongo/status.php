<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/includes/PayMongoIntegrationSecurity.php';
require_once ROOT_PATH . '/modules/payment/includes/PayMongoConfigurationService.php';
require_once ROOT_PATH . '/modules/payment/includes/PayMongoStatusRequest.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function payMongoStatusRespond(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!isAuthenticated()) payMongoStatusRespond(['error' => 'AUTHENTICATION_REQUIRED'], 401);
requireAuth();
try {
    $corePdo = db();
    if (!$corePdo) throw new RuntimeException('Core database unavailable.');
    PayMongoIntegrationSecurity::requireActiveMisActor($corePdo);
} catch (DomainException $e) {
    payMongoStatusRespond(['error' => 'ACTOR_SESSION_STALE'], 403);
} catch (Throwable $e) {
    error_log('PayMongo status authorization failed: ' . get_class($e));
    payMongoStatusRespond(['error' => 'STATUS_UNAVAILABLE'], 503);
}

$request = PayMongoStatusRequest::evaluate(
    (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
    $_GET,
    $_POST,
    static fn(string $token): bool => verifyCsrfToken($token)
);
if (!$request['allowed']) {
    if ($request['status'] === 405) header('Allow: GET, POST');
    payMongoStatusRespond(['error' => $request['status'] === 403 ? 'CSRF_INVALID' : 'METHOD_NOT_ALLOWED'], $request['status']);
}

require_once ROOT_PATH . '/modules/payment/database/db_connect.php';
require_once ROOT_PATH . '/modules/payment/includes/paymongo/PayMongoService.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentChannelService.php';
global $pdo;

$forceRefresh = $request['force'];
$providerCheckRequested = $request['provider_check'];

$config = require ROOT_PATH . '/modules/payment/config/paymongo.php';
$mode = in_array(($config['env'] ?? ''), ['test', 'live'], true) ? $config['env'] : null;
if ($mode === null) payMongoStatusRespond(['error' => 'PAYMONGO_CONFIG_INVALID'], 503);
$isLive = $mode === 'live';
$expectedWebhookUrl = rtrim((string) BASE_URL, '/') . '/modules/payment/api/paymongo/webhook.php';
$publicKey = trim((string) ($config['public_key'] ?? ''));
$secretKey = trim((string) ($config['secret_key'] ?? ''));
$publicKeyExpectedPrefix = $isLive ? 'pk_live_' : 'pk_test_';
$secretKeyExpectedPrefix = $isLive ? 'sk_live_' : 'sk_test_';
$publicKeyConfigured = $publicKey !== '';
$secretConfigured = $secretKey !== '';
$publicKeyFormatValid = $publicKeyConfigured && str_starts_with($publicKey, $publicKeyExpectedPrefix);
$secretKeyFormatValid = $secretConfigured && str_starts_with($secretKey, $secretKeyExpectedPrefix);
$apiCredentialsFormatValid = $publicKeyFormatValid && $secretKeyFormatValid;
$webhookSecretConfigured = (string) ($config['webhook_secret'] ?? '') !== '';
$apiConfigurationMessage = !$secretConfigured
    ? 'The selected environment secret key is not configured.'
    : (!$publicKeyConfigured
        ? 'The selected environment public key is not configured.'
        : (!$apiCredentialsFormatValid
            ? 'A selected environment API key has the wrong key type. Check the PAYMONGO_PK and PAYMONGO_SK variables for this mode.'
            : 'Provider authentication has not been checked in this session.'));
$response = [
    'provider_check' => $providerCheckRequested,
    'environment' => $mode,
    'credentials' => [
        'public_key' => !$publicKeyConfigured ? 'NOT_CONFIGURED' : ($publicKeyFormatValid ? 'CONFIGURED' : 'INVALID_FORMAT'),
        'secret_key' => !$secretConfigured ? 'NOT_CONFIGURED' : ($secretKeyFormatValid ? 'CONFIGURED' : 'INVALID_FORMAT'),
        'webhook_secret' => $webhookSecretConfigured ? 'CONFIGURED' : 'NOT_CONFIGURED',
    ],
    'api' => [
        'configured' => $apiCredentialsFormatValid,
        'connected' => false,
        'status' => !$secretConfigured || !$publicKeyConfigured ? 'CONFIGURATION_ERROR' : (!$apiCredentialsFormatValid ? 'CREDENTIAL_FORMAT_INVALID' : 'NOT_CHECKED'),
        'message' => $apiConfigurationMessage,
    ],
    'webhook' => [
        'configured' => $webhookSecretConfigured, 'registered' => false, 'enabled' => false,
        'correct_environment' => false, 'correct_event' => false, 'url_status' => 'UNVERIFIED',
        'expected_url' => $expectedWebhookUrl,
        'status' => $webhookSecretConfigured ? 'not_checked' : 'not_configured',
        'message' => $webhookSecretConfigured ? 'Provider webhook status has not been checked.' : 'Webhook secret is not configured.',
    ],
    'gateway' => ['active' => false, 'status' => 'INACTIVE', 'message' => 'Payment gateway is inactive.'],
    'channels' => ['status' => 'not_checked', 'items' => []],
    'verification' => ['status' => 'NOT_CHECKED', 'checked_at' => null, 'age_seconds' => null, 'source' => 'none', 'stale' => true],
    'last_test' => ['status' => null, 'successful_at' => null, 'failed_at' => null],
    'checked_at' => gmdate('c'),
];

try {
    $metaStmt = $pdo->query("SELECT setting_key, setting_value FROM payment_gateway_settings WHERE setting_key IN ('paymongo_last_test_status','paymongo_last_successful_test','paymongo_last_failed_test','paymongo_last_config_update')");
    $meta = $metaStmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $response['last_test'] = ['status' => $meta['paymongo_last_test_status'] ?? null, 'successful_at' => $meta['paymongo_last_successful_test'] ?? null, 'failed_at' => $meta['paymongo_last_failed_test'] ?? null];
} catch (Throwable $e) {
    $meta = [];
    error_log('PayMongo status metadata unavailable: ' . get_class($e));
}

$configurationFingerprint = hash('sha256', implode("\0", [
    $mode,
    (string) ($config['public_key'] ?? ''),
    (string) ($config['secret_key'] ?? ''),
    (string) ($config['webhook_secret'] ?? ''),
    $expectedWebhookUrl,
    (string) ($meta['paymongo_last_config_update'] ?? ''),
    (string) ($meta['paymongo_last_test_status'] ?? ''),
    (string) ($meta['paymongo_last_successful_test'] ?? ''),
    (string) ($meta['paymongo_last_failed_test'] ?? ''),
]));
$statusCacheTtlSeconds = 300;
if (!$forceRefresh && isset($_SESSION['paymongo_status_cache'])) {
    $cache = $_SESSION['paymongo_status_cache'];
    $cacheAge = is_array($cache) ? max(0, time() - (int) ($cache['timestamp'] ?? 0)) : PHP_INT_MAX;
    if (is_array($cache)
        && is_array($cache['data'] ?? null)
        && isset($cache['configuration_fingerprint'])
        && hash_equals((string) $cache['configuration_fingerprint'], $configurationFingerprint)
        && !empty($cache['data']['provider_check'])
        && $cacheAge <= $statusCacheTtlSeconds) {
        $cachedResponse = $cache['data'];
        $cachedResponse['verification'] = [
            'status' => $cachedResponse['verification']['status'] ?? 'CHECKED',
            'checked_at' => $cachedResponse['verification']['checked_at'] ?? ($cachedResponse['checked_at'] ?? null),
            'age_seconds' => $cacheAge,
            'source' => 'cached_provider_check',
            'stale' => false,
        ];
        $cachedResponse['status_source'] = 'cached_provider_check';
        $cachedResponse['cache_age_seconds'] = $cacheAge;
        payMongoStatusRespond($cachedResponse);
    }
}

$providerCheckedAt = null;
$providerCheckFailed = false;
$capabilityCheckSucceeded = false;
$capabilities = [];
if ($providerCheckRequested && $apiCredentialsFormatValid) {
    $providerCheckedAt = gmdate('c');
    try {
        $service = new PayMongoService();
        $apiData = $service->testConnection();
        $response['api'] = ['configured' => true, 'connected' => true, 'status' => 'CONNECTED', 'message' => 'Authenticated provider request succeeded.'];
        $webhooks = isset($apiData['data']) && is_array($apiData['data']) ? $apiData['data'] : [];
        $response['webhook']['registered'] = count($webhooks) > 0;
        $candidateFound = false;
        foreach ($webhooks as $webhook) {
            $attributes = is_array($webhook['attributes'] ?? null) ? $webhook['attributes'] : [];
            $environmentMatches = (bool) ($attributes['livemode'] ?? false) === $isLive;
            $enabled = ($attributes['status'] ?? '') === 'enabled';
            $events = is_array($attributes['events'] ?? null) ? $attributes['events'] : [];
            $requiredEvents = $mode === 'test' ? ['payment.paid', 'checkout_session.payment.paid'] : ['payment.paid'];
            $eventsMatch = empty(array_diff($requiredEvents, $events));
            if (!$environmentMatches || !$enabled || !$eventsMatch) continue;
            $candidateFound = true;
            $response['webhook']['correct_environment'] = true;
            $response['webhook']['correct_event'] = true;
            $response['webhook']['enabled'] = true;
            $providerUrl = PayMongoConfigurationService::normalizeWebhookUrl((string) ($attributes['url'] ?? ''));
            $expectedUrl = PayMongoConfigurationService::normalizeWebhookUrl($expectedWebhookUrl);
            $response['webhook']['url_status'] = $providerUrl === '' ? 'NOT_CONFIGURED' : ($providerUrl === $expectedUrl ? 'MATCH' : 'MISMATCH');
            if ($response['webhook']['url_status'] === 'MATCH') break;
        }
        if (!$response['webhook']['registered']) {
            $response['webhook']['status'] = 'not_registered';
            $response['webhook']['url_status'] = 'NOT_CONFIGURED';
            $response['webhook']['message'] = 'No PayMongo webhook is registered.';
        } elseif (!$candidateFound) {
            $response['webhook']['status'] = 'configured_but_invalid';
            $response['webhook']['message'] = 'The webhook environment, status, or required events do not match.';
        } elseif ($response['webhook']['url_status'] !== 'MATCH') {
            $response['webhook']['status'] = 'url_mismatch';
            $response['webhook']['message'] = 'The registered webhook URL does not match the expected PMS endpoint.';
        } else {
            $response['webhook']['status'] = 'ready';
            $response['webhook']['message'] = 'The webhook is enabled with the expected URL and events.';
        }
        if ($response['webhook']['status'] === 'ready' && !$webhookSecretConfigured) {
            $response['webhook']['status'] = 'not_configured';
            $response['webhook']['message'] = 'The PayMongo webhook signing secret is not configured.';
        }
        if ($mode === 'live') {
            try {
                $capabilities = $service->getMerchantCapabilities();
                $capabilityCheckSucceeded = true;
            } catch (Throwable $e) {
                $providerCheckFailed = true;
            }
        }
    } catch (PayMongoProviderException $e) {
        $providerCheckFailed = true;
        $response['api']['status'] = $e->category;
        $response['api']['message'] = payMongoSafeStatusMessage($e->category, $mode);
    } catch (Throwable $e) {
        $providerCheckFailed = true;
        error_log('PayMongo provider status failed: ' . get_class($e));
        $response['api']['status'] = 'PROVIDER_ERROR';
        $response['api']['message'] = payMongoSafeStatusMessage('PROVIDER_ERROR');
    }
} elseif ($providerCheckRequested) {
    $providerCheckFailed = true;
    $providerCheckedAt = gmdate('c');
}

$apiOk = $response['api']['connected'];
$webhookReady = $response['webhook']['status'] === 'ready';
$httpsReady = str_starts_with($expectedWebhookUrl, 'https://');
if ($mode === 'test') {
    $response['gateway'] = $apiOk && $apiCredentialsFormatValid && $webhookReady
        ? ['active' => true, 'status' => 'TEST READY', 'message' => 'PayMongo authentication and webhook checks passed in test mode.']
        : ['active' => false, 'status' => 'TEST NOT READY', 'message' => 'Test integration configuration is incomplete or has not passed provider checks.'];
} else {
    $response['gateway'] = $apiOk && $apiCredentialsFormatValid && $webhookReady && $httpsReady && $webhookSecretConfigured
        ? ['active' => false, 'status' => 'LIVE READY', 'message' => 'Technical checks passed; activation remains a controlled manual decision.']
        : ['active' => false, 'status' => 'LIVE NOT READY', 'message' => 'Live integration configuration is incomplete.'];
}

try {
    $channelService = new PaymentChannelService($pdo);
    $adminSettings = $channelService->getAdminSettings($mode);
    $channelNames = $mode === 'live'
        ? ['qrph' => 'QR Ph']
        : ['card' => 'Card / Debit', 'gcash' => 'GCash', 'maya' => 'Maya', 'qrph' => 'QR Ph'];
    $providerStatuses = null;
    if (!$providerCheckRequested) {
        foreach ($channelNames as $code => $label) {
            $policyAllowed = $mode !== 'live' || $code === 'qrph';
            $response['channels']['items'][] = ['code' => $code, 'name' => $label, 'configured' => !empty($adminSettings[$code]), 'provider_active' => null, 'test_only' => !$isLive, 'verification_source' => 'none', 'policy_allowed' => $policyAllowed, 'available_to_students' => false, 'status' => $policyAllowed ? 'NOT_CHECKED' : 'POLICY_RESTRICTED'];
        }
        $response['channels']['status'] = 'not_checked';
    } elseif ($mode === 'test') {
        $providerStatuses = array_fill_keys(array_keys($channelNames), ['provider_active' => null]);
    } elseif ($capabilityCheckSucceeded) {
        $providerStatuses = [];
        foreach ($channelNames as $code => $_label) {
            $providerStatuses[$code] = ['provider_active' => isset($capabilities[$code]) && $capabilities[$code] === 'active' ? true : null];
        }
    } else {
        $providerStatuses = array_fill_keys(array_keys($channelNames), ['provider_active' => null]);
    }
    if ($providerStatuses !== null) {
        foreach ($channelNames as $code => $label) {
            $policyAllowed = $mode !== 'live' || $code === 'qrph';
            $providerActive = $providerStatuses[$code]['provider_active'];
            $configured = !empty($adminSettings[$code]);
            $liveReady = $mode === 'live' && $apiOk && $apiCredentialsFormatValid && $webhookReady && $httpsReady && $webhookSecretConfigured;
            $available = $mode === 'test'
                ? ($configured && $policyAllowed)
                : ($configured && $providerActive === true && $policyAllowed && $liveReady && !$providerCheckFailed);
            $status = !$policyAllowed ? 'POLICY_RESTRICTED' : (!$configured ? 'DISABLED_BY_CONFIGURATION' : ($mode === 'test' ? 'TEST_ONLY_UNVERIFIED' : ($providerActive === true ? ($available ? 'VERIFIED_ACTIVE' : 'NOT_READY') : 'UNVERIFIED')));
            $message = match ($status) {
                'POLICY_RESTRICTED' => 'This channel is not permitted in live mode.',
                'DISABLED_BY_CONFIGURATION' => 'This channel is disabled in local configuration.',
                'TEST_ONLY_UNVERIFIED' => 'Enabled for test mode only; provider capability is unverified.',
                'VERIFIED_ACTIVE' => 'Current channel-specific provider evidence and integration checks passed.',
                'NOT_READY' => 'Provider channel evidence exists, but live integration readiness checks are incomplete.',
                default => 'No current channel-specific provider evidence is available.',
            };
            $verificationSource = $mode === 'live'
                ? ($capabilityCheckSucceeded ? 'fresh_provider_capability_check' : 'fresh_provider_check_failed')
                : 'test_mode_unverified';
            $response['channels']['items'][] = ['code' => $code, 'name' => $label, 'configured' => $configured, 'provider_active' => $providerActive, 'test_only' => !$isLive, 'verification_source' => $verificationSource, 'policy_allowed' => $policyAllowed, 'available_to_students' => $available, 'status' => $status, 'message' => $message];
        }
        $response['channels']['status'] = $mode === 'test' ? 'test_only' : ($capabilityCheckSucceeded ? 'checked' : 'unverified');
    }
} catch (Throwable $e) {
    error_log('PayMongo channel readiness failed: ' . get_class($e));
    $response['channels'] = ['status' => 'error', 'items' => []];
}

if ($mode === 'live' && ($response['gateway']['status'] ?? '') === 'LIVE READY') {
    $qrReady = false;
    foreach ($response['channels']['items'] as $item) {
        if (($item['code'] ?? '') === 'qrph' && !empty($item['available_to_students'])) $qrReady = true;
    }
    if (!$qrReady) {
        $response['gateway'] = ['active' => false, 'status' => 'LIVE NOT READY', 'message' => 'The API and webhook are ready, but current QR Ph channel-specific availability has not been verified.'];
    } else {
        $response['gateway'] = ['active' => true, 'status' => 'LIVE READY', 'message' => 'Current API, webhook, and QR Ph channel checks passed for the live environment.'];
    }
}

if ($providerCheckRequested && !$providerCheckFailed) {
    $_SESSION['paymongo_status_last_attempt'] = ['timestamp' => time(), 'configuration_fingerprint' => $configurationFingerprint, 'success' => true];
    $response['verification'] = ['status' => 'CHECKED', 'checked_at' => $providerCheckedAt, 'age_seconds' => 0, 'source' => 'fresh_provider_check', 'stale' => false];
} elseif ($providerCheckRequested) {
    $_SESSION['paymongo_status_last_attempt'] = ['timestamp' => time(), 'configuration_fingerprint' => $configurationFingerprint, 'success' => false];
    $previous = hash_equals((string) ($_SESSION['paymongo_status_cache']['configuration_fingerprint'] ?? ''), $configurationFingerprint)
        ? ($_SESSION['paymongo_status_cache']['data']['verification']['checked_at'] ?? null)
        : null;
    $age = $previous ? max(0, time() - (int) strtotime((string) $previous)) : null;
    $response['verification'] = ['status' => 'FAILED', 'checked_at' => $previous, 'last_attempt_at' => $providerCheckedAt, 'age_seconds' => $age, 'source' => 'fresh_provider_check_failed', 'stale' => $age === null || $age > $statusCacheTtlSeconds];
} elseif (isset($_SESSION['paymongo_status_cache']['data']['verification']['checked_at'])
    && hash_equals((string) ($_SESSION['paymongo_status_cache']['configuration_fingerprint'] ?? ''), $configurationFingerprint)) {
    $previous = (string) $_SESSION['paymongo_status_cache']['data']['verification']['checked_at'];
    $age = max(0, time() - (int) strtotime($previous));
    $response['verification'] = ['status' => $age > $statusCacheTtlSeconds ? 'STALE' : 'CHECKED', 'checked_at' => $previous, 'age_seconds' => $age, 'source' => 'cached_provider_check', 'stale' => $age > $statusCacheTtlSeconds];
}

if ($providerCheckRequested && !$providerCheckFailed) {
    $_SESSION['paymongo_status_cache'] = [
        'timestamp' => time(),
        'configuration_fingerprint' => $configurationFingerprint,
        'data' => $response,
    ];
}
payMongoStatusRespond($response);

function payMongoSafeStatusMessage(string $category, ?string $mode = null): string
{
    return match ($category) {
        'AUTHENTICATION_FAILED' => 'PayMongo rejected the configured ' . ($mode === 'live' ? 'live' : 'test') . ' secret key. Confirm the active PAYMONGO_SK variable in HostForge and restart the app after updating it.',
        'CONFIGURATION_ERROR' => 'Required PayMongo configuration is missing or invalid.',
        'NETWORK_ERROR' => 'The server could not reach PayMongo.',
        'TIMEOUT' => 'The PayMongo request timed out.',
        default => 'PayMongo could not complete the technical status check.',
    };
}
