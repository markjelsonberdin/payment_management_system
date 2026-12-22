<?php

declare(strict_types=1);

/*
 * S0-2a test kit (pms_payment_db_test only): synthetic fixtures for the Ledger posting contract and the PayMongo
 * webhook, and a clean-up that removes exactly those rows (by their synthetic markers) in foreign-key order.
 * Every name carries "S02A-TEST" so nobody mistakes it for real data. academicTestPdo() refuses every database
 * except pms_payment_db_test on localhost.
 */

require_once __DIR__ . '/academic-term-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/ledger/InProcessPaymentLedger.php';

const LEDGER_KIT_STUDENT_USERS = [990951, 990952];

/**
 * Two students, each with one Assessment billing of 1000.00: items of 300.00 and 700.00 that enrollment-priority
 * payments may pay (source context "Enrollment Assessment", a non-tuition category).
 *
 * @return array{category_id:int,fee_id:int,students:list<int>,billings:list<int>}
 */
function ledgerKitCreateFixtures(PDO $pdo): array
{
    $fx = ['students' => [], 'billings' => []];
    $pdo->prepare("INSERT INTO fee_categories (category_name, priority_order, status) VALUES ('S02A-TEST category', 1, 'Active')")->execute();
    $fx['category_id'] = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO fees (fee_name, category_id, default_amount, is_required, status) VALUES ('S02A-TEST fee', ?, '0.00', 0, 'Inactive')")->execute([$fx['category_id']]);
    $fx['fee_id'] = (int) $pdo->lastInsertId();
    foreach (LEDGER_KIT_STUDENT_USERS as $i => $userId) {
        $pdo->prepare("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (?, ?, ?, 'BSIT', '1', 'Enrolled')")
            ->execute([$userId, 'S02A-TEST-' . ($i + 1), 'S02A-TEST Student ' . ($i + 1)]);
        $sid = (int) $pdo->lastInsertId();
        $fx['students'][] = $sid;
        $pdo->prepare("INSERT INTO billing (student_id, billing_type, academic_year, semester, total_amount, remaining_balance) VALUES (?, 'Assessment', '2026-2027', '1st', '1000.00', '1000.00')")->execute([$sid]);
        $bid = (int) $pdo->lastInsertId();
        $fx['billings'][] = $bid;
        foreach (['300.00', '700.00'] as $amount) {
            $pdo->prepare("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount) VALUES (?, ?, 'S02A-TEST fee', 'Enrollment Assessment', ?, ?)")
                ->execute([$bid, $fx['fee_id'], $amount, $amount]);
        }
    }
    return $fx;
}

/**
 * A pending online attempt, shaped like the row create-qr-payment.php inserts.
 * @return array{payment_id:int,reference:string,intent:string,session:?string}
 */
function ledgerKitPendingPayment(PDO $pdo, int $studentId, int $billingId, string $amount, string $checkoutTotal,
    string $environment = 'live', string $channel = 'QRPh', string $status = 'Pending', bool $withSession = false,
    ?string $processingFee = null): array
{
    $reference = 'S02A-TEST-' . bin2hex(random_bytes(6));
    $intent = 'pi_s02atest' . bin2hex(random_bytes(8));
    $session = $withSession ? 'cs_s02atest' . bin2hex(random_bytes(8)) : null;
    // Default: the fee is what the student pays on top (pass_to_student). absorb_by_school passes its own fee.
    $fee = $processingFee ?? LedgerMoney::fromCentavos(LedgerMoney::storedToCentavos($checkoutTotal) - LedgerMoney::storedToCentavos($amount));
    $pdo->prepare("INSERT INTO payments (student_id, billing_id, allocation_context, transaction_type, payment_method, amount, processing_fee,
            checkout_total, payment_channel, reference_number, payment_status, payment_date, expires_at, gateway_environment, payment_intent_id, checkout_session_id)
        VALUES (?, ?, 'ENROLLMENT_PRIORITY', 'Online', 'Online', ?, ?, ?, ?, ?, ?, CURDATE(), NOW() + INTERVAL 10 MINUTE, ?, ?, ?)")
        ->execute([$studentId, $billingId, $amount, $fee, $checkoutTotal, $channel, $reference, $status, $environment, $intent, $session]);
    return ['payment_id' => (int) $pdo->lastInsertId(), 'reference' => $reference, 'intent' => $intent, 'session' => $session];
}

/** @return array<string,mixed> */
function ledgerKitPayment(PDO $pdo, int $paymentId): array
{
    $s = $pdo->prepare('SELECT * FROM payments WHERE payment_id = ?');
    $s->execute([$paymentId]);
    return (array) $s->fetch(PDO::FETCH_ASSOC);
}

/** Counts that must never move on a replay or a refused post. */
function ledgerKitCounts(PDO $pdo, array $fx): array
{
    $in = implode(',', array_map('intval', $fx['students']));
    $row = $pdo->query("SELECT
            (SELECT COUNT(*) FROM payments WHERE student_id IN ($in)) AS payments,
            (SELECT COUNT(*) FROM payments WHERE student_id IN ($in) AND payment_status = 'Verified') AS verified,
            (SELECT COUNT(*) FROM payment_allocations pa JOIN payments p ON p.payment_id = pa.payment_id WHERE p.student_id IN ($in)) AS allocations,
            (SELECT COALESCE(SUM(pa.allocated_amount), 0) FROM payment_allocations pa JOIN payments p ON p.payment_id = pa.payment_id WHERE p.student_id IN ($in)) AS allocated,
            (SELECT COUNT(*) FROM paymongo_transactions pt JOIN payments p ON p.payment_id = pt.payment_id WHERE p.student_id IN ($in)) AS events")
        ->fetch(PDO::FETCH_ASSOC);
    return array_map('strval', $row);
}

/** Sum of the allocations of one payment, in centavos. */
function ledgerKitAllocatedCentavos(PDO $pdo, int $paymentId): int
{
    $s = $pdo->prepare('SELECT allocated_amount FROM payment_allocations WHERE payment_id = ?');
    $s->execute([$paymentId]);
    $total = 0;
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $amount) $total += LedgerMoney::storedToCentavos((string) $amount);
    return $total;
}

/** Remove the fixture rows (children first). Only rows of the S02A-TEST students and fee are touched. */
function ledgerKitCleanup(PDO $pdo, array $fx): void
{
    if ($pdo->inTransaction()) $pdo->rollBack();
    $students = $fx['students'] ?? [];
    if ($students !== []) {
        $in = implode(',', array_map('intval', $students));
        $ids = array_map('intval', $pdo->query("SELECT payment_id FROM payments WHERE student_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN));
        if ($ids !== []) {
            $pin = implode(',', $ids);
            $pdo->exec("DELETE FROM payment_allocations WHERE payment_id IN ($pin)");
            $pdo->exec("DELETE FROM paymongo_transactions WHERE payment_id IN ($pin)");
            $pdo->exec("DELETE FROM payment_audit_outbox WHERE entity_type = 'payment' AND entity_id IN ($pin)");
            $pdo->exec("DELETE FROM payment_notifications WHERE event_key IN ('" . implode("','", array_map(static fn(int $id): string => 'payment-success:' . $id, $ids)) . "')");
            $pdo->exec("DELETE FROM payments WHERE payment_id IN ($pin)");
        }
        $pdo->exec("DELETE bi FROM billing_items bi JOIN billing b ON b.billing_id = bi.billing_id WHERE b.student_id IN ($in)");
        $pdo->exec("DELETE FROM billing WHERE student_id IN ($in)");
        $pdo->exec("DELETE FROM students WHERE student_id IN ($in)");
    }
    if (!empty($fx['fee_id'])) $pdo->exec('DELETE FROM fees WHERE fee_id = ' . (int) $fx['fee_id']);
    if (!empty($fx['category_id'])) $pdo->exec('DELETE FROM fee_categories WHERE category_id = ' . (int) $fx['category_id']);
}

/** Stale rows from an aborted earlier run (same synthetic student numbers) would break the fixtures. */
function ledgerKitRemoveLeftovers(PDO $pdo): void
{
    $students = array_map('intval', $pdo->query("SELECT student_id FROM students WHERE student_number LIKE 'S02A-TEST-%'")->fetchAll(PDO::FETCH_COLUMN));
    $fees = array_map('intval', $pdo->query("SELECT fee_id FROM fees WHERE fee_name = 'S02A-TEST fee'")->fetchAll(PDO::FETCH_COLUMN));
    $categories = array_map('intval', $pdo->query("SELECT category_id FROM fee_categories WHERE category_name = 'S02A-TEST category'")->fetchAll(PDO::FETCH_COLUMN));
    ledgerKitCleanup($pdo, ['students' => $students]);
    foreach ($fees as $id) $pdo->exec('DELETE FROM fees WHERE fee_id = ' . $id);
    foreach ($categories as $id) $pdo->exec('DELETE FROM fee_categories WHERE category_id = ' . $id);
}

/** A gateway command for a pending attempt (what the webhook builds). */
function ledgerKitCommand(array $attempt, int $studentId, int $billingId, string $amount, int $providerCentavos): PostPaymentCommand
{
    return new PostPaymentCommand(PostPaymentCommand::SOURCE_GATEWAY, $attempt['reference'], $studentId, $billingId, $amount, $providerCentavos);
}
