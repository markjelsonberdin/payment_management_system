<?php

declare(strict_types=1);

/*
 * FS-T12 race worker (test database only). Waits for a shared start time, then runs ONE insert in a transaction
 * and commits. Prints one JSON line: {"ok":bool,"driver":int|null}.
 *   billing mode: php billing-schema-c-race-worker.php <start_at> billing <student_id> <term_id>
 *                 inserts an Assessment billing for the student-term (owner item 4).
 *   item mode:    php billing-schema-c-race-worker.php <start_at> item <billing_id> <student_id> <term_id> <fee_id> <line_id>
 *                 inserts a schedule item for the breakdown on the given billing (review fix #1).
 */

if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/academic-term-test-db.php';

$startAt = (float) $argv[1];
$mode = (string) $argv[2];
$pdo = academicTestPdo();
while (microtime(true) < $startAt) usleep(200);
try {
    $pdo->beginTransaction();
    if ($mode === 'billing') {
        $pdo->prepare("INSERT INTO billing (student_id, billing_type, academic_year, semester, academic_term_id) VALUES (?, 'Assessment', '2191-2192', '1st', ?)")
            ->execute([(int) $argv[3], (int) $argv[4]]);
    } elseif ($mode === 'item') {
        $pdo->prepare("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id,
                fee_breakdown_line_id, billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot,
                group_name_snapshot, behavior_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
            VALUES (?, ?, 'FS-T12-TEST breakdown', 'FS-T12 race', '120.50', '120.50', 1, ?, ?, ?, 'NON_ACADEMIC', 1, 'FS-T12-TEST group', 'Standard', 1, 0)")
            ->execute([(int) $argv[3], (int) $argv[6], (int) $argv[7], (int) $argv[4], (int) $argv[5]]);
    } else {
        throw new InvalidArgumentException('mode must be billing or item');
    }
    $pdo->commit();
    echo json_encode(['ok' => true, 'driver' => null]), "\n";
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['ok' => false, 'driver' => (int) ($e->errorInfo[1] ?? 0)]), "\n";
}
