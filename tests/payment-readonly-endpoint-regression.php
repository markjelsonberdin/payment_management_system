<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentReadOnlyEndpointRequest.php';

$n = 0;
$check = static function (bool $ok, string $label) use (&$n): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    $n++;
};
$check(PaymentReadOnlyEndpointRequest::isGet('GET'), 'GET accepted');
foreach (['POST', 'PUT', 'DELETE', 'HEAD', ''] as $method) {
    $check(!PaymentReadOnlyEndpointRequest::isGet($method), "{$method} rejected");
}
$check(PaymentReadOnlyEndpointRequest::optionalPositiveId(null) === null, 'Absent ID distinguished from invalid ID');
$check(PaymentReadOnlyEndpointRequest::optionalPositiveId('1') === 1, 'Valid ID accepted');
$check(PaymentReadOnlyEndpointRequest::optionalPositiveId(42) === 42, 'Integer ID accepted');
foreach (['0', '-1', '+1', '01', ' 1', '1abc', '', '999999999999999999999999999999', [], ['1'], true, 1.0] as $value) {
    try {
        PaymentReadOnlyEndpointRequest::optionalPositiveId($value);
        $check(false, 'Malformed ID was accepted');
    } catch (InvalidArgumentException) {
        $check(true, 'Malformed ID rejected');
    }
}
$root = dirname(__DIR__);
$viewer = (string) file_get_contents($root . '/modules/payment/api/accounting/view-receipt.php');
$receipt = (string) file_get_contents($root . '/modules/payment/pages/cashier/print-receipt.php');
$check(str_contains($viewer, 'PaymentReadOnlyEndpointRequest::optionalPositiveId') &&
    str_contains($viewer, 'PaymentReadOnlyEndpointRequest::isGet'), 'Receipt viewer uses request guard');
$check(str_contains($receipt, 'PaymentReadOnlyEndpointRequest::optionalPositiveId') &&
    str_contains($receipt, 'Cache-Control: private, no-store'), 'Cashier receipt validates IDs and prevents caching');
foreach (['export-history.php', 'export-cashier-history.php', 'export-accounting-collections.php'] as $name) {
    $source = (string) file_get_contents($root . '/modules/payment/api/' . $name);
    $check(str_contains($source, 'PaymentReadOnlyEndpointRequest::isGet'), "{$name} has GET guard");
}
echo "Payment read-only endpoint guards: {$n} assertions passed.\n";
