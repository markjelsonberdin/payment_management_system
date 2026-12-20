<?php
declare(strict_types=1);
/*
 * S0-2a regression (pms_payment_db_test only): the real PayMongo webhook endpoint, end to end, after it was moved
 * onto the Ledger posting contract. It starts PHP's built-in web server on 127.0.0.1 with:
 *   - PAYMENT_DB_* pointing at pms_payment_db_test (the only database this test accepts), and
 *   - random, test-only webhook secrets generated for this run (never real PayMongo secrets),
 * then POSTs signed (and forged) events to modules/payment/api/paymongo/webhook.php and checks the database.
 * No PayMongo API is called. Fixtures are synthetic ("S02A-TEST") and removed at the end.
 *
 * Covered: forged / missing / wrong-mode signature, amount and currency mismatch, a valid event posts exactly
 * once, duplicate and re-sent events, out-of-order events (failed or expired after paid, paid after expired),
 * failed and expired Pending attempts, a TEST attempt (no allocation), the test hosted-Checkout path (new intent).
 *
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/payment-paymongo-webhook-ledger-mariadb-regression.php
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/helpers/ledger-posting-test-kit.php';
require_once ROOT_PATH . '/modules/payment/includes/ConvenienceFeeService.php';
if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(77);
}
$checks = 0;
function wc(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

$pdo = academicTestPdo();   // refuses anything but pms_payment_db_test on localhost
$identity = $pdo->query("SELECT DATABASE() AS db, VERSION() AS version,
    COALESCE((SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME = 'INNODB_SNAPSHOT_ISOLATION'), 'n/a') AS snap")->fetch();
echo "Server {$identity['version']}, innodb_snapshot_isolation={$identity['snap']}\n";

// ---------------------------------------------------------------- the web server (test DB, test-only secrets)
$server = academicTestServer();
$secrets = ['test' => 'whsec_unit_' . bin2hex(random_bytes(16)), 'live' => 'whsec_unit_' . bin2hex(random_bytes(16))];
$port = random_int(18100, 18999);
$serverLog = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 's02a-webhook-server-' . $port . '.log';
$env = array_merge(getenv(), [
    'APP_ENV' => 'test',
    'PAYMENT_DB_HOST' => $server['host'], 'PAYMENT_DB_PORT' => $server['port'], 'PAYMENT_DB_DATABASE' => ACADEMIC_TERM_TEST_DB,
    'PAYMENT_DB_USER' => $server['user'], 'PAYMENT_DB_PASS' => $server['pass'],
    'PAYMONGO_WHSEC_TEST' => $secrets['test'], 'PAYMONGO_WHSEC_LIVE' => $secrets['live'],
]);
if (!str_ends_with($env['PAYMENT_DB_DATABASE'], '_test')) throw new RuntimeException('REFUSED: the webhook server must use a _test database.');
$serverProc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', ROOT_PATH], [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']],
    $serverPipes, ROOT_PATH, $env, ['bypass_shell' => true]);
$ready = false;
for ($i = 0; $i < 50 && !$ready; $i++) {
    $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($sock) { fclose($sock); $ready = true; } else usleep(100000);
}
if (!$ready) { proc_terminate($serverProc); throw new RuntimeException('The local PHP server did not start.'); }

/** POST a raw body to the webhook. $sign: 'test' / 'live' (header key te= / li=), 'forged', or null (no header). */
function webhookPost(int $port, string $raw, ?string $sign, array $secrets, string $method = 'POST', int $timestampOffset = 0): array
{
    $headers = "Content-Type: application/json\r\n";
    if ($sign !== null) {
        $t = (string) (time() + $timestampOffset);
        $secret = $sign === 'forged' ? 'whsec_forged_' . bin2hex(random_bytes(8)) : $secrets[$sign];
        $key = $sign === 'test' ? 'te' : 'li';
        $headers .= 'Paymongo-Signature: t=' . $t . ',' . $key . '=' . hash_hmac('sha256', $t . '.' . $raw, $secret) . "\r\n";
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => $headers, 'content' => $raw, 'ignore_errors' => true, 'timeout' => 30]]);
    $body = (string) file_get_contents("http://127.0.0.1:$port/modules/payment/api/paymongo/webhook.php", false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $status = (int) $m[1];
    return ['status' => $status, 'json' => json_decode($body, true) ?? [], 'body' => $body];
}

function paidEvent(string $eventId, string $intent, int $centavos, bool $live, string $currency = 'PHP'): string
{
    return json_encode(['data' => ['id' => $eventId, 'type' => 'event', 'attributes' => ['type' => 'payment.paid', 'livemode' => $live,
        'data' => ['id' => 'pay_s02atest' . bin2hex(random_bytes(6)), 'type' => 'payment', 'attributes' => [
            'amount' => $centavos, 'currency' => $currency, 'payment_intent_id' => $intent, 'status' => 'paid', 'livemode' => $live]]]]]);
}
function statusEvent(string $type, string $intent, bool $live): string
{
    return json_encode(['data' => ['id' => 'evt_s02atest' . bin2hex(random_bytes(8)), 'type' => 'event', 'attributes' => ['type' => $type, 'livemode' => $live,
        'data' => ['id' => $intent, 'attributes' => ['payment_intent_id' => $intent, 'livemode' => $live]]]]]);
}
function eventRows(PDO $pdo, int $paymentId): array
{
    $s = $pdo->prepare('SELECT processing_status FROM paymongo_transactions WHERE payment_id = ?');
    $s->execute([$paymentId]);
    return $s->fetchAll(PDO::FETCH_COLUMN);
}
function auditRows(PDO $pdo, int $paymentId): int
{
    $s = $pdo->prepare("SELECT COUNT(*) FROM payment_audit_outbox WHERE entity_type = 'payment' AND entity_id = ? AND action = 'PAYMONGO_LIVE_PAYMENT_SETTLED'");
    $s->execute([$paymentId]);
    return (int) $s->fetchColumn();
}

ledgerKitRemoveLeftovers($pdo);
$fx = ledgerKitCreateFixtures($pdo);
[$s1, $s2] = $fx['students'];
[$b1, $b2] = $fx['billings'];
$failed = false;
$ok = static fn(array $r, string $message): bool => $r['status'] === 200 && ($r['json']['success'] ?? null) === true && ($r['json']['message'] ?? '') === $message;
$rejected = static fn(array $r): bool => $r['status'] === 400 && ($r['json'] ?? []) === ['success' => false, 'error' => 'Webhook processing failed'];

try {
    // ---------------------------------------------------------------- signatures and validation (nothing may change)
    $a = ledgerKitPendingPayment($pdo, $s1, $b1, '500.00', '511.40');
    $event = paidEvent('evt_s02atest' . bin2hex(random_bytes(8)), $a['intent'], 51140, true);
    foreach (['forged' => 'a forged signature', null => 'a missing signature', 'test' => 'a test-mode signature on a live event'] as $sign => $what) {
        wc($rejected(webhookPost($port, $event, $sign === '' ? null : (string) $sign, $secrets)), "$what is rejected with the generic 400");
    }
    wc($rejected(webhookPost($port, paidEvent('evt_s02atest' . bin2hex(random_bytes(8)), $a['intent'], 51139, true), 'live', $secrets)),
        'an amount 1 centavo short is rejected');
    wc($rejected(webhookPost($port, paidEvent('evt_s02atest' . bin2hex(random_bytes(8)), $a['intent'], 51140, true, 'USD'), 'live', $secrets)),
        'a wrong currency is rejected');
    wc($rejected(webhookPost($port, $event, 'live', $secrets, 'GET')), 'GET is rejected');
    wc($rejected(webhookPost($port, $event, 'live', $secrets, 'POST', 600)), 'a correctly signed event dated 10 minutes in the future is rejected');
    wc(ledgerKitPayment($pdo, $a['payment_id'])['payment_status'] === 'Pending' && eventRows($pdo, $a['payment_id']) === []
        && ledgerKitAllocatedCentavos($pdo, $a['payment_id']) === 0, 'the rejected events changed nothing (no posting, no event row)');

    // ---------------------------------------------------------------- a valid event posts exactly once
    $r = webhookPost($port, $event, 'live', $secrets);
    wc($ok($r, 'LIVE payment successfully verified and allocated'), 'a valid live payment.paid is posted: ' . $r['body']);
    $posted = ledgerKitPayment($pdo, $a['payment_id']);
    wc($posted['payment_status'] === 'Verified' && ledgerKitAllocatedCentavos($pdo, $a['payment_id']) === 50000, 'Verified and allocated exactly 500.00');
    wc(eventRows($pdo, $a['payment_id']) === ['Processed'] && auditRows($pdo, $a['payment_id']) === 1, 'one Processed event row and one settlement audit row');
    $notices = (int) $pdo->query("SELECT COUNT(*) FROM payment_notifications WHERE event_key = 'payment-success:{$a['payment_id']}'")->fetchColumn();
    wc($notices === 1, 'one student notification');
    $countsAfterPost = ledgerKitCounts($pdo, $fx);

    // ---------------------------------------------------------------- duplicates and out-of-order events
    wc($ok(webhookPost($port, $event, 'live', $secrets), 'Already verified'), 'the same event again answers "Already verified"');
    wc($ok(webhookPost($port, paidEvent('evt_s02atest' . bin2hex(random_bytes(8)), $a['intent'], 51140, true), 'live', $secrets), 'Already verified'),
        'a second paid event for the same payment answers "Already verified"');
    wc($ok(webhookPost($port, statusEvent('payment.failed', $a['intent'], true), 'live', $secrets), 'Payment marked failed')
        && ledgerKitPayment($pdo, $a['payment_id'])['payment_status'] === 'Verified', 'payment.failed after payment.paid leaves it Verified');
    wc($ok(webhookPost($port, statusEvent('qrph.expired', $a['intent'], true), 'live', $secrets), 'QR Ph expired noted')
        && ledgerKitPayment($pdo, $a['payment_id'])['payment_status'] === 'Verified', 'an expiry after payment.paid leaves it Verified');
    wc(ledgerKitCounts($pdo, $fx) === $countsAfterPost && auditRows($pdo, $a['payment_id']) === 1
        && ledgerKitPayment($pdo, $a['payment_id'])['verified_at'] === $posted['verified_at'], 'duplicates and late events wrote nothing');

    // ---------------------------------------------------------------- failed and expired Pending attempts
    $f = ledgerKitPendingPayment($pdo, $s1, $b1, '100.00', '102.28');
    wc($ok(webhookPost($port, statusEvent('payment.failed', $f['intent'], true), 'live', $secrets), 'Payment marked failed')
        && ledgerKitPayment($pdo, $f['payment_id'])['payment_status'] === 'Failed', 'payment.failed marks a Pending live attempt Failed');
    $e = ledgerKitPendingPayment($pdo, $s1, $b1, '100.00', '102.28');
    wc($ok(webhookPost($port, statusEvent('qrph.expired', $e['intent'], false), 'test', $secrets), 'QR Ph expired noted')
        && ledgerKitPayment($pdo, $e['payment_id'])['payment_status'] === 'Pending', 'an expiry from the other environment changes nothing');
    wc($ok(webhookPost($port, statusEvent('qrph.expired', $e['intent'], true), 'live', $secrets), 'QR Ph expired noted')
        && ledgerKitPayment($pdo, $e['payment_id'])['payment_status'] === 'Expired', 'qrph.expired marks a Pending live attempt Expired');
    $late = webhookPost($port, paidEvent('evt_s02atest' . bin2hex(random_bytes(8)), $e['intent'], 10228, true), 'live', $secrets);
    wc($ok($late, 'LIVE payment successfully verified and allocated') && ledgerKitAllocatedCentavos($pdo, $e['payment_id']) === 10000,
        'payment.paid after the expiry still posts once (late reconciliation, as before)');

    // ---------------------------------------------------------------- TEST environment
    $t = ledgerKitPendingPayment($pdo, $s2, $b2, '50.00', '51.14', 'test');
    wc($ok(webhookPost($port, statusEvent('payment.failed', $t['intent'], false), 'test', $secrets), 'Test payment attempt failure noted; checkout remains available for retry')
        && ($tn = ledgerKitPayment($pdo, $t['payment_id']))['payment_status'] === 'Pending' && str_contains((string) $tn['remarks'], '[PayMongo test attempt failed]'),
        'a failed TEST QR attempt is noted and stays Pending');
    wc($ok(webhookPost($port, paidEvent('evt_s02atest' . bin2hex(random_bytes(8)), $t['intent'], 5114, false), 'test', $secrets), 'Payment verified for audit; production allocation was not applied')
        && ledgerKitPayment($pdo, $t['payment_id'])['payment_status'] === 'Verified' && ledgerKitAllocatedCentavos($pdo, $t['payment_id']) === 0
        && auditRows($pdo, $t['payment_id']) === 0, 'a TEST payment.paid is Verified without allocation or settlement audit');

    // ---------------------------------------------------------------- TEST hosted Checkout (new payment intent)
    $c = ledgerKitPendingPayment($pdo, $s2, $b2, '75.00', '76.71', 'test', 'GCash', 'Pending', true);
    $newIntent = 'pi_s02atest' . bin2hex(random_bytes(8));
    $checkout = json_encode(['data' => ['id' => 'evt_s02atest' . bin2hex(random_bytes(8)), 'type' => 'event', 'attributes' => [
        'type' => 'checkout_session.payment.paid', 'livemode' => false, 'data' => ['id' => $c['session'], 'attributes' => [
            'livemode' => false, 'reference_number' => $c['reference'], 'payment_intent' => ['id' => $newIntent],
            'payments' => [['attributes' => ['status' => 'paid', 'amount' => 7671, 'currency' => 'PHP', 'payment_intent_id' => $newIntent,
                'source' => ['type' => 'gcash'], 'livemode' => false]]]]]]]]);
    wc($ok(webhookPost($port, $checkout, 'test', $secrets), 'Payment verified for audit; production allocation was not applied')
        && ($cp = ledgerKitPayment($pdo, $c['payment_id']))['payment_status'] === 'Verified' && $cp['payment_intent_id'] === $newIntent
        && eventRows($pdo, $c['payment_id']) === ['Processed'], 'a test Checkout payment is Verified and keeps the newest intent');

    // ---------------------------------------------------------------- follow-up A: an attempt with no reference number
    $noRef = ledgerKitPendingPayment($pdo, $s1, $b1, '100.00', '102.28');
    $pdo->prepare('UPDATE payments SET reference_number = NULL WHERE payment_id = ?')->execute([$noRef['payment_id']]);
    $countsNoRef = ledgerKitCounts($pdo, $fx);
    wc($rejected(webhookPost($port, paidEvent('evt_s02atest' . bin2hex(random_bytes(8)), $noRef['intent'], 10228, true), 'live', $secrets))
        && ledgerKitPayment($pdo, $noRef['payment_id'])['payment_status'] === 'Pending' && eventRows($pdo, $noRef['payment_id']) === []
        && ledgerKitCounts($pdo, $fx) === $countsNoRef, 'a paid event for an attempt with a NULL reference is refused; nothing is written');

    // ---------------------------------------------------------------- follow-up B: both fee policies
    // The attempt's checkout_total comes from the real ConvenienceFeeService, as create-qr-payment.php does:
    // pass_to_student -> amount + processing fee; absorb_by_school -> the amount only. PayMongo is asked to charge
    // round(checkout_total * 100) centavos (PayMongoService::createPaymentIntent), and that is what the webhook compares.
    foreach (['pass_to_student', 'absorb_by_school'] as $policy) {
        $fee = (new ConvenienceFeeService())->calculateFee(500.00, 'qrph', $policy);
        $total = sprintf('%.2f', $fee['checkout_total']);
        $totalCentavos = LedgerMoney::storedToCentavos($total);
        $p = ledgerKitPendingPayment($pdo, $s2, $b2, '500.00', $total, 'live', 'QRPh', 'Pending', false, sprintf('%.2f', $fee['processing_fee']));
        wc($policy === 'absorb_by_school' ? $total === '500.00' : $totalCentavos > 50000, "$policy: checkout_total is $total");
        foreach ([-1 => 'short', 1 => 'over'] as $delta => $what) {
            wc($rejected(webhookPost($port, paidEvent('evt_s02atest' . bin2hex(random_bytes(8)), $p['intent'], $totalCentavos + $delta, true), 'live', $secrets))
                && ledgerKitPayment($pdo, $p['payment_id'])['payment_status'] === 'Pending' && ledgerKitAllocatedCentavos($pdo, $p['payment_id']) === 0,
                "$policy: a total 1 centavo $what is refused");
        }
        $exact = paidEvent('evt_s02atest' . bin2hex(random_bytes(8)), $p['intent'], $totalCentavos, true);
        wc($ok(webhookPost($port, $exact, 'live', $secrets), 'LIVE payment successfully verified and allocated')
            && ledgerKitAllocatedCentavos($pdo, $p['payment_id']) === 50000, "$policy: the exact total posts and allocates the 500.00 amount (not the fee)");
        wc($ok(webhookPost($port, $exact, 'live', $secrets), 'Already verified') && ledgerKitAllocatedCentavos($pdo, $p['payment_id']) === 50000
            && eventRows($pdo, $p['payment_id']) === ['Processed'] && auditRows($pdo, $p['payment_id']) === 1, "$policy: it posts only once");
    }

    wc($ok(webhookPost($port, json_encode(['data' => ['id' => 'evt_s02atest' . bin2hex(random_bytes(8)), 'attributes' => ['type' => 'source.chargeable', 'livemode' => true, 'data' => []]]]), 'live', $secrets), 'Event ignored'),
        'an unhandled event type is ignored');

    // ---------------------------------------------------------------- the server log holds no secret and no payload
    $log = (string) @file_get_contents($serverLog);
    wc(!str_contains($log, $secrets['live']) && !str_contains($log, $secrets['test']) && !str_contains($log, $a['intent']), 'the server log holds no secret, signature or payment reference');
} catch (Throwable $e) {
    echo 'ERROR: ' . $e->getMessage() . ' (line ' . $e->getLine() . ")\n";
    $failed = true;
} finally {
    proc_terminate($serverProc);
    proc_close($serverProc);
    ledgerKitCleanup(academicTestPdo(), $fx);
    @unlink($serverLog);
}

$left = (int) $pdo->query("SELECT COUNT(*) FROM students WHERE student_number LIKE 'S02A-TEST-%'")->fetchColumn();
echo ($left === 0 ? 'CLEAN' : 'NOT CLEAN') . ": S02A-TEST fixture students left $left\n";
if ($failed || $left !== 0) {
    echo "FAIL after $checks passing checks.\n";
    exit(1);
}
echo "PASS: $checks PayMongo webhook checks through the Ledger on {$identity['db']} ({$identity['version']}, innodb_snapshot_isolation={$identity['snap']}).\n";
