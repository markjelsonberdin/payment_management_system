<?php
/**
 * SMS 2 - Payment Channel Service
 * Handles the logic for checking channel availability based on PayMongo capabilities and Admin settings.
 */

declare(strict_types=1);

require_once __DIR__ . '/paymongo/PayMongoService.php';

class PaymentChannelService
{
    private PDO $pdo;
    private array $adminSettingsCache = [];

    public function __construct(PDO $pdo, private readonly ?array $liveConfiguration = null)
    {
        $this->pdo = $pdo;
    }

    /**
     * Get the active environment mode (test/live)
     */
    public function getActiveEnvironment(): string
    {
        $stmt = $this->pdo->query("SELECT setting_value FROM payment_gateway_settings WHERE setting_key = 'gateway_mode'");
        $environment = (string) ($stmt->fetchColumn() ?: 'test');
        return in_array($environment, ['test', 'live'], true) ? $environment : 'test';
    }

    /**
     * Get admin channel settings for a specific environment
     */
    public function getAdminSettings(string $env): array
    {
        if (isset($this->adminSettingsCache[$env])) {
            return $this->adminSettingsCache[$env];
        }

        $prefix = ($env === 'live') ? 'live_' : 'test_';
        
        $stmt = $this->pdo->prepare("SELECT setting_key, setting_value FROM payment_gateway_settings WHERE setting_key LIKE :prefix");
        $stmt->execute([':prefix' => $prefix . 'channel_%']);
        
        $settings = [
            'gcash' => $env === 'test',
            'maya'  => $env === 'test',
            'card'  => $env === 'test',
            'qrph'  => $env === 'test',
        ];

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $channelName = str_replace($prefix . 'channel_', '', $row['setting_key']);
            if (array_key_exists($channelName, $settings)) {
                $settings[$channelName] = ($row['setting_value'] === '1');
            }
        }
        
        $this->adminSettingsCache[$env] = $settings;
        return $settings;
    }

    /**
     * Evaluates the final statuses of all channels for the specified environment
     */
    public function getChannelStatuses(PayMongoService $paymongo, string $env, bool $forceProviderCheck = false): array
    {
        $adminSettings = $this->getAdminSettings($env);
        
        $channels = $env === 'live' ? ['qrph'] : ['card', 'gcash', 'maya', 'qrph'];
        $providerCapabilities = [];
        $capabilityCheckSucceeded = false;
        $capabilityCheckedAt = null;
        $capabilitySource = 'none';
        $liveIntegrationReady = false;
        if ($env === 'live') {
            $config = $this->liveConfiguration ?? require __DIR__ . '/../config/paymongo.php';
            $expectedWebhookUrl = defined('BASE_URL')
                ? rtrim((string) BASE_URL, '/') . '/modules/payment/api/paymongo/webhook.php'
                : '';
            $fingerprint = hash('sha256', implode("\0", [
                $env, (string) ($config['secret_key'] ?? ''), (string) ($config['webhook_secret'] ?? ''),
                $expectedWebhookUrl,
            ]));
            $cached = $_SESSION['paymongo_channel_capability_cache'] ?? null;
            $cacheAge = is_array($cached) ? max(0, time() - (int) ($cached['timestamp'] ?? 0)) : PHP_INT_MAX;
            if (!$forceProviderCheck && is_array($cached) && is_array($cached['capabilities'] ?? null)
                && hash_equals((string) ($cached['fingerprint'] ?? ''), $fingerprint) && $cacheAge <= 300) {
                $providerCapabilities = $cached['capabilities'];
                $capabilityCheckedAt = $cached['checked_at'] ?? null;
                $capabilityCheckSucceeded = !empty($cached['success']);
                $liveIntegrationReady = !empty($cached['integration_ready']);
                $capabilitySource = !empty($cached['success']) ? 'cached_provider_capability_check' : 'cached_failed_provider_check';
            } else {
                $previousCheckedAt = is_array($cached) && hash_equals((string) ($cached['fingerprint'] ?? ''), $fingerprint)
                    ? ($cached['checked_at'] ?? null) : null;
                try {
                    if ($expectedWebhookUrl === '' || !str_starts_with($expectedWebhookUrl, 'https://')
                        || (string) ($config['webhook_secret'] ?? '') === '') {
                        throw new RuntimeException('LIVE_WEBHOOK_CONFIGURATION_UNAVAILABLE');
                    }
                    $webhookResponse = $paymongo->testConnection();
                    $webhooks = is_array($webhookResponse['data'] ?? null) ? $webhookResponse['data'] : [];
                    $webhookReady = $this->hasReadyWebhook($webhooks, $expectedWebhookUrl);
                    $providerCapabilities = $paymongo->getMerchantCapabilities();
                    $capabilityCheckSucceeded = true;
                    $capabilityCheckedAt = gmdate('c');
                    $capabilitySource = 'fresh_provider_capability_check';
                    $liveIntegrationReady = $webhookReady;
                    if (isset($_SESSION) && is_array($_SESSION)) {
                        $_SESSION['paymongo_channel_capability_cache'] = [
                            'timestamp' => time(), 'checked_at' => $capabilityCheckedAt, 'fingerprint' => $fingerprint,
                            'success' => true, 'integration_ready' => $liveIntegrationReady, 'capabilities' => $providerCapabilities,
                        ];
                    }
                } catch (Throwable $e) {
                    $capabilityCheckSucceeded = false;
                    $providerCapabilities = [];
                    $capabilitySource = 'fresh_provider_capability_check_failed';
                    $capabilityCheckedAt = $previousCheckedAt;
                    if (isset($_SESSION) && is_array($_SESSION)) {
                        $_SESSION['paymongo_channel_capability_cache'] = [
                            'timestamp' => time(), 'checked_at' => $previousCheckedAt, 'fingerprint' => $fingerprint,
                            'success' => false, 'integration_ready' => false, 'capabilities' => [],
                        ];
                    }
                }
            }
        }
        $results = [];

        foreach ($channels as $channel) {
            if ($env === 'test') {
                $providerActive = null;
            } else {
                $providerActive = isset($providerCapabilities[$channel]) && $providerCapabilities[$channel] === 'active'
                    ? true
                    : null;
            }
            
            $adminEnabled = $adminSettings[$channel];

            if ($env === 'test' && $adminEnabled) {
                $status = 'TEST_ONLY_UNVERIFIED';
                $message = 'Enabled for sandbox testing only; provider capability is unverified.';
            } elseif (!$adminEnabled) {
                $status = 'DISABLED_BY_CONFIGURATION';
                $message = 'Disabled by local configuration';
            } elseif ($providerActive === true && $capabilityCheckSucceeded && ($env !== 'live' || $liveIntegrationReady)) {
                $status = 'AVAILABLE';
                $message = 'Channel-specific provider evidence confirms availability.';
            } elseif ($providerActive === true && $capabilityCheckSucceeded) {
                $status = 'NOT_READY';
                $message = 'QR Ph is provider-active, but the live webhook readiness checks have not passed.';
            } else {
                $status = 'UNVERIFIED';
                $message = 'No current channel-specific provider evidence is available.';
            }

            $results[$channel] = [
                'provider_active' => $providerActive,
                'admin_enabled'   => $adminEnabled,
                'test_only'       => $env === 'test',
                'verification_source' => $env === 'live' ? $capabilitySource : 'none',
                'verified_at' => $capabilityCheckedAt,
                'verification_age_seconds' => $env === 'live' && $capabilityCheckedAt ? max(0, time() - (int) strtotime((string) $capabilityCheckedAt)) : null,
                'verification_stale' => $env === 'live' && $capabilityCheckedAt ? time() - (int) strtotime((string) $capabilityCheckedAt) > 300 : true,
                'integration_ready' => $env === 'live' ? $liveIntegrationReady : null,
                'status'          => $status,
                'message'         => $message
            ];
        }

        return $results;
    }

    /**
     * Test checkout is sandbox-only and follows the local channel toggle. Live
     * checkout requires a fresh, explicit channel-specific provider capability.
     */
    public function isChannelAvailable(PayMongoService $paymongo, string $env, string $channelCode, bool $forceProviderCheck = false): bool
    {
        $allowedChannels = $env === 'test'
            ? ['card', 'gcash', 'maya', 'qrph']
            : ($env === 'live' ? ['qrph'] : []);
        if (!in_array($channelCode, $allowedChannels, true)) {
            return false;
        }

        $statuses = $this->getChannelStatuses($paymongo, $env, $forceProviderCheck);
        if (!isset($statuses[$channelCode])) {
            return false;
        }
        if ($env === 'test') {
            return !empty($statuses[$channelCode]['admin_enabled']) && !empty($statuses[$channelCode]['test_only']);
        }
        return $statuses[$channelCode]['status'] === 'AVAILABLE'
            && $statuses[$channelCode]['provider_active'] === true
            && !empty($statuses[$channelCode]['integration_ready'])
            && $statuses[$channelCode]['verification_source'] === 'fresh_provider_capability_check';
    }

    /** @param list<array<string,mixed>> $webhooks */
    private function hasReadyWebhook(array $webhooks, string $expectedUrl): bool
    {
        $normalize = static function (string $url): string {
            $parts = parse_url(trim($url));
            if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) return '';
            $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
            return strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']) . $port . rtrim('/' . ltrim((string) ($parts['path'] ?? ''), '/'), '/');
        };
        $expected = $normalize($expectedUrl);
        foreach ($webhooks as $webhook) {
            $attributes = is_array($webhook['attributes'] ?? null) ? $webhook['attributes'] : [];
            if (($attributes['status'] ?? '') !== 'enabled' || empty($attributes['livemode'])) continue;
            $events = is_array($attributes['events'] ?? null) ? $attributes['events'] : [];
            if (!in_array('payment.paid', $events, true)) continue;
            if ($expected !== '' && hash_equals($expected, $normalize((string) ($attributes['url'] ?? '')))) return true;
        }
        return false;
    }
}
