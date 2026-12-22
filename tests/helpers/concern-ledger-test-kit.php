<?php

declare(strict_types=1);

/*
 * S0-2c test kit (pms_payment_db_test only): synthetic fixtures for the payment concern Verify through the Ledger
 * (postPayment CONCERN), and a clean-up that removes exactly those rows in foreign-key order. Every name carries
 * "S02C-TEST" so nobody mistakes it for real data. academicTestPdo() refuses every database except
 * pms_payment_db_test on localhost.
 *
 * S02C_CODE_ROOT (defined before this file is loaded, default ROOT_PATH) is the tree the payment classes are loaded
 * from, so the parity run can load the 3b3e3ff versions from a temp dir in a separate process. Nothing in this kit
 * uses a Ledger or allocation class itself (amounts are handled as centavos here), so the two trees never mix.
 *
 * Tuition: PaymentAllocationService treats category_id 1 as tuition. The kit creates category 1 when it is missing
 * ("S02C-TEST tuition") and removes it again at the end; an existing category 1 is used as it is.
 */

require_once __DIR__ . '/academic-term-test-db.php';
require_once __DIR__ . '/ledger-selection-test-kit.php';
require_once __DIR__ . '/ledger-posting-key-test-kit.php';
if (!defined('S02C_CODE_ROOT')) define('S02C_CODE_ROOT', ROOT_PATH);
require_once S02C_CODE_ROOT . '/modules/payment/includes/PaymentConcernService.php';

const S02C_OFFICERS = [990821, 990822];
const S02C_FIRST_STUDENT_USER = 991001;   // 991001 ... 991060
const S02C_TRANSACTION_DATE = '2026-11-20';

/** "1500.5" -> 150050 (fixture amounts only; strict format). */
function s02cCents(string $amount): int
{
    if (!preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?$/D', $amount, $m)) throw new InvalidArgumentException("bad fixture amount $amount");
    return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
}

function s02cMoney(int $cents): string
{
    return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
}

/**
 * Students, each with one billing. $layout: label => ['type' => 'Enrollment'|'Assessment', 'items' => list of [item label, 'T'|'A'|'B', amount, source]]
 * Category T = tuition (id 1, priority 3), A = priority 1, B = priority 2.
 * @return array{tuition_created:bool,categories:array<string,int>,fees:array<string,int>,students:array<string,int>,billings:array<string,int>,items:array<string,int>,labels:array<int,string>,concerns:array<string,int>,payments:array<string,int>}
 */
function s02cKitCreateFixtures(PDO $pdo, array $layout): array
{
    academicTestAssertTarget($pdo);
    ledgerSelectionAssertTriggers($pdo);   // fail closed if an earlier clean-up left a trigger swapped
    ledgerPostingKeyAssertTriggers($pdo);
    $fx = ['tuition_created' => false, 'categories' => [], 'fees' => [], 'students' => [], 'billings' => [], 'items' => [], 'labels' => [], 'concerns' => [], 'payments' => []];
    if ((int) $pdo->query('SELECT COUNT(*) FROM fee_categories WHERE category_id = 1')->fetchColumn() !== 1) {
        $pdo->exec("INSERT INTO fee_categories (category_id, category_name, priority_order, status) VALUES (1, 'S02C-TEST tuition', 3, 'Active')");
        $fx['tuition_created'] = true;
    }
    $fx['categories']['T'] = 1;
    foreach (['A' => 1, 'B' => 2] as $code => $priority) {
        $pdo->prepare("INSERT INTO fee_categories (category_name, priority_order, status) VALUES (?, ?, 'Active')")->execute(["S02C-TEST category $code", $priority]);
        $fx['categories'][$code] = (int) $pdo->lastInsertId();
    }
    foreach ($fx['categories'] as $code => $categoryId) {
        $pdo->prepare("INSERT INTO fees (fee_name, category_id, default_amount, is_required, status) VALUES (?, ?, '0.00', 0, 'Inactive')")
            ->execute(["S02C-TEST fee $code", $categoryId]);
        $fx['fees'][$code] = (int) $pdo->lastInsertId();
    }
    $i = 0;
    foreach ($layout as $label => $billing) {
        $pdo->prepare("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (?, ?, ?, 'BSIT', '1', 'Enrolled')")
            ->execute([S02C_FIRST_STUDENT_USER + $i, 'S02C-TEST-' . $label, 'S02C-TEST Student ' . $label]);
        $sid = (int) $pdo->lastInsertId();
        $fx['students'][$label] = $sid;
        $total = 0;
        foreach ($billing['items'] as [, , $amount]) $total += s02cCents($amount);
        $pdo->prepare("INSERT INTO billing (student_id, billing_type, academic_year, semester, total_amount) VALUES (?, ?, '2026-2027', '1st', ?)")
            ->execute([$sid, $billing['type'], s02cMoney($total)]);
        $fx['billings'][$label] = (int) $pdo->lastInsertId();
        foreach ($billing['items'] as [$itemLabel, $code, $amount, $source]) {
            $pdo->prepare('INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$fx['billings'][$label], $fx['fees'][$code], "S02C-TEST fee $code", $source, $amount, $amount]);
            $id = (int) $pdo->lastInsertId();
            $fx['items'][$label . '.' . $itemLabel] = $id;
            $fx['labels'][$id] = $label . '.' . $itemLabel;
        }
        $i++;
    }
    return $fx;
}

/** A Pending concern for a fixture student, optionally linked to a payment. */
function s02cKitConcern(PDO $pdo, array &$fx, string $label, string $studentLabel, ?int $paymentId = null, string $status = 'Pending'): int
{
    $pdo->prepare("INSERT INTO payment_concerns (student_id, payment_id, receipt_path, verification_status, ocr_status, remarks) VALUES (?, ?, 'S02C-TEST/receipt.png', ?, 'Completed', ?)")
        ->execute([$fx['students'][$studentLabel], $paymentId, $status, "[S02C-TEST] $label"]);
    $fx['concerns'][$label] = (int) $pdo->lastInsertId();
    return $fx['concerns'][$label];
}

/** A payment row written directly as fixture data (a linked Pending concern payment, a verified walk-in, ...). */
function s02cKitPayment(PDO $pdo, array &$fx, string $label, string $studentLabel, array $columns): int
{
    $row = array_merge([
        'student_id' => $fx['students'][$studentLabel], 'billing_id' => $fx['billings'][$studentLabel], 'transaction_type' => 'Payment Concern',
        'payment_method' => 'Bank Transfer', 'amount' => '100.00', 'payment_channel' => 'Bank', 'reference_number' => 'S02C-TEST-' . $label,
        'payment_status' => 'Pending', 'payment_date' => S02C_TRANSACTION_DATE,
    ], $columns);
    $names = array_keys($row);
    $pdo->prepare('INSERT INTO payments (' . implode(', ', $names) . ') VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')')->execute(array_values($row));
    $fx['payments'][$label] = (int) $pdo->lastInsertId();
    return $fx['payments'][$label];
}

/** Remove the fixture rows (children first): concerns, notifications, keys and selections (test-only swap), allocations, payments, billing, students. */
function s02cKitCleanup(PDO $pdo, array $fx): void
{
    if ($pdo->inTransaction()) $pdo->rollBack();
    academicTestAssertTarget($pdo);
    $students = array_values(array_map('intval', $fx['students'] ?? []));
    if ($students !== []) {
        $in = implode(',', $students);
        $pdo->exec("DELETE FROM payment_concerns WHERE student_id IN ($in)");
        $ids = array_map('intval', $pdo->query("SELECT payment_id FROM payments WHERE student_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN));
        if ($ids !== []) {
            $pin = implode(',', $ids);
            ledgerPostingKeyTestDelete($pdo, $ids);
            ledgerSelectionTestDelete($pdo, $ids);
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
        if ($code === 'T' && empty($fx['tuition_created'])) continue;
        $pdo->exec('DELETE FROM fee_categories WHERE category_id = ' . (int) $categoryId);
    }
}

/** Stale rows from an aborted earlier run (same markers). */
function s02cKitRemoveLeftovers(PDO $pdo): void
{
    $students = [];
    foreach ($pdo->query("SELECT student_id, student_number FROM students WHERE student_number LIKE 'S02C-TEST-%'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $students[(string) $r['student_number']] = (int) $r['student_id'];
    }
    $fees = array_map('intval', $pdo->query("SELECT fee_id FROM fees WHERE fee_name LIKE 'S02C-TEST fee %'")->fetchAll(PDO::FETCH_COLUMN));
    $categories = array_map('intval', $pdo->query("SELECT category_id FROM fee_categories WHERE category_name LIKE 'S02C-TEST %'")->fetchAll(PDO::FETCH_COLUMN));
    s02cKitCleanup($pdo, ['students' => $students, 'fees' => $fees, 'categories' => $categories, 'tuition_created' => true]);
}

/** S02C-TEST rows still in the database (must be 0 at the end of every run). */
function s02cKitLeft(PDO $pdo): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM students WHERE student_number LIKE 'S02C-TEST-%'")->fetchColumn()
        + (int) $pdo->query("SELECT COUNT(*) FROM fee_categories WHERE category_name LIKE 'S02C-TEST %'")->fetchColumn()
        + (int) $pdo->query("SELECT COUNT(*) FROM payment_concerns WHERE remarks LIKE '[S02C-TEST]%'")->fetchColumn();
}

/** The reviewed evidence the Officer form sends (verifiedData of PaymentConcernService::verifyConcern). */
function s02cKitEvidence(mixed $amount, string $reference, string $channel = 'Bank Transfer', string $date = S02C_TRANSACTION_DATE, bool $confirmed = true): array
{
    return ['review_confirmed' => $confirmed, 'amount' => $amount, 'reference_number' => $reference, 'transaction_date' => $date, 'payment_channel' => $channel];
}
