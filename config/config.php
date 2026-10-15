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
$sms2LocalConfig = __DIR__ . '/local.php';
if (is_readable($sms2LocalConfig)) {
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

if (!function_exists('sms2_public_origin')) {
    /** Return the explicitly configured HTTPS origin used in security links. */
    function sms2_public_origin(): ?string
    {
        $origin = trim((string) sms2_env('SMS2_PUBLIC_ORIGIN', ''));
        if ($origin === '' || preg_match('/[\x00-\x20]/', $origin) === 1 || str_contains($origin, '\\')) {
            return null;
        }

        $parts = parse_url($origin);
        if (!is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')
        ) {
            return null;
        }

        $host = (string) $parts['host'];
        if (!filter_var($host, FILTER_VALIDATE_IP)
            && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        ) {
            return null;
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        return 'https://' . strtolower($host) . ($port !== null ? ':' . $port : '');
    }
}

if (!function_exists('paymentSchoolSalesSellingEnabled')) {
    /** Cashier School Sales is fail-closed; only normalized exact "true" enables it. */
    function paymentSchoolSalesSellingEnabled(): bool
    {
        return strtolower(trim((string) sms2_env('PAYMENT_SCHOOL_SALES_SELLING_ENABLED', ''))) === 'true';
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

/**
 * Module registry — drives sidebar navigation and subsystem index cards.
 * slug: URL-safe filename (without .php)
 */
$MODULES = [
    'enrollment' => [
        'label' => 'Enrollment Management',
        'icon'  => 'fa-user-graduate',
        'groups' => [
            'Registration' => [
                'online-pre-registration',
                'document-upload-portal',
                'enrollment-validation',
            ],
            'Student Assignment' => [
                'id-number-generation',
                'grade-level-assignment',
                'auto-section-assignment',
            ],
            'Queue & Waitlist' => [
                'waiting-list-queue',
                'cross-enrollment-checker',
            ],
            'Communication' => [
                'parent-notification',
            ],
            'Reports' => [
                'enrollment-dashboard',
            ],
        ],
        'pages' => [
            ['slug' => 'online-pre-registration', 'title' => 'Online Pre-registration'],
            ['slug' => 'document-upload-portal', 'title' => 'Document Upload Portal'],
            ['slug' => 'enrollment-validation', 'title' => 'Enrollment Validation'],
            ['slug' => 'id-number-generation', 'title' => 'ID Number Generation'],
            ['slug' => 'grade-level-assignment', 'title' => 'Grade Level Assignment'],
            ['slug' => 'waiting-list-queue', 'title' => 'Waiting List Queue'],
            ['slug' => 'cross-enrollment-checker', 'title' => 'Cross-enrollment Checker'],
            ['slug' => 'auto-section-assignment', 'title' => 'Auto Section Assignment'],
            ['slug' => 'parent-notification', 'title' => 'Parent Notification'],
            ['slug' => 'enrollment-dashboard', 'title' => 'Enrollment Dashboard'],
        ],
    ],
    'registrar' => [
        'label' => 'Registrar',
        'icon'  => 'fa-folder-open',
        'groups' => [
            'Student Records' => [
                'student-information-system',
                'persona-file-database',
                'guardian-emergency-contact',
                'academic-history',
            ],
            'Health & Compliance' => [
                'health-record-log',
                'rfid-qr-code-integration',
            ],
            'Documents & ID' => [
                'student-id-generation',
                'document-requests',
                'transcript-management',
            ],
            'Digital Files' => [
                'student-status-tracker',
                'digital-file-storage',
            ],
        ],
        'pages' => [
            ['slug' => 'student-information-system', 'title' => 'Student Information System'],
            ['slug' => 'persona-file-database', 'title' => 'Persona File Database'],
            ['slug' => 'guardian-emergency-contact', 'title' => 'Guardian & Emergency Contact'],
            ['slug' => 'academic-history', 'title' => 'Academic History'],
            ['slug' => 'health-record-log', 'title' => 'Health Record Log'],
            ['slug' => 'rfid-qr-code-integration', 'title' => 'RFID/QR Code Integration'],
            ['slug' => 'student-id-generation', 'title' => 'Student ID Generation'],
            ['slug' => 'document-requests', 'title' => 'Document Requests'],
            ['slug' => 'student-status-tracker', 'title' => 'Student Status Tracker'],
            ['slug' => 'digital-file-storage', 'title' => 'Digital File Storage'],
            ['slug' => 'transcript-management', 'title' => 'Transcript Management'],
        ],
    ],
    'curriculum' => [
        'label' => 'Curriculum & Subject Management',
        'icon'  => 'fa-book',
        'groups' => [
            'Curriculum Setup' => [
                'curriculum-builder',
                'subject-mapping',
                'pre-requisite-configuration',
                'electives-manager',
                'academic-strand-assignment',
            ],
            'Subject Management' => [
                'subject-offering-history',
                'subject-equivalency-tool',
                'grade-weighting-setup',
            ],
            'Validation & Export' => [
                'ched-deped-validator',
                'curriculum-export-tool',
            ],
        ],
        'pages' => [
            ['slug' => 'curriculum-builder', 'title' => 'Curriculum Builder'],
            ['slug' => 'subject-mapping', 'title' => 'Subject Mapping'],
            ['slug' => 'pre-requisite-configuration', 'title' => 'Pre-requisite Configuration'],
            ['slug' => 'electives-manager', 'title' => 'Electives Manager'],
            ['slug' => 'academic-strand-assignment', 'title' => 'Academic Strand Assignment'],
            ['slug' => 'subject-offering-history', 'title' => 'Subject Offering History'],
            ['slug' => 'subject-equivalency-tool', 'title' => 'Subject Equivalency Tool'],
            ['slug' => 'grade-weighting-setup', 'title' => 'Grade Weighting Setup'],
            ['slug' => 'ched-deped-validator', 'title' => 'CHED/DepEd Validator'],
            ['slug' => 'curriculum-export-tool', 'title' => 'Curriculum Export Tool'],
        ],
    ],
    'accreditation' => [
        'label' => 'Accreditation Management',
        'icon'  => 'fa-award',
        'groups' => [
            'Documents & Reports' => [
                'accreditation-document-repository',
                'self-assessment-report-builder',
            ],
            'Compliance & Tracking' => [
                'compliance-matrix-criteria-tracking',
                'program-accreditation-tracker',
                'faculty-staff-qualification-tracking',
                'physical-facilities-monitoring',
            ],
            'Quality Audits' => [
                'internal-quality-audit-scheduler',
                'continuous-improvement-action-planning',
            ],
            'Accreditation Visits' => [
                'accreditation-visit-management',
            ],
            'Reports' => [
                'accreditation-reports-analytics',
            ],
        ],
        'pages' => [
            ['slug' => 'accreditation-document-repository', 'title' => 'Accreditation Document Repository'],
            ['slug' => 'self-assessment-report-builder', 'title' => 'Self Assessment Report Builder'],
            ['slug' => 'compliance-matrix-criteria-tracking', 'title' => 'Compliance Matrix & Criteria Tracking'],
            ['slug' => 'internal-quality-audit-scheduler', 'title' => 'Internal Quality Audit Scheduler'],
            ['slug' => 'accreditation-visit-management', 'title' => 'Accreditation Visit Management'],
            ['slug' => 'program-accreditation-tracker', 'title' => 'Program Accreditation Tracker'],
            ['slug' => 'faculty-staff-qualification-tracking', 'title' => 'Faculty & Staff Qualification Tracking'],
            ['slug' => 'physical-facilities-monitoring', 'title' => 'Physical Facilities Monitoring'],
            ['slug' => 'continuous-improvement-action-planning', 'title' => 'Continuous Improvement Action Planning'],
            ['slug' => 'accreditation-reports-analytics', 'title' => 'Accreditation Reports & Analytics'],
        ],
    ],
    'payment' => [
        'label' => 'Payment Management',
        'icon'  => 'fa-credit-card',
        'groups' => [
            'ACCOUNTING PORTAL' => [
                'accounting/student-billing-invoicing',
                'accounting/discount-scholarship-application',
                'accounting/payment-history-ledger-system',
                'accounting/payment-concern-portal',
                'accounting/bank-reconciliation',
                'accounting/collection-reporting-analytics',
            ],
            'ACCOUNTING ADMIN PORTAL' => [
                'accounting_admin/dashboard',
                'accounting/fee-setup-configuration',
                'accounting_admin/managed-bulk-approval',
                'accounting/payment-history-ledger-system',
                'accounting/bank-reconciliation',
                'accounting/collection-reporting-analytics',
                'accounting_admin/school-sales-catalog',
            ],
            'CASHIER PORTAL' => [
                'cashier/payment-collection-portal',
                'cashier/dashboard',
                'cashier/walk-in-transaction-history',
            ],
            'MIS ADMIN' => ['mis_admin/payment-user-management', 'mis_admin/roles-permissions'],
            'Integrations' => [
                'mis_admin/online-payment-integration',
                'mis_admin/google-ocr-integration',
            ],
            'Security' => ['mis_admin/security-monitoring'],
        ],
        'pages' => [
            // Accounting / Cashier Pages
            ['slug' => 'accounting/dashboard', 'title' => 'Dashboard', 'permission' => 'billing.individual.process'],
            ['slug' => 'accounting_admin/dashboard', 'title' => 'Dashboard', 'permission' => 'billing.bulk.approve'],
            ['slug' => 'accounting/fee-setup-configuration', 'title' => 'Fee Setup & Configuration', 'permission' => 'fee.view'],
            ['slug' => 'accounting/student-billing-invoicing', 'title' => 'Student Billing & Invoicing', 'permission' => 'billing.individual.process'],
            ['slug' => 'cashier/payment-collection-portal', 'title' => 'Payment Collection Portal', 'permission' => 'payment.collection'],
            ['slug' => 'cashier/dashboard', 'title' => 'Dashboard', 'permission' => 'payment.cashier_dashboard'],
            ...(paymentSchoolSalesSellingEnabled() ? [['slug' => 'cashier/school-sales', 'title' => 'School Sales', 'permission' => 'payment.school_sales']] : []),
            ['slug' => 'accounting/discount-scholarship-application', 'title' => 'Discount & Scholarship', 'permission' => 'payment.discount'],
            ['slug' => 'accounting/payment-history-ledger-system', 'title' => 'Payment History & Ledger', 'permission' => 'ledger.view'],
            ['slug' => 'accounting/collection-reporting-analytics', 'title' => 'Collection & Analytics', 'permission' => 'report.view'],
            ['slug' => 'accounting_admin/managed-bulk-approval', 'title' => 'Managed Bulk Run Approval', 'permission' => 'billing.bulk.approve'],
            ['slug' => 'accounting_admin/school-sales-catalog', 'title' => 'School Sales Catalog', 'permission' => 'school_sales.catalog.view'],
            ['slug' => 'accounting/payment-concern-portal', 'title' => 'Payment Concern Review', 'permission' => 'payment.concern.view'],
            ['slug' => 'accounting/bank-reconciliation', 'title' => 'AUB Bank Reconciliation', 'permission' => 'payment.reconciliation.view'],
            ['slug' => 'cashier/walk-in-transaction-history', 'title' => 'Transactions', 'permission' => 'payment.walkin_history'],
            
            ['slug' => 'mis_admin/dashboard', 'title' => 'Dashboard', 'permission' => 'payment.mis_overview'],
            ['slug' => 'mis_admin/security-monitoring', 'title' => 'Security Monitoring', 'permission' => 'payment.security.view'],
            ['slug' => 'mis_admin/payment-user-management', 'title' => 'Payment Users', 'permission' => 'payment_users.view'],
            ['slug' => 'mis_admin/roles-permissions', 'title' => 'Roles & Permissions', 'permission' => 'payment.permissions.manage'],
            ['slug' => 'mis_admin/online-payment-integration', 'title' => 'PayMongo Integration', 'permission' => 'integration.paymongo.manage'],
            ['slug' => 'mis_admin/google-ocr-integration', 'title' => 'Google OCR Integration', 'permission' => 'integration.ocr.manage'],
        ],
    ],
    'faculty' => [
        'label' => 'Faculty Management',
        'icon'  => 'fa-chalkboard-teacher',
        'groups' => [
            'Faculty Profiles' => [
                'faculty-profile',
                'faculty-directory',
                'teaching-history',
            ],
            'Schedule & Load' => [
                'subject-load-tracker',
                'schedule-assignment',
                'attendance-monitoring',
            ],
            'Leave & Payroll' => [
                'leave-application-approval',
                'salary-grade-payroll-setup',
            ],
            'Evaluation & Clearance' => [
                'evaluation-summary',
                'clearance-system',
            ],
        ],
        'pages' => [
            ['slug' => 'faculty-profile', 'title' => 'Faculty Profile'],
            ['slug' => 'subject-load-tracker', 'title' => 'Subject Load Tracker'],
            ['slug' => 'schedule-assignment', 'title' => 'Schedule Assignment'],
            ['slug' => 'attendance-monitoring', 'title' => 'Attendance Monitoring'],
            ['slug' => 'leave-application-approval', 'title' => 'Leave Application & Approval'],
            ['slug' => 'salary-grade-payroll-setup', 'title' => 'Salary Grade & Payroll Setup'],
            ['slug' => 'teaching-history', 'title' => 'Teaching History'],
            ['slug' => 'clearance-system', 'title' => 'Clearance System'],
            ['slug' => 'evaluation-summary', 'title' => 'Evaluation Summary'],
            ['slug' => 'faculty-directory', 'title' => 'Faculty Directory'],
        ],
    ],
    'scheduling' => [
        'label' => 'Class Schedule',
        'icon'  => 'fa-calendar-alt',
        'groups' => [
            'Schedule Setup' => [
                'section-assignment-tool',
                'teacher-schedule-mapping',
                'special-class-scheduler',
                'exam-timetable-generator',
            ],
            'Conflict & Rooms' => [
                'conflict-checker',
                'room-availability-checker',
                'substitute-assignment-tracker',
            ],
            'Tools & Integration' => [
                'schedule-cloning-tool',
                'time-block-generator',
                'calendar-integration',
            ],
        ],
        'pages' => [
            ['slug' => 'section-assignment-tool', 'title' => 'Section Assignment Tool'],
            ['slug' => 'teacher-schedule-mapping', 'title' => 'Teacher Schedule Mapping'],
            ['slug' => 'conflict-checker', 'title' => 'Conflict Checker'],
            ['slug' => 'exam-timetable-generator', 'title' => 'Exam Timetable Generator'],
            ['slug' => 'substitute-assignment-tracker', 'title' => 'Substitute Assignment Tracker'],
            ['slug' => 'special-class-scheduler', 'title' => 'Special Class Scheduler'],
            ['slug' => 'room-availability-checker', 'title' => 'Room Availability Checker'],
            ['slug' => 'schedule-cloning-tool', 'title' => 'Schedule Cloning Tool'],
            ['slug' => 'time-block-generator', 'title' => 'Time Block Generator'],
            ['slug' => 'calendar-integration', 'title' => 'Calendar Integration'],
        ],
    ],
    'cocurricular' => [
        'label' => 'Co-Curricular',
        'icon'  => 'fa-users',
        'groups' => [
            'Clubs & Membership' => [
                'club-registration-portal',
                'student-club-membership',
                'club-officer-elections',
                'club-directory',
            ],
            'Events & Activities' => [
                'event-activity-logs',
                'attendance-tracker',
                'club-achievement-records',
                'inter-school-communication',
            ],
            'Budget & Volunteering' => [
                'budget-requests',
                'volunteer-hour-tracking',
            ],
        ],
        'pages' => [
            ['slug' => 'club-registration-portal', 'title' => 'Club Registration Portal'],
            ['slug' => 'student-club-membership', 'title' => 'Student Club Membership'],
            ['slug' => 'club-officer-elections', 'title' => 'Club Officer Elections'],
            ['slug' => 'event-activity-logs', 'title' => 'Event & Activity Logs'],
            ['slug' => 'attendance-tracker', 'title' => 'Attendance Tracker'],
            ['slug' => 'club-achievement-records', 'title' => 'Club Achievement Records'],
            ['slug' => 'budget-requests', 'title' => 'Budget Requests'],
            ['slug' => 'inter-school-communication', 'title' => 'Inter-school Communication'],
            ['slug' => 'volunteer-hour-tracking', 'title' => 'Volunteer Hour Tracking'],
            ['slug' => 'club-directory', 'title' => 'Club Directory'],
        ],
    ],
    'lms' => [
        'label' => 'Online Learning & LMS',
        'icon'  => 'fa-laptop',
        'groups' => [
            'Class & Materials' => [
                'class-portal',
                'lesson-material-upload',
                'multimedia-support',
                'virtual-classroom-integration',
            ],
            'Assessments' => [
                'assignment-submission',
                'online-quiz',
                'grading-integration',
                'feedback-comments',
            ],
            'Tracking & Analytics' => [
                'module-completion-tracking',
                'lms-analytics',
            ],
        ],
        'pages' => [
            ['slug' => 'class-portal', 'title' => 'Class Portal'],
            ['slug' => 'lesson-material-upload', 'title' => 'Lesson Material Upload'],
            ['slug' => 'assignment-submission', 'title' => 'Assignment Submission'],
            ['slug' => 'online-quiz', 'title' => 'Online Quiz'],
            ['slug' => 'virtual-classroom-integration', 'title' => 'Virtual Classroom Integration'],
            ['slug' => 'grading-integration', 'title' => 'Grading Integration'],
            ['slug' => 'feedback-comments', 'title' => 'Feedback & Comments'],
            ['slug' => 'module-completion-tracking', 'title' => 'Module Completion Tracking'],
            ['slug' => 'multimedia-support', 'title' => 'Multimedia Support'],
            ['slug' => 'lms-analytics', 'title' => 'LMS Analytics'],
        ],
    ],
    'crad' => [
        'label' => 'CRAD',
        'icon'  => 'fa-flask',
        'groups' => [
            'Research Proposal' => [
                'register-proposal',
                'research-group-number',
            ],
            'Research Management' => [
                'research-coordinator-management',
                'research-defense-scheduling',
                'capstone-group-student-registry',
            ],
            'Core System' => [
                'dashboard-analytics',
                'grant-opportunities',
                'proposals-applications',
            ],
            'Research Documents' => [
                'documentation-publication-management',
            ],
            'Reports' => [
                'research-analytics-reporting',
            ],
        ],
        'pages' => [
            ['slug' => 'register-proposal', 'title' => 'Register Proposal'],
            ['slug' => 'research-group-number', 'title' => 'Research Group Number'],
            ['slug' => 'adviser-panel-assignment', 'title' => 'Record Adviser/Panel Assignment'],
            ['slug' => 'research-coordinator-management', 'title' => 'Research Coordinator Management'],
            ['slug' => 'capstone-group-student-registry', 'title' => 'Capstone Group/Student Registry'],
            ['slug' => 'research-defense-scheduling', 'title' => 'Research Defense Scheduling'],
            ['slug' => 'dashboard-analytics', 'title' => 'Dashboard & Analytics'],
            ['slug' => 'grant-opportunities', 'title' => 'Grant Opportunities'],
            ['slug' => 'proposals-applications', 'title' => 'Proposals & Applications'],
            ['slug' => 'documentation-publication-management', 'title' => 'Documentation & Publication Management'],
            ['slug' => 'research-analytics-reporting', 'title' => 'Research Analytics & Reporting'],
        ],
    ],
    'reports-analytics' => [
        'label' => 'Reports & Analytics',
        'icon'  => 'fa-chart-bar',
        'pages' => [
            // Pages are filtered per role via includes/reports-catalog.php
            ['slug' => 'performance-trends', 'title' => 'Performance Trends'],
            ['slug' => 'export-center', 'title' => 'Export Center'],
            ['slug' => 'enrollment-analytics', 'title' => 'Enrollment Analytics'],
            ['slug' => 'student-records-report', 'title' => 'Student Records Report'],
            ['slug' => 'document-release-analytics', 'title' => 'Document Release Analytics'],
            ['slug' => 'curriculum-analytics', 'title' => 'Curriculum Analytics'],
            ['slug' => 'class-schedule-analytics', 'title' => 'Class Schedule Analytics'],
            ['slug' => 'research-proposal-analytics', 'title' => 'Research Proposal Analytics'],
            ['slug' => 'adviser-grants-report', 'title' => 'Adviser & Grants Report'],
            ['slug' => 'publication-repository-report', 'title' => 'Publication & Repository Report'],
            ['slug' => 'collections-analytics', 'title' => 'Collections Analytics'],
            ['slug' => 'receivables-report', 'title' => 'Receivables Report'],
            ['slug' => 'faculty-load-report', 'title' => 'Faculty Load Report'],
            ['slug' => 'leave-evaluation-analytics', 'title' => 'Leave & Evaluation Analytics'],
            ['slug' => 'lms-engagement-report', 'title' => 'LMS Engagement Report'],
            ['slug' => 'module-completion-analytics', 'title' => 'Module Completion Analytics'],
            ['slug' => 'club-activity-report', 'title' => 'Club & Activity Report'],
            ['slug' => 'volunteer-budget-analytics', 'title' => 'Volunteer & Budget Analytics'],
            ['slug' => 'accreditation-compliance-report', 'title' => 'Accreditation Compliance Report'],
            ['slug' => 'audit-findings-analytics', 'title' => 'Audit Findings Analytics'],
        ],
    ],

    // ── Research Grant (CRAD Officer – grant management view) ───────────────
    'crad_grant' => [
        'label' => 'Research Grant',
        'icon'  => 'fa-hand-holding-usd',
        'groups' => [
            'Grant Management' => [
                'grant-opportunities',
                'post-publish-grant-call',
                'grant-applications',
            ],
            'Proposal Evaluation' => [
                'for-evaluation',
                'evaluation-scoring',
                'evaluation-history',
            ],
            'Approval Workflow' => [
                'pending-approvals',
                'approval-status',
                'approval-history',
            ],
            'Funding Management' => [
                'approved-funded',
                'fund-release',
                'disbursement-records',
                'funding-status',
            ],
            'Research Monitoring' => [
                'funded-research',
                'project-milestones',
                'progress-tracking',
            ],
            'Research Output' => [
                'final-outputs',
                'publications',
                'publications-ip-repository',
            ],
            'Reports' => [
                'grant-reports',
                'funding-reports',
                'research-analytics',
            ],
        ],
        'pages' => [
            ['slug' => 'grant-opportunities',       'title' => 'Grant Opportunities'],
            ['slug' => 'post-publish-grant-call',   'title' => 'Post / Publish Grant Call'],
            ['slug' => 'grant-applications',        'title' => 'Grant Applications'],
            ['slug' => 'for-evaluation',            'title' => 'For Evaluation'],
            ['slug' => 'evaluation-scoring',        'title' => 'Evaluation & Scoring'],
            ['slug' => 'evaluation-history',        'title' => 'Evaluation History'],
            ['slug' => 'pending-approvals',         'title' => 'Pending Approvals'],
            ['slug' => 'approval-status',           'title' => 'Approval Status'],
            ['slug' => 'approval-history',          'title' => 'Approval History'],
            ['slug' => 'approved-funded',           'title' => 'Approved & Funded'],
            ['slug' => 'fund-release',              'title' => 'Fund Release'],
            ['slug' => 'disbursement-records',      'title' => 'Disbursement Records'],
            ['slug' => 'funding-status',            'title' => 'Funding Status'],
            ['slug' => 'funded-research',           'title' => 'Funded Research'],
            ['slug' => 'project-milestones',        'title' => 'Project Milestones'],
            ['slug' => 'progress-tracking',         'title' => 'Progress Tracking'],
            ['slug' => 'final-outputs',             'title' => 'Final Outputs'],
            ['slug' => 'publications',              'title' => 'Publications'],
            ['slug' => 'publications-ip-repository','title' => 'Publications & IP Repository'],
            ['slug' => 'grant-reports',             'title' => 'Grant Reports'],
            ['slug' => 'funding-reports',           'title' => 'Funding Reports'],
            ['slug' => 'research-analytics',        'title' => 'Research Analytics'],
        ],
    ],

    // ── Superadmin only ──────────────────────────────────────────────────────
    'user-management' => [
        'label' => 'User Management',
        'icon'  => 'fa-users-cog',
        'groups' => [
            'Accounts & Roles' => [
                'user-accounts',
                'role-permissions',
            ],
            'Security' => [
                'module-security',
            ],
            'Monitoring' => [
                'activity-logs',
            ],
            'Settings' => [
                'system-settings',
            ],
        ],
        'pages' => [
            ['slug' => 'user-accounts',    'title' => 'User Accounts'],
            ['slug' => 'role-permissions', 'title' => 'Role & Permissions'],
            ['slug' => 'module-security',  'title' => 'Module Security'],
            ['slug' => 'activity-logs',    'title' => 'Activity Logs'],
            ['slug' => 'system-settings',  'title' => 'System Settings'],
        ],
    ],
];
