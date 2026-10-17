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

    public function __construct(PDO $pdo)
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
    public function getChannelStatuses(PayMongoService $paymongo, string $env): array
    {
        $adminSettings = $this->getAdminSettings($env);
        
        $channels = $env === 'live' ? ['qrph'] : ['card', 'gcash', 'maya', 'qrph'];
        $providerCapabilities = [];
        if ($env === 'live') {
            try {
                $providerCapabilities = $paymongo->getMerchantCapabilities();
            } catch (Exception $e) {
                $providerCapabilities = [];
            }
        }
        $results = [];

        foreach ($channels as $channel) {
            // Sandbox capabilities are not reliable for local channel preview;
            // expose only the payment types supported by the hosted test flow.
            if ($env === 'test') {
                $providerActive = true;
            } else {
                $providerActive = isset($providerCapabilities[$channel]) && $providerCapabilities[$channel] === 'active';
            }
            
            $adminEnabled = $adminSettings[$channel];

            if ($providerActive && $adminEnabled) {
                $status = 'AVAILABLE';
                $message = 'Available to students';
            } elseif ($providerActive && !$adminEnabled) {
                $status = 'DISABLED_BY_ADMIN';
                $message = 'Disabled by administrator';
            } elseif (!$providerActive && $adminEnabled) {
                $status = 'NOT_ACTIVE_IN_PAYMONGO';
                $message = 'Not enabled in PayMongo';
            } else {
                $status = 'UNAVAILABLE';
                $message = 'Unavailable';
            }

            $results[$channel] = [
                'provider_active' => $providerActive,
                'admin_enabled'   => $adminEnabled,
                'status'          => $status,
                'message'         => $message
            ];
        }

        return $results;
    }

    /**
     * Checks if a specific payment method is completely available (Active in PayMongo AND Enabled by Admin)
     */
    public function isChannelAvailable(PayMongoService $paymongo, string $env, string $channelCode): bool
    {
        $allowedChannels = $env === 'test'
            ? ['card', 'gcash', 'maya', 'qrph']
            : ($env === 'live' ? ['qrph'] : []);
        if (!in_array($channelCode, $allowedChannels, true)) {
            return false;
        }

        $statuses = $this->getChannelStatuses($paymongo, $env);
        if (!isset($statuses[$channelCode])) {
            return false;
        }
        return $statuses[$channelCode]['status'] === 'AVAILABLE';
    }
}
