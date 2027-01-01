<?php
declare(strict_types=1);

/**
 * Phase 18B (Batch 2) Live MariaDB 11.8.8 Regression Suite:
 * - Batch 1 carry-over: malformed ?as_of= returns 422 AS_OF_DATE_INVALID with Cache-Control: no-store
 * - Production PayMongo Online Checkout API:
 *   - POST /api/v1/me/payments/checkout (QR Ph + wallet/card, exact fees, idempotent replay, 409 PENDING_PAYMENT_EXISTS,
 *     anti-open-redirect allowlist, OR-03 CREDIT/DEBIT validation, 502 provider rollback)
 *   - GET  /api/v1/me/payments/checkout/{ref}/status (live status, MARK_EXPIRED_IF_DUE sweep, 404 anti-IDOR)
 *   - POST /api/v1/me/payments/checkout/{ref}/cancel (MARK_CANCELLED, 409 on Verified, 404 anti-IDOR)
 * - Full Phase 3B Payment Concern API:
 *   - GET  /api/v1/me/payments/concerns (student-scoped list with can_reply, ocr_status, updated_at)
 *   - GET  /api/v1/me/payments/concerns/{id} (detail, latest_officer_request, safe receipt metadata, student-safe timeline, 404 anti-IDOR)
 *   - POST /api/v1/me/payments/concerns (Phase 3B submit + base64 image-only JPEG/PNG/WebP receipt stored in payment_receipt_files, magic-byte & 5MB guards, Manual Scan Only)
 *   - POST /api/v1/me/payments/concerns/{id}/reply (Waiting for Student reply + optional replacement receipt, 409 invalid state, 404 anti-IDOR)
 * - Zero-float & security header static guardrails
 *
 * Runs strictly on disposable MariaDB 11.8.8 database `p18b_student_api_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/gateway/StranglerGatewayRouter.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentConcernWorkflowService.php';
require_once ROOT_PATH . '/modules/payment/includes/ocr/PrivateReceiptStorageService.php';

$pass = 0;
$fail = 0;
function p18bCheck(bool $ok, string $label): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

// ============================================================================
// PART 1: Static Guardrails (Zero-Float + Security Headers)
// ============================================================================
$stripComments = static function (string $source): string {
    $out = '';
    foreach (token_get_all($source) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
};

foreach ([
    'api/v1/controllers/StudentPortalRestController.php',
    'modules/payment/includes/gateway/StranglerGatewayRouter.php',
] as $rel) {
    $code = $stripComments((string) file_get_contents(ROOT_PATH . '/' . $rel));
    p18bCheck(
        !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(|\bround\s*\(|\bnumber_format\s*\(/i', $code),
        "Static Zero-Float: {$rel} has zero (float)/floatval/round/number_format"
    );
}

$routerSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/gateway/StranglerGatewayRouter.php');
p18bCheck(
    str_contains($routerSrc, 'catch (StudentCreditException') && str_contains($routerSrc, "'Cache-Control' => 'no-store'"),
    'Static Router: StranglerGatewayRouter catches StudentCreditException and sets Cache-Control: no-store on errors'
);

$ctrlSrc = (string) file_get_contents(ROOT_PATH . '/api/v1/controllers/StudentPortalRestController.php');
$cancelPos = strpos($ctrlSrc, 'function cancelPaymentIntent');
$cancelBody = $cancelPos !== false ? substr($ctrlSrc, $cancelPos, 1800) : '';
$txPos = strpos($cancelBody, 'beginTransaction()');
$forUpdatePos = strpos($cancelBody, 'FOR UPDATE');
$verPos = strpos($cancelBody, 'PAYMENT_ALREADY_VERIFIED');
p18bCheck(
    $txPos !== false && $forUpdatePos !== false && $verPos !== false && $txPos < $forUpdatePos && $forUpdatePos < $verPos,
    'Static TOCTOU Guard: cancelPaymentIntent() locks payment row with FOR UPDATE inside beginTransaction() before Verified check'
);

// ============================================================================
// PART 2: Live MariaDB 11.8.8 Setup (disposable DB `p18b_student_api_test`)
// ============================================================================
$srv = academicTestServer();
$testDb = 'p18b_student_api_test';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    academicTestPdoOptions()
);
academicTestApplySession($rootPdo);

$importSql = static function (string $dbName, string $sqlPath) use ($srv): void {
    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $cmd = sprintf(
        '"%s" --host=%s --port=%s --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($srv['host']),
        escapeshellarg((string) $srv['port']),
        escapeshellarg($srv['user']),
        $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
        escapeshellarg($dbName),
        $sqlPath
    );
    exec($cmd, $out, $rc);
    if ($rc !== 0) {
        throw new RuntimeException('SQL import failed (' . basename($sqlPath) . '): ' . implode("\n", array_slice($out, 0, 10)));
    }
};

$origPortalUrl = getenv('STUDENT_PORTAL_URL');

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    $rootPdo->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $importSql($testDb, ROOT_PATH . '/modules/payment/database/staging_payment_schema.sql');

    putenv('PAYMENT_DB_HOST=' . $srv['host']);
    putenv('PAYMENT_DB_PORT=' . (string) $srv['port']);
    putenv('PAYMENT_DB_DATABASE=' . $testDb);
    putenv('PAYMENT_DB_USER=' . $srv['user']);
    putenv('PAYMENT_DB_PASS=' . $srv['pass']);
    putenv('PAYMONGO_SK_TEST=sk_test_phase18b_synthetic_00001');
    putenv('PAYMONGO_PK_TEST=pk_test_phase18b_synthetic_00001');
    putenv('STUDENT_PORTAL_URL=https://portal.school.edu.ph');

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $testDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($pdo);

    $idRow = $pdo->query('SELECT DATABASE() AS db, VERSION() AS ver')->fetch(PDO::FETCH_ASSOC);
    echo "Phase 18B MariaDB Regression: db={$idRow['db']} ver={$idRow['ver']}\n";

    // Gateway settings: test mode, all channels enabled, pass_to_student fee policy
    $upsertSetting = $pdo->prepare(
        "INSERT INTO payment_gateway_settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );
    foreach ([
        'gateway_mode' => 'test',
        'test_channel_qrph' => '1',
        'test_channel_gcash' => '1',
        'test_channel_maya' => '1',
        'test_channel_card' => '1',
        'fee_policy' => 'pass_to_student',
    ] as $k => $v) {
        $upsertSetting->execute([$k, $v]);
    }
    $pdo->exec(
        "INSERT INTO fee_policy_config (setting_key, setting_value) VALUES ('fee_policy', 'pass_to_student')
         ON DUPLICATE KEY UPDATE setting_value = 'pass_to_student'"
    );

    // Fee categories & fees
    $pdo->exec("INSERT IGNORE INTO fee_categories (category_id, category_name, priority_order, status) VALUES (1, 'Tuition', 1, 'Active'), (2, 'Miscellaneous', 2, 'Active')");
    $pdo->exec("INSERT INTO fees (category_id, fee_name, default_amount, is_required, status) VALUES (2, 'Laboratory & Misc Fee', 3000.00, 1, 'Active')");
    $miscFeeId = (int) $pdo->lastInsertId();

    // Academic Years + Terms (one per billing to satisfy uq_billing_one_assessment_per_term)
    $pdo->exec("INSERT INTO academic_years (ay_code, start_date, end_date, created_by) VALUES ('2025-2026', '2025-08-01', '2026-05-31', 1)");
    $ayPrevId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, closed_at, closed_by, close_reason, created_by)
                VALUES ({$ayPrevId}, '2nd', '2nd Sem 2025-2026', '2026-01-10', '2026-05-20', 'CLOSED', '2026-01-10 08:00:00', 1, '2026-05-21 17:00:00', 1, 'Term ended', 1)");
    $termClosedId = (int) $pdo->lastInsertId();

    $pdo->exec("INSERT INTO academic_years (ay_code, start_date, end_date, created_by) VALUES ('2026-2027', '2026-08-01', '2027-05-31', 1)");
    $ayId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, created_by)
                VALUES ({$ayId}, '1st', '1st Sem 2026-2027', '2026-08-10', '2026-12-20', 'OPEN', '2026-08-10 08:00:00', 1, 1)");
    $termOpenId = (int) $pdo->lastInsertId();

    // Students A & B
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (982001, '2026-890001', 'Liza Mendoza', 'BSCS', '3', 'Enrolled')");
    $studentAId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (982002, '2026-890002', 'Marco Villanueva', 'BSIT', '2', 'Enrolled')");
    $studentBId = (int) $pdo->lastInsertId();

    // Seed an Available Accounting Officer for Phase 3B auto-assignment
    $pdo->exec(
        "INSERT INTO payment_concern_staff_availability (staff_user_id, staff_name, role_key, availability_status, last_status_change_at)
         VALUES (101, 'Officer Ana', 'accounting_officer', 'Available', NOW())"
    );

    // Helper for OR-03 adjustments
    $postOr03 = static function (
        PDO $pdo,
        int $billingId,
        int $itemId,
        int $studentId,
        string $feeName,
        string $origAmt,
        string $reqAmt,
        string $delta,
        string $type,
        string $absAmt,
        string $refKey
    ): void {
        $corr1 = sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
        $corr2 = sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
        $reqStmt = $pdo->prepare(
            "INSERT INTO billing_correction_requests
                (billing_item_id, billing_id, student_id, correction_type, fee_name_snapshot, original_amount, original_paid_amount,
                 original_remaining_amount, original_item_status, requested_amount, requested_delta, reason,
                 before_snapshot, requested_after_snapshot, correlation_id, status,
                 requested_by, requested_by_name, approved_by, approved_by_name, decided_at)
             VALUES (?, ?, ?, 'AMOUNT_CHANGE', ?, ?, '0.00', ?, 'Unpaid', ?, ?, 'Phase 18B test adjustment',
                     '{}', '{}', ?, 'ApprovedPendingPosting', 101, 'Officer', 102, 'Manager', NOW())"
        );
        $reqStmt->execute([$itemId, $billingId, $studentId, $feeName, $origAmt, $origAmt, $reqAmt, $delta, $corr1]);
        $reqId = (int) $pdo->lastInsertId();

        $adjStmt = $pdo->prepare(
            "INSERT INTO billing_adjustments
                (posting_group_key, correction_request_id, billing_item_id, billing_id, student_id,
                 adjustment_type, amount, business_reference, evidence_reference, reason,
                 requested_by, approved_by, posted_by, correlation_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Phase 18B test adjustment', 101, 102, 102, ?)"
        );
        $adjStmt->execute([hash('sha256', $refKey), $reqId, $itemId, $billingId, $studentId, $type, $absAmt, $refKey, $refKey, $corr2]);
    };

    // Student A Billing 1: ₱3,000.00 unpaid
    $pdo->exec("INSERT INTO billing (student_id, academic_term_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status)
                VALUES ({$studentAId}, {$termOpenId}, '2026-2027', '1st', 'Enrollment', 3000.00, 0.00, 3000.00, 'Unpaid')");
    $billingA1 = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                VALUES ({$billingA1}, {$miscFeeId}, 'Laboratory & Misc Fee', 'Enrollment Assessment', 3000.00, 0.00, 3000.00, 'Unpaid')");
    $itemA1 = (int) $pdo->lastInsertId();

    // Student A Billing 2: Paid ₱2,000.00 (will be reopened by OR-03 DEBIT +₱500.00)
    $pdo->exec("INSERT INTO billing (student_id, academic_term_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status)
                VALUES ({$studentAId}, {$termClosedId}, '2025-2026', '2nd', 'Enrollment', 2000.00, 0.00, 2000.00, 'Unpaid')");
    $billingA2Paid = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                VALUES ({$billingA2Paid}, {$miscFeeId}, 'Laboratory & Misc Fee', 'Enrollment Assessment', 2000.00, 0.00, 2000.00, 'Unpaid')");
    $itemA2Paid = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, payment_channel, reference_number, receipt_number, payment_status, payment_date, verified_at)
                VALUES ({$studentAId}, {$billingA2Paid}, 101, 'Walk-in', 'Walk-in', 2000.00, 'Cash', 'WALKIN-P18B-VER', 'OR-P18B-VER-1', 'Verified', '2026-08-20', '2026-08-20 09:00:00')");
    $verifiedPayId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES ({$verifiedPayId}, {$itemA2Paid}, 2000.00)");
    $pdo->exec("UPDATE billing SET remaining_balance = 0.00, billing_status = 'Paid' WHERE billing_id = {$billingA2Paid}");

    // Stub PayMongo checkout factory (deterministic, zero external network calls)
    $providerShouldFail = false;
    $capturedFactoryCalls = [];
    $stubPayMongoFactory = static function (
        string $channel,
        string $checkoutTotal,
        string $description,
        string $referenceNumber,
        string $successUrl,
        string $cancelUrl,
        int $qrExpirySeconds
    ) use (&$providerShouldFail, &$capturedFactoryCalls, $pdo): array {
        $capturedFactoryCalls[] = [
            'channel' => $channel,
            'checkout_total' => $checkoutTotal,
            'reference_number' => $referenceNumber,
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'qr_expiry_seconds' => $qrExpirySeconds,
            'in_transaction_during_provider_call' => $pdo->inTransaction(),
        ];
        if ($providerShouldFail) {
            throw new PayMongoProviderException('TIMEOUT', 'Simulated PayMongo outage');
        }
        if ($channel === 'qrph') {
            return [
                'payment_intent_id' => 'pi_stub_' . substr(md5($referenceNumber), 0, 12),
                'payment_method_id' => 'pm_stub_' . substr(md5($referenceNumber), 0, 12),
                'qr_image' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
                'checkout_url' => null,
                'checkout_session_id' => null,
            ];
        }
        return [
            'checkout_session_id' => 'cs_stub_' . substr(md5($referenceNumber), 0, 12),
            'payment_intent_id' => 'pi_cs_' . substr(md5($referenceNumber), 0, 12),
            'payment_method_id' => null,
            'qr_image' => null,
            'checkout_url' => 'https://checkout.paymongo.com/cs_stub_' . substr(md5($referenceNumber), 0, 12),
        ];
    };

    // Build StranglerGatewayRouter with HMAC verifier & injected PayMongo factory
    $keysJson = json_encode([
        'keys' => [
            ['key_id' => 'portal-2026b', 'client' => 'student-portal', 'secret' => str_repeat('Q', 40), 'scopes' => ['student:self'], 'status' => 'active'],
        ],
    ], JSON_THROW_ON_ERROR);
    $fixedNow = 1797761000;
    $store = new EnvServiceKeyStore($keysJson);
    $verifier = new ServiceRequestVerifier($store, 300, static fn(): int => $fixedNow);
    $middleware = new ServiceGatewayMiddleware($verifier, 300, 200, static fn(): int => $fixedNow);
    $router = new StranglerGatewayRouter($pdo, $middleware, $stubPayMongoFactory);
    $portalKey = $store->findKey('portal-2026b');

    $dispatch = static function (
        string $method,
        string $pathWithQuery,
        string $studentRef,
        ?array $body = null,
        string $idemKey = ''
    ) use ($router, $portalKey, $fixedNow): GatewayHttpResponse {
        $cid = '22222222-3333-4444-8555-666666666666';
        $rawBody = $body !== null ? json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : '';
        $headers = ServiceRequestSigner::headers($portalKey, $method, $pathWithQuery, $rawBody, $cid, $idemKey, $studentRef, $fixedNow);
        $q = [];
        $qPos = strpos($pathWithQuery, '?');
        if ($qPos !== false) {
            parse_str(substr($pathWithQuery, $qPos + 1), $q);
        }
        return $router->handle(new GatewayHttpRequest($method, $pathWithQuery, $headers, $rawBody, $q));
    };

    // ========================================================================
    // CHECK 1: Batch 1 Carry-Over — Malformed ?as_of= -> 422 AS_OF_DATE_INVALID + Cache-Control: no-store
    // ========================================================================
    $badAsOfSum = $dispatch('GET', '/api/v1/me/payments/summary?as_of=not-a-date', '2026-890001');
    p18bCheck(
        $badAsOfSum->status === 422
            && ($badAsOfSum->body['error'] ?? '') === 'AS_OF_DATE_INVALID'
            && ($badAsOfSum->headers['Cache-Control'] ?? '') === 'no-store',
        'Carry-Over: GET /summary?as_of=not-a-date returns 422 AS_OF_DATE_INVALID (not 500) with Cache-Control: no-store'
    );

    $badAsOfSoa = $dispatch('GET', "/api/v1/me/payments/soa/{$billingA1}?as_of=2026-99-99", '2026-890001');
    p18bCheck(
        $badAsOfSoa->status === 422
            && ($badAsOfSoa->body['error'] ?? '') === 'AS_OF_DATE_INVALID'
            && ($badAsOfSoa->headers['Cache-Control'] ?? '') === 'no-store',
        'Carry-Over: GET /soa/{id}?as_of=2026-99-99 returns 422 AS_OF_DATE_INVALID with Cache-Control: no-store'
    );

    // ========================================================================
    // CHECK 2: Production Checkout Lifecycle (/checkout, /status, /cancel)
    // ========================================================================
    // 2a. Valid QR Ph checkout (case-insensitive channel 'QRPh')
    $chk1 = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890001', [
        'billing_id' => $billingA1,
        'amount' => '1500.00',
        'channel' => 'QRPh',
        'allocation_context' => 'ENROLLMENT_PRIORITY',
    ], 'p18b-chk-001');
    $chk1Data = $chk1->body['data'] ?? [];
    $chk1Obj = $chk1Data['checkout'] ?? [];
    $qrRef = (string) ($chk1Obj['reference_number'] ?? '');
    $qrPayId = (int) ($chk1Obj['payment_id'] ?? 0);
    p18bCheck(
        $chk1->status === 201
            && ($chk1->headers['Cache-Control'] ?? '') === 'no-store'
            && ($chk1Data['idempotent_replay'] ?? null) === false
            && str_starts_with($qrRef, 'PAY-')
            && ($chk1Obj['amount'] ?? '') === '1500.00'
            && ($chk1Obj['processing_fee'] ?? '') === '20.37'
            && ($chk1Obj['checkout_total'] ?? '') === '1520.37'
            && ($chk1Obj['payment_channel'] ?? '') === 'QRPh'
            && ($chk1Obj['gateway_environment'] ?? '') === 'test'
            && ($chk1Obj['payment_status'] ?? '') === 'Pending'
            && str_starts_with((string) ($chk1Obj['qr_image'] ?? ''), 'data:image/png;base64,')
            && str_starts_with((string) ($chk1Obj['payment_intent_id'] ?? ''), 'pi_stub_'),
        'Checkout QRPh: POST /checkout returns 201 with exact fee (1500.00 + 20.37 = 1520.37), qr_image & payment_intent_id'
    );

    // Verify DB persistence of payment_intent_id & payment_method_id, AND zero open DB tx during PayMongo call!
    $firstCall = $capturedFactoryCalls[0] ?? [];
    p18bCheck(
        ($firstCall['in_transaction_during_provider_call'] ?? true) === false,
        'Two-Phase Checkout: DB transaction (students FOR UPDATE) is NOT held during external PayMongo call'
    );

    // Cross-student billing_id on POST /checkout -> 404 BILLING_NOT_FOUND (no 422 existence oracle)
    $idorCheckout = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890002', [
        'billing_id' => $billingA1,
        'amount' => '1500.00',
        'channel' => 'qrph',
        'allocation_context' => 'ENROLLMENT_PRIORITY',
    ], 'p18b-idor-chk-1');
    p18bCheck(
        $idorCheckout->status === 404 && ($idorCheckout->body['error'] ?? '') === 'BILLING_NOT_FOUND',
        'Anti-IDOR Checkout: Student B requesting checkout on Student A billing_id receives 404 BILLING_NOT_FOUND'
    );

    $dbPayStmt = $pdo->prepare('SELECT payment_status, payment_intent_id, payment_method_id, expires_at FROM payments WHERE payment_id = ?');
    $dbPayStmt->execute([$qrPayId]);
    $dbPayRow = $dbPayStmt->fetch(PDO::FETCH_ASSOC);
    p18bCheck(
        is_array($dbPayRow)
            && ($dbPayRow['payment_status'] ?? '') === 'Pending'
            && str_starts_with((string) ($dbPayRow['payment_intent_id'] ?? ''), 'pi_stub_')
            && str_starts_with((string) ($dbPayRow['payment_method_id'] ?? ''), 'pm_stub_')
            && !empty($dbPayRow['expires_at']),
        'Checkout QRPh: DB row persists Pending status, payment_intent_id, payment_method_id & expires_at'
    );

    // 2b. Idempotent replay with SAME Idempotency-Key -> 200 idempotent_replay=true & ZERO duplicate rows
    $countBeforeReplay = (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE reference_number = " . $pdo->quote($qrRef))->fetchColumn();
    $chkReplay = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890001', [
        'billing_id' => $billingA1,
        'amount' => '1500.00',
        'channel' => 'QRPh',
        'allocation_context' => 'ENROLLMENT_PRIORITY',
    ], 'p18b-chk-001');
    $countAfterReplay = (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE reference_number = " . $pdo->quote($qrRef))->fetchColumn();
    p18bCheck(
        $chkReplay->status === 200
            && ($chkReplay->body['data']['idempotent_replay'] ?? null) === true
            && ($chkReplay->body['data']['checkout']['reference_number'] ?? '') === $qrRef
            && $countBeforeReplay === 1
            && $countAfterReplay === 1,
        'Checkout Idempotency: replay with same Idempotency-Key returns 200 idempotent_replay=true with ZERO duplicate rows'
    );

    // 2b-conflict. Reusing same Idempotency-Key with mismatched amount/channel/billing_id/allocation_context -> 409 IDEMPOTENCY_CONFLICT
    $chkConflictAmt = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890001', [
        'billing_id' => $billingA1,
        'amount' => '1400.00',
        'channel' => 'QRPh',
        'allocation_context' => 'ENROLLMENT_PRIORITY',
    ], 'p18b-chk-001');
    $chkConflictChan = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890001', [
        'billing_id' => $billingA1,
        'amount' => '1500.00',
        'channel' => 'gcash',
        'allocation_context' => 'ENROLLMENT_PRIORITY',
    ], 'p18b-chk-001');
    $chkConflictCtx = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890001', [
        'billing_id' => $billingA1,
        'amount' => '1500.00',
        'channel' => 'QRPh',
        'allocation_context' => 'SPECIFIC_ITEM',
        'billing_item_id' => $itemA1,
    ], 'p18b-chk-001');
    $chkConflictBilling = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890001', [
        'billing_id' => $billingA2Paid,
        'amount' => '1500.00',
        'channel' => 'QRPh',
        'allocation_context' => 'ENROLLMENT_PRIORITY',
    ], 'p18b-chk-001');
    p18bCheck(
        $chkConflictAmt->status === 409 && ($chkConflictAmt->body['error'] ?? '') === 'IDEMPOTENCY_CONFLICT'
            && $chkConflictChan->status === 409 && ($chkConflictChan->body['error'] ?? '') === 'IDEMPOTENCY_CONFLICT'
            && $chkConflictCtx->status === 409 && ($chkConflictCtx->body['error'] ?? '') === 'IDEMPOTENCY_CONFLICT'
            && $chkConflictBilling->status === 409 && ($chkConflictBilling->body['error'] ?? '') === 'IDEMPOTENCY_CONFLICT',
        'Checkout Idempotency Conflict: reusing Idempotency-Key with different amount, channel, allocation_context, or billing_id returns 409 IDEMPOTENCY_CONFLICT'
    );

    // 2b-scalar. Non-scalar array inputs on POST /checkout return 422 cleanly without PHP warnings
    $chkArrayInput = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890001', [
        'billing_id' => [$billingA1],
        'amount' => ['1500.00'],
        'channel' => ['qrph'],
        'allocation_context' => ['ENROLLMENT_PRIORITY'],
    ], 'p18b-chk-array-guard');
    p18bCheck(
        $chkArrayInput->status === 422 && ($chkArrayInput->body['error'] ?? '') === 'PAYMENT_VALIDATION_FAILED',
        'Checkout Scalar Guard: non-scalar array fields return 422 PAYMENT_VALIDATION_FAILED cleanly'
    );

    // 2c. Second checkout with NEW Idempotency-Key on same billing target -> 409 PENDING_PAYMENT_EXISTS + existing_reference
    $chkDup = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890001', [
        'billing_id' => $billingA1,
        'amount' => '1500.00',
        'channel' => 'qrph',
        'allocation_context' => 'ENROLLMENT_PRIORITY',
    ], 'p18b-chk-002');
    p18bCheck(
        $chkDup->status === 409
            && ($chkDup->body['error'] ?? '') === 'PENDING_PAYMENT_EXISTS'
            && ($chkDup->body['existing_reference'] ?? '') === $qrRef
            && ($chkDup->headers['Cache-Control'] ?? '') === 'no-store',
        'Checkout Duplicate Guard: new Idempotency-Key on active target returns 409 PENDING_PAYMENT_EXISTS with existing_reference'
    );

    // 2d. GET /checkout/{ref}/status -> Pending
    $stPending = $dispatch('GET', "/api/v1/me/payments/checkout/{$qrRef}/status", '2026-890001');
    p18bCheck(
        $stPending->status === 200
            && ($stPending->headers['Cache-Control'] ?? '') === 'no-store'
            && ($stPending->body['data']['payment_status'] ?? '') === 'Pending'
            && ($stPending->body['data']['is_official_verified'] ?? null) === false,
        'Checkout Status: GET /checkout/{ref}/status returns 200 Pending and is_official_verified=false'
    );

    // 2e. Anti-IDOR: Student B calling /status or /cancel on Student A's ref -> 404
    $idorSt = $dispatch('GET', "/api/v1/me/payments/checkout/{$qrRef}/status", '2026-890002');
    $idorCancel = $dispatch('POST', "/api/v1/me/payments/checkout/{$qrRef}/cancel", '2026-890002', [], 'p18b-idor-cancel-1');
    p18bCheck(
        $idorSt->status === 404 && ($idorSt->body['error'] ?? '') === 'PAYMENT_INTENT_NOT_FOUND'
            && $idorCancel->status === 404 && ($idorCancel->body['error'] ?? '') === 'PAYMENT_INTENT_NOT_FOUND',
        'Anti-IDOR: Student B attempting /checkout/{ref}/status or /cancel on Student A ref receives 404'
    );

    // 2f. Backdate expires_at to past -> GET /status sweeps to Expired!
    $pdo->prepare('UPDATE payments SET expires_at = DATE_SUB(NOW(), INTERVAL 5 MINUTE) WHERE payment_id = ?')->execute([$qrPayId]);
    $stExpired = $dispatch('GET', "/api/v1/me/payments/checkout/{$qrRef}/status", '2026-890001');
    $dbStatusAfterSweep = (string) $pdo->query("SELECT payment_status FROM payments WHERE payment_id = {$qrPayId}")->fetchColumn();
    p18bCheck(
        $stExpired->status === 200
            && ($stExpired->body['data']['payment_status'] ?? '') === 'Expired'
            && $dbStatusAfterSweep === 'Expired',
        'Checkout Expiry Sweep: backdated Pending payment transitions to Expired via MARK_EXPIRED_IF_DUE on /status'
    );

    // 2g. Open-redirect protection (incl. ASCII control char injection) + Wallet (gcash) checkout
    $capturedFactoryCalls = [];
    $chkGcash = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890001', [
        'billing_id' => $billingA1,
        'amount' => '1200.00',
        'channel' => 'gcash',
        'allocation_context' => 'ENROLLMENT_PRIORITY',
        'success_url' => 'https://evil.example/phish',
        'cancel_url' => "https://portal.school.edu.ph/ok\r\nX-Injected: 1",
    ], 'p18b-chk-gcash-001');
    $gcashRef = (string) ($chkGcash->body['data']['checkout']['reference_number'] ?? '');
    $lastCall = $capturedFactoryCalls[count($capturedFactoryCalls) - 1] ?? [];
    p18bCheck(
        $chkGcash->status === 201
            && str_starts_with((string) ($chkGcash->body['data']['checkout']['checkout_url'] ?? ''), 'https://checkout.paymongo.com/cs_stub_')
            && str_starts_with((string) ($lastCall['success_url'] ?? ''), 'https://portal.school.edu.ph/payment/return.php?ref=')
            && !str_contains((string) ($lastCall['success_url'] ?? ''), 'evil.example')
            && str_starts_with((string) ($lastCall['cancel_url'] ?? ''), 'https://portal.school.edu.ph/payment/return.php?ref=')
            && !str_contains((string) ($lastCall['cancel_url'] ?? ''), "\r"),
        'Anti-Open-Redirect: malicious & CRLF-injected redirect URLs stripped and replaced with safe STUDENT_PORTAL_URL default'
    );

    // 2h. Cancel Pending GCash checkout via POST /checkout/{ref}/cancel
    $cancelGcash = $dispatch('POST', "/api/v1/me/payments/checkout/{$gcashRef}/cancel", '2026-890001', [], 'p18b-cancel-gcash-1');
    $dbGcashStatus = (string) $pdo->query('SELECT payment_status FROM payments WHERE reference_number = ' . $pdo->quote($gcashRef))->fetchColumn();
    p18bCheck(
        $cancelGcash->status === 200
            && ($cancelGcash->body['data']['payment_status'] ?? '') === 'Cancelled'
            && $dbGcashStatus === 'Cancelled',
        'Checkout Cancel: POST /checkout/{ref}/cancel transitions Pending payment to Cancelled'
    );

    // 2i. Cancel on already-Verified payment -> 409
    $cancelVerified = $dispatch('POST', '/api/v1/me/payments/checkout/WALKIN-P18B-VER/cancel', '2026-890001', [], 'p18b-cancel-ver-1');
    p18bCheck(
        $cancelVerified->status === 409,
        'Checkout Cancel Guard: cancelling an already-Verified payment returns 409'
    );

    // 2j. Allowed portal redirect URL is preserved when host+scheme matches STUDENT_PORTAL_URL
    $capturedFactoryCalls = [];
    $chkAllowedUrl = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890001', [
        'billing_id' => $billingA1,
        'amount' => '1000.00',
        'channel' => 'maya',
        'allocation_context' => 'ENROLLMENT_PRIORITY',
        'success_url' => 'https://portal.school.edu.ph/payments/complete',
        'cancel_url' => 'https://portal.school.edu.ph/payments/cancelled',
    ], 'p18b-chk-maya-001');
    $mayaRef = (string) ($chkAllowedUrl->body['data']['checkout']['reference_number'] ?? '');
    $lastCallMaya = $capturedFactoryCalls[count($capturedFactoryCalls) - 1] ?? [];
    p18bCheck(
        $chkAllowedUrl->status === 201
            && ($lastCallMaya['success_url'] ?? '') === 'https://portal.school.edu.ph/payments/complete'
            && ($lastCallMaya['cancel_url'] ?? '') === 'https://portal.school.edu.ph/payments/cancelled',
        'Redirect Allowlist: valid STUDENT_PORTAL_URL redirect URLs are preserved'
    );
    // Cancel maya checkout so billingA1 has no active pending attempt for OR-03 check
    $dispatch('POST', "/api/v1/me/payments/checkout/{$mayaRef}/cancel", '2026-890001', [], 'p18b-cancel-maya-1');

    // 2k. Provider outage -> 502 PAYMENT_PROVIDER_UNAVAILABLE, marks Pending->Failed via MARK_INIT_FAILED (zero active Pending), allowing immediate retry!
    $providerShouldFail = true;
    $chkOutage = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890001', [
        'billing_id' => $billingA1,
        'amount' => '1000.00',
        'channel' => 'qrph',
        'allocation_context' => 'ENROLLMENT_PRIORITY',
    ], 'p18b-chk-outage-001');
    $providerShouldFail = false;
    $activePendingAfterOutage = (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE student_id = {$studentAId} AND billing_id = {$billingA1} AND payment_status = 'Pending'")->fetchColumn();
    $failedAfterOutage = (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE student_id = {$studentAId} AND billing_id = {$billingA1} AND payment_status = 'Failed'")->fetchColumn();
    $chkRetryAfterOutage = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890001', [
        'billing_id' => $billingA1,
        'amount' => '1000.00',
        'channel' => 'qrph',
        'allocation_context' => 'ENROLLMENT_PRIORITY',
    ], 'p18b-chk-outage-retry-002');
    $retryRef = (string) ($chkRetryAfterOutage->body['data']['checkout']['reference_number'] ?? '');
    if ($retryRef !== '') {
        $dispatch('POST', "/api/v1/me/payments/checkout/{$retryRef}/cancel", '2026-890001', [], 'p18b-cancel-retry-002');
    }
    p18bCheck(
        $chkOutage->status === 502
            && ($chkOutage->body['error'] ?? '') === 'PAYMENT_PROVIDER_UNAVAILABLE'
            && $activePendingAfterOutage === 0
            && $failedAfterOutage >= 1
            && $chkRetryAfterOutage->status === 201,
        'Checkout Provider Failure: returns 502, transitions Pending->Failed (zero active Pending), and allows immediate retry'
    );

    // 2l. OR-03 CREDIT reduces balance -> checkout for old higher amount returns 422; OR-03 DEBIT reopens Paid billing -> 201!
    $postOr03($pdo, $billingA1, $itemA1, $studentAId, 'Laboratory & Misc Fee', '3000.00', '2000.00', '-1000.00', 'CREDIT', '1000.00', 'OR03-P18B-CR-1');
    $chkOverCredit = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890001', [
        'billing_id' => $billingA1,
        'amount' => '2500.00',
        'channel' => 'qrph',
        'allocation_context' => 'ENROLLMENT_PRIORITY',
    ], 'p18b-chk-or03-over');
    p18bCheck(
        $chkOverCredit->status === 422 && ($chkOverCredit->body['error'] ?? '') === 'PAYMENT_VALIDATION_FAILED',
        'OR-03 CREDIT + Checkout: requesting ₱2,500.00 after -₱1,000.00 CREDIT reduces balance to ₱2,000.00 returns 422'
    );

    $postOr03($pdo, $billingA2Paid, $itemA2Paid, $studentAId, 'Laboratory & Misc Fee', '2000.00', '2500.00', '500.00', 'DEBIT', '500.00', 'OR03-P18B-DR-1');
    $chkReopened = $dispatch('POST', '/api/v1/me/payments/checkout', '2026-890001', [
        'billing_id' => $billingA2Paid,
        'amount' => '500.00',
        'channel' => 'qrph',
        'allocation_context' => 'ENROLLMENT_PRIORITY',
    ], 'p18b-chk-or03-reopen');
    p18bCheck(
        $chkReopened->status === 201 && ($chkReopened->body['data']['checkout']['amount'] ?? '') === '500.00',
        'OR-03 DEBIT + Checkout: Paid billing reopened by +₱500.00 DEBIT succeeds with 201 checkout for ₱500.00'
    );

    // ========================================================================
    // CHECK 3: Full Phase 3B Concern E2E Lifecycle (/concerns, /{id}, /{id}/reply)
    // ========================================================================
    $validPngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
    $validPngBytes = base64_decode($validPngBase64, true);

    // 3a. Submit concern with valid PNG base64 receipt_attachment AND attempted mass-assignment of internal flags
    $subConcern = $dispatch('POST', '/api/v1/me/payments/concerns', '2026-890001', [
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-P18B-001',
        'aub_reference' => 'AUB-P18B-001',
        'claimed_payment_date' => '2026-12-20',
        'claimed_amount' => '1500.00',
        'student_remarks' => 'Paid via HelloMoney transfer but balance not yet updated.',
        'requires_bank_verification' => false,
        'requires_financial_action' => true,
        'receipt_attachment' => [
            'filename' => 'hellomoney-receipt.png',
            'content_base64' => $validPngBase64,
        ],
    ], 'p18b-concern-sub-1');
    $concernData = $subConcern->body['data'] ?? [];
    $concernId = (int) ($concernData['concern_id'] ?? 0);

    $receiptPathRow = $pdo->prepare('SELECT receipt_path, ocr_status FROM payment_concerns WHERE concern_id = ?');
    $receiptPathRow->execute([$concernId]);
    $pcRow = $receiptPathRow->fetch(PDO::FETCH_ASSOC);
    $wfFlagsStmt = $pdo->prepare('SELECT requires_bank_verification, requires_financial_action FROM payment_concern_workflows WHERE concern_id = ?');
    $wfFlagsStmt->execute([$concernId]);
    $wfFlagsRow = $wfFlagsStmt->fetch(PDO::FETCH_ASSOC);
    $storedReceiptRef = (string) ($pcRow['receipt_path'] ?? '');
    $storage = new PrivateReceiptStorageService(null, $pdo);
    $readBackBytes = null;
    if (str_starts_with($storedReceiptRef, PrivateReceiptStorageService::DB_PREFIX)) {
        $readBack = $storage->read($storedReceiptRef);
        $readBackBytes = $readBack['bytes'];
    }
    p18bCheck(
        $subConcern->status === 201
            && ($subConcern->headers['Cache-Control'] ?? '') === 'no-store'
            && $concernId > 0
            && ($concernData['ocr_status'] ?? '') === 'Not Scanned'
            && ($pcRow['ocr_status'] ?? '') === 'Not Scanned'
            && ($concernData['workflow_status'] ?? '') === 'Under Review'
            && str_starts_with($storedReceiptRef, PrivateReceiptStorageService::DB_PREFIX)
            && $readBackBytes === $validPngBytes,
        'Concern Submit: POST /concerns returns 201, ocr_status=Not Scanned, auto-assigned Under Review, PNG persisted via PrivateReceiptStorageService'
    );
    p18bCheck(
        is_array($wfFlagsRow)
            && (int) ($wfFlagsRow['requires_bank_verification'] ?? 0) === 1
            && (int) ($wfFlagsRow['requires_financial_action'] ?? 1) === 0,
        'Mass-Assignment Guard: client-injected requires_bank_verification=false / requires_financial_action=true are ignored'
    );
    p18bCheck(
        !array_key_exists('assigned_staff_id', $concernData)
            && !array_key_exists('assignment_type', $concernData)
            && !array_key_exists('related_duplicate_concern_ids', $concernData),
        'Concern Projection: POST /concerns response omits assigned_staff_id, assignment_type & related_duplicate_concern_ids'
    );

    // 3a-idem. Replaying POST /concerns with identical Idempotency-Key & payload returns 200 idempotent_replay=true with ZERO duplicate concerns or receipt blobs!
    $concernsBeforeSubReplay = (int) $pdo->query('SELECT COUNT(*) FROM payment_concerns')->fetchColumn();
    $receiptsBeforeSubReplay = (int) $pdo->query('SELECT COUNT(*) FROM payment_receipt_files')->fetchColumn();
    $subConcernReplay = $dispatch('POST', '/api/v1/me/payments/concerns', '2026-890001', [
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-P18B-001',
        'aub_reference' => 'AUB-P18B-001',
        'claimed_payment_date' => '2026-12-20',
        'claimed_amount' => '1500.00',
        'student_remarks' => 'Paid via HelloMoney transfer but balance not yet updated.',
        'receipt_attachment' => [
            'filename' => 'hellomoney-receipt.png',
            'content_base64' => $validPngBase64,
        ],
    ], 'p18b-concern-sub-1');
    $concernsAfterSubReplay = (int) $pdo->query('SELECT COUNT(*) FROM payment_concerns')->fetchColumn();
    $receiptsAfterSubReplay = (int) $pdo->query('SELECT COUNT(*) FROM payment_receipt_files')->fetchColumn();
    p18bCheck(
        $subConcernReplay->status === 200
            && ($subConcernReplay->body['data']['idempotent_replay'] ?? null) === true
            && (int) ($subConcernReplay->body['data']['concern_id'] ?? 0) === $concernId
            && $concernsAfterSubReplay === $concernsBeforeSubReplay
            && $receiptsAfterSubReplay === $receiptsBeforeSubReplay,
        'Concern Submit Idempotency: identical replay returns 200 idempotent_replay=true with same concern_id & ZERO duplicate concerns or receipt blobs'
    );

    // 3a-conflict. Replaying POST /concerns with SAME Idempotency-Key & DIFFERENT payload returns 409 IDEMPOTENCY_CONFLICT
    $subConcernConflict = $dispatch('POST', '/api/v1/me/payments/concerns', '2026-890001', [
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-P18B-001',
        'aub_reference' => 'AUB-P18B-001',
        'claimed_payment_date' => '2026-12-20',
        'claimed_amount' => '1800.00',
        'student_remarks' => 'Different amount with same Idempotency-Key.',
    ], 'p18b-concern-sub-1');
    p18bCheck(
        $subConcernConflict->status === 409 && ($subConcernConflict->body['error'] ?? '') === 'IDEMPOTENCY_CONFLICT',
        'Concern Submit Idempotency Conflict: reusing Idempotency-Key with different payload returns 409 IDEMPOTENCY_CONFLICT'
    );

    // 3a-scalar. Non-scalar array fields on POST /concerns return 422 cleanly
    $subConcernArray = $dispatch('POST', '/api/v1/me/payments/concerns', '2026-890001', [
        'concern_category' => ['Payment Not Reflected'],
        'hellomoney_reference' => ['HM-ARRAY'],
        'claimed_payment_date' => '2026-12-20',
        'claimed_amount' => '1500.00',
        'student_remarks' => ['Array remarks'],
    ], 'p18b-concern-array-guard');
    p18bCheck(
        $subConcernArray->status === 422,
        'Concern Submit Scalar Guard: non-scalar array fields return 422 cleanly'
    );

    // 3b. Reject disguised HTML file as .png -> 422 UNSUPPORTED_RECEIPT_TYPE (and no orphan concern row)
    $concernsBeforeBad = (int) $pdo->query('SELECT COUNT(*) FROM payment_concerns')->fetchColumn();
    $badMime = $dispatch('POST', '/api/v1/me/payments/concerns', '2026-890001', [
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-P18B-BADMIME',
        'claimed_payment_date' => '2026-12-20',
        'claimed_amount' => '1500.00',
        'student_remarks' => 'Disguised HTML upload attempt.',
        'receipt_attachment' => [
            'filename' => 'fake.png',
            'content_base64' => base64_encode('<!DOCTYPE html><html><body><script>alert(1)</script></body></html>'),
        ],
    ], 'p18b-concern-badmime');
    $concernsAfterBad = (int) $pdo->query('SELECT COUNT(*) FROM payment_concerns')->fetchColumn();
    p18bCheck(
        $badMime->status === 422
            && ($badMime->body['error'] ?? '') === 'UNSUPPORTED_RECEIPT_TYPE'
            && $concernsBeforeBad === $concernsAfterBad,
        'Receipt Guard: text/html disguised as .png rejected with 422 UNSUPPORTED_RECEIPT_TYPE and zero DB writes'
    );

    // 3c. Reject invalid base64 -> 422 INVALID_RECEIPT_ATTACHMENT
    $badB64 = $dispatch('POST', '/api/v1/me/payments/concerns', '2026-890001', [
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-P18B-BADB64',
        'claimed_payment_date' => '2026-12-20',
        'claimed_amount' => '1500.00',
        'student_remarks' => 'Bad base64 string.',
        'receipt_attachment' => [
            'filename' => 'bad.png',
            'content_base64' => '%%%NOT_VALID_BASE64%%%',
        ],
    ], 'p18b-concern-badb64');
    p18bCheck(
        $badB64->status === 422 && ($badB64->body['error'] ?? '') === 'INVALID_RECEIPT_ATTACHMENT',
        'Receipt Guard: malformed base64 rejected with 422 INVALID_RECEIPT_ATTACHMENT'
    );

    // 3d. Reject oversized attachment (> 5 MB canonical PrivateReceiptStorageService limit) -> 422 RECEIPT_TOO_LARGE
    $oversizedRaw = str_repeat('A', (5 * 1024 * 1024) + 16);
    $tooLarge = $dispatch('POST', '/api/v1/me/payments/concerns', '2026-890001', [
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-P18B-LARGE',
        'claimed_payment_date' => '2026-12-20',
        'claimed_amount' => '1500.00',
        'student_remarks' => 'Oversized upload.',
        'receipt_attachment' => [
            'filename' => 'huge.png',
            'content_base64' => base64_encode($oversizedRaw),
        ],
    ], 'p18b-concern-large');
    unset($oversizedRaw);
    p18bCheck(
        $tooLarge->status === 422 && ($tooLarge->body['error'] ?? '') === 'RECEIPT_TOO_LARGE',
        'Receipt Guard: attachment exceeding 5 MB canonical limit rejected with 422 RECEIPT_TOO_LARGE'
    );

    // 3e. GET /api/v1/me/payments/concerns lists Student A's concerns with can_reply=false
    $listResp = $dispatch('GET', '/api/v1/me/payments/concerns', '2026-890001');
    $listItems = $listResp->body['data']['concerns'] ?? [];
    p18bCheck(
        $listResp->status === 200
            && ($listResp->headers['Cache-Control'] ?? '') === 'no-store'
            && count($listItems) === 1
            && (int) ($listItems[0]['concern_id'] ?? 0) === $concernId
            && ($listItems[0]['workflow_status'] ?? '') === 'Under Review'
            && ($listItems[0]['can_reply'] ?? null) === false
            && ($listItems[0]['aub_reference'] ?? '') === 'AUB-P18B-001'
            && ($listItems[0]['ocr_status'] ?? '') === 'Not Scanned',
        'Concern List: GET /api/v1/me/payments/concerns returns student concern with can_reply=false & ocr_status=Not Scanned'
    );

    // 3f. Reply while NOT in Waiting for Student -> 409
    $earlyReply = $dispatch('POST', "/api/v1/me/payments/concerns/{$concernId}/reply", '2026-890001', [
        'message' => 'Trying to reply before officer requested info.',
    ], 'p18b-reply-early');
    p18bCheck(
        $earlyReply->status === 409,
        'Concern Reply Guard: replying while Under Review (not Waiting for Student) returns 409'
    );

    // 3g. Accounting Officer calls requestInformation() -> Waiting for Student
    $officerPrompt = 'Please upload a clearer screenshot showing the full HelloMoney reference and timestamp.';
    $reqInfoRes = (new PaymentConcernWorkflowService($pdo))->requestInformation(
        $concernId,
        101,
        'accounting_officer',
        $officerPrompt
    );
    p18bCheck(
        ($reqInfoRes['workflow_status'] ?? '') === 'Waiting for Student',
        'Phase 3B Officer Action: requestInformation() transitions concern to Waiting for Student'
    );

    // 3h. Student A calls GET /api/v1/me/payments/concerns/{id} -> sees can_reply=true, officer request, safe receipt metadata & timeline
    $detailResp = $dispatch('GET', "/api/v1/me/payments/concerns/{$concernId}", '2026-890001');
    $detailData = $detailResp->body['data'] ?? [];
    $detailJson = json_encode($detailData, JSON_UNESCAPED_SLASHES);
    $timelineTypes = array_map(static fn(array $e): string => (string) ($e['event_type'] ?? ''), $detailData['timeline'] ?? []);
    p18bCheck(
        $detailResp->status === 200
            && ($detailResp->headers['Cache-Control'] ?? '') === 'no-store'
            && ($detailData['workflow_status'] ?? '') === 'Waiting for Student'
            && ($detailData['can_reply'] ?? null) === true
            && ($detailData['latest_officer_request']['message'] ?? '') === $officerPrompt
            && ($detailData['receipt']['has_receipt'] ?? null) === true
            && ($detailData['receipt']['mime_type'] ?? '') === 'image/png'
            && (int) ($detailData['receipt']['file_size'] ?? 0) === strlen($validPngBytes)
            && !str_contains((string) $detailJson, 'db-receipt:')
            && in_array('INFORMATION_REQUESTED', $timelineTypes, true),
        'Concern Detail: GET /concerns/{id} returns can_reply=true, officer prompt, safe receipt metadata (zero raw path leak), and timeline'
    );

    // 3i. Anti-IDOR: Student B calling GET /concerns/{id} or POST /concerns/{id}/reply -> 404 CONCERN_NOT_FOUND
    $idorDetail = $dispatch('GET', "/api/v1/me/payments/concerns/{$concernId}", '2026-890002');
    $idorReply = $dispatch('POST', "/api/v1/me/payments/concerns/{$concernId}/reply", '2026-890002', [
        'message' => 'Cross-student reply attempt.',
    ], 'p18b-idor-reply');
    p18bCheck(
        $idorDetail->status === 404 && ($idorDetail->body['error'] ?? '') === 'CONCERN_NOT_FOUND'
            && $idorReply->status === 404 && ($idorReply->body['error'] ?? '') === 'CONCERN_NOT_FOUND',
        'Anti-IDOR: Student B calling GET /concerns/{id} or POST /concerns/{id}/reply receives 404 CONCERN_NOT_FOUND'
    );

    // 3j. Student A calls POST /concerns/{id}/reply with replacement PNG -> returns to Under Review
    $replyResp = $dispatch('POST', "/api/v1/me/payments/concerns/{$concernId}/reply", '2026-890001', [
        'message' => 'Here is the clearer HelloMoney receipt showing the full reference.',
        'receipt_attachment' => [
            'filename' => 'clearer-receipt.png',
            'content_base64' => $validPngBase64,
        ],
    ], 'p18b-reply-ok-1');
    $replyData = $replyResp->body['data'] ?? [];
    $detailAfterReply = $dispatch('GET', "/api/v1/me/payments/concerns/{$concernId}", '2026-890001');
    $timelineAfter = array_map(static fn(array $e): string => (string) ($e['event_type'] ?? ''), $detailAfterReply->body['data']['timeline'] ?? []);
    p18bCheck(
        $replyResp->status === 200
            && ($replyResp->headers['Cache-Control'] ?? '') === 'no-store'
            && ($replyData['workflow_status'] ?? '') === 'Under Review'
            && ($detailAfterReply->body['data']['can_reply'] ?? null) === false
            && in_array('STUDENT_RESPONDED', $timelineAfter, true)
            && !in_array('StudentApiIdempotency', $timelineAfter, true),
        'Concern Reply: POST /concerns/{id}/reply transitions Waiting for Student -> Under Review, records STUDENT_RESPONDED & hides StudentApiIdempotency from student timeline'
    );

    // 3j-idem. Replaying POST /concerns/{id}/reply with SAME Idempotency-Key & payload returns 200 idempotent_replay=true (NOT 409) & ZERO duplicate receipt blobs!
    $receiptsBeforeReplyReplay = (int) $pdo->query('SELECT COUNT(*) FROM payment_receipt_files')->fetchColumn();
    $replyReplay = $dispatch('POST', "/api/v1/me/payments/concerns/{$concernId}/reply", '2026-890001', [
        'message' => 'Here is the clearer HelloMoney receipt showing the full reference.',
        'receipt_attachment' => [
            'filename' => 'clearer-receipt.png',
            'content_base64' => $validPngBase64,
        ],
    ], 'p18b-reply-ok-1');
    $receiptsAfterReplyReplay = (int) $pdo->query('SELECT COUNT(*) FROM payment_receipt_files')->fetchColumn();
    p18bCheck(
        $replyReplay->status === 200
            && ($replyReplay->body['data']['idempotent_replay'] ?? null) === true
            && ($replyReplay->body['data']['workflow_status'] ?? '') === 'Under Review'
            && $receiptsAfterReplyReplay === $receiptsBeforeReplyReplay,
        'Concern Reply Idempotency: identical replay returns 200 idempotent_replay=true (not 409) & ZERO duplicate receipt blobs'
    );

    // 3j-conflict. Replaying POST /concerns/{id}/reply with SAME Idempotency-Key & DIFFERENT message returns 409 IDEMPOTENCY_CONFLICT
    $replyConflict = $dispatch('POST', "/api/v1/me/payments/concerns/{$concernId}/reply", '2026-890001', [
        'message' => 'Changed reply body on same Idempotency-Key.',
    ], 'p18b-reply-ok-1');
    p18bCheck(
        $replyConflict->status === 409 && ($replyConflict->body['error'] ?? '') === 'IDEMPOTENCY_CONFLICT',
        'Concern Reply Idempotency Conflict: reusing Idempotency-Key with different payload returns 409 IDEMPOTENCY_CONFLICT'
    );

    // 3j-scalar. Non-scalar array message on POST /concerns/{id}/reply returns 422 cleanly
    $replyArray = $dispatch('POST', "/api/v1/me/payments/concerns/{$concernId}/reply", '2026-890001', [
        'message' => ['array message'],
    ], 'p18b-reply-array-guard');
    p18bCheck(
        $replyArray->status === 422,
        'Concern Reply Scalar Guard: non-scalar array message returns 422 cleanly'
    );

    // 3k. Canonical PrivateReceiptStorageService parity: application/pdf rejected with 422 UNSUPPORTED_RECEIPT_TYPE
    $minimalPdf = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 0/Kids[]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
    $pdfConcern = $dispatch('POST', '/api/v1/me/payments/concerns', '2026-890001', [
        'concern_category' => 'Bank Transfer Verification',
        'hellomoney_reference' => 'HM-P18B-PDF-001',
        'claimed_payment_date' => '2026-12-21',
        'claimed_amount' => '2000.00',
        'student_remarks' => 'Attaching PDF transfer confirmation.',
        'receipt_attachment' => [
            'filename' => 'bank-slip.pdf',
            'content_base64' => base64_encode($minimalPdf),
        ],
    ], 'p18b-concern-pdf-1');
    p18bCheck(
        $pdfConcern->status === 422 && ($pdfConcern->body['error'] ?? '') === 'UNSUPPORTED_RECEIPT_TYPE',
        'Receipt Parity Guard: application/pdf rejected with 422 UNSUPPORTED_RECEIPT_TYPE (image-only PrivateReceiptStorageService policy)'
    );

    // 3l. Cross-student duplicate HelloMoney ref: flagged as duplicate, but NEVER leaks Student A's concern_id or staff ID!
    $dupConcernB = $dispatch('POST', '/api/v1/me/payments/concerns', '2026-890002', [
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-P18B-001',
        'claimed_payment_date' => '2026-12-20',
        'claimed_amount' => '1500.00',
        'student_remarks' => 'Student B submitting same HelloMoney reference.',
    ], 'p18b-concern-dup-b');
    $dupDataB = $dupConcernB->body['data'] ?? [];
    p18bCheck(
        $dupConcernB->status === 201
            && ($dupDataB['is_duplicate_flagged'] ?? false) === true
            && !array_key_exists('related_duplicate_concern_ids', $dupDataB)
            && !array_key_exists('assigned_staff_id', $dupDataB)
            && !array_key_exists('assignment_type', $dupDataB),
        'Anti-Leak Duplicate Concern: Student B duplicate ref sets is_duplicate_flagged=true without leaking Student A concern_id or assigned_staff_id'
    );

    // 3m. Optional HelloMoney reference for Missing/Invalid Payment Reference: two blank-ref submissions both succeed with ZERO false duplicate linking!
    $optConcern1 = $dispatch('POST', '/api/v1/me/payments/concerns', '2026-890001', [
        'concern_category' => 'Missing or Invalid Payment Reference',
        'hellomoney_reference' => '',
        'claimed_payment_date' => '2026-12-21',
        'claimed_amount' => '1200.00',
        'student_remarks' => 'Lost reference number on my HelloMoney confirmation screen.',
    ], 'p18b-concern-optref-1');
    $optConcern2 = $dispatch('POST', '/api/v1/me/payments/concerns', '2026-890002', [
        'concern_category' => 'Missing or Invalid Payment Reference',
        'hellomoney_reference' => '',
        'claimed_payment_date' => '2026-12-21',
        'claimed_amount' => '950.00',
        'student_remarks' => 'App closed before I could copy the HelloMoney reference.',
    ], 'p18b-concern-optref-2');
    $optId1 = (int) ($optConcern1->body['data']['concern_id'] ?? 0);
    $optId2 = (int) ($optConcern2->body['data']['concern_id'] ?? 0);
    $optDupLinks = (int) $pdo->query(
        "SELECT COUNT(*) FROM payment_concern_duplicate_links WHERE concern_id IN ({$optId1}, {$optId2}) OR related_concern_id IN ({$optId1}, {$optId2})"
    )->fetchColumn();
    p18bCheck(
        $optConcern1->status === 201
            && $optConcern2->status === 201
            && $optId1 > 0 && $optId2 > 0
            && ($optConcern1->body['data']['is_duplicate_flagged'] ?? true) === false
            && ($optConcern2->body['data']['is_duplicate_flagged'] ?? true) === false
            && $optDupLinks === 0,
        'Optional Reference Category: Missing or Invalid Payment Reference accepts blank hellomoney_reference twice with ZERO false duplicate linking'
    );

    // 3n. Required-reference categories (e.g. Payment Not Reflected) still require hellomoney_reference
    $reqRefMissing = $dispatch('POST', '/api/v1/me/payments/concerns', '2026-890001', [
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => '',
        'claimed_payment_date' => '2026-12-21',
        'claimed_amount' => '1500.00',
        'student_remarks' => 'Missing reference on required-reference category.',
    ], 'p18b-concern-reqref-missing');
    p18bCheck(
        $reqRefMissing->status === 422 && ($reqRefMissing->body['error'] ?? '') === 'HELLOMONEY_REF_REQUIRED',
        'Required Reference Guard: Payment Not Reflected still rejects blank hellomoney_reference with 422 HELLOMONEY_REF_REQUIRED'
    );
} finally {
    if ($origPortalUrl === false) {
        putenv('STUDENT_PORTAL_URL');
    } else {
        putenv('STUDENT_PORTAL_URL=' . $origPortalUrl);
    }
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    } catch (Throwable) {
    }
}

echo "\nPhase 18B Summary: {$pass} PASSED, {$fail} FAILED\n";
exit($fail === 0 ? 0 : 1);
