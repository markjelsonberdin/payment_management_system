<?php
// Load the Payment module's single local secret file when present. Hosted
// environment variables remain authoritative and are not overwritten.
require_once __DIR__ . '/../config/env_loader.php';
payment_load_env(__DIR__ . '/../.env');

// Payment owns financial records. Prefer PAYMENT_DB_* so its connection
// remains independent from the SMS2 Core authentication connection.
// The DB_* fallback preserves existing local installations during migration.
$host = getenv('PAYMENT_DB_HOST') ?: (getenv('DB_HOST') ?: '127.0.0.1');
$port = getenv('PAYMENT_DB_PORT') ?: (getenv('DB_PORT') ?: '3307');
$dbname = getenv('PAYMENT_DB_DATABASE') ?: (getenv('DB_DATABASE') ?: 'payment_db');
$username = getenv('PAYMENT_DB_USER') ?: (getenv('DB_USERNAME') ?: 'root');
$password = getenv('PAYMENT_DB_PASS') ?: (getenv('DB_PASSWORD') ?: '');
$charset = getenv('PAYMENT_DB_CHARSET') ?: 'utf8mb4';

try {
    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$dbname;charset=$charset", $username, $password);
    
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    // Payment business timestamps use Philippine Standard Time consistently.
    $pdo->exec("SET time_zone = '+08:00'");
    
} catch(PDOException $e) {
    error_log('Payment database connection failed: ' . $e->getMessage());
    if (defined('PAYMENT_DB_SAFE_FAILURE') && PAYMENT_DB_SAFE_FAILURE) {
        $pdo = null;
        return;
    }
    http_response_code(503);
    die('The Payment database is unavailable.');
}
?>
