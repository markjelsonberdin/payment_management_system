<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentReceiptRequestIntent.php';

$checks = 0;
$check = static function (bool $condition) use (&$checks): void {
    if (!$condition) throw new RuntimeException('Receipt intent regression failed.');
    $checks++;
};
$check(!PaymentReceiptRequestIntent::isSpeculative([]));
$check(PaymentReceiptRequestIntent::isSpeculative(['HTTP_SEC_PURPOSE' => 'prefetch']));
$check(PaymentReceiptRequestIntent::isSpeculative(['HTTP_SEC_PURPOSE' => 'prefetch;prerender']));
$check(PaymentReceiptRequestIntent::isSpeculative(['HTTP_PURPOSE' => 'PREFETCH']));
$check(PaymentReceiptRequestIntent::isSpeculative(['HTTP_X_MOZ' => 'prefetch']));
$check(!PaymentReceiptRequestIntent::isSpeculative(['HTTP_SEC_PURPOSE' => 'not-prefetch']));
$check(!PaymentReceiptRequestIntent::isSpeculative(['HTTP_SEC_PURPOSE' => 'navigate']));
$check(!PaymentReceiptRequestIntent::isSpeculative(['HTTP_SEC_PURPOSE' => ['prefetch']]));
$source = (string) file_get_contents(dirname(__DIR__) . '/modules/payment/pages/cashier/print-receipt.php');
$check(str_contains($source, 'PaymentReceiptRequestIntent::isSpeculative($_SERVER)'));
echo "Payment receipt request intent: {$checks} assertions passed.\n";
