<?php
declare(strict_types=1);

/**
 * Phase 16C (Accounting Officer Portal Hardening — Batch 3) Live MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  - P1-3: Concern-originated OR-03 (`initiate_financial_correction` in `payment-concern-workspace.php`)
 *          invokes `PaymentNotificationService::notifyAccountingManagers()` with idempotent key prefix
 *          `mgr-or03-concern:{correction_request_id}` targeting
 *          `/modules/payment/pages/accounting_manager/dashboard.php#modalBillingCorrections` —
 *          verified live via PHP-CGI against disposable MariaDB 11.8.8 databases.
 *  - Receipt Download Header: `modules/payment/api/accounting/view-receipt.php` returns
 *          `Content-Disposition: inline` by default and `Content-Disposition: attachment` when
 *          `download=1` (with filename strictly sanitized to `[A-Za-z0-9._-]`) — verified live via PHP-CGI.
 *  - P1-1 + Medium #6/#7/#8 + Optional Feature #3:
 *          * `payment-concern-portal.php` retires legacy `verifyConcern()` POST handler, sets
 *            `$activePage = 'accounting/payment-concern-portal'`, removes unbounded `SELECT ... FROM billing`,
 *            has zero `(float)`/`floatval()` casts, NEVER pre-fills verified inputs from OCR columns,
 *            keeps KPI 2 & KPI 3 disjoint, exposes granular Phase 3B capability flags, renders
 *            Queue Quick Filter Pills, upgrades OR-03 modal to `<select>` billing-item picker,
 *            bumps `payment-concern-workspace.js?v=4`, and preserves `$isManagerReadOnly` isolation.
 *          * `payment-concern-workspace.js` wires all Phase 3B actions, hydrates availability badge on load,
 *            wires Queue Quick Filter Pills, removes `bg-warning text-dark` / `bg-info text-dark`, and
 *            complies with all `phase11c`/`phase11e` popup & theming invariants.
 *
 * Runs strictly on disposable MariaDB 11.8.8 databases `p16c_core_test` and `p16c_pay_test` (dropped in `finally`).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentMoney.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentConcernWorkflowService.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentNotificationService.php';
require_once ROOT_PATH . '/modules/payment/includes/ocr/PrivateReceiptStorageService.php';

$pass = 0;
$fail = 0;
function p16cAssert(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

$cgiCandidates = array_filter([
    (string) (getenv('RBAC_EV_PHP_CGI') ?: ''),
    dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi.exe',
    dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi',
    'C:/xampp/php/php-cgi.exe',
]);
$cgi = '';
foreach ($cgiCandidates as $candidate) {
    if ($candidate !== '' && is_file($candidate)) {
        $cgi = $candidate;
        break;
    }
}
if ($cgi === '') {
    throw new RuntimeException('BLOCKED: php-cgi executable is required for Phase 16C live endpoint tests.');
}

// ============================================================================
// PART 1: Static & Security Guardrails (P1-1, P1-3, Zero Float, Zero OCR Pre-Fill)
// ============================================================================
$portalPath = ROOT_PATH . '/modules/payment/pages/accounting/payment-concern-portal.php';
$jsPath = ROOT_PATH . '/modules/payment/assets/js/payment-concern-workspace.js';
$apiPath = ROOT_PATH . '/modules/payment/api/accounting/payment-concern-workspace.php';
$receiptPath = ROOT_PATH . '/modules/payment/api/accounting/view-receipt.php';

$portalSrc = (string) file_get_contents($portalPath);
$jsSrc = (string) file_get_contents($jsPath);
$apiSrc = (string) file_get_contents($apiPath);
$receiptSrc = (string) file_get_contents($receiptPath);

p16cAssert(
    !str_contains($portalSrc, 'verifyConcern(')
        && !str_contains($portalSrc, "\$_POST['action_concern']"),
    'P1-1 Static: payment-concern-portal.php retires legacy verifyConcern() POST handler'
);

p16cAssert(
    (bool) preg_match('/\$activePage\s*=\s*[\'"]accounting\/payment-concern-portal[\'"]\s*;/', $portalSrc)
        && !str_contains($portalSrc, "'accounting/payment-concerns'"),
    'Medium #6 Static: payment-concern-portal.php sets $activePage = accounting/payment-concern-portal'
);

p16cAssert(
    !preg_match('/SELECT\b[^;]*\bFROM\s+billing\b/i', $portalSrc),
    'Medium #7 Static: payment-concern-portal.php removes unbounded page-level SELECT ... FROM billing query'
);

p16cAssert(
    !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $portalSrc)
        && str_contains($portalSrc, 'PaymentMoney::formatPeso('),
    'Zero-Float Static: payment-concern-portal.php has zero (float)/floatval casts and uses PaymentMoney::formatPeso()'
);

// OCR columns must NEVER pre-fill verified_* inputs
$verifiedPrefillLeak = (bool) preg_match('/name="verified_(?:amount|reference|aub_reference|channel|payment_channel|date|payment_date)"[^>]*value="[^"]*(?:extracted_amount|ocr_ref|transaction_date)/i', $portalSrc)
    || (bool) preg_match('/name="verified_(?:channel|payment_channel)"[\s\S]{0,400}bank_name/i', $portalSrc);
p16cAssert(
    !$verifiedPrefillLeak,
    'P1-1 OCR Guard Static: verified_* inputs are NEVER pre-filled from OCR columns (extracted_amount/ocr_ref/bank_name/transaction_date)'
);

// Manager read-only branch preserved cleanly
$mgrStart = strpos($portalSrc, '<?php if ($isManagerReadOnly): ?>');
$offElse = $mgrStart !== false ? strpos($portalSrc, '<?php else: ?>', $mgrStart) : false;
$mgrHtml = ($mgrStart !== false && $offElse !== false) ? substr($portalSrc, $mgrStart, $offElse - $mgrStart) : '';
$offHtml = $offElse !== false ? substr($portalSrc, $offElse) : '';
p16cAssert(
    $mgrHtml !== ''
        && !str_contains($mgrHtml, 'pcwSetAvailability')
        && !str_contains($mgrHtml, 'pcwOr03CorrectionModal')
        && !str_contains($mgrHtml, 'data-pcw-filter'),
    'RBAC Static: $isManagerReadOnly branch stays strictly read-only with zero Officer controls or quick-filter pills'
);

p16cAssert(
    str_contains($offHtml, 'data-pcw-filter="all"')
        && str_contains($offHtml, 'data-pcw-filter="mine"')
        && str_contains($offHtml, 'data-pcw-filter="unassigned"')
        && str_contains($offHtml, 'data-pcw-filter="sla_risk"'),
    'Feature #3 Static: Officer view renders Queue Quick Filter Pills (All, Assigned to Me, Unassigned, SLA At-Risk)'
);

p16cAssert(
    str_contains($offHtml, 'window.SMS2_CONCERN_WORKSPACE')
        && str_contains($offHtml, 'canReview')
        && str_contains($offHtml, 'canRequestInfo')
        && str_contains($offHtml, 'canBankLink')
        && str_contains($offHtml, 'canVerify')
        && str_contains($offHtml, 'canFinancialCorrection')
        && str_contains($offHtml, 'canReassign')
        && str_contains($offHtml, 'canEscalate')
        && str_contains($offHtml, 'canResolve')
        && str_contains($offHtml, 'canReject')
        && (bool) preg_match('/payment-concern-workspace\.js\?v=([5-9]|\d{2,})/', $offHtml),
    'P1-1 Static: Officer portal exposes granular Phase 3B capability flags and bumps payment-concern-workspace.js (>=v5)'
);

p16cAssert(
    (bool) preg_match('/<select[^>]*name="billing_item_id"/i', $offHtml)
        && !(bool) preg_match('/<input[^>]*name="billing_item_id"/i', $offHtml),
    'Medium #8 Static: OR-03 modal replaces manual numeric billing_item_id input with dynamic <select> picker'
);

// Phase 3B actions wired in payment-concern-workspace.js
$requiredJsActions = [
    'set_availability',
    'availability',
    'request_information',
    'mark_waiting_bank',
    'confirm_bank_checked_no_match',
    'evaluate_bank_match',
    'bank_search',
    'link_bank_transaction',
    'record_verified_details',
    'billing_preview',
    'apply_to_billing',
    'initiate_financial_correction',
    'reassign',
    'escalate',
    'resolve',
    'reject',
    'reopen',
];
$missingActions = array_values(array_filter($requiredJsActions, static fn (string $a): bool => !str_contains($jsSrc, $a)));
p16cAssert(
    $missingActions === [],
    'P1-1 JS Static: payment-concern-workspace.js wires all Phase 3B actions' . ($missingActions ? ' (missing: ' . implode(', ', $missingActions) . ')' : '')
);

p16cAssert(
    !str_contains($jsSrc, 'bg-warning text-dark')
        && !str_contains($jsSrc, 'bg-info text-dark')
        && !str_contains($jsSrc, 'bg-white')
        && !preg_match('/(?<![.\w])(alert|confirm|prompt)\s*\(/', $jsSrc)
        && !preg_match('/smsPopup\.notify\s*\(\s*[\'"]/', $jsSrc),
    'UI Hygiene Static: payment-concern-workspace.js uses theme-aware semantic pills with zero hardcoded light badges or raw popups'
);

// Verify every smsPopup.confirm() in JS specifies actionLabel and zero tone: in notify()
$jsConfirmMissingLabel = false;
if (preg_match_all('/smsPopup\.confirm\s*\(\s*\{([\s\S]*?)\}\s*\)/', $jsSrc, $cm)) {
    foreach ($cm[1] as $body) {
        if (!preg_match('/\bactionLabel\s*:/', $body)) {
            $jsConfirmMissingLabel = true;
            break;
        }
    }
}
$jsNotifyHasTone = false;
if (preg_match_all('/smsPopup\.notify\s*\(\s*\{([\s\S]*?)\}\s*\)/', $jsSrc, $nm)) {
    foreach ($nm[1] as $body) {
        if (preg_match('/\btone\s*:/', $body)) {
            $jsNotifyHasTone = true;
            break;
        }
    }
}
p16cAssert(
    !$jsConfirmMissingLabel && !$jsNotifyHasTone,
    'Phase 11E Guard Static: payment-concern-workspace.js smsPopup calls pass actionLabel and omit tone:'
);

p16cAssert(
    str_contains($apiSrc, 'notifyAccountingManagers(')
        && str_contains($apiSrc, 'mgr-or03-concern:')
        && str_contains($apiSrc, '/modules/payment/pages/accounting_manager/dashboard.php#modalBillingCorrections'),
    'P1-3 Static: payment-concern-workspace.php notifies Accounting Managers on concern-originated OR-03'
);

p16cAssert(
    str_contains($receiptSrc, 'download')
        && str_contains($receiptSrc, 'attachment')
        && str_contains($receiptSrc, 'inline'),
    'Receipt Download Static: view-receipt.php honors download=1 with Content-Disposition: attachment'
);

// ============================================================================
// PART 2: Live MariaDB 11.8.8 + PHP-CGI E2E Verification (P1-3, billing_preview, view-receipt)
// ============================================================================
$srv = academicTestServer();
$coreDb = 'p16c_core_test';
$payDb = 'p16c_pay_test';
$sessDir = sys_get_temp_dir() . '/p16c-cgi-' . bin2hex(random_bytes(8));
$tempFiles = [];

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

try {
    foreach ([$coreDb, $payDb] as $dbName) {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        $rootPdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    $importSql($coreDb, ROOT_PATH . '/database/pms_core_schema.sql');
    $importSql($payDb, ROOT_PATH . '/modules/payment/database/staging_payment_schema.sql');

    $corePdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $coreDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($corePdo);

    $payPdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($payPdo);

    // Ensure Phase 2D OR-03 columns/constraints exist on disposable test DB
    $payPdo->exec("
        ALTER TABLE billing_correction_requests
            MODIFY COLUMN correction_type ENUM('AMOUNT_CHANGE','PAYMENT_CONCERN_POSTED_CORRECTION') NOT NULL DEFAULT 'AMOUNT_CHANGE',
            ADD COLUMN IF NOT EXISTS source_module ENUM('BILLING','LEDGER','PAYMENT_CONCERN') NOT NULL DEFAULT 'BILLING' AFTER correction_type,
            ADD COLUMN IF NOT EXISTS source_reference_id VARCHAR(120) NULL DEFAULT NULL AFTER source_module,
            ADD COLUMN IF NOT EXISTS evidence_reference VARCHAR(120) NOT NULL DEFAULT '' AFTER reason,
            ADD COLUMN IF NOT EXISTS evidence_file_ref VARCHAR(255) NOT NULL DEFAULT '' AFTER evidence_reference,
            ADD COLUMN IF NOT EXISTS evidence_content_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER evidence_file_ref,
            MODIFY COLUMN status ENUM('PendingManagerReview','ApprovedPendingPosting','Posted','PostingFailed','Rejected','Stale','Cancelled') NOT NULL DEFAULT 'PendingManagerReview',
            ADD COLUMN IF NOT EXISTS posted_at DATETIME(6) NULL DEFAULT NULL AFTER decided_at,
            DROP CONSTRAINT IF EXISTS chk_billing_correction_request_amounts,
            ADD CONSTRAINT chk_billing_correction_request_amounts CHECK (original_amount > 0 AND original_paid_amount >= 0 AND original_remaining_amount >= 0 AND requested_amount >= 0)
    ");

    if (!mkdir($sessDir, 0700)) {
        throw new RuntimeException('Cannot create private PHP-CGI session directory.');
    }

    // Seed Core staff users: 1 Officer, 2 active Managers, 1 inactive Manager
    $users = [];
    $seedUser = static function (int $uid, string $username, string $roleKey, string $status = 'active') use ($corePdo): array {
        $fullName = 'P16C ' . $username;
        $corePdo->prepare(
            "INSERT INTO users(id, username, email, password_hash, full_name, role_key, status, must_change_password, password_changed_at)
             VALUES(?, ?, ?, ?, ?, ?, ?, 0, NOW())"
        )->execute([
            $uid,
            $username,
            $username . '@example.invalid',
            '$2y$10$' . str_repeat('x', 53),
            $fullName,
            $roleKey,
            $status,
        ]);
        return [
            'user_id' => $uid,
            'user_name' => $fullName,
            'full_name' => $fullName,
            'user_role' => $roleKey,
            'user_role_key' => $roleKey,
        ];
    };

    $users['accounting_officer'] = $seedUser(9916301, 'p16c-officer', 'accounting_officer', 'active');
    $users['accounting_manager'] = $seedUser(9916302, 'p16c-mgr-1', 'accounting_manager', 'active');
    $users['accounting_manager_2'] = $seedUser(9916303, 'p16c-mgr-2', 'accounting_manager', 'active');
    $seedUser(9916304, 'p16c-mgr-inactive', 'accounting_manager', 'inactive');

    // Grant officer explicit concern permissions used by Phase 3B + OR-03 + receipt viewer
    $grantStmt = $corePdo->prepare(
        "INSERT INTO role_permissions(role_key, module_key, granted) VALUES (?, ?, 1)
         ON DUPLICATE KEY UPDATE granted = 1"
    );
    foreach ([
        'payment.concern.view',
        'payment.concern.evidence.review',
        'payment.concern.decision',
        'payment.concern.verify',
        'payment_concern.view',
        'payment_concern.review',
        'payment_concern.verify',
        'payment_concern.financial_correction',
        'billing.correction.request',
    ] as $perm) {
        $grantStmt->execute(['accounting_officer', $perm]);
    }

    $cgiCall = static function (string $method, string $apiRelPath, string $queryString, string $roleKey, ?array $payload = null) use ($cgi, $sessDir, $users, $srv, $coreDb, $payDb, &$tempFiles): array {
        $sessionId = bin2hex(random_bytes(16));
        $csrfToken = bin2hex(random_bytes(32));
        $sessionFile = $sessDir . '/sess_' . $sessionId;
        $body = $payload !== null ? json_encode($payload, JSON_THROW_ON_ERROR) : '';

        $sessionData = $users[$roleKey] + [
            'login_at' => time(),
            'last_activity' => time(),
            'csrf_token' => $csrfToken,
        ];
        $encoded = '';
        foreach ($sessionData as $k => $v) {
            $encoded .= $k . '|' . serialize($v);
        }
        file_put_contents($sessionFile, $encoded);
        $tempFiles[] = $sessionFile;

        $env = [];
        foreach (['SystemRoot', 'SYSTEMROOT', 'WINDIR', 'PATH', 'Path', 'TEMP', 'TMP', 'COMSPEC'] as $ek) {
            if (getenv($ek) !== false) {
                $env[$ek] = (string) getenv($ek);
            }
        }
        $env += [
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'SERVER_SOFTWARE' => 'p16c-cgi',
            'REDIRECT_STATUS' => '200',
            'REQUEST_METHOD' => $method,
            'SCRIPT_FILENAME' => ROOT_PATH . $apiRelPath,
            'SCRIPT_NAME' => $apiRelPath,
            'PHP_SELF' => $apiRelPath,
            'REQUEST_URI' => $apiRelPath . ($queryString !== '' ? '?' . $queryString : ''),
            'QUERY_STRING' => $queryString,
            'DOCUMENT_ROOT' => ROOT_PATH,
            'SERVER_NAME' => 'localhost',
            'SERVER_PORT' => '80',
            'HTTP_HOST' => 'localhost',
            'REMOTE_ADDR' => '127.0.0.1',
            'REMOTE_PORT' => '50163',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_USER_AGENT' => 'P16C Regression Runner',
            'CONTENT_TYPE' => $method === 'POST' ? 'application/json' : '',
            'CONTENT_LENGTH' => (string) strlen($body),
            'HTTP_COOKIE' => 'SMS2SESSID=' . $sessionId,
            'HTTP_X_CSRF_TOKEN' => $csrfToken,
            'SMS2_DB_HOST' => $srv['host'],
            'SMS2_DB_PORT' => (string) $srv['port'],
            'SMS2_DB_DATABASE' => $coreDb,
            'SMS2_DB_USER' => $srv['user'],
            'SMS2_DB_PASS' => $srv['pass'],
            'PAYMENT_DB_HOST' => $srv['host'],
            'PAYMENT_DB_PORT' => (string) $srv['port'],
            'PAYMENT_DB_DATABASE' => $payDb,
            'PAYMENT_DB_USER' => $srv['user'],
            'PAYMENT_DB_PASS' => $srv['pass'],
            'APP_ENV' => 'test',
            'SMS2_APP_KEY' => '',
        ];

        $inFile = $sessDir . '/in-' . $sessionId;
        $outFile = $sessDir . '/out-' . $sessionId;
        $errFile = $sessDir . '/err-' . $sessionId;
        array_push($tempFiles, $inFile, $outFile, $errFile);
        file_put_contents($inFile, $body);

        $proc = proc_open(
            [$cgi, '-d', 'session.save_path=' . $sessDir, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $errFile],
            [0 => ['file', $inFile, 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'a']],
            $pipes,
            ROOT_PATH,
            $env,
            ['bypass_shell' => true]
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('Cannot start php-cgi process.');
        }
        $exitCode = proc_close($proc);
        $rawOut = (string) file_get_contents($outFile);
        if ($exitCode !== 0) {
            throw new RuntimeException('php-cgi exited ' . $exitCode . ': ' . (string) file_get_contents($errFile));
        }
        $parts = preg_split('/\r?\n\r?\n/', $rawOut, 2);
        $headers = $parts[0] ?? '';
        $bodyRaw = $parts[1] ?? '';
        $status = preg_match('/^Status:\s*(\d+)/mi', $headers, $m)
            ? (int) $m[1]
            : (preg_match('/^Location:/mi', $headers) ? 302 : 200);

        return [
            'status' => $status,
            'headers' => $headers,
            'body' => json_decode($bodyRaw, true),
            'raw' => $bodyRaw,
        ];
    };

    // Seed student, fee, billing, billing_item, and a 1x1 PNG receipt in payment_receipt_files
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (1631, 51631, 'S202600163', 'Reyes, Juan Carlos', 'BSIT', '3', 'Enrolled')");
    $payPdo->exec("INSERT INTO fee_categories (category_id, category_name, priority_order, status) VALUES (1631, 'Tuition', 1, 'Active')");
    $payPdo->exec("INSERT INTO fees (fee_id, fee_name, category_id, default_amount, is_required, status) VALUES (1631, 'Tuition Fee', 1631, '4500.00', 1, 'Active')");
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (1631, 1631, 'Assessment', '2026-2027', '1st', '4500.00', '0.00', '4500.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (1631, 1631, 1631, 'Tuition Fee', 'Assessment', '4500.00', '0.00', '4500.00', 'Unpaid')");

    // Store a real 1x1 PNG receipt in DB storage (canonical schema: file_id, mime_type, byte_size, sha256, content)
    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true);
    $fileId = bin2hex(random_bytes(24));
    $receiptKey = PrivateReceiptStorageService::DB_PREFIX . $fileId;
    $payPdo->exec("
        CREATE TABLE IF NOT EXISTS payment_receipt_files (
            file_id CHAR(48) NOT NULL PRIMARY KEY,
            mime_type VARCHAR(20) NOT NULL,
            byte_size INT UNSIGNED NOT NULL,
            sha256 CHAR(64) NOT NULL,
            content MEDIUMBLOB NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");
    $payPdo->prepare(
        "INSERT INTO payment_receipt_files (file_id, mime_type, byte_size, sha256, content)
         VALUES (?, 'image/png', ?, ?, ?)"
    )->execute([$fileId, strlen($pngBytes), hash('sha256', $pngBytes), $pngBytes]);

    // Submit Phase 3B concern via workflow service
    $wfSvc = new PaymentConcernWorkflowService($payPdo);
    $submitted = $wfSvc->submitConcern(1631, 'S202600163', [
        'concern_category' => 'Incorrect Payment Amount',
        'hellomoney_reference' => 'HM-P16C-20261228',
        'payment_date' => '2026-12-27',
        'claimed_amount' => '4000.00',
        'description' => 'Tuition fee should be adjusted to 4000.00 per registrar memo.',
        'receipt_path' => $receiptKey,
    ]);
    $concernId = (int) $submitted['concern_id'];

    // Live Test 1: billing_preview returns student's billings + items for Officer and 403 for Manager
    $rPreview = $cgiCall('GET', '/modules/payment/api/accounting/payment-concern-workspace.php', 'action=billing_preview&concern_id=' . $concernId, 'accounting_officer');
    $previewItems = $rPreview['body']['data']['billings'][0]['items'] ?? [];
    p16cAssert(
        $rPreview['status'] === 200
            && ($rPreview['body']['success'] ?? false) === true
            && count($previewItems) === 1
            && (int) ($previewItems[0]['billing_item_id'] ?? 0) === 1631,
        'P1-1 Live HTTP: GET billing_preview returns concern student billings with nested billing_items for OR-03 picker'
    );

    $rPreviewMgr = $cgiCall('GET', '/modules/payment/api/accounting/payment-concern-workspace.php', 'action=billing_preview&concern_id=' . $concernId, 'accounting_manager');
    p16cAssert(
        $rPreviewMgr['status'] === 403,
        'RBAC Live HTTP: accounting_manager is blocked (403) from GET billing_preview'
    );

    // Live Test 2 (P1-3): Officer submits concern-originated OR-03 -> notifies active accounting_managers
    $rOr03 = $cgiCall('POST', '/modules/payment/api/accounting/payment-concern-workspace.php', '', 'accounting_officer', [
        'action' => 'initiate_financial_correction',
        'concern_id' => $concernId,
        'billing_item_id' => 1631,
        'requested_amount' => '4000.00',
        'evidence_reference' => 'AUB-REF-P16C-001',
        'evidence_file_ref' => 'concern:' . $concernId . '/receipt',
        'reason' => 'Registrar memo confirms tuition correction from concern investigation.',
    ]);
    $corrId = (int) ($rOr03['body']['data']['correction_request_id'] ?? 0);
    p16cAssert(
        $rOr03['status'] === 200
            && ($rOr03['body']['success'] ?? false) === true
            && $corrId > 0,
        'P1-3 Live HTTP: POST initiate_financial_correction succeeds and creates OR-03 correction #' . $corrId
    );

    $notifStmt = $payPdo->prepare(
        "SELECT recipient_user_id, event_key, title, body, target_url
         FROM payment_notifications
         WHERE event_key LIKE ?
         ORDER BY recipient_user_id ASC"
    );
    $notifStmt->execute(["mgr-or03-concern:{$corrId}:%"]);
    $notifs = $notifStmt->fetchAll(PDO::FETCH_ASSOC);
    $recipientIds = array_map(static fn (array $n): int => (int) $n['recipient_user_id'], $notifs);
    p16cAssert(
        $recipientIds === [9916302, 9916303]
            && $notifs[0]['event_key'] === "mgr-or03-concern:{$corrId}:u9916302"
            && $notifs[0]['target_url'] === '/modules/payment/pages/accounting_manager/dashboard.php#modalBillingCorrections'
            && str_contains((string) $notifs[0]['body'], (string) $corrId)
            && str_contains((string) $notifs[0]['body'], (string) $concernId),
        'P1-3 Live MariaDB: Both active accounting_managers (not inactive) receive idempotent mgr-or03-concern notification targeting #modalBillingCorrections'
    );

    // Live Test 3: view-receipt.php Content-Disposition inline vs attachment (download=1)
    $rInline = $cgiCall('GET', '/modules/payment/api/accounting/view-receipt.php', 'concern_id=' . $concernId, 'accounting_officer');
    p16cAssert(
        $rInline['status'] === 200
            && (bool) preg_match('/^Content-Disposition:\s*inline;\s*filename="receipt_' . $concernId . '\.png"/mi', $rInline['headers']),
        'Receipt Live HTTP: view-receipt.php sends Content-Disposition: inline by default'
    );

    $rDownload = $cgiCall('GET', '/modules/payment/api/accounting/view-receipt.php', 'concern_id=' . $concernId . '&download=1', 'accounting_officer');
    p16cAssert(
        $rDownload['status'] === 200
            && (bool) preg_match('/^Content-Disposition:\s*attachment;\s*filename="receipt_' . $concernId . '\.png"/mi', $rDownload['headers']),
        'Receipt Live HTTP: view-receipt.php?download=1 sends Content-Disposition: attachment with sanitized filename'
    );
} finally {
    foreach ($tempFiles as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
    if (is_dir($sessDir)) {
        @rmdir($sessDir);
    }
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
}

echo "\nPhase 16C Accounting Officer Batch 3 MariaDB Regression Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
