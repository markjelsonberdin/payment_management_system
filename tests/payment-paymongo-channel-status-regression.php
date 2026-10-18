<?php
declare(strict_types=1);

require_once __DIR__ . '/../modules/payment/includes/PaymentChannelService.php';
if (!defined('BASE_URL')) define('BASE_URL', 'https://sms2.example.test');
$_SESSION = [];

final class MockPayMongoChannels extends PayMongoService
{
    public array $capabilities = [];
    public array $webhooks = [];
    public bool $failCapabilities = false;
    public bool $failConnection = false;
    public int $connectionCalls = 0;
    public int $capabilityCalls = 0;

    public function __construct() {}
    public function testConnection(): array
    {
        $this->connectionCalls++;
        if ($this->failConnection) throw new RuntimeException('mock connectivity failure');
        return ['data' => $this->webhooks];
    }
    public function getMerchantCapabilities(): array
    {
        $this->capabilityCalls++;
        if ($this->failCapabilities) throw new RuntimeException('mock provider failure');
        return $this->capabilities;
    }
}

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    $checks++;
};
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE payment_gateway_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL)');
$pdo->exec("INSERT INTO payment_gateway_settings VALUES ('gateway_mode','test'),('test_channel_card','1'),('test_channel_gcash','0'),('test_channel_maya','1'),('test_channel_qrph','1'),('live_channel_qrph','1'),('live_channel_card','1')");
$config = ['secret_key' => 'mock-secret', 'webhook_secret' => 'mock-webhook'];
$mock = new MockPayMongoChannels();
$service = new PaymentChannelService($pdo, $config);
$testStatuses = $service->getChannelStatuses($mock, 'test');
$check($testStatuses['card']['status'] === 'TEST_ONLY_UNVERIFIED' && $testStatuses['card']['provider_active'] === null && $testStatuses['card']['test_only'], 'Enabled sandbox card is explicitly test-only and provider-unverified');
$check($testStatuses['gcash']['status'] === 'DISABLED_BY_CONFIGURATION' && !$service->isChannelAvailable($mock, 'test', 'gcash'), 'Disabled test method is not available');
$check($service->isChannelAvailable($mock, 'test', 'maya') && $mock->capabilityCalls === 0, 'Enabled sandbox checkout remains available without a false provider claim or provider request');

$pdo->exec("UPDATE payment_gateway_settings SET setting_value='live' WHERE setting_key='gateway_mode'");
$mock->capabilities = ['qrph' => 'active', 'card' => 'active'];
$mock->webhooks = [['attributes' => ['status' => 'enabled', 'livemode' => true, 'events' => ['payment.paid'], 'url' => BASE_URL . '/modules/payment/api/paymongo/webhook.php']]];
$live = new PaymentChannelService($pdo, $config);
$liveStatuses = $live->getChannelStatuses($mock, 'live');
$checkedAt = $liveStatuses['qrph']['verified_at'];
$check(array_keys($liveStatuses) === ['qrph'] && $liveStatuses['qrph']['status'] === 'AVAILABLE' && $liveStatuses['qrph']['integration_ready'], 'Live mode exposes only QR Ph after current capability, API, and webhook checks');
$check(!$live->isChannelAvailable($mock, 'live', 'card') && $mock->capabilityCalls === 1 && $mock->connectionCalls === 1, 'Card is rejected in live mode without another provider request');
$mock->capabilities = [];
$cachedStatuses = $live->getChannelStatuses($mock, 'live');
$check($cachedStatuses['qrph']['status'] === 'AVAILABLE' && $cachedStatuses['qrph']['verification_source'] === 'cached_provider_capability_check' && $cachedStatuses['qrph']['verified_at'] === $checkedAt, 'Five-minute cache preserves original successful verification time');
$check($mock->capabilityCalls === 1 && $mock->connectionCalls === 1, 'Fresh cached evidence avoids duplicate provider checks');

$_SESSION = [];
$mock->capabilities = ['card' => 'active'];
$partial = (new PaymentChannelService($pdo, $config))->getChannelStatuses($mock, 'live');
$check($partial['qrph']['status'] === 'UNVERIFIED' && $partial['qrph']['provider_active'] === null, 'Partial capability response omitting QR Ph remains unverified');

$_SESSION = [];
$mock->capabilities = ['qrph' => 'active'];
$mock->webhooks = [];
$webhookMissing = (new PaymentChannelService($pdo, $config))->getChannelStatuses($mock, 'live');
$check($webhookMissing['qrph']['status'] === 'NOT_READY' && !$webhookMissing['qrph']['integration_ready'], 'Verified channel is not live-available without required webhook readiness');

$_SESSION = [];
$mock->webhooks = [['attributes' => ['status' => 'enabled', 'livemode' => true, 'events' => ['payment.paid'], 'url' => BASE_URL . '/modules/payment/api/paymongo/webhook.php']]];
$mock->failCapabilities = true;
$failed = (new PaymentChannelService($pdo, $config))->getChannelStatuses($mock, 'live');
$check($failed['qrph']['status'] === 'UNVERIFIED' && str_contains($failed['qrph']['verification_source'], 'failed'), 'Failed capability request remains unverified');
$mock->failCapabilities = false;

$_SESSION = [];
$mock->failConnection = true;
$connectivityFailed = (new PaymentChannelService($pdo, $config))->getChannelStatuses($mock, 'live');
$check($connectivityFailed['qrph']['status'] === 'UNVERIFIED' && !$connectivityFailed['qrph']['integration_ready'], 'Provider connectivity failure cannot verify live channel readiness');
$mock->failConnection = false;

$_SESSION = [];
$mock->capabilities = ['qrph' => 'active'];
$seedService = new PaymentChannelService($pdo, $config);
$seedService->getChannelStatuses($mock, 'live');
$beforeForced = $mock->capabilityCalls;
$mock->capabilities = [];
$check(!$seedService->isChannelAvailable($mock, 'live', 'qrph', true) && $mock->capabilityCalls === $beforeForced + 1, 'Forced initiation revalidation bypasses a fresh cache and rejects missing evidence');

$cacheFingerprint = hash('sha256', implode("\0", ['live', $config['secret_key'], $config['webhook_secret'], BASE_URL . '/modules/payment/api/paymongo/webhook.php']));
$_SESSION = ['paymongo_channel_capability_cache' => [
    'timestamp' => time() - 301, 'checked_at' => gmdate('c', time() - 301), 'fingerprint' => $cacheFingerprint,
    'success' => true, 'integration_ready' => true, 'capabilities' => ['qrph' => 'active'],
]];
$beforeStale = $mock->capabilityCalls;
$mock->capabilities = ['qrph' => 'active'];
$refreshed = (new PaymentChannelService($pdo, $config))->getChannelStatuses($mock, 'live');
$check($mock->capabilityCalls === $beforeStale + 1 && $refreshed['qrph']['verification_source'] === 'fresh_provider_capability_check', 'Evidence older than five minutes is refreshed before it can be used');

echo "PayMongo channel status regression: {$checks} checks passed.\n";
