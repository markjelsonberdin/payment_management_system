<?php
declare(strict_types=1);

/**
 * Execute the canonical official-collection predicate against isolated SQLite rows.
 * String-only checks miss changes to AND/OR grouping and comparison operators.
 * No production DB, secrets, provider calls or fixture files.
 */
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentReportingScope.php';

$count = 0;
$check = static function (bool $ok, string $label) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    $count++;
};

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE payments (
    payment_id INTEGER PRIMARY KEY,
    payment_status TEXT NOT NULL,
    transaction_type TEXT NOT NULL,
    payment_method TEXT NOT NULL,
    payment_channel TEXT NOT NULL,
    gateway_environment TEXT,
    payment_intent_id TEXT,
    verified_by INTEGER
)');

$base = [
    'payment_status' => 'Verified',
    'transaction_type' => 'Online',
    'payment_method' => 'Online',
    'payment_channel' => 'QRPh',
    'gateway_environment' => 'live',
    'payment_intent_id' => 'pi_synthetic',
    'verified_by' => null,
];
$scenarios = [
    ['verified live QR Ph with intent', [], true],
    ['pending live QR Ph', ['payment_status' => 'Pending'], false],
    ['failed live QR Ph', ['payment_status' => 'Failed'], false],
    ['expired live QR Ph', ['payment_status' => 'Expired'], false],
    ['cancelled live QR Ph', ['payment_status' => 'Cancelled'], false],
    ['rejected live QR Ph', ['payment_status' => 'Rejected'], false],
    ['test environment QR Ph', ['gateway_environment' => 'test'], false],
    ['unknown environment QR Ph', ['gateway_environment' => 'unknown'], false],
    ['missing environment QR Ph', ['gateway_environment' => null], false],
    ['mixed-case LIVE environment', ['gateway_environment' => 'LIVE'], false],
    ['wrong gateway method', ['payment_method' => 'Cash'], false],
    ['wrong online payment channel', ['payment_channel' => 'Card'], false],
    ['GCash checkout channel', ['payment_channel' => 'GCash'], false],
    ['empty payment intent', ['payment_intent_id' => ''], false],
    ['missing payment intent', ['payment_intent_id' => null], false],
    ['verified walk-in with verifier', [
        'transaction_type' => 'Walk-in', 'payment_method' => 'Walk-in',
        'payment_channel' => 'Cash', 'gateway_environment' => null,
        'payment_intent_id' => null, 'verified_by' => 11
    ], true],
    ['verified walk-in missing verifier', [
        'transaction_type' => 'Walk-in', 'payment_method' => 'Walk-in',
        'payment_channel' => 'Cash', 'gateway_environment' => null,
        'payment_intent_id' => null, 'verified_by' => null
    ], false],
    ['pending walk-in with verifier', [
        'payment_status' => 'Pending', 'transaction_type' => 'Walk-in',
        'payment_method' => 'Walk-in', 'payment_channel' => 'Cash',
        'gateway_environment' => null, 'payment_intent_id' => null, 'verified_by' => 11
    ], false],
    ['verified payment concern with verifier', [
        'transaction_type' => 'Payment Concern', 'payment_method' => 'Bank Transfer',
        'payment_channel' => 'Bank', 'gateway_environment' => null,
        'payment_intent_id' => null, 'verified_by' => 12
    ], true],
    ['verified payment concern missing verifier', [
        'transaction_type' => 'Payment Concern', 'payment_method' => 'Bank Transfer',
        'payment_channel' => 'Bank', 'gateway_environment' => null,
        'payment_intent_id' => null, 'verified_by' => null
    ], false],
    ['failed payment concern with verifier', [
        'payment_status' => 'Failed', 'transaction_type' => 'Payment Concern',
        'payment_method' => 'Bank Transfer', 'payment_channel' => 'Bank',
        'gateway_environment' => null, 'payment_intent_id' => null, 'verified_by' => 12
    ], false],
];
$insert = $pdo->prepare('INSERT INTO payments
    (payment_id, payment_status, transaction_type, payment_method, payment_channel,
     gateway_environment, payment_intent_id, verified_by)
    VALUES (:payment_id, :payment_status, :transaction_type, :payment_method, :payment_channel,
            :gateway_environment, :payment_intent_id, :verified_by)');
foreach ($scenarios as $index => $scenario) {
    [$label, $overrides, $expected] = $scenario;
    $row = array_merge($base, $overrides);
    $row['payment_id'] = $index + 1;
    $insert->execute($row);
}

$plain = PaymentReportingScope::officialCondition();
$aliased = PaymentReportingScope::officialCondition('p');
$unaliasedQuery = $pdo->prepare('SELECT COUNT(*) FROM payments WHERE payment_id = ? AND (' . $plain . ')');
$aliasedQuery = $pdo->prepare('SELECT COUNT(*) FROM payments p WHERE p.payment_id = ? AND (' . $aliased . ')');

$expectedIds = [];
foreach ($scenarios as $index => $scenario) {
    [$label, , $expected] = $scenario;
    $id = $index + 1;
    if ($expected) {
        $expectedIds[] = $id;
    }
    $unaliasedQuery->execute([$id]);
    $check(((int)$unaliasedQuery->fetchColumn() === 1) === $expected, 'Unaliased filter: ' . $label);
    $aliasedQuery->execute([$id]);
    $check(((int)$aliasedQuery->fetchColumn() === 1) === $expected, 'Aliased filter: ' . $label);
}
$selected = $pdo->query('SELECT payment_id FROM payments p WHERE ' . $aliased . ' ORDER BY payment_id')
    ->fetchAll(PDO::FETCH_COLUMN);
$check(array_map('intval', $selected) === $expectedIds, 'Full financial report query returns only eligible rows.');

$check(PaymentReportingScope::officialCondition('') === $plain, 'Empty alias is allowed.');
foreach (['p; DROP TABLE payments', 'p.data', 'p-p', 'p p', 'p) OR 1=1 --'] as $badAlias) {
    $rejected = false;
    try {
        PaymentReportingScope::officialCondition($badAlias);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    $check($rejected, 'Unsafe SQL alias rejected.');
}
echo "Payment official reporting boundary: {$count} assertions passed.\n";
