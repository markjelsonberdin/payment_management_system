<?php

declare(strict_types=1);

/*
 * S0-2b test kit (pms_payment_db_test only): synthetic fixtures for the Cashier walk-in posting through the Ledger
 * contract (postPayment CASHIER), and a clean-up that removes exactly those rows (by their synthetic ids and
 * markers) in foreign-key order. Every name carries "S02B-TEST" so nobody mistakes it for real data.
 * academicTestPdo() refuses every database except pms_payment_db_test on localhost.
 *
 * Tuition: PaymentAllocationService treats category_id 1 as tuition (TUITION_CATEGORY_ID). The test database has
 * no fee categories, so the kit creates category 1 itself when it is missing ("S02B-TEST tuition") and removes it
 * again at the end. An existing category 1 is used as it is and never changed or removed.
 */

require_once __DIR__ . '/cashier-or-race-kit.php';   // orKitSequence(), orKitSequenceKey(), the walk-in service
require_once ROOT_PATH . '/modules/payment/includes/ledger/InProcessPaymentLedger.php';
require_once __DIR__ . '/ledger-selection-test-kit.php';   // S0-2b2a: append-only selection rows of test payments

const S02B_CASHIERS = [990811, 990812];
const S02B_STUDENT_USERS = [990961, 990962, 990963, 990964, 990965, 990966, 990967, 990968, 990969];   // S0-2b2a: 9 students

/**
 * Students, each with one billing.
 *   $layout: list of ['type' => 'Enrollment'|'Assessment', 'items' => list of [label, 'T'|'A'|'B', amount, source]]
 *   Category T = tuition (id 1, priority 3), A = priority 1, B = priority 2.
 * @return array{tuition_created:bool,categories:array<string,int>,fees:array<string,int>,students:list<int>,billings:list<int>,items:array<string,int>,labels:array<int,string>}
 */
function s02bKitCreateFixtures(PDO $pdo, array $layout): array
{
    academicTestAssertTarget($pdo);
    ledgerSelectionAssertTriggers($pdo);   // S0-2b2a: refuse to start if an earlier clean-up left a trigger missing
    $fx = ['tuition_created' => false, 'categories' => [], 'fees' => [], 'students' => [], 'billings' => [], 'items' => [], 'labels' => []];
    $hasTuition = (int) $pdo->query('SELECT COUNT(*) FROM fee_categories WHERE category_id = ' . PaymentAllocationService::TUITION_CATEGORY_ID)->fetchColumn() === 1;
    if (!$hasTuition) {
        $pdo->prepare("INSERT INTO fee_categories (category_id, category_name, priority_order, status) VALUES (?, 'S02B-TEST tuition', 3, 'Active')")
            ->execute([PaymentAllocationService::TUITION_CATEGORY_ID]);
        $fx['tuition_created'] = true;
    }
    $fx['categories']['T'] = PaymentAllocationService::TUITION_CATEGORY_ID;
    foreach (['A' => 1, 'B' => 2] as $code => $priority) {
        $pdo->prepare("INSERT INTO fee_categories (category_name, priority_order, status) VALUES (?, ?, 'Active')")->execute(["S02B-TEST category $code", $priority]);
        $fx['categories'][$code] = (int) $pdo->lastInsertId();
    }
    foreach ($fx['categories'] as $code => $categoryId) {
        $pdo->prepare("INSERT INTO fees (fee_name, category_id, default_amount, is_required, status) VALUES (?, ?, '0.00', 0, 'Inactive')")
            ->execute(["S02B-TEST fee $code", $categoryId]);
        $fx['fees'][$code] = (int) $pdo->lastInsertId();
    }
    foreach ($layout as $i => $billing) {
        $userId = S02B_STUDENT_USERS[$i];
        $pdo->prepare("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (?, ?, ?, 'BSIT', '1', 'Enrolled')")
            ->execute([$userId, 'S02B-TEST-' . ($i + 1), 'S02B-TEST Student ' . ($i + 1)]);
        $sid = (int) $pdo->lastInsertId();
        $fx['students'][] = $sid;
        $total = 0;
        foreach ($billing['items'] as [, , $amount]) $total += LedgerMoney::toCentavos($amount);
        $pdo->prepare("INSERT INTO billing (student_id, billing_type, academic_year, semester, total_amount) VALUES (?, ?, '2026-2027', '1st', ?)")
            ->execute([$sid, $billing['type'], LedgerMoney::fromCentavos($total)]);
        $bid = (int) $pdo->lastInsertId();
        $fx['billings'][] = $bid;
        foreach ($billing['items'] as [$label, $code, $amount, $source]) {
            $pdo->prepare('INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$bid, $fx['fees'][$code], "S02B-TEST fee $code", $source, $amount, $amount]);
            $fx['items'][$label] = (int) $pdo->lastInsertId();
            $fx['labels'][$fx['items'][$label]] = $label;
        }
    }
    return $fx;
}

/** Remove the fixture rows (children first). Restores the OR sequence to $sequenceBefore (null = row did not exist). */
function s02bKitCleanup(PDO $pdo, array $fx, ?int $sequenceBefore, bool $restoreSequence = true): void
{
    if ($pdo->inTransaction()) $pdo->rollBack();
    academicTestAssertTarget($pdo);
    $students = $fx['students'] ?? [];
    $pdo->exec('DELETE FROM cashier_payment_idempotency WHERE cashier_user_id IN (' . implode(',', S02B_CASHIERS) . ')');
    if ($students !== []) {
        $in = implode(',', array_map('intval', $students));
        $ids = array_map('intval', $pdo->query("SELECT payment_id FROM payments WHERE student_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN));
        if ($ids !== []) {
            $pin = implode(',', $ids);
            ledgerSelectionTestDelete($pdo, $ids);   // S0-2b2a: append-only selection rows first (test-only trigger swap)
            $pdo->exec("DELETE FROM payment_allocations WHERE payment_id IN ($pin)");
            $pdo->exec("DELETE FROM payment_notifications WHERE event_key IN ('" . implode("','", array_map(static fn(int $id): string => 'payment-success:' . $id, $ids)) . "')");
            $pdo->exec("DELETE FROM payments WHERE payment_id IN ($pin)");
        }
        $pdo->exec("DELETE bi FROM billing_items bi JOIN billing b ON b.billing_id = bi.billing_id WHERE b.student_id IN ($in)");
        $pdo->exec("DELETE FROM billing WHERE student_id IN ($in)");
        $pdo->exec("DELETE FROM students WHERE student_id IN ($in)");
    }
    foreach ($fx['fees'] ?? [] as $feeId) $pdo->exec('DELETE FROM fees WHERE fee_id = ' . (int) $feeId);
    foreach ($fx['categories'] ?? [] as $code => $categoryId) {
        if ($code === 'T' && empty($fx['tuition_created'])) continue;   // an existing category 1 is never removed
        $pdo->exec('DELETE FROM fee_categories WHERE category_id = ' . (int) $categoryId);
    }
    if ($restoreSequence) {
        if ($sequenceBefore === null) {
            $pdo->prepare('DELETE FROM official_receipt_sequences WHERE sequence_key = ?')->execute([orKitSequenceKey()]);
        } else {
            $pdo->prepare('UPDATE official_receipt_sequences SET next_number = ? WHERE sequence_key = ?')->execute([$sequenceBefore, orKitSequenceKey()]);
        }
    }
}

/** Stale rows from an aborted earlier run (same synthetic markers) would break the fixtures. */
function s02bKitRemoveLeftovers(PDO $pdo): void
{
    $students = array_map('intval', $pdo->query("SELECT student_id FROM students WHERE student_number LIKE 'S02B-TEST-%'")->fetchAll(PDO::FETCH_COLUMN));
    $fees = array_map('intval', $pdo->query("SELECT fee_id FROM fees WHERE fee_name LIKE 'S02B-TEST fee %'")->fetchAll(PDO::FETCH_COLUMN));
    $categories = [];
    foreach ($pdo->query("SELECT category_id, category_name FROM fee_categories WHERE category_name LIKE 'S02B-TEST %'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $categories[(string) $row['category_name']] = (int) $row['category_id'];
    }
    $fx = ['students' => $students, 'fees' => $fees, 'categories' => array_values($categories), 'tuition_created' => true];
    s02bKitCleanup($pdo, $fx, null, false);
}

/** Number of S02B-TEST students still in the database (must be 0 at the end of every run). */
function s02bKitLeft(PDO $pdo): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM students WHERE student_number LIKE 'S02B-TEST-%'")->fetchColumn()
        + (int) $pdo->query("SELECT COUNT(*) FROM fee_categories WHERE category_name LIKE 'S02B-TEST %'")->fetchColumn()
        + (int) $pdo->query('SELECT COUNT(*) FROM cashier_payment_idempotency WHERE cashier_user_id IN (' . implode(',', S02B_CASHIERS) . ')')->fetchColumn();
}

/** A cashier form submission (amounts as text, like the browser sends them). Fields set to null are left out. */
function s02bKitForm(int $studentId, int $billingId, mixed $amount, mixed $cash, string $context = 'GENERAL_PRIORITY', array $extra = [], ?string $key = null): array
{
    $form = ['billing_id' => (string) $billingId, 'student_id' => (string) $studentId, 'amount_paid' => $amount, 'cash_received' => $cash,
        'payment_context' => $context, 'idempotency_key' => $key ?? bin2hex(random_bytes(32)), 'remarks' => 'S02B-TEST'];
    foreach ($extra as $field => $value) {
        if ($value === null) unset($form[$field]); else $form[$field] = $value;
    }
    return $form;
}
