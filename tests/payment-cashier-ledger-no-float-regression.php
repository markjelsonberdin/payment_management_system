<?php
declare(strict_types=1);
/*
 * S0-2b source regression (no database): no float on the Cashier walk-in money path (AC-30.06, AC-31.13; CLAUDE.md §7;
 * S0-2a decision 5). Fails if any of these contain a float cast, floatval(), round() or number_format() on money, or a
 * `float` money parameter or return type:
 *   - modules/payment/includes/CashierWalkInPaymentService.php (whole file)
 *   - modules/payment/includes/ledger/InProcessPaymentLedger.php (whole file, so the CASHIER branch too)
 *   - modules/payment/includes/ledger/PaymentLedgerPosting.php (whole file)
 *   - PaymentSecurityService::validatePaymentContext (the method body and signature)
 *   - modules/payment/api/paymongo/webhook.php (the audit after_state amount and the notification amount)
 *   - the walk-in audit text in pages/cashier/payment-collection-portal.php
 *   - S0-2b2a: PaymentAllocationService::enrollmentPriorityScopeCentavos and the several-items (SPECIFIC_ITEMS) branch
 *   - S0-2c: PaymentConcernService::verifyConcern and InProcessPaymentLedger::postConcern, which must also have no
 *     FILTER_VALIDATE_FLOAT and no float literal (AC-30.06, AC-41.16)
 * Allowed on purpose: PaymentNotificationService::notifyVerifiedPayment keeps `string|float $amount` (a later clean-up);
 * since S0-2c every caller passes a DECIMAL string, formatted without float.
 * Usage: php tests/payment-cashier-ledger-no-float-regression.php
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
$root = dirname(__DIR__);
$checks = 0;
$failures = [];
$check = static function (bool $ok, string $message) use (&$checks, &$failures): void {
    $checks++;
    if (!$ok) $failures[] = $message;
};
/** Code without comments, so a comment that mentions float does not count. */
$code = static function (string $source): string {
    $out = '';
    foreach (token_get_all($source) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
};
$floatPatterns = [
    '(float) cast' => '/\(\s*float\s*\)/i',
    'floatval()' => '/\bfloatval\s*\(/i',
    'round()' => '/\bround\s*\(/i',
    'number_format()' => '/\bnumber_format\s*\(/i',
    'float parameter or return type' => '/(?<![|\w])float\s+\$|\)\s*:\s*\??float\b|\bfloat\s*\|/i',
];
$noFloat = static function (string $label, string $src) use ($check, $floatPatterns): void {
    foreach ($floatPatterns as $what => $pattern) {
        $check(!preg_match($pattern, $src, $m), "$label has no $what" . (isset($m[0]) ? " (found '{$m[0]}')" : ''));
    }
};
$read = static fn(string $f): string => (string) file_get_contents($root . '/' . $f);

foreach (['modules/payment/includes/CashierWalkInPaymentService.php', 'modules/payment/includes/ledger/InProcessPaymentLedger.php',
    'modules/payment/includes/ledger/PaymentLedgerPosting.php'] as $file) {
    $noFloat($file, $code($read($file)));
}

// FS-T13a / AC-20.14: every new Billing file, its endpoint and the category validation path.
foreach (array_merge(glob($root.'/modules/payment/includes/billing/*.php') ?: [], [
    $root.'/modules/payment/api/accounting/published-schedule-billing.php',
    $root.'/modules/payment/includes/OnlinePaymentValidationService.php',
]) as $file) {
    $noFloat('AC-20.14 '.basename($file), $code((string)file_get_contents($file)));
}

// FS-T13b / OR-03 / Phase 2A: Ready-to-Bill, PaymentMoney, ConvenienceFeeService, FeeSetupService, and create-qr-payment use exact centavo/DECIMAL money.
foreach (array_merge(glob($root.'/modules/payment/includes/billing/ready/*.php') ?: [], [
    $root.'/modules/payment/api/accounting/ready-to-bill.php',
    $root.'/modules/payment/includes/PaymentMoney.php',
    $root.'/modules/payment/includes/ConvenienceFeeService.php',
    $root.'/modules/payment/includes/FeeSetupService.php',
    $root.'/modules/payment/includes/PaymentValidationService.php',
    $root.'/modules/payment/includes/BillingCorrectionRequestService.php',
    $root.'/modules/payment/includes/StudentCreditLedgerService.php',
    $root.'/modules/payment/includes/StudentBalanceReadModelService.php',
    $root.'/modules/payment/includes/SchoolSalesCategoryManagementService.php',
    $root.'/modules/payment/includes/SchoolSalesInventoryService.php',
    $root.'/modules/payment/includes/SchoolSalesDailyClosingService.php',
    $root.'/modules/payment/api/accounting/billing-corrections.php',
    $root.'/modules/payment/api/accounting/financial-position-asof.php',
    $root.'/modules/payment/api/accounting/school-sales-categories.php',
    $root.'/modules/payment/api/accounting/school-sales-inventory.php',
    $root.'/modules/payment/api/accounting/school-sales-reports.php',
    $root.'/modules/payment/api/cashier/school-sales-daily-closing.php',
    $root.'/modules/payment/api/paymongo/create-qr-payment.php',
]) as $file) {
    $noFloat('FS-T13b/OR-03/Phase2A '.basename($file), $code((string)file_get_contents($file)));
}

// S0-2b2a: the new allocation code (the enrollment scope total and the several-items branch). The rest of
// PaymentAllocationService keeps its float-tolerant toCentavos() for the callers not moved yet (concerns, S0-2c).
$allocation = $code($read('modules/payment/includes/PaymentAllocationService.php'));
$scopeStart = strpos($allocation, 'function enrollmentPriorityScopeCentavos(');
$scopeEnd = strpos($allocation, 'function allocatePayment(');
$check($scopeStart !== false && $scopeEnd !== false && $scopeStart < $scopeEnd, 'AC-30.06 enrollmentPriorityScopeCentavos is found');
$noFloat('AC-30.06 PaymentAllocationService::enrollmentPriorityScopeCentavos', $scopeStart !== false && $scopeEnd !== false ? substr($allocation, $scopeStart, $scopeEnd - $scopeStart) : '');
$itemsStart = strpos($allocation, "if (\$context === 'SPECIFIC_ITEMS') {");
$itemsEnd = strpos($allocation, "if (\$context === 'GENERAL_PRIORITY') {");
$check($itemsStart !== false && $itemsEnd !== false && $itemsStart < $itemsEnd, 'AC-30.06 the several-items allocation branch is found');
$noFloat('AC-31.13 PaymentAllocationService several-items branch', $itemsStart !== false && $itemsEnd !== false ? substr($allocation, $itemsStart, $itemsEnd - $itemsStart) : '');
$check(str_contains($allocation, 'public function enrollmentPriorityScopeCentavos(int $billingId): int'), 'AC-30.06 the enrollment scope total is integer centavos');

// FS-T14: shared ordering fragments and the Cashier fetch now use exact server-side amounts.
$orderedStart = strpos($allocation, 'function orderedScopeSql(');
$orderedEnd = strpos($allocation, 'function updateBillingSummary(');
$check($orderedStart !== false && $orderedEnd !== false && $orderedStart < $orderedEnd, 'FS-T14 shared order builder is found');
$noFloat('FS-T14 allocation ordering', $orderedStart !== false && $orderedEnd !== false ? substr($allocation, $orderedStart, $orderedEnd - $orderedStart) : '');
$noFloat('FS-T14 Cashier fetch', $code($read('modules/payment/api/fetch_collection_billing.php')));
// FS-T14-R: the new eligibility accessor and both Cashier string-format consumers.
$eligibleStart = strpos($allocation, 'function billingItemEligibilitySql(');
$check($eligibleStart !== false, 'FS-T14-R shared eligibility accessor is found');
$noFloat('FS-T14-R shared eligibility', $eligibleStart !== false && $orderedStart !== false ? substr($allocation, $eligibleStart, $orderedStart - $eligibleStart) : '');
foreach (['modules/payment/assets/js/money-format.js','modules/payment/assets/js/payment-collection.js'] as $file) {
    $check(!preg_match('/\b(?:parseFloat|Number)\s*\(|\.toFixed\s*\(/', $read($file)), 'FS-T14-R '.$file.' has no money float conversion or rounding');
}
$dashboard = $read('modules/payment/pages/cashier/dashboard.php');
preg_match('/const billingMoney=([^;]+);/', $dashboard, $billingFormatter);
$check(isset($billingFormatter[1]) && str_contains($billingFormatter[1], 'SMS2MoneyFormat.formatDecimal') && !preg_match('/\b(?:parseFloat|Number)\s*\(|\.toFixed\s*\(/', $billingFormatter[1]), 'FS-T14-R dashboard billing lookup uses the string formatter');

// S0-2c: the payment concern Verify path and the Ledger's CONCERN branch (AC-30.06, AC-41.16).
$concernPatterns = $floatPatterns + [
    'FILTER_VALIDATE_FLOAT' => '/\bFILTER_VALIDATE_FLOAT\b/',
    'float literal' => '/(?<![\w.$])[0-9]+\.[0-9]+(?![\w.])/',
];
$noConcernFloat = static function (string $label, string $src) use ($check, $concernPatterns): void {
    foreach ($concernPatterns as $what => $pattern) {
        $check(!preg_match($pattern, $src, $m), "$label has no $what" . (isset($m[0]) ? " (found '{$m[0]}')" : ''));
    }
};
$concernSrc = $code($read('modules/payment/includes/PaymentConcernService.php'));
$verifyStart = strpos($concernSrc, 'function verifyConcern(');
$check($verifyStart !== false, 'AC-41.16 PaymentConcernService::verifyConcern is found');
$noConcernFloat('AC-41.16 PaymentConcernService::verifyConcern', $verifyStart !== false ? substr($concernSrc, $verifyStart) : '');
$ledgerSrc = $code($read('modules/payment/includes/ledger/InProcessPaymentLedger.php'));
$postConcernStart = strpos($ledgerSrc, 'private function postConcern(');
$postConcernEnd = strpos($ledgerSrc, 'private function sameConcernBody(');
$check($postConcernStart !== false && $postConcernEnd !== false && $postConcernStart < $postConcernEnd, 'AC-30.06 InProcessPaymentLedger::postConcern is found');
$noConcernFloat('AC-30.06 InProcessPaymentLedger::postConcern', $postConcernStart !== false && $postConcernEnd !== false ? substr($ledgerSrc, $postConcernStart, $postConcernEnd - $postConcernStart) : '');

$security = $code($read('modules/payment/includes/PaymentSecurityService.php'));
$start = strpos($security, 'function validatePaymentContext(');
$end = strpos($security, 'function validatePaymentState(');
$check($start !== false && $end !== false && $start < $end, 'validatePaymentContext is found');
$noFloat('PaymentSecurityService::validatePaymentContext', $start !== false && $end !== false ? substr($security, $start, $end - $start) : '');

$webhook = $code($read('modules/payment/api/paymongo/webhook.php'));
$check(!preg_match('/\(\s*float\s*\)/i', $webhook) && !preg_match('/\bfloatval\s*\(/i', $webhook), 'webhook.php has no (float) cast and no floatval()');
$check((bool) preg_match("/'amount'\s*=>\s*LedgerMoney::fromCentavos\(LedgerMoney::storedToCentavos\(\(string\) \\\$internalPayment\['amount'\]\)\)/", $webhook),
    'webhook audit after_state.amount is a DECIMAL string from the stored value');
$notify = substr($webhook, (int) strpos($webhook, 'notifyVerifiedPayment('), 400);
$check(str_contains($notify, 'LedgerMoney::fromCentavos(LedgerMoney::storedToCentavos((string) $internalPayment[\'amount\']))'),
    'webhook passes the notification amount as a DECIMAL string');

$page = $code($read('modules/payment/pages/cashier/payment-collection-portal.php'));
$walkInAudit = substr($page, (int) strpos($page, "'process_walk_in_payment'"), 300);
$check(!str_contains($walkInAudit, 'number_format(') && str_contains($walkInAudit, 'LedgerMoney::formatCentavos('), 'the walk-in audit text is built from centavos');

$notification = $code($read('modules/payment/includes/PaymentNotificationService.php'));
$check(str_contains($notification, 'function notifyVerifiedPayment(int $studentId, int $paymentId, string|float $amount,')
    && str_contains($notification, 'LedgerMoney::formatCentavos(LedgerMoney::storedToCentavos($amount))'),
    'notifyVerifiedPayment formats a DECIMAL string without float (string|float allowed until S0-2c)');

// The money helpers themselves: formatCentavos gives number_format's text for the same amount.
require_once $root . '/modules/payment/includes/ledger/PaymentLedgerPosting.php';
$same = true;
foreach ([0, 1, 9, 10, 99, 100, 101, 99999, 100000, 123456, 1000000, 99999999, 100000000, 123456789, 9999999999] as $c) {
    $same = $same && LedgerMoney::formatCentavos($c) === number_format($c / 100, 2);   // test-only float, to compare the texts
}
$check($same, 'LedgerMoney::formatCentavos() text equals number_format() for the same amounts');

if ($failures !== []) {
    foreach ($failures as $f) echo "FAILED: $f\n";
    echo "FAIL: " . count($failures) . " of $checks no-float checks failed.\n";
    exit(1);
}
echo "PASS: $checks Cashier walk-in no-float source checks.\n";
