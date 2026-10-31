<?php
declare(strict_types=1);

/**
 * Database-free assertions protecting the canonical official-collection predicate.
 * No SQL queries, production records, credentials or external providers are used.
 */
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentReportingScope.php';

$assertions = 0;
$check = static function (bool $value, string $label) use (&$assertions): void {
    if (!$value) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    $assertions++;
};

$plain = PaymentReportingScope::officialCondition();
$aliased = PaymentReportingScope::officialCondition('p');

$check(str_contains($plain, "payment_status = 'Verified'"), 'Only verified payments qualify.');
$check(str_contains($plain, "gateway_environment = 'live'"), 'Online payments must be live.');
$check(str_contains($plain, "payment_channel = 'QRPh'"), 'Online payments must use QR Ph.');
$check(str_contains($plain, "payment_intent_id IS NOT NULL"), 'Online payments require intent evidence.');
$check(str_contains($plain, "verified_by IS NOT NULL"), 'Offline verification requires an actor.');
$check(str_contains($aliased, "p.payment_status = 'Verified'"), 'SQL alias is applied to status.');
$check(str_contains($aliased, "p.gateway_environment = 'live'"), 'SQL alias is applied to environment.');
$check(!str_contains($plain, 'p.payment_status'), 'No alias prefix is added by default.');
foreach (['p; DROP TABLE payments', 'p.data', 'p-p', ''] as $alias) {
    if ($alias === '') {
        $check(PaymentReportingScope::officialCondition($alias) === $plain, 'Empty alias is supported.');
        continue;
    }
    try {
        PaymentReportingScope::officialCondition($alias);
        throw new RuntimeException('Invalid alias unexpectedly accepted.');
    } catch (InvalidArgumentException $exception) {
        $check(true, 'Invalid SQL alias denied.');
    }
}

echo "Payment official reporting boundary: {$assertions} assertions passed.\n";
