<?php
declare(strict_types=1);

// Discount & Scholarship is out of scope. Its page, API, and permission stay gone, and balances still subtract any stored discount.
$root = dirname(__DIR__);
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);

$checks = [
    'The page is gone' => !is_file($root . '/modules/payment/pages/accounting/discount-scholarship-application.php'),
    'The service is gone' => !is_file($root . '/modules/payment/includes/ScholarshipDiscountService.php'),
    'The lookup API is gone' => !is_file($root . '/modules/payment/api/fetch_unpaid_billing.php'),
    'The script is gone' => !is_file($root . '/modules/payment/assets/js/discount-scholarship.js'),
    'The stylesheet is gone' => !is_file($root . '/modules/payment/assets/css/accounting/discount-scholarship.css'),
    'The sidebar has no link' => !str_contains($read('config/config.php'), 'discount-scholarship'),
    'The overview has no card' => !str_contains($read('modules/payment/index.php'), 'discount-scholarship'),
    'No role holds the permission' => !str_contains($read('includes/authentication.php'), 'payment.discount'),
    'New databases do not seed the permission' => !str_contains($read('database/pms_core_schema.sql'), 'payment.discount'),
    'Students no longer see a discount card' => !str_contains($read('modules/student-portal/pages/account-balance.php'), 'iscount'),
    'The ledger shows a discount only when one is stored' => str_contains($read('modules/payment/assets/js/payment-history-ledger.js'), 'if (Number(data.ledger.discount_amount) > 0)'),
    'A statement shows a discount only when one is stored' => str_contains($read('modules/payment/pages/accounting/view-soa.php'), "if (\$billing['discount_amount'] > 0)"),
    'Billing still subtracts a stored discount' => str_contains($read('modules/payment/includes/BillingService.php'), '($newTotalAmount - $discount) - $newTotalPaid'),
    'Allocations still subtract a stored discount' => str_contains($read('modules/payment/includes/PaymentAllocationService.php'), 'max(0, $totalCents - $discountCents)'),
    'Reports still subtract a stored discount' => str_contains($read('modules/payment/includes/AccountingReportingService.php'), 'SUM(total_amount-COALESCE(discount_amount,0))'),
];

$failed = array_keys(array_filter($checks, static fn (bool $passed): bool => !$passed));
if ($failed !== []) {
    fwrite(STDERR, "FAIL payment-discount-removal-regression:\n - " . implode("\n - ", $failed) . "\n");
    exit(1);
}
echo 'PASS payment-discount-removal-regression (' . count($checks) . " checks)\n";
