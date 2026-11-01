<?php
declare(strict_types=1);
// Native PHP session storage for policy tests only. No identities or factors are verified here.
if (PHP_SAPI !== 'cli') { throw new RuntimeException('CLI fixture only'); }
$paymentTestSessionDirectory = sys_get_temp_dir() . '/payment-security-session-' . bin2hex(random_bytes(12));
if (!mkdir($paymentTestSessionDirectory, 0700)) { throw new RuntimeException('Test session directory unavailable'); }
ini_set('session.save_path', $paymentTestSessionDirectory);
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('PAYMENT_POLICY_TEST');
if (!session_start()) { throw new RuntimeException('Test session unavailable'); }
register_shutdown_function(static function () use ($paymentTestSessionDirectory): void {
    if (session_status() === PHP_SESSION_ACTIVE) { session_destroy(); }
    foreach (glob($paymentTestSessionDirectory . '/sess_*') ?: [] as $file) { unlink($file); }
    rmdir($paymentTestSessionDirectory);
});
