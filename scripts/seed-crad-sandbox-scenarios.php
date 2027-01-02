<?php
declare(strict_types=1);

/**
 * Guarded CRAD Staging Sandbox Scenario Seeder & Cleaner (`^S[0-9]{9}$`).
 *
 * Seeds or cleans up the 5 canonical CRAD UAT scenarios (`S269990001`..`S269990005`)
 * plus any optional Step 9 group student numbers (`--group-ids=S269990011,S269990012`):
 *   - S269990001: Verified Paid CRAD-RES1 (1500.00, OR-2026-900001, crad_cleared=true) + Unpaid Tuition (5000.00 privacy probe)
 *   - S269990002: Unpaid CRAD-RES1 (1500.00, crad_cleared=false)
 *   - S269990003: Partial Verified CRAD-RES2 (2000.00 due / 500.00 paid OR-2026-900003 / 1500.00 remaining, crad_cleared=false)
 *   - S269990004: Unpaid CRAD-RES1 (1500.00) with Expired & Cancelled online attempts (crad_cleared=false)
 *   - S269990005: CRAD-RES1 (1500.00) with approved OR-03 CREDIT -500.00 adjustment (1000.00 remaining, crad_cleared=false)
 *
 * Fail-closed safety guards:
 *   - CLI only.
 *   - Requires explicit `--confirm-sandbox`.
 *   - Refuses to execute when APP_ENV=production unless the target database name contains
 *     `staging`, `sandbox`, or `test`.
 *
 * Usage:
 *   php scripts/seed-crad-sandbox-scenarios.php --confirm-sandbox
 *   php scripts/seed-crad-sandbox-scenarios.php --confirm-sandbox --group-ids=S269990011,S269990012
 *   php scripts/seed-crad-sandbox-scenarios.php --confirm-sandbox --cleanup
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "ERROR: CLI only.\n");
    exit(1);
}

require_once dirname(__DIR__) . '/modules/payment/includes/ledger/InProcessPaymentLedger.php';

$opts = getopt('', ['confirm-sandbox', 'cleanup', 'group-ids::', 'ay::', 'semester::']);
if (!array_key_exists('confirm-sandbox', $opts)) {
    fwrite(STDERR, "REFUSED: Pass --confirm-sandbox to confirm you are targeting a Staging/Sandbox database.\n");
    exit(1);
}

$cleanupOnly = array_key_exists('cleanup', $opts);
$academicYear = is_string($opts['ay'] ?? null) && trim($opts['ay']) !== '' ? trim($opts['ay']) : '2026-2027';
$semester = is_string($opts['semester'] ?? null) && trim($opts['semester']) !== '' ? trim($opts['semester']) : '1st';

$groupIds = [];
if (is_string($opts['group-ids'] ?? null) && trim($opts['group-ids']) !== '') {
    foreach (explode(',', $opts['group-ids']) as $rawId) {
        $cleanId = strtoupper(trim($rawId));
        if ($cleanId === '') {
            continue;
        }
        if (!preg_match('/^S[0-9]{9}$/', $cleanId)) {
            fwrite(STDERR, "ERROR: Invalid student number '{$cleanId}' in --group-ids (expected ^S[0-9]{9}$).\n");
            exit(1);
        }
        $groupIds[] = $cleanId;
    }
    $groupIds = array_values(array_unique($groupIds));
}

// Resolve Payment DB PDO (explicit env vars take precedence for Staging/CLI/test runs)
$envHost = trim((string) (getenv('PAYMENT_DB_HOST') ?: ''));
$envDb = trim((string) (getenv('PAYMENT_DB_DATABASE') ?: ''));
$envUser = trim((string) (getenv('PAYMENT_DB_USER') ?: ''));
$envPass = (string) (getenv('PAYMENT_DB_PASS') ?: '');
$envPort = trim((string) (getenv('PAYMENT_DB_PORT') ?: '3306'));

if ($envHost !== '' && $envDb !== '' && $envUser !== '') {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $envHost, $envPort, $envDb),
        $envUser,
        $envPass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} else {
    $dbBootstrap = dirname(__DIR__) . '/modules/payment/database/db_connect.php';
    if (!is_file($dbBootstrap)) {
        fwrite(STDERR, "ERROR: Payment DB environment variables not set and modules/payment/database/db_connect.php not found.\n");
        exit(1);
    }
    require_once $dbBootstrap;
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        fwrite(STDERR, "ERROR: Could not initialize Payment PDO connection.\n");
        exit(1);
    }
}

$pdo->exec("SET time_zone = '+08:00'");
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$appEnv = strtolower(trim((string) (getenv('APP_ENV') ?: '')));

if ($appEnv === 'production' && !preg_match('/(staging|sandbox|test)/i', $dbName)) {
    fwrite(
        STDERR,
        "REFUSED: APP_ENV=production and database '{$dbName}' does not look like a staging/sandbox/test database.\n"
    );
    exit(1);
}

$defaultStudentNumbers = [
    'S269990001',
    'S269990002',
    'S269990003',
    'S269990004',
    'S269990005',
];
$allTargetStudentNumbers = array_values(array_unique(array_merge($defaultStudentNumbers, $groupIds)));

$hasTable = static function (PDO $pdo, string $table): bool {
    $st = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
    $st->execute([$table]);
    return (bool) $st->fetchColumn();
};

$uuidV4 = static function (): string {
    return sprintf(
        '%08x-%04x-4%03x-8%03x-%012x',
        random_int(0, 0xffffffff),
        random_int(0, 0xffff),
        random_int(0, 0xfff),
        random_int(0, 0xfff),
        random_int(0, 0xffffffffffff)
    );
};

/**
 * Deletes mutable synthetic records belonging to target sandbox student numbers.
 * Respects database immutability triggers (`billing_adjustments`, posted ledger rules)
 * by reporting protected posted-ledger rows cleanly rather than disabling triggers.
 *
 * @param list<string> $studentNumbers
 * @return array{removed:int,skipped_immutable:list<string>}
 */
$cleanupSyntheticStudents = static function (PDO $pdo, array $studentNumbers) use ($hasTable): array {
    $removed = 0;
    $skippedImmutable = [];

    foreach ($studentNumbers as $sn) {
        $sStmt = $pdo->prepare('SELECT student_id FROM students WHERE student_number = ? LIMIT 1');
        $sStmt->execute([$sn]);
        $sid = $sStmt->fetchColumn();
        if ($sid === false) {
            continue;
        }
        $studentId = (int) $sid;

        $pdo->beginTransaction();
        try {
            $pCount = (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE student_id = {$studentId}")->fetchColumn();
            if ($pCount > 0) {
                $pdo->rollBack();
                $skippedImmutable[] = $sn;
                continue;
            }

            $bIds = array_map('intval', $pdo->query("SELECT billing_id FROM billing WHERE student_id = {$studentId}")->fetchAll(PDO::FETCH_COLUMN));

            if ($hasTable($pdo, 'one_time_fee_ledger')) {
                $pdo->exec("DELETE FROM one_time_fee_ledger WHERE student_id = {$studentId}");
            }
            if ($hasTable($pdo, 'billing_adjustments')) {
                $pdo->exec("DELETE FROM billing_adjustments WHERE student_id = {$studentId}");
            }
            if ($hasTable($pdo, 'billing_correction_requests')) {
                $pdo->exec("DELETE FROM billing_correction_requests WHERE student_id = {$studentId}");
            }
            if ($bIds !== []) {
                $bIn = implode(',', $bIds);
                if ($hasTable($pdo, 'billing_items')) {
                    $pdo->exec("DELETE FROM billing_items WHERE billing_id IN ({$bIn})");
                }
                $pdo->exec("DELETE FROM billing WHERE billing_id IN ({$bIn})");
            }
            $pdo->exec("DELETE FROM students WHERE student_id = {$studentId}");
            $pdo->commit();
            $removed++;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e->getCode() === '45000') {
                $skippedImmutable[] = $sn;
                continue;
            }
            throw $e;
        }
    }

    return ['removed' => $removed, 'skipped_immutable' => $skippedImmutable];
};

if ($cleanupOnly) {
    $res = $cleanupSyntheticStudents($pdo, $allTargetStudentNumbers);
    echo "CRAD Sandbox Cleanup Complete on '{$dbName}': removed {$res['removed']} mutable synthetic student(s).\n";
    if ($res['skipped_immutable'] !== []) {
        echo "  - Preserved immutable posted-ledger student(s) (protected by DB ledger triggers): "
            . implode(', ', $res['skipped_immutable']) . "\n";
    }
    exit(0);
}

$studentExists = static function (PDO $pdo, string $studentNumber): bool {
    $q = $pdo->prepare('SELECT 1 FROM students WHERE student_number = ? LIMIT 1');
    $q->execute([$studentNumber]);
    return (bool) $q->fetchColumn();
};

$pdo->beginTransaction();
try {
    // Ensure fee categories exist
    $pdo->exec(
        "INSERT IGNORE INTO fee_categories (category_id, category_name, priority_order, status)
         VALUES (1, 'Tuition', 1, 'Active'), (2, 'Non-Academic', 2, 'Active')"
    );

    // Ensure CRAD-RES1, CRAD-RES2, and non-CRAD TUI-SANDBOX fees exist
    $ensureFee = static function (PDO $pdo, int $catId, string $code, string $name, string $desc, string $amount): int {
        $q = $pdo->prepare('SELECT fee_id FROM fees WHERE UPPER(TRIM(COALESCE(fee_code, ""))) = ? LIMIT 1');
        $q->execute([strtoupper($code)]);
        $existing = $q->fetchColumn();
        if ($existing !== false) {
            return (int) $existing;
        }
        $ins = $pdo->prepare(
            "INSERT INTO fees (category_id, fee_code, fee_name, description, default_amount, is_required, status)
             VALUES (?, ?, ?, ?, ?, 1, 'Active')"
        );
        $ins->execute([$catId, $code, $name, $desc, $amount]);
        return (int) $pdo->lastInsertId();
    };

    $tuitionFeeId = $ensureFee($pdo, 1, 'TUI-SANDBOX', 'Sandbox Tuition Fee', 'Non-CRAD Tuition Privacy Probe', '5000.00');
    $res1FeeId = $ensureFee($pdo, 2, 'CRAD-RES1', 'Research 1', 'Research 1 Proposal & Clearance Fee', '1500.00');
    $res2FeeId = $ensureFee($pdo, 2, 'CRAD-RES2', 'Research 2', 'Research 2 Final Defense & Clearance Fee', '2000.00');

    $insStudent = $pdo->prepare(
        "INSERT INTO students (user_id, student_number, full_name, course, year_level, status)
         VALUES (?, ?, ?, 'BSIT', '4', 'Enrolled')"
    );
    $insBilling = $pdo->prepare(
        "INSERT INTO billing (student_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status, created_at)
         VALUES (?, ?, ?, 'Enrollment', ?, '0.00', ?, ?, '2026-08-15 09:00:00')"
    );
    $hasBehaviorCol = (bool) $pdo->query("SHOW COLUMNS FROM billing_items LIKE 'behavior_snapshot'")->fetch(PDO::FETCH_ASSOC);
    $insItemSql = $hasBehaviorCol
        ? "INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status, behavior_snapshot)
           VALUES (?, ?, ?, 'Enrollment Assessment', ?, ?, ?, ?, ?)"
        : "INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
           VALUES (?, ?, ?, 'Enrollment Assessment', ?, ?, ?, ?)";
    $insItemStmt = $pdo->prepare($insItemSql);
    $hasOneTimeLedger = $hasTable($pdo, 'one_time_fee_ledger');
    $insOneTime = $hasOneTimeLedger
        ? $pdo->prepare(
            "INSERT IGNORE INTO one_time_fee_ledger (student_id, fee_id, billing_item_id, entry_type, charge_no, actor_user_id, correlation_id)
             VALUES (?, ?, ?, 'CHARGE', 1, 1, ?)"
        )
        : null;
    $addItem = static function (
        int $billingId,
        int $studentId,
        int $feeId,
        string $feeName,
        string $amount,
        string $behavior = 'Standard'
    ) use ($pdo, $insItemStmt, $hasBehaviorCol, $insOneTime, $uuidV4): int {
        $params = [$billingId, $feeId, $feeName, $amount, '0.00', $amount, 'Unpaid'];
        if ($hasBehaviorCol) {
            $params[] = $behavior;
        }
        $insItemStmt->execute($params);
        $itemId = (int) $pdo->lastInsertId();
        if ($behavior === 'One-Time' && $insOneTime !== null) {
            $insOneTime->execute([$studentId, $feeId, $itemId, $uuidV4()]);
        }
        return $itemId;
    };
    $ledger = new InProcessPaymentLedger($pdo);

    $created = [];
    $skipped = [];

    // Scenario 1: S269990001 — Verified Paid CRAD-RES1 (One-Time, 1500.00, OR-2026-900001) + Unpaid Tuition (5000.00 privacy probe)
    if ($studentExists($pdo, 'S269990001')) {
        $skipped[] = 'S269990001';
    } else {
        $insStudent->execute([999001, 'S269990001', 'CRAD Sandbox Student 1 (Cleared)']);
        $s1Id = (int) $pdo->lastInsertId();
        $insBilling->execute([$s1Id, $academicYear, $semester, '6500.00', '6500.00', 'Unpaid']);
        $b1Id = (int) $pdo->lastInsertId();
        $addItem($b1Id, $s1Id, $tuitionFeeId, 'Sandbox Tuition Fee', '5000.00', 'Standard');
        $b1Res1ItemId = $addItem($b1Id, $s1Id, $res1FeeId, 'Research 1', '1500.00', 'One-Time');
        $ledger->postPayment(new PostPaymentCommand(
            PostPaymentCommand::SOURCE_CASHIER,
            'OR-2026-900001',
            $s1Id,
            $b1Id,
            '1500.00',
            null,
            1,
            AllocationSelection::specificItems([$b1Res1ItemId]),
            new CashierTender('1500.00'),
            'CRAD Sandbox Verified Paid'
        ));
        $created[] = 'S269990001';
    }

    // Scenario 2: S269990002 — Unpaid CRAD-RES1 (One-Time, 1500.00)
    if ($studentExists($pdo, 'S269990002')) {
        $skipped[] = 'S269990002';
    } else {
        $insStudent->execute([999002, 'S269990002', 'CRAD Sandbox Student 2 (Unpaid)']);
        $s2Id = (int) $pdo->lastInsertId();
        $insBilling->execute([$s2Id, $academicYear, $semester, '1500.00', '1500.00', 'Unpaid']);
        $b2Id = (int) $pdo->lastInsertId();
        $addItem($b2Id, $s2Id, $res1FeeId, 'Research 1', '1500.00', 'One-Time');
        $created[] = 'S269990002';
    }

    // Scenario 3: S269990003 — Partial Verified CRAD-RES2 (One-Time, 2000.00 due / 500.00 paid / 1500.00 remaining)
    if ($studentExists($pdo, 'S269990003')) {
        $skipped[] = 'S269990003';
    } else {
        $insStudent->execute([999003, 'S269990003', 'CRAD Sandbox Student 3 (Partial)']);
        $s3Id = (int) $pdo->lastInsertId();
        $insBilling->execute([$s3Id, $academicYear, $semester, '2000.00', '2000.00', 'Unpaid']);
        $b3Id = (int) $pdo->lastInsertId();
        $b3Res2ItemId = $addItem($b3Id, $s3Id, $res2FeeId, 'Research 2', '2000.00', 'One-Time');
        $ledger->postPayment(new PostPaymentCommand(
            PostPaymentCommand::SOURCE_CASHIER,
            'OR-2026-900003',
            $s3Id,
            $b3Id,
            '500.00',
            null,
            1,
            AllocationSelection::specificItems([$b3Res2ItemId]),
            new CashierTender('500.00'),
            'CRAD Sandbox Partial Payment'
        ));
        $created[] = 'S269990003';
    }

    // Scenario 4: S269990004 — Expired & Cancelled Online Attempts on CRAD-RES1 (One-Time)
    if ($studentExists($pdo, 'S269990004')) {
        $skipped[] = 'S269990004';
    } else {
        $insStudent->execute([999004, 'S269990004', 'CRAD Sandbox Student 4 (Expired/Cancelled)']);
        $s4Id = (int) $pdo->lastInsertId();
        $insBilling->execute([$s4Id, $academicYear, $semester, '1500.00', '1500.00', 'Unpaid']);
        $b4Id = (int) $pdo->lastInsertId();
        $b4Res1ItemId = $addItem($b4Id, $s4Id, $res1FeeId, 'Research 1', '1500.00', 'One-Time');
        $expPid = $ledger->createPendingGatewayAttempt(new CreatePendingGatewayAttemptCommand(
            $s4Id,
            $b4Id,
            null,
            'SPECIFIC_ITEM',
            $b4Res1ItemId,
            '1500.00',
            '0.00',
            '1500.00',
            'QRPh',
            'PAY-CRAD-SBX-EXP',
            'test',
            30
        ));
        $ledger->changePendingStatus(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_EXPIRED_BY_ID, $expPid));
        $canPid = $ledger->createPendingGatewayAttempt(new CreatePendingGatewayAttemptCommand(
            $s4Id,
            $b4Id,
            null,
            'SPECIFIC_ITEM',
            $b4Res1ItemId,
            '1500.00',
            '0.00',
            '1500.00',
            'QRPh',
            'PAY-CRAD-SBX-CAN',
            'test',
            30
        ));
        $ledger->changePendingStatus(new PendingStatusChangeCommand(PendingStatusChangeCommand::MARK_CANCELLED, $canPid));
        $created[] = 'S269990004';
    }

    // Scenario 5: S269990005 — OR-03 CREDIT -500.00 Adjustment on CRAD-RES1 (One-Time, 1500.00 -> 1000.00 remaining)
    if ($studentExists($pdo, 'S269990005')) {
        $skipped[] = 'S269990005';
    } else {
        $insStudent->execute([999005, 'S269990005', 'CRAD Sandbox Student 5 (OR-03 Adjusted)']);
        $s5Id = (int) $pdo->lastInsertId();
        $insBilling->execute([$s5Id, $academicYear, $semester, '1500.00', '1500.00', 'Unpaid']);
        $b5Id = (int) $pdo->lastInsertId();
        $b5Res1ItemId = $addItem($b5Id, $s5Id, $res1FeeId, 'Research 1', '1500.00', 'One-Time');

        if ($hasTable($pdo, 'billing_correction_requests') && $hasTable($pdo, 'billing_adjustments')) {
            $reqStmt = $pdo->prepare(
                "INSERT INTO billing_correction_requests
                    (billing_item_id, billing_id, student_id, correction_type, fee_name_snapshot, original_amount, original_paid_amount,
                     original_remaining_amount, original_item_status, requested_amount, requested_delta, reason,
                     before_snapshot, requested_after_snapshot, correlation_id, status,
                     requested_by, requested_by_name, approved_by, approved_by_name, decided_at)
                 VALUES (?, ?, ?, 'AMOUNT_CHANGE', 'Research 1', '1500.00', '0.00', '1500.00', 'Unpaid', '1000.00', '-500.00',
                         'CRAD Sandbox OR-03 credit adjustment scenario', '{}', '{}', ?, 'ApprovedPendingPosting',
                         101, 'Sandbox Officer', 102, 'Sandbox Manager', NOW())"
            );
            $reqStmt->execute([$b5Res1ItemId, $b5Id, $s5Id, $uuidV4()]);
            $reqId = (int) $pdo->lastInsertId();

            $adjRef = 'OR03-CRAD-SBX-005';
            $adjStmt = $pdo->prepare(
                "INSERT INTO billing_adjustments
                    (posting_group_key, correction_request_id, billing_item_id, billing_id, student_id,
                     adjustment_type, amount, business_reference, evidence_reference, reason,
                     requested_by, approved_by, posted_by, correlation_id)
                 VALUES (?, ?, ?, ?, ?, 'CREDIT', '500.00', ?, ?, 'CRAD Sandbox OR-03 credit adjustment scenario',
                         101, 102, 102, ?)"
            );
            $adjStmt->execute([hash('sha256', $adjRef), $reqId, $b5Res1ItemId, $b5Id, $s5Id, $adjRef, $adjRef, $uuidV4()]);
        }
        $created[] = 'S269990005';
    }

    // Optional Step 9 group members supplied via --group-ids=S...
    $groupUserSeq = 999100;
    $seededGroup = [];
    foreach ($groupIds as $gid) {
        if (in_array($gid, $defaultStudentNumbers, true)) {
            continue;
        }
        if ($studentExists($pdo, $gid)) {
            $skipped[] = $gid;
            continue;
        }
        $groupUserSeq++;
        $insStudent->execute([$groupUserSeq, $gid, 'CRAD Step 9 Group Member ' . $gid]);
        $gsId = (int) $pdo->lastInsertId();
        $insBilling->execute([$gsId, $academicYear, $semester, '1500.00', '1500.00', 'Unpaid']);
        $gbId = (int) $pdo->lastInsertId();
        $addItem($gbId, $gsId, $res1FeeId, 'Research 1', '1500.00', 'One-Time');
        $seededGroup[] = $gid;
        $created[] = $gid;
    }

    $pdo->commit();

    echo "CRAD Sandbox Seed Complete on '{$dbName}' ({$academicYear} {$semester}):\n";
    echo "  - Created : " . ($created !== [] ? implode(', ', $created) : 'none (all already present)') . "\n";
    if ($skipped !== []) {
        echo "  - Skipped (already seeded): " . implode(', ', $skipped) . "\n";
    }
    if ($seededGroup !== []) {
        echo "  - Step 9 Group Members Added (Unpaid CRAD-RES1): " . implode(', ', $seededGroup) . "\n";
    }
    exit(0);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "ERROR: Sandbox seed failed: " . $e->getMessage() . "\n");
    exit(1);
}
