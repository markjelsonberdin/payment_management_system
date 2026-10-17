<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
// Reuse the existing authenticated, CSRF-protected payment initializer. It
// allows hosted checkout methods only while the saved environment is test.
require __DIR__ . '/create-qr-payment.php';
