<?php
declare(strict_types=1);

// Loopback-only allowlist router for the component fixture. Never expose the repository tree.
$allowed = [
    '/tests/browser/google-ocr-modals-fixture.html' => __DIR__ . '/google-ocr-modals-fixture.html',
    '/tests/browser/google-ocr-modals-fixture.js' => __DIR__ . '/google-ocr-modals-fixture.js',
    '/assets/vendor/bootstrap/bootstrap.min.css' => dirname(__DIR__, 2) . '/assets/vendor/bootstrap/bootstrap.min.css',
    '/assets/vendor/bootstrap/bootstrap.bundle.min.js' => dirname(__DIR__, 2) . '/assets/vendor/bootstrap/bootstrap.bundle.min.js',
    '/assets/css/theme.css' => dirname(__DIR__, 2) . '/assets/css/theme.css',
    '/assets/js/theme.js' => dirname(__DIR__, 2) . '/assets/js/theme.js',
    '/modules/payment/assets/css/payment-theme-compat.css' => dirname(__DIR__, 2) . '/modules/payment/assets/css/payment-theme-compat.css',
    '/modules/payment/assets/css/payment-mis-admin.css' => dirname(__DIR__, 2) . '/modules/payment/assets/css/payment-mis-admin.css',
    '/modules/payment/assets/css/mis/google-ocr-config.css' => dirname(__DIR__, 2) . '/modules/payment/assets/css/mis/google-ocr-config.css',
    '/modules/payment/assets/css/mis/google-ocr-colors.css' => dirname(__DIR__, 2) . '/modules/payment/assets/css/mis/google-ocr-colors.css',
    '/modules/payment/assets/css/mis/google-ocr-readiness.css' => dirname(__DIR__, 2) . '/modules/payment/assets/css/mis/google-ocr-readiness.css',
    '/modules/payment/assets/css/mis/google-ocr-modals.css' => dirname(__DIR__, 2) . '/modules/payment/assets/css/mis/google-ocr-modals.css',
    '/modules/payment/assets/js/payment-ocr-administration.js' => dirname(__DIR__, 2) . '/modules/payment/assets/js/payment-ocr-administration.js',
];

if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$file = is_string($path) ? ($allowed[$path] ?? null) : null;
if (!is_string($file) || !is_file($file) || !is_readable($file)) {
    http_response_code(404);
    exit;
}

$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$contentTypes = [
    'css' => 'text/css; charset=utf-8',
    'html' => 'text/html; charset=utf-8',
    'js' => 'text/javascript; charset=utf-8',
];
header('Content-Type: ' . ($contentTypes[$extension] ?? 'application/octet-stream'));
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . (string) filesize($file));
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
    readfile($file);
}
