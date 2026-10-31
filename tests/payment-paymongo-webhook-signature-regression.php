<?php
declare(strict_types=1);

/**
 * Signature-slot regression with real positive/negative calls.
 * A negative assertion must never catch its own test failure as expected rejection.
 */
$root = dirname(__DIR__);
define('ROOT_PATH', $root);
require_once $root . '/modules/payment/includes/paymongo/PayMongoWebhookSecurityService.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE payment_gateway_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT)');
$pdo->exec('CREATE TABLE payments (payment_id INTEGER PRIMARY KEY, payment_status TEXT)');

$oldTest = getenv('PAYMONGO_WHSEC_TEST');
$oldLive = getenv('PAYMONGO_WHSEC_LIVE');
$count = 0;
$check = static function (bool $ok, string $label) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    $count++;
};
$expectReject = static function (callable $action, string $errorFragment, string $label) use (&$count): void {
    $caught = null;
    try {
        $action();
    } catch (Throwable $error) {
        $caught = $error;
    }
    if ($caught === null || !str_contains($caught->getMessage(), $errorFragment)) {
        throw new RuntimeException('FAIL: ' . $label . ' (expected rejection not observed)');
    }
    $count++;
};

try {
    $testSecret = 'isolated-test-webhook-secret';
    $liveSecret = 'isolated-live-webhook-secret';
    putenv('PAYMONGO_WHSEC_TEST=' . $testSecret);
    putenv('PAYMONGO_WHSEC_LIVE=' . $liveSecret);

    $payload = '{"data":{"id":"evt_synthetic"}}';
    $timestamp = (string)time();
    $sign = static fn(string $secret, string $time, string $body): string =>
        hash_hmac('sha256', $time . '.' . $body, $secret);
    $testHmac = $sign($testSecret, $timestamp, $payload);
    $liveHmac = $sign($liveSecret, $timestamp, $payload);
    $testVerifier = new PayMongoWebhookSecurityService($pdo, 'test');
    $liveVerifier = new PayMongoWebhookSecurityService($pdo, 'live');

    $check($testVerifier->verifySignature("t={$timestamp},te={$testHmac}", $payload) === true,
        'Test accepts matching test signature in test slot.');
    $check($liveVerifier->verifySignature("t={$timestamp},li={$liveHmac}", $payload) === true,
        'Live accepts matching live signature in live slot.');
    $check($testVerifier->verifySignature("t={$timestamp},te={$testHmac},li={$liveHmac}", $payload) === true,
        'Test accepts matching test slot in dual-slot header.');
    $check($liveVerifier->verifySignature("t={$timestamp},te={$testHmac},li={$liveHmac}", $payload) === true,
        'Live accepts matching live slot in dual-slot header.');

    $expectReject(static fn() => $testVerifier->verifySignature("t={$timestamp},li={$testHmac}", $payload),
        'Invalid webhook signature', 'Test does not accept matching HMAC in live slot.');
    $expectReject(static fn() => $liveVerifier->verifySignature("t={$timestamp},te={$liveHmac}", $payload),
        'Invalid webhook signature', 'Live does not accept matching HMAC in test slot.');
    $expectReject(static fn() => $testVerifier->verifySignature("t={$timestamp},te={$liveHmac}", $payload),
        'Invalid webhook signature', 'Test does not accept live-secret signature.');
    $expectReject(static fn() => $liveVerifier->verifySignature("t={$timestamp},li={$testHmac}", $payload),
        'Invalid webhook signature', 'Live does not accept test-secret signature.');
    $expectReject(static fn() => $testVerifier->verifySignature("t={$timestamp},te={$testHmac}", $payload . 'x'),
        'Invalid webhook signature', 'Tampered raw webhook payload rejected.');
    $expectReject(static fn() => $testVerifier->verifySignature("te={$testHmac}", $payload),
        'Missing timestamp', 'Missing signature timestamp rejected.');
    $expectReject(static fn() => $testVerifier->verifySignature('', $payload),
        'Missing Paymongo-Signature', 'Missing signature header rejected.');
    // Stay well beyond the 300-second rejection limit despite scheduling delay.
    $future = (string)(time() + 3600);
    $futureSig = $sign($testSecret, $future, $payload);
    $expectReject(static fn() => $testVerifier->verifySignature("t={$future},te={$futureSig}", $payload),
        'Invalid webhook timestamp', 'Excessive future timestamp rejected.');
    $expectReject(static fn() => new PayMongoWebhookSecurityService($pdo, 'staging'),
        'Invalid PayMongo environment', 'Unknown webhook environment rejected.');

    $pdo->exec("INSERT INTO payments VALUES (1, 'Pending'), (2, 'Verified'), (3, 'Failed')");
    $check($testVerifier->isDuplicate(1) === false, 'Pending attempt not yet finalized.');
    $check($testVerifier->isDuplicate(2) === true, 'Verified attempt recognized as processed.');
    $check($testVerifier->isDuplicate(3) === true, 'Failed attempt recognized as finalized.');
    $check($testVerifier->isDuplicate(4) === false, 'Missing attempt not misclassified as processed.');
} finally {
    putenv($oldTest === false ? 'PAYMONGO_WHSEC_TEST' : 'PAYMONGO_WHSEC_TEST=' . $oldTest);
    putenv($oldLive === false ? 'PAYMONGO_WHSEC_LIVE' : 'PAYMONGO_WHSEC_LIVE=' . $oldLive);
}
echo "PayMongo webhook signature regression: {$count} assertions passed.\n";
