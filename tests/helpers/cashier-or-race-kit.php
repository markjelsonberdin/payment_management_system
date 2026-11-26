<?php

declare(strict_types=1);

/*
 * D-1b test kit (pms_payment_db_test only): synthetic fixtures for the cashier walk-in payment and the
 * school-item sale, the OR sequence reader, and a clean-up that removes exactly the fixture rows (by their
 * synthetic ids/markers) in foreign-key order. Every name carries "D1B-TEST" so nobody mistakes it for real data.
 */

require_once __DIR__ . '/academic-term-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/CashierWalkInPaymentService.php';
require_once ROOT_PATH . '/modules/payment/includes/CashSaleService.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentSafeError.php';
require_once __DIR__ . '/ledger-selection-test-kit.php';   // S0-2b2a: append-only selection rows of test payments

const ORKIT_CASHIERS = [990801, 990802];
const ORKIT_STUDENT_USERS = [990901, 990902];

function orKitSequenceKey(): string
{
    return 'OR-' . date('Y');
}

/** next_number of this year's OR sequence, or null if the row does not exist yet. */
function orKitSequence(PDO $pdo): ?int
{
    $s = $pdo->prepare('SELECT next_number FROM official_receipt_sequences WHERE sequence_key = ?');
    $s->execute([orKitSequenceKey()]);
    $v = $s->fetchColumn();
    return $v === false ? null : (int) $v;
}

/** @return array<string,mixed> ids of the fixture rows */
function orKitCreateFixtures(PDO $pdo): array
{
    ledgerSelectionAssertTriggers($pdo);   // S0-2b2a: refuse to start if an earlier clean-up left a trigger missing
    $fx = [];
    $pdo->prepare("INSERT INTO fee_categories (category_name, priority_order, status) VALUES ('D1B-TEST category', 1, 'Active')")->execute();
    $fx['category_id'] = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO fees (fee_name, category_id, default_amount, is_required, status) VALUES ('D1B-TEST fee', ?, '0.00', 0, 'Inactive')")->execute([$fx['category_id']]);
    $fx['fee_id'] = (int) $pdo->lastInsertId();
    $fx['students'] = [];
    $fx['billings'] = [];
    foreach (ORKIT_STUDENT_USERS as $i => $userId) {
        $pdo->prepare("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (?, ?, ?, 'BSIT', '1', 'Enrolled')")
            ->execute([$userId, 'D1B-TEST-' . ($i + 1), 'D1B-TEST Student ' . ($i + 1)]);
        $sid = (int) $pdo->lastInsertId();
        $fx['students'][] = $sid;
        $pdo->prepare("INSERT INTO billing (student_id, billing_type, academic_year, semester, total_amount) VALUES (?, 'Assessment', '2026-2027', '1st', '10000.00')")->execute([$sid]);
        $bid = (int) $pdo->lastInsertId();
        $fx['billings'][] = $bid;
        $pdo->prepare("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount) VALUES (?, ?, 'D1B-TEST fee', 'Assessment', '10000.00', '10000.00')")
            ->execute([$bid, $fx['fee_id']]);
    }
    $pdo->prepare("INSERT INTO school_sale_categories (category_code, category_name, status) VALUES ('D1B-TEST-CAT', 'D1B-TEST school category', 'Active')")->execute();
    $fx['sale_category_id'] = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO school_sale_item_types (type_code, type_name, metadata_profile, status) VALUES ('D1B-TEST-TYPE', 'D1B-TEST type', 'NONE', 'Active')")->execute();
    $fx['sale_type_id'] = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO school_sale_items (item_code, sale_category_id, sale_item_type_id, item_name, applicability_mode, status) VALUES ('D1B-TEST-ITEM', ?, ?, 'D1B-TEST item', 'ALL', 'Active')")
        ->execute([$fx['sale_category_id'], $fx['sale_type_id']]);
    $fx['sale_item_id'] = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO school_sale_item_variants (sale_item_id, variant_code, variant_name, status) VALUES (?, 'D1B-TEST-VAR', 'D1B-TEST variant', 'Active')")->execute([$fx['sale_item_id']]);
    $fx['variant_id'] = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO school_sale_variant_prices (sale_variant_id, amount, effective_from, status) VALUES (?, '150.00', UTC_TIMESTAMP() - INTERVAL 1 DAY, 'Active')")->execute([$fx['variant_id']]);
    $fx['price_id'] = (int) $pdo->lastInsertId();
    return $fx;
}

/** Remove the fixture rows (children first). Restores the OR sequence to $sequenceBefore (null = row did not exist). */
function orKitCleanup(PDO $pdo, array $fx, ?int $sequenceBefore): void
{
    $students = $fx['students'] ?? [];
    if ($students !== []) {
        $in = implode(',', array_map('intval', $students));
        // S0-2b2a: the append-only selection rows of these test payments first (test-only trigger swap).
        ledgerSelectionTestDelete($pdo, array_map('intval', $pdo->query("SELECT payment_id FROM payments WHERE student_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN)));
        $pdo->exec("DELETE pa FROM payment_allocations pa JOIN payments p ON p.payment_id = pa.payment_id WHERE p.student_id IN ($in)");
        $pdo->exec('DELETE FROM cashier_payment_idempotency WHERE cashier_user_id IN (' . implode(',', ORKIT_CASHIERS) . ')');
        $pdo->exec("DELETE FROM payments WHERE student_id IN ($in)");
        $pdo->exec("DELETE ci FROM cash_sale_items ci JOIN cash_sales cs ON cs.cash_sale_id = ci.cash_sale_id WHERE cs.student_id IN ($in)");
        $pdo->exec("DELETE FROM cash_sales WHERE student_id IN ($in)");
        $pdo->exec("DELETE FROM cashier_transactions WHERE student_id IN ($in)");
        $pdo->exec("DELETE bi FROM billing_items bi JOIN billing b ON b.billing_id = bi.billing_id WHERE b.student_id IN ($in)");
        $pdo->exec("DELETE FROM billing WHERE student_id IN ($in)");
        $pdo->exec("DELETE FROM students WHERE student_id IN ($in)");
    }
    if (!empty($fx['variant_id'])) $pdo->exec('DELETE FROM school_sale_variant_prices WHERE sale_variant_id = ' . (int) $fx['variant_id']);
    if (!empty($fx['variant_id'])) $pdo->exec('DELETE FROM school_sale_item_variants WHERE sale_variant_id = ' . (int) $fx['variant_id']);
    if (!empty($fx['sale_item_id'])) $pdo->exec('DELETE FROM school_sale_items WHERE sale_item_id = ' . (int) $fx['sale_item_id']);
    if (!empty($fx['sale_type_id'])) $pdo->exec('DELETE FROM school_sale_item_types WHERE sale_item_type_id = ' . (int) $fx['sale_type_id']);
    if (!empty($fx['sale_category_id'])) $pdo->exec('DELETE FROM school_sale_categories WHERE sale_category_id = ' . (int) $fx['sale_category_id']);
    if (!empty($fx['fee_id'])) $pdo->exec('DELETE FROM fees WHERE fee_id = ' . (int) $fx['fee_id']);
    if (!empty($fx['category_id'])) $pdo->exec('DELETE FROM fee_categories WHERE category_id = ' . (int) $fx['category_id']);
    if ($sequenceBefore === null) {
        $pdo->prepare('DELETE FROM official_receipt_sequences WHERE sequence_key = ?')->execute([orKitSequenceKey()]);
    } else {
        $pdo->prepare('UPDATE official_receipt_sequences SET next_number = ? WHERE sequence_key = ?')->execute([$sequenceBefore, orKitSequenceKey()]);
    }
}

/** A walk-in submission exactly like the cashier form (amounts as text). */
function orKitWalkIn(int $studentId, int $billingId, string $amount = '100.00', ?string $key = null): array
{
    return ['billing_id' => (string) $billingId, 'student_id' => (string) $studentId, 'amount_paid' => $amount, 'cash_received' => $amount,
        'payment_context' => 'GENERAL_PRIORITY', 'idempotency_key' => $key ?? bin2hex(random_bytes(32)), 'remarks' => 'D1B-TEST'];
}
