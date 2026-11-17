<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$read = static fn(string $path): string => file_get_contents($root . '/' . $path);
$configuration = $read('modules/payment/includes/PayMongoConfigurationService.php');
$channels = $read('modules/payment/includes/PaymentChannelService.php');
$validation = $read('modules/payment/includes/PaymentValidationService.php');
$provider = $read('modules/payment/includes/paymongo/PayMongoService.php');
$webhook = $read('modules/payment/api/paymongo/webhook.php');
$status = $read('modules/payment/api/paymongo/status.php');
$connection = $read('modules/payment/api/paymongo/test-connection.php');
$checkout = $read('modules/payment/api/paymongo/create-checkout.php');
$qr = $read('modules/payment/api/paymongo/create-qr-payment.php');
$page = $read('modules/payment/pages/mis_admin/online-payment-integration.php');
$student = $read('modules/student-portal/pages/account-balance.php');
$resume = $read('modules/student-portal/api/resume-payment.php');
$security = $read('modules/payment/includes/paymongo/PayMongoWebhookSecurityService.php');

$count = 0;
$check = static function (bool $condition, string $label) use (&$count): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    $count++;
};

$check(str_contains($configuration, "private const CHANNELS = ['card', 'gcash', 'maya', 'qrph'];"), 'Configuration persists the four supported channel selections per mode.');
$check(str_contains($page, "'card' => ['Card / Debit'") && str_contains($page, "'gcash' => ['GCash'") && str_contains($page, "'maya' => ['Maya'") && str_contains($page, 'name="channel_<?= e($channelCode) ?>"'), 'Admin controls expose hosted checkout methods for test mode.');
$check(str_contains($channels, "\$channels = \$env === 'live' ? ['qrph'] : ['card', 'gcash', 'maya', 'qrph']"), 'Channel policy allows hosted checkout methods in test and QR Ph only in live.');
$check(str_contains($channels, "'TEST_ONLY_UNVERIFIED'") && str_contains($channels, "'UNVERIFIED'"), 'Test-only channels are not reported as provider-verified and missing live evidence is unverified.');
$check(str_contains($validation, "(\$env === 'live' && \$channel !== 'qrph')") && str_contains($validation, 'isChannelAvailable($paymongo, $env, $channel, true)'), 'Payment validation rejects non-QR live methods and force-revalidates provider capability at initiation.');
$check(str_contains($provider, "'payment_method_allowed' => ['qrph']"), 'Payment Intent permits QR Ph only.');
$check(str_contains($provider, "'type' => 'qrph'"), 'Payment Method is QR Ph.');
$check(str_contains($checkout, "require __DIR__ . '/create-qr-payment.php'") && str_contains($qr, 'createCheckoutSession('), 'Existing Checkout Session endpoint delegates to the authenticated payment initializer.');
$check(str_contains($qr, 'checkout.paymongo.com') && str_contains($qr, "'checkout_url' => \$checkoutUrl"), 'Hosted checkout redirects only to the trusted PayMongo checkout host.');
$check(str_contains($webhook, "checkout_session.payment.paid") && str_contains($webhook, 'checkout_session_id'), 'Webhook matches paid Checkout Session events to the stored session.');
$check(str_contains($webhook, "'GCash' => 'gcash'") && str_contains($webhook, "'Maya' => 'paymaya'") && str_contains($webhook, "'Visa' => 'card'"), 'Checkout webhook verifies the selected payment source against the pending method.');
$check(str_contains($webhook, "eventType === 'payment.paid'"), 'Webhook accepts the active paid event.');
$check(str_contains($webhook, "payment.failed"), 'Webhook handles active payment failure.');
$check(str_contains($webhook, 'verifySignature'), 'Webhook verifies its signature.');
$check(str_contains($security, 'hash_equals'), 'Webhook signature comparison is timing safe.');
$check(str_contains($webhook, 'gateway_environment') && str_contains($webhook, 'payloadEnv'), 'Webhook checks payment environment.');
$check(str_contains($webhook, "strtoupper((string)") && str_contains($webhook, "paymongoCurrency"), 'Webhook rejects wrong currency.');
$check(str_contains($webhook, 'checkout_total') && str_contains($webhook, 'Amount mismatch'), 'Webhook verifies authorized total.');
$check(str_contains($webhook, 'FOR UPDATE'), 'Webhook locks the payment row.');
$check(str_contains($webhook, 'webhook_event_id') && str_contains($webhook, 'INSERT IGNORE'), 'Webhook event idempotency is retained.');
$check(str_contains($webhook, '$internalPayment[\'payment_status\'] === \'Verified\''), 'Payment-level settlement idempotency is retained.');
$check(str_contains($webhook, 'PAYMONGO_LIVE_PAYMENT_SETTLED'), 'Live settlement creates durable audit intent.');
// S0-2a: allocation moved into the Ledger; the webhook calls postPayment before the outbox and the commit.
$ledger = $read('modules/payment/includes/ledger/InProcessPaymentLedger.php');
$allocation = strpos($webhook, '->postPayment(');
$outbox = strpos($webhook, 'insertPending(');
$commit = strpos($webhook, '$pdo->commit();', (int) $allocation);
$check($allocation !== false && $outbox !== false && $commit !== false && $allocation < $outbox && $outbox < $commit
    && str_contains($ledger, 'allocatePayment('), 'Allocation (Ledger) and outbox insertion precede the same commit.');
$check(str_contains($webhook, 'PaymentAuditOutboxService($pdo)') && !str_contains($webhook, '->deliver('), 'Webhook leaves Core audit delivery recoverable and separate from allocation.');
$check(str_contains($ledger, '$shouldAllocate = ($payment[\'gateway_environment\'] ?? null) === \'live\'')
    && str_contains($webhook, '$shouldAllocate = $posting->allocationApplied;'), 'Only live attempts allocate (rule in the Ledger, used by the webhook).');
$check(str_contains($status, "['payment.paid', 'checkout_session.payment.paid']") && str_contains($status, "['payment.paid']"), 'Webhook diagnostics require Checkout and Payment Intent paid events in their respective modes.');
$check(str_contains($status, "['card' => 'Card / Debit', 'gcash' => 'GCash', 'maya' => 'Maya', 'qrph' => 'QR Ph']"), 'Readiness reports all test channels.');
$check(str_contains($connection, "!== 'POST'") && str_contains($connection, 'verifyCsrfToken') && str_contains($connection, 'requireActiveMisActor'), 'Diagnostics require POST, CSRF, and active MIS authority.');
$check(str_contains($student, "const allowedInTest = ['card', 'gcash', 'maya', 'qrph']") && str_contains($student, "channel === 'qrph' ? 'create-qr-payment.php' : 'create-checkout.php'"), 'Student checkout routes supported sandbox methods through Hosted Checkout.');
$check(str_contains($resume, "\$payMongoStatus !== 'expired'") && str_contains($resume, 'createCheckoutSession('), 'Resume only creates a replacement session after PayMongo confirms expiry.');
$check(str_contains($resume, "!== 'test'"), 'Hosted Checkout resume is limited to the original sandbox environment.');
$check(str_contains($qr, 'getCurrentUserId') && str_contains($qr, 'student_id') && str_contains($qr, "!isset(\$paymentChannelLabels[\$channel])"), 'Payment creation derives student identity and validates the requested channel.');
$check(str_contains($qr, "\$channel === 'qrph'") && str_contains($qr, "':gateway_environment' => \$env"), 'QR attempts retain the local expiry while hosted sessions remain explicitly expirable.');
$check(str_contains($provider, 'expireCheckoutSession') && str_contains($provider, "'/checkout_sessions/' . rawurlencode(\$sessionId) . '/expire'"), 'Checkout cancellation uses PayMongo session expiration.');
$check(str_contains($page, 'Last verified ') === false && str_contains($configuration, 'PAYMONGO_CONNECTION_TESTED'), 'Banner omits verification time while status-history events remain in the existing audit implementation.');
$check(str_contains($page, 'gcash.jpg') && str_contains($page, 'maya.jpg') && str_contains($page, 'visa.jpg') && str_contains($page, 'qrph logo.jpg'), 'Admin channel list uses the existing compact payment brand assets.');
$check(str_contains($qr, 'Idempotency') || str_contains($provider, 'Idempotency-Key'), 'Provider initialization uses an idempotency key.');
$check(!preg_match('/(?:sk_live_|sk_test_|whsec_)[A-Za-z0-9_-]{8,}/', $page . $status . $connection . $webhook), 'Runtime and MIS sources contain no credential literals.');

echo "PayMongo channel and checkout source regression: {$count} assertions passed.\n";
