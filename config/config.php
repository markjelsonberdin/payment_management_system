<?php
/**
 * SMS 2 - Global Configuration
 * Bestlink College of the Philippines
 */

if (!defined('APP_NAME')) {
    define('APP_NAME', 'Bestlink College of the Philippines');
}
if (!defined('APP_SHORT_NAME')) {
    define('APP_SHORT_NAME', 'BCP');
}
if (!defined('INSTITUTION')) {
    define('INSTITUTION', 'Bestlink College of the Philippines');
}
if (!defined('APP_VERSION')) {
    define('APP_VERSION', '1.0.0');
}

if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__));
}

// ---------------------------------------------------------
// Global Secure Error Handling
// ---------------------------------------------------------
if (!function_exists('sms2_secure_log_error')) {
    function sms2_secure_log_error($message) {
        // HostForge/Linux captures PHP stderr; keep this portable and usable
        // outside the original XAMPP Windows environment.
        @error_log((string) $message);
        $logDir = 'C:\xampp\sms2_logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $logFile = $logDir . DIRECTORY_SEPARATOR . 'error.log';
        $timestamp = date('Y-m-d H:i:s');
        @error_log("[$timestamp] $message\n", 3, $logFile);
    }
}

set_exception_handler(function($e) {
    $errorMsg = "Exception: " . get_class($e) . " - " . $e->getMessage() . " in " . $e->getFile() . " on line " . $e->getLine() . "\nStack trace:\n" . $e->getTraceAsString();
    sms2_secure_log_error($errorMsg);
    
    if (php_sapi_name() === 'cli') {
        echo "An unexpected system error occurred.\n";
        // A failed CLI run must not look successful: the test runner (exit 0 = PASS) and scheduled jobs read the
        // exit code. T-SUITE-2 (review RV-1).
        exit(1);
    } else {
        if (!headers_sent()) {
            http_response_code(500);
        }
        echo "An unexpected system error occurred. Please try again later.";
    }
    exit;
});

register_shutdown_function(function() {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        $errorMsg = "Fatal Error: {$error['message']} in {$error['file']} on line {$error['line']}";
        sms2_secure_log_error($errorMsg);
        
        if (php_sapi_name() !== 'cli' && !headers_sent()) {
            http_response_code(500);
            echo "An unexpected system error occurred. Please try again later.";
        }
    }
});

// Optional machine-specific overrides. Copy config/local.example.php to
// config/local.php on another computer if its MySQL settings are different.
// Never load machine-local overrides during isolated APP_ENV=test runs so
// disposable test databases cannot be redirected to a developer's local DB.
$sms2LocalConfig = __DIR__ . '/local.php';
$sms2IsIsolatedTestEnv = strtolower(trim((string) (getenv('APP_ENV') ?: ''))) === 'test';
if (!$sms2IsIsolatedTestEnv && is_readable($sms2LocalConfig)) {
    require_once $sms2LocalConfig;
}

if (!function_exists('sms2_env')) {
    function sms2_env(string $key, ?string $default = null): ?string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            return $default;
        }
        return $value;
    }
}

if (!function_exists('paymentEnsureModuleEnvLoaded')) {
    /**
     * Load the Payment module's single local `.env` file once (if present) without overwriting
     * OS / HostForge / Docker environment variables, which always remain authoritative.
     */
    function paymentEnsureModuleEnvLoaded(): void
    {
        static $loaded = false;
        if ($loaded) {
            return;
        }
        $loaded = true;
        $loader = ROOT_PATH . '/modules/payment/config/env_loader.php';
        $envFile = ROOT_PATH . '/modules/payment/.env';
        if (is_file($loader)) {
            require_once $loader;
            if (function_exists('payment_load_env') && is_file($envFile)) {
                payment_load_env($envFile, false);
            }
        }
    }
}

if (!function_exists('paymentSchoolSalesSellingEnabled')) {
    /** Cashier School Sales is fail-closed; only normalized exact "true" enables it. */
    function paymentSchoolSalesSellingEnabled(): bool
    {
        paymentEnsureModuleEnvLoaded();
        return strtolower(trim((string) sms2_env('PAYMENT_SCHOOL_SALES_SELLING_ENABLED', ''))) === 'true';
    }
}

if (!function_exists('paymentFeeSetupTabsEnabled')) {
    /**
     * FS-T5b..FS-T10: the new tabbed Fee Setup page (Fee Schedule, Fee Catalogue, Academic Terms).
     * Fail-closed like School Sales: only the exact value "true" turns it on. When off, the sidebar keeps
     * the legacy Fee Setup page and the new page and API refuse requests. The flag stays until FS-T10 passes.
     */
    function paymentFeeSetupTabsEnabled(): bool
    {
        paymentEnsureModuleEnvLoaded();
        return strtolower(trim((string) sms2_env('PAYMENT_FEE_SETUP_TABS_ENABLED', ''))) === 'true';
    }
}

if (!function_exists('sms2_detect_base_url')) {
    function sms2_detect_base_url(): string
    {
        $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $markers = [
            '/account/',
            '/api/',
            '/dashboard/',
            '/database/',
            '/login/',
            '/modules/',
            '/notifications/',
            '/setup/',
            '/welcome/',
        ];

        foreach ($markers as $marker) {
            $pos = strpos($scriptName, $marker);
            if ($pos !== false) {
                return rtrim(substr($scriptName, 0, $pos), '/');
            }
        }

        $dir = str_replace('\\', '/', dirname($scriptName));
        return $dir === '/' || $dir === '.' ? '' : rtrim($dir, '/');
    }
}

// Auto-detect the folder name so the app still works when copied to another
// XAMPP htdocs directory. Set SMS2_BASE_URL or APP_BASE_URL to override.
if (!defined('BASE_URL')) {
    define('BASE_URL', rtrim((string) sms2_env('SMS2_BASE_URL', sms2_env('APP_BASE_URL', sms2_detect_base_url())), '/'));
}

date_default_timezone_set('Asia/Manila');

// Errors belong in the log. PHP shows them to visitors when no php.ini sets otherwise.
if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

/**
 * Module registry — drives sidebar navigation and subsystem index cards.
 * slug: URL-safe filename (without .php)
 */
$MODULES = [
    'payment' => [
        'label' => 'Payment Management',
        'icon'  => 'fa-credit-card',
        'groups' => [
            'ACCOUNTING MANAGER PORTAL' => [
                'accounting_manager/dashboard',
                'accounting_manager/bulk-billing-approvals',
                'accounting/payment-concern-portal',
                'accounting/payment-history-ledger-system',
                'accounting/collection-reporting-analytics',
            ],
            'ACCOUNTING PORTAL' => [
                'accounting/student-billing-invoicing',
                'accounting/payment-history-ledger-system',
                'accounting/payment-concern-portal',
                'accounting/bank-reconciliation',
                'accounting/collection-reporting-analytics',
            ],
            'ACCOUNTING ADMIN PORTAL' => [
                'accounting_admin/payment-fee-policy',
                'accounting/fee-setup-configuration',
                'accounting_admin/school-sales-catalog',
            ],
            'CASHIER PORTAL' => [
                'cashier/payment-collection-portal',
                ...(paymentSchoolSalesSellingEnabled() ? ['cashier/school-sales'] : []),
                'cashier/dashboard',
                'cashier/walk-in-transaction-history',
                'cashier/school-sale-void-requests',
            ],
            'Users' => ['mis_admin/payment-user-management'],
            'Integrations' => [
                'mis_admin/online-payment-integration',
                'mis_admin/google-ocr-integration',
            ],
            'Security' => ['mis_admin/security-monitoring'],
        ],
        'pages' => [
            // Accounting / Cashier Pages
            ['slug' => 'accounting/dashboard', 'title' => 'Dashboard', 'permission' => 'billing.individual.process'],
            ['slug' => 'accounting_manager/dashboard', 'title' => 'Financial Oversight', 'permission' => 'billing.bulk.view'],
            ['slug' => 'accounting_manager/bulk-billing-approvals', 'title' => 'Bulk Billing Approvals', 'permission' => 'billing.bulk.approve'],
            ['slug' => 'accounting_admin/dashboard', 'title' => 'Dashboard', 'permission' => 'report.admin_dashboard.view'],
            ['slug' => 'accounting_admin/payment-fee-policy', 'title' => 'Fee Policies', 'permission' => 'fee.manage'],
            ['slug' => 'accounting/fee-setup-configuration', 'title' => 'Fee Setup Configuration', 'permission' => 'fee.view'],
            ['slug' => 'accounting/student-billing-invoicing', 'title' => 'Student Billing & Invoicing', 'permission' => 'billing.individual.process'],
            ['slug' => 'cashier/payment-collection-portal', 'title' => 'Payment Collection Portal', 'permission' => 'payment.collection'],
            ['slug' => 'cashier/dashboard', 'title' => 'Dashboard', 'permission' => 'payment.cashier_dashboard'],
            ...(paymentSchoolSalesSellingEnabled() ? [['slug' => 'cashier/school-sales', 'title' => 'School Sales Portal', 'permission' => 'payment.school_sales']] : []),
            ['slug' => 'accounting/payment-history-ledger-system', 'title' => 'History', 'permission' => 'ledger.view'],
            ['slug' => 'accounting/collection-reporting-analytics', 'title' => 'Reports', 'permission' => 'report.view'],
            ['slug' => 'accounting_admin/school-sales-catalog', 'title' => 'School Item Configuration', 'permission' => 'school_sales.catalog.view'],
            ['slug' => 'accounting/payment-concern-portal', 'title' => 'Payment Concern Review', 'permission' => 'payment.concern.view'],
            ['slug' => 'accounting/bank-reconciliation', 'title' => 'AUB Bank Reconciliation', 'permission' => 'payment.reconciliation.view'],
            ['slug' => 'cashier/walk-in-transaction-history', 'title' => 'Transactions', 'permission' => 'payment.walkin_history'],
            ['slug' => 'cashier/school-sale-void-requests', 'title' => 'School Sale Void Requests', 'permission' => 'cashier.void.request'],
            
            ['slug' => 'mis_admin/dashboard', 'title' => 'Dashboard', 'permission' => 'payment.mis_overview'],
            ['slug' => 'mis_admin/security-monitoring', 'title' => 'Security Monitoring', 'permission' => 'payment.security.view'],
            ['slug' => 'mis_admin/payment-user-management', 'title' => 'Payment Users', 'permission' => 'payment_users.view'],
            ['slug' => 'mis_admin/online-payment-integration', 'title' => 'PayMongo Integration', 'permission' => 'integration.paymongo.manage'],
            ['slug' => 'mis_admin/google-ocr-integration', 'title' => 'Google OCR Integration', 'permission' => 'integration.ocr.manage'],
        ],
    ],

    // ── Research Grant (CRAD Officer – grant management view) ───────────────

];

// FS-T5b..FS-T10: with PAYMENT_FEE_SETUP_TABS_ENABLED=true, the single Fee Setup menu item opens the new
// tabbed page instead of the legacy one. The legacy slug above stays the default, so nothing changes
// while the flag is off, and the legacy page file is not touched.
if (paymentFeeSetupTabsEnabled()) {
    foreach ($MODULES['payment']['groups'] as $paymentGroup => $paymentSlugs) {
        $MODULES['payment']['groups'][$paymentGroup] = array_map(
            static fn(string $slug): string => $slug === 'accounting/fee-setup-configuration' ? 'accounting/fee-setup' : $slug,
            $paymentSlugs
        );
    }
    foreach ($MODULES['payment']['pages'] as $paymentIndex => $paymentPage) {
        if (($paymentPage['slug'] ?? '') === 'accounting/fee-setup-configuration') {
            $MODULES['payment']['pages'][$paymentIndex] = ['slug' => 'accounting/fee-setup', 'title' => 'Fee Setup', 'permission' => 'fee.view'];
        }
    }
    unset($paymentGroup, $paymentSlugs, $paymentIndex, $paymentPage);
}
