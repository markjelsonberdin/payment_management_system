<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/modules/payment/includes/PayMongoConfigurationService.php';

$checks = 0;
function checkPayMongo(bool $condition, string $label): void
{
    global $checks;
    $checks++;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    echo "PASS: {$label}\n";
}

$pdo = new PDO('sqlite::memory:');
$outbox = new PaymentAuditOutboxService($pdo);
$service = new PayMongoConfigurationService($pdo, new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox));
$actor = ['id' => 7, 'name' => 'MIS Admin', 'role' => 'mis_admin'];

try {
    $service->update(['gateway_mode' => 'production2', 'correlation_id' => CatalogCorrelationId::generate()], $actor);
    checkPayMongo(false, 'arbitrary gateway mode rejected');
} catch (InvalidArgumentException $e) {
    checkPayMongo($e->getMessage() === 'GATEWAY_MODE_INVALID', 'arbitrary gateway mode rejected');
}

try {
    $service->update(['gateway_mode' => 'test', 'fee_policy' => 'arbitrary_fee_policy', 'correlation_id' => CatalogCorrelationId::generate()], $actor);
    checkPayMongo(false, 'arbitrary fee policy rejected');
} catch (InvalidArgumentException $e) {
    checkPayMongo($e->getMessage() === 'FEE_POLICY_INVALID', 'arbitrary fee policy rejected');
}

checkPayMongo(
    PayMongoConfigurationService::normalizeWebhookUrl('HTTPS://Example.COM/paymongo/webhook.php/')
        === 'https://example.com/paymongo/webhook.php',
    'webhook URL comparison normalizes scheme, host, and trailing slash'
);
checkPayMongo(PayMongoConfigurationService::normalizeWebhookUrl('not-a-url') === '', 'invalid webhook URL fails closed');

$page = file_get_contents($root . '/modules/payment/pages/mis_admin/online-payment-integration.php');
$status = file_get_contents($root . '/modules/payment/api/paymongo/status.php');
$test = file_get_contents($root . '/modules/payment/api/paymongo/test-connection.php');
$channels = file_get_contents($root . '/modules/payment/api/paymongo/channels.php');
$legacy = file_get_contents($root . '/modules/payment/api/payment-webhook.php');

checkPayMongo(str_contains($page, 'verifyCsrfToken') && str_contains($page, 'PayMongoIntegrationSecurity::requireActiveMisActor'), 'configuration save enforces CSRF and active MIS actor');
checkPayMongo((bool) preg_match('/name=["\']fee_policy["\']/', $page), 'validated processing-fee choices are available');
checkPayMongo(str_contains($page, 'pass_to_student') && str_contains($page, 'absorb_by_school'), 'processing-fee choices are allowlisted');
checkPayMongo(str_contains($page, 'class="paymongo-mask"') && str_contains($page, '••••••••••••••••') && str_contains($page, 'Keys stay masked'), 'credential values are masked by default in the initial UI');
checkPayMongo(str_contains($page, 'paymongo-key-view') && str_contains($page, 'paymongo-key-copy') && str_contains($page, 'ti ti-eye-off'), 'masked credential values have explicit view and copy controls');
checkPayMongo(!preg_match('/(?:PAYMONGO_SK_(?:TEST|LIVE)|PAYMONGO_WHSEC_(?:TEST|LIVE))\s*[=:]\s*["\'][^"\']+/i', $page), 'actual secret credentials are not embedded in initial HTML or JavaScript');
checkPayMongo(str_contains($page, 'csrf_token') && str_contains($page, 'credentials: \'same-origin\'') && str_contains($page, 'paymongo-credential.php'), 'view and copy controls use the protected same-origin credential API');
$credentialApi = file_get_contents($root . '/modules/payment/api/mis_admin/paymongo-credential.php');
checkPayMongo(str_contains($credentialApi, 'isAuthenticated()') && str_contains($credentialApi, 'requireAuth()'), 'credential access API requires an authenticated active session');
checkPayMongo(str_contains($credentialApi, 'verifyCsrfToken') && str_contains($credentialApi, 'requireActiveMisActor'), 'credential access API requires CSRF and an active authorized MIS actor');
checkPayMongo(str_contains(file_get_contents($root . '/modules/payment/includes/PayMongoIntegrationSecurity.php'), 'string $permission = \'integration.paymongo.manage\''), 'credential access is restricted to the PayMongo MIS permission');
checkPayMongo(str_contains($credentialApi, 'PAYMONGO_CREDENTIAL_ACCESSED'), 'credential access is audited');
checkPayMongo(str_contains($credentialApi, 'CREDENTIAL_ACCESS_UNAVAILABLE') && !str_contains($credentialApi, 'getMessage()'), 'credential API errors do not return underlying values or exception messages');
checkPayMongo(!str_contains($page, 'Payment gateway settings updated successfully.'), 'successful save has no passive green update banner');
checkPayMongo(!str_contains($page, 'sk_test_') && !str_contains($page, 'sk_live_') && !str_contains($page, 'whsec_'), 'HTML source contains no PayMongo key fragments');
checkPayMongo(str_contains($test, 'REQUEST_METHOD') && str_contains($test, "!== 'POST'") && str_contains($test, 'verifyCsrfToken'), 'connection test requires POST and CSRF');
checkPayMongo(str_contains($status, 'PayMongoIntegrationSecurity::requireActiveMisActor') && str_contains($channels, 'PayMongoIntegrationSecurity::requireActiveMisActor'), 'MIS status endpoints enforce current active actor');
checkPayMongo(str_contains($status, "'provider_check' => \$providerCheckRequested") && str_contains($status, 'if ($providerCheckRequested && $secretConfigured)'), 'provider diagnostic runs only when explicitly requested');
checkPayMongo(str_contains($status, "['status_source'] = 'last_provider_check'") && str_contains($status, "'configuration_fingerprint'") && str_contains($status, 'hash_equals'), 'same-configuration page loads restore the last verified session status without rechecking the provider');
checkPayMongo(str_contains($status, "'paymongo_last_config_update'") && str_contains($status, "'configuration_fingerprint' => \$configurationFingerprint"), 'saved configuration changes invalidate the cached provider result');
checkPayMongo(str_contains($page, 'fetchStatus(false, false)') && str_contains($page, 'fetchStatus(true, true)'), 'initial load and polling are local-only; explicit refresh requests provider status');
checkPayMongo(str_contains($page, "\$_SESSION['paymongo_config_saved'] = true") && str_contains($page, 'paymongoConfigSavedModal') && str_contains($page, 'Gateway configuration saved'), 'successful gateway saves show a one-time confirmation modal');
checkPayMongo(str_contains($page, 'const gatewayMessage = data.gateway.message;') && !str_contains($page, 'Last verified '), 'status banner omits the timestamp while retained readiness remains available');
checkPayMongo(str_contains($page, 'let providerStatusChecked = false') && str_contains($page, 'const renderProviderStatus = providerCheck || !providerStatusChecked') && str_contains($page, 'requestSequence < latestProviderCheckSequence') && str_contains($page, 'requestSequence < latestProviderCheckSequence || providerStatusChecked'), 'local polls and stale success or error responses cannot overwrite the latest explicit provider status');
checkPayMongo(str_contains($page, "gatewaySelect.addEventListener('change'") && str_contains($page, 'fetchChannelsStatus(); // Re-fetch capabilities for the new mode'), 'mode changes refresh local channel settings without invoking provider diagnostics');
checkPayMongo(str_contains($page, "const policyAllowed = mode !== 'live' || c === 'qrph';") && str_contains($page, "container.style.display = policyAllowed ? '' : 'none';") && str_contains($page, 'if (policyAllowed && div)'), 'live mode keeps non-QR methods hidden during capability checks and failures');
checkPayMongo(!str_contains($channels, 'getChannelStatuses(') && !str_contains($channels, 'new PayMongoService'), 'channel page-load status uses local settings without provider calls');
checkPayMongo(str_contains($page, "if (statusData.status === 'NOT_CHECKED')") && str_contains($page, "container.style.display = '';"), 'unverified local channel state remains visible on initial load');
checkPayMongo(strpos($test, 'CatalogCorrelationId::assertValid($correlationId)') < strpos($test, '(new PayMongoService())->testConnection()'), 'correlation ID is validated before provider client construction and request');
foreach (['AUTHENTICATION_FAILED', 'CONFIGURATION_ERROR', 'NETWORK_ERROR', 'TIMEOUT', 'PROVIDER_ERROR', 'NOT_CHECKED'] as $category) {
    checkPayMongo(str_contains($page, $category), "UI has explicit sanitized feedback mapping for {$category}");
}
foreach (['CONNECTED', 'AUTHENTICATION_FAILED', 'CONFIGURATION_ERROR', 'NETWORK_ERROR', 'TIMEOUT', 'PROVIDER_ERROR'] as $category) {
    checkPayMongo(str_contains($test, "'{$category}' =>"), "API returns a safe message for {$category}");
}
checkPayMongo(str_contains($page, 'data.api.connected && data.provider_check === true'), 'integration is shown connected only from a verified provider status result');
checkPayMongo(!preg_match('/->(?:createPaymentIntent|createQrPaymentMethod|attachPaymentIntent)\(/', $status . $channels . $test), 'MIS Admin status and diagnostic endpoints do not create payment objects');
checkPayMongo(str_contains($status, "['active' => false, 'status' => 'LIVE READY'") && str_contains($status, "['active' => false, 'status' => 'LIVE NOT READY'"), 'live diagnostics never activate the live gateway');
checkPayMongo(str_contains($status, "'status' => 'TEST READY'") && str_contains($status, "'status' => 'TEST NOT READY'") && str_contains($page, "data.gateway.status === 'TEST READY'") && str_contains($page, "data.gateway.status === 'TEST NOT READY'"), 'test mode displays explicit readiness only after provider checks');
checkPayMongo(str_contains($page, "if (ok && label === 'CONNECTED')") && str_contains($page, 'fetchStatus(true, true);') && str_contains($page, 'Authentication alone is not integration readiness'), 'successful connection test refreshes full provider, webhook, and mode readiness');
checkPayMongo(str_contains($page, 'let connectionTestRunning = false') && str_contains($page, 'if (connectionTestRunning) return;'), 'duplicate connection-test submissions are blocked while in flight');
checkPayMongo(str_contains($page, 'btnRefresh.disabled = true') && str_contains($page, 'btnRefresh.disabled = false'), 'refresh control blocks duplicate provider status requests while running');
checkPayMongo(str_contains($test, "'REQUEST_INVALID'") && str_contains($test, 'InvalidArgumentException'), 'invalid correlation ID receives a safe validation response');
checkPayMongo(str_contains($status, "'url_status' => 'UNVERIFIED'") && str_contains($status, "'MISMATCH'"), 'status API reports safe webhook URL states');
checkPayMongo(str_contains($test, 'PAYMONGO_CONNECTION_TESTED') || str_contains(file_get_contents($root . '/modules/payment/includes/PayMongoConfigurationService.php'), 'PAYMONGO_CONNECTION_TESTED'), 'connection test uses structured audit event');
checkPayMongo(str_contains($legacy, '410'), 'legacy webhook remains retired with HTTP 410');

$sensitivePatterns = ['PAYMONGO_SK_TEST', 'PAYMONGO_SK_LIVE', 'PAYMONGO_WHSEC_TEST', 'PAYMONGO_WHSEC_LIVE'];
foreach ([$status, $test, $channels] as $source) {
    foreach ($sensitivePatterns as $pattern) {
        checkPayMongo(!preg_match('/json_encode\([^;]*' . preg_quote($pattern, '/') . '/s', $source), "{$pattern} is not serialized by MIS APIs");
    }
}

echo "PayMongo MIS-5A regression checks passed: {$checks}\n";

