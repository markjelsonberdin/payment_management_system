<?php
/**
 * Centralized PayMongo Configuration
 * Loads environment variables and provides them securely.
 */

// Load Environment securely
require_once __DIR__ . '/env_loader.php';
payment_load_env(__DIR__ . '/../.env');

// Fetch Gateway Mode from Database securely
$gatewayMode = 'test'; // Default

try {
    // Use central database connection to ensure correct port (e.g. 3307) and credentials
    require_once __DIR__ . '/../database/db_connect.php';
    global $pdo;
    
    $stmt = $pdo->query("SELECT setting_value FROM payment_gateway_settings WHERE setting_key = 'gateway_mode'");
    if ($row = $stmt->fetch()) {
        $gatewayMode = $row['setting_value'] === 'live' ? 'live' : 'test';
    }
} catch (Exception $e) {
    // Failsafe: Default to test mode if DB is unreachable here
}

$isLive = ($gatewayMode === 'live');
$readPaymentEnv = static function (string $name): string {
    $value = getenv($name);
    return is_string($value) ? trim($value) : '';
};

return [
    'env'            => $gatewayMode,
    'public_key'     => $isLive ? $readPaymentEnv('PAYMONGO_PK_LIVE') : $readPaymentEnv('PAYMONGO_PK_TEST'),
    'secret_key'     => $isLive ? $readPaymentEnv('PAYMONGO_SK_LIVE') : $readPaymentEnv('PAYMONGO_SK_TEST'),
    'webhook_secret' => $isLive ? $readPaymentEnv('PAYMONGO_WHSEC_LIVE') : $readPaymentEnv('PAYMONGO_WHSEC_TEST'),
];
