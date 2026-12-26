<?php
declare(strict_types=1);

require_once __DIR__ . '/ServiceSettingsRepository.php';
require_once __DIR__ . '/outbox/ServiceEventOutbox.php';

/**
 * Phase 4A: Dependency-Aware Readiness Evaluator for `/health.php?mode=ready`.
 *
 * Security invariants:
 * - Never exposes credentials, DSNs, raw SQL errors, stack traces, host paths, or PII.
 * - Returns HTTP 200 when core and payment databases are reachable, HTTP 503 when degraded.
 */
final class SystemHealthService
{
    public static function liveness(string $serviceName = 'SMS2'): array
    {
        return [
            'status' => 'ok',
            'service' => $serviceName,
            'mode' => 'liveness',
        ];
    }

    /**
     * Evaluates runtime dependency readiness.
     *
     * @return array{http_status:int,body:array<string,mixed>}
     */
    public static function readiness(?PDO $corePdo, ?PDO $paymentPdo, string $serviceName = 'SMS2'): array
    {
        $coreCheck = self::probePdo($corePdo);
        $paymentCheck = self::probePdo($paymentPdo);

        $settingsSplit = 'unavailable';
        $outboxMetrics = null;
        if ($paymentCheck['status'] === 'up' && $paymentPdo instanceof PDO) {
            try {
                $repo = new ServiceSettingsRepository($paymentPdo);
                $allSplit = $repo->hasSplitTable(ServiceSettingsRepository::OWNER_PAYMENT_GATEWAY)
                    && $repo->hasSplitTable(ServiceSettingsRepository::OWNER_OCR_SERVICE)
                    && $repo->hasSplitTable(ServiceSettingsRepository::OWNER_FEE_POLICY);
                $settingsSplit = $allSplit ? 'split_active' : 'legacy_fallback';
            } catch (Throwable) {
                $settingsSplit = 'unknown';
            }

            try {
                $hasOutbox = $paymentPdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'service_event_outbox' LIMIT 1");
                if ($hasOutbox && $hasOutbox->fetchColumn()) {
                    $outboxMetrics = (new ServiceEventOutbox($paymentPdo))->metrics();
                }
            } catch (Throwable) {
                $outboxMetrics = null;
            }
        }

        $identityAuthAvailable = is_file(__DIR__ . '/ServiceRequestAuthentication.php');
        $serviceKeysConfigured = trim((string) getenv('PAYMENT_SERVICE_KEYS')) !== '';
        $serviceIdConfigured = trim((string) getenv('SMS2_SERVICE_ID')) !== '' || $serviceKeysConfigured;

        $allDepsUp = ($coreCheck['status'] === 'up') && ($paymentCheck['status'] === 'up');
        $httpStatus = $allDepsUp ? 200 : 503;

        $feeSetupTabsEnabled = function_exists('paymentFeeSetupTabsEnabled')
            ? paymentFeeSetupTabsEnabled()
            : (strtolower(trim((string) getenv('PAYMENT_FEE_SETUP_TABS_ENABLED'))) === 'true');

        $body = [
            'status' => $allDepsUp ? 'ready' : 'degraded',
            'service' => $serviceName,
            'mode' => 'readiness',
            'timestamp_utc' => gmdate('c'),
            'fee_setup_tabs_enabled' => $feeSetupTabsEnabled,
            'dependencies' => [
                'core_db' => $coreCheck,
                'payment_db' => $paymentCheck,
                'service_identity' => [
                    'status' => $identityAuthAvailable ? 'available' : 'missing',
                    'service_id_configured' => $serviceIdConfigured,
                    'keys_configured' => $serviceKeysConfigured,
                ],
                'settings_split' => $settingsSplit,
                'outbox' => $outboxMetrics ?? ['status' => 'not_migrated'],
            ],
        ];

        if (!$feeSetupTabsEnabled) {
            $body['fee_setup_tabs_warning'] = 'FEE_SETUP_TABS_DISABLED_WHILE_LEGACY_FROZEN';
        }

        return [
            'http_status' => $httpStatus,
            'body' => $body,
        ];
    }

    /**
     * @return array{status:string,latency_ms:?int}
     */
    private static function probePdo(?PDO $pdo): array
    {
        if (!($pdo instanceof PDO)) {
            return ['status' => 'down', 'latency_ms' => null];
        }
        $start = hrtime(true);
        try {
            $ok = (int) $pdo->query('SELECT 1')->fetchColumn() === 1;
            $elapsedMs = (int) round((hrtime(true) - $start) / 1_000_000);
            return ['status' => $ok ? 'up' : 'down', 'latency_ms' => $elapsedMs];
        } catch (Throwable) {
            return ['status' => 'down', 'latency_ms' => null];
        }
    }
}
