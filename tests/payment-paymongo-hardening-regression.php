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
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE payment_gateway_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL)');
$pdo->exec('CREATE TABLE payment_audit_outbox (
    audit_outbox_id INTEGER PRIMARY KEY AUTOINCREMENT, correlation_id TEXT UNIQUE, request_fingerprint TEXT,
    action TEXT, module_key TEXT, entity_type TEXT, entity_id INTEGER, detail TEXT, before_state TEXT,
    after_state TEXT, committed_result TEXT, actor_user_id INTEGER, actor_user_name TEXT, actor_role_key TEXT,
    actor_ip_address TEXT, actor_user_agent TEXT, delivery_status TEXT, attempt_count INTEGER,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT
)');
$pdo->exec("INSERT INTO payment_gateway_settings VALUES ('fee_policy', 'pass_to_student')");
$outbox = new PaymentAuditOutboxService($pdo);
$service = new PayMongoConfigurationService($pdo, new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox));
$actor = ['id' => 7, 'name' => 'MIS Admin', 'role' => 'mis_admin'];

try {
    $service->update(['gateway_mode' => 'production2', 'correlation_id' => CatalogCorrelationId::generate()], $actor);
    checkPayMongo(false, 'arbitrary gateway mode rejected');
} catch (InvalidArgumentException $e) {
    checkPayMongo($e->getMessage() === 'GATEWAY_MODE_INVALID', 'arbitrary gateway mode rejected');
}

$service->update(['gateway_mode' => 'test', 'fee_policy' => 'absorb_by_school', 'correlation_id' => CatalogCorrelationId::generate()], $actor);
checkPayMongo($pdo->query("SELECT setting_value FROM payment_gateway_settings WHERE setting_key='fee_policy'")->fetchColumn() === 'pass_to_student', 'MIS technical configuration ignores submitted fee_policy and preserves existing financial policy');
checkPayMongo(!array_key_exists('fee_policy', $service->currentTechnicalState()), 'MIS technical audit state excludes fee policy');

require_once $root . '/modules/payment/includes/PaymentFeePolicyService.php';
$feeService = new PaymentFeePolicyService($pdo, new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox));
$accountingActor = ['id' => 9, 'name' => 'Accounting Admin', 'role' => 'accounting_admin'];
foreach (PaymentFeePolicyService::POLICIES as $policy) {
    $saved = $feeService->update($policy, CatalogCorrelationId::generate(), $accountingActor);
    checkPayMongo(!empty($saved['committed']) && $feeService->current()['value'] === $policy, 'Accounting Admin saves supported fee policy ' . $policy);
}
try {
    $feeService->update('absorb_by_student', CatalogCorrelationId::generate(), $accountingActor);
    checkPayMongo(false, 'unsupported fee policy rejected');
} catch (InvalidArgumentException $e) {
    checkPayMongo($e->getMessage() === 'FEE_POLICY_INVALID', 'unsupported fee policy rejected');
}
try {
    $feeService->update(null, CatalogCorrelationId::generate(), $accountingActor);
    checkPayMongo(false, 'missing fee policy rejected');
} catch (InvalidArgumentException $e) {
    checkPayMongo($e->getMessage() === 'FEE_POLICY_INVALID', 'missing fee policy rejected');
}
$feeHistory = $feeService->history();
checkPayMongo(count($feeHistory) === 2 && $feeHistory[0]['actor_user_name'] === 'Accounting Admin', 'policy audit history records actor and each committed update');
checkPayMongo($feeHistory[0]['before_state']['fee_policy'] === 'pass_to_student' && $feeHistory[0]['after_state']['fee_policy'] === 'absorb_by_school', 'policy audit history records before and after values');
$auditFailurePdo = new PDO('sqlite::memory:');
$auditFailurePdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$auditFailurePdo->exec('CREATE TABLE payment_gateway_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL)');
$auditFailurePdo->exec("INSERT INTO payment_gateway_settings VALUES ('fee_policy','pass_to_student')");
$auditFailureService = new PaymentFeePolicyService($auditFailurePdo, new SchoolSalesCatalogMutationInfrastructure($auditFailurePdo, new PaymentAuditOutboxService($auditFailurePdo)));
try {
    $auditFailureService->update('absorb_by_school', CatalogCorrelationId::generate(), $accountingActor);
    checkPayMongo(false, 'outbox insertion failure does not return success');
} catch (PDOException) {
    checkPayMongo($auditFailurePdo->query("SELECT setting_value FROM payment_gateway_settings WHERE setting_key='fee_policy'")->fetchColumn() === 'pass_to_student', 'audit outbox insertion failure rolls back the policy write');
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
checkPayMongo(!preg_match('/name=["\']fee_policy["\']/', $page) && !str_contains(file_get_contents($root . '/modules/payment/includes/PayMongoConfigurationService.php'), "['fee_policy'") , 'MIS PayMongo page and technical service have no fee-policy write control');
$feePolicyPage = file_get_contents($root . '/modules/payment/pages/accounting_admin/payment-fee-policy.php');
checkPayMongo(str_contains($feePolicyPage, "requirePaymentPermission('fee.manage')") && str_contains($feePolicyPage, "!== 'accounting_admin'"), 'fee policy workflow enforces Accounting Admin role and permission server-side');
checkPayMongo(str_contains(file_get_contents($root . '/tests/payment-accounting-role-matrix-regression.php'), "denyRole('accounting_officer'") && str_contains(file_get_contents($root . '/tests/payment-accounting-role-matrix-regression.php'), "denyRole('mis_admin'") && str_contains(file_get_contents($root . '/tests/payment-accounting-role-matrix-regression.php'), "denyRole('cashier'"), 'Existing role matrix denies fee.manage to Officer, MIS Admin, and Cashier');
checkPayMongo(str_contains($feePolicyPage, 'verifyCsrfToken') && str_contains($feePolicyPage, 'payment_audit_outbox') === false, 'fee policy workflow validates CSRF and reads history through its service');
checkPayMongo(str_contains($feePolicyPage, 'pass_to_student') && str_contains($feePolicyPage, 'absorb_by_school'), 'Accounting Admin page exposes only the supported fee policies');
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
checkPayMongo(!preg_match('/(?:pk|sk)_(?:live|test)_[A-Za-z0-9_-]{12,}|whsec_[A-Za-z0-9_-]{12,}/', $page), 'HTML source contains no PayMongo credential values (mode prefixes are allowed)');
checkPayMongo(str_contains($test, 'REQUEST_METHOD') && str_contains($test, "!== 'POST'") && str_contains($test, 'verifyCsrfToken'), 'connection test requires POST and CSRF');
checkPayMongo(str_contains($status, 'PayMongoIntegrationSecurity::requireActiveMisActor') && str_contains($channels, 'PayMongoIntegrationSecurity::requireActiveMisActor'), 'MIS status endpoints enforce current active actor');
checkPayMongo(str_contains($status, "'provider_check' => \$providerCheckRequested") && str_contains($status, 'if ($providerCheckRequested && $apiCredentialsFormatValid)'), 'provider diagnostic runs only when explicitly requested with mode-matched credentials');
checkPayMongo(str_contains($status, "'source' => 'cached_provider_check'") && str_contains($status, "'configuration_fingerprint'") && str_contains($status, 'hash_equals'), 'same-configuration page loads preserve original provider verification time and identify cache source');
checkPayMongo(str_contains($status, "'paymongo_last_config_update'") && str_contains($status, "'configuration_fingerprint' => \$configurationFingerprint"), 'saved configuration changes invalidate the cached provider result');
checkPayMongo(str_contains($page, 'fetchStatus(false, true);') && str_contains($page, 'fetchStatus(true, true)'), 'page entry restores or automatically checks provider status; explicit refresh forces a fresh check');
checkPayMongo(str_contains($page, "\$_SESSION['paymongo_config_saved'] = true") && str_contains($page, 'paymongoConfigSavedModal') && str_contains($page, 'Gateway configuration saved'), 'successful gateway saves show a one-time confirmation modal');
checkPayMongo(str_contains($page, 'const gatewayMessage = data.gateway.message;') && !str_contains($page, 'Last verified '), 'restored readiness is shown without a timestamp in the status banner');
checkPayMongo(str_contains($page, 'let providerStatusChecked = false') && str_contains($page, 'const renderProviderStatus = providerCheck || !providerStatusChecked') && str_contains($page, 'requestSequence < latestProviderCheckSequence') && str_contains($page, 'requestSequence < latestProviderCheckSequence || providerStatusChecked'), 'local polls and stale success or error responses cannot overwrite the latest explicit provider status');
checkPayMongo(str_contains($page, "gatewaySelect.addEventListener('change'") && str_contains($page, 'fetchChannelsStatus(); // Re-fetch capabilities for the new mode'), 'mode changes refresh local channel settings without invoking provider diagnostics');
checkPayMongo(str_contains($page, "const policyAllowed = mode !== 'live' || c === 'qrph';") && str_contains($page, "container.style.display = policyAllowed ? '' : 'none';") && str_contains($page, 'if (policyAllowed && div)'), 'live mode keeps non-QR methods hidden during capability checks and failures');
checkPayMongo(!str_contains($channels, 'getChannelStatuses(') && !str_contains($channels, 'new PayMongoService'), 'channel page-load status uses local settings without provider calls');
checkPayMongo(str_contains($page, "statusData.status === 'TEST_ONLY_UNVERIFIED'") && str_contains($page, "statusData.status === 'UNVERIFIED'"), 'test channels are labeled test-only and live missing evidence stays visible as unverified');
checkPayMongo(strpos($test, 'CatalogCorrelationId::assertValid($correlationId)') < strpos($test, '(new PayMongoService())->testConnection()'), 'correlation ID is validated before provider client construction and request');
foreach (['AUTHENTICATION_FAILED', 'CONFIGURATION_ERROR', 'NETWORK_ERROR', 'TIMEOUT', 'PROVIDER_ERROR', 'NOT_CHECKED'] as $category) {
    checkPayMongo(str_contains($page, $category), "UI has explicit sanitized feedback mapping for {$category}");
}
foreach (['CONNECTED', 'AUTHENTICATION_FAILED', 'CONFIGURATION_ERROR', 'NETWORK_ERROR', 'TIMEOUT', 'PROVIDER_ERROR'] as $category) {
    checkPayMongo(str_contains($test, "'{$category}' =>"), "API returns a safe message for {$category}");
}
checkPayMongo(str_contains($page, 'data.api.connected && data.provider_check === true'), 'integration is shown connected only from a verified provider status result');
checkPayMongo(str_contains($page, "if (ok && label === 'CONNECTED')") && str_contains($page, 'fetchStatus(true, true);') && str_contains($page, 'Authentication alone is not integration readiness'), 'successful connection test refreshes full provider, webhook, and mode readiness');
checkPayMongo(!preg_match('/->(?:createPaymentIntent|createQrPaymentMethod|attachPaymentIntent)\(/', $status . $channels . $test), 'MIS Admin status and diagnostic endpoints do not create payment objects');
checkPayMongo(str_contains($status, "'status' => 'LIVE READY'") && str_contains($status, "'status' => 'LIVE NOT READY'") && str_contains($status, "['active' => true, 'status' => 'LIVE READY'"), 'live readiness activates only after current QR Ph evidence and required checks pass');
checkPayMongo(str_contains($status, "'status' => 'TEST READY'") && str_contains($status, "'status' => 'TEST NOT READY'") && str_contains($page, "data.gateway.status === 'TEST READY'") && str_contains($page, "data.gateway.status === 'TEST NOT READY'"), 'test mode displays explicit readiness only after provider checks');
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

