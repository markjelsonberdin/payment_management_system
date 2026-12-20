<?php
/**
 * Shared navigation / module page icons
 */
if (!function_exists('smsNavPageIcon')) {
    function smsNavPageIcon(string $slug): string
    {
        static $map = [
            'accounting/dashboard' => 'fa-th-large',
            'accounting_admin/dashboard' => 'fa-th-large',
            'accounting_admin/payment-fee-policy' => 'fa-percentage',
            'cashier/dashboard' => 'fa-th-large',
            'accounting/student-billing-invoicing' => 'fa-file-invoice-dollar',
            'accounting/payment-history-ledger-system' => 'fa-receipt',
            'accounting/payment-concern-portal' => 'fa-flag',
            'accounting/bank-reconciliation' => 'fa-university',
            'accounting/fee-setup-configuration' => 'fa-list-alt',
            'accounting/fee-setup' => 'fa-list-alt',
            'accounting/collection-reporting-analytics' => 'fa-chart-bar',
            'accounting_admin/school-sales-catalog' => 'fa-store',
            'cashier/payment-collection-portal' => 'fa-wallet',
            'cashier/school-sales' => 'fa-store',
            'cashier/school-sale-void-requests' => 'fa-undo-alt',
            'accounting_manager/dashboard' => 'fa-th-large',
            'accounting_manager/bulk-billing-approvals' => 'fa-check-double',
            'mis_admin/dashboard' => 'fa-th-large',
            'mis_admin/payment-user-management' => 'fa-users-cog',
            'mis_admin/online-payment-integration' => 'fa-credit-card',
            'mis_admin/google-ocr-integration' => 'fa-file-image',
            'mis_admin/security-monitoring' => 'fa-fingerprint',
            'cashier/walk-in-transaction-history' => 'fa-receipt',
            'module-security' => 'fa-lock',
            'security-settings' => 'fa-shield-alt',
        ];

        if (isset($map[$slug])) {
            return $map[$slug];
        }

        if (str_contains($slug, 'payment') || str_contains($slug, 'billing') || str_contains($slug, 'fee') || str_contains($slug, 'peso') || str_contains($slug, 'receivable') || str_contains($slug, 'penalty') || str_contains($slug, 'collection') || str_contains($slug, 'ledger')) {
            return 'fa-peso-sign';
        }
        if (str_contains($slug, 'report') || str_contains($slug, 'analytics') || str_contains($slug, 'dashboard')) {
            return 'fa-chart-bar';
        }
        if (str_contains($slug, 'schedule') || str_contains($slug, 'calendar') || str_contains($slug, 'timetable') || str_contains($slug, 'time-block')) {
            return 'fa-calendar';
        }
        if (str_contains($slug, 'upload') || str_contains($slug, 'document') || str_contains($slug, 'file') || str_contains($slug, 'repository')) {
            return 'fa-file-alt';
        }
        if (str_contains($slug, 'faculty') || str_contains($slug, 'teacher') || str_contains($slug, 'teaching') || str_contains($slug, 'evaluation')) {
            return 'fa-chalkboard-teacher';
        }
        if (str_contains($slug, 'quiz') || str_contains($slug, 'lms') || str_contains($slug, 'lesson') || str_contains($slug, 'classroom') || str_contains($slug, 'assignment') || str_contains($slug, 'module')) {
            return 'fa-laptop';
        }
        if (str_contains($slug, 'research') || str_contains($slug, 'grant') || str_contains($slug, 'proposal') || str_contains($slug, 'publication')) {
            return 'fa-flask';
        }
        if (str_contains($slug, 'club') || str_contains($slug, 'event') || str_contains($slug, 'volunteer') || str_contains($slug, 'co-curricular') || str_contains($slug, 'cocurricular')) {
            return 'fa-users';
        }
        if (str_contains($slug, 'curriculum') || str_contains($slug, 'subject') || str_contains($slug, 'elective') || str_contains($slug, 'prerequisite') || str_contains($slug, 'strand')) {
            return 'fa-book';
        }
        if (str_contains($slug, 'accreditation') || str_contains($slug, 'compliance') || str_contains($slug, 'audit') || str_contains($slug, 'quality')) {
            return 'fa-award';
        }
        if (str_contains($slug, 'leave') || str_contains($slug, 'attendance') || str_contains($slug, 'clearance') || str_contains($slug, 'payroll') || str_contains($slug, 'salary')) {
            return 'fa-user-clock';
        }
        if (str_contains($slug, 'room') || str_contains($slug, 'conflict') || str_contains($slug, 'section') || str_contains($slug, 'exam') || str_contains($slug, 'substitute') || str_contains($slug, 'cloning')) {
            return 'fa-calendar-check';
        }
        if (str_contains($slug, 'user') || str_contains($slug, 'account') || str_contains($slug, 'role') || str_contains($slug, 'permission') || str_contains($slug, 'activity-log') || str_contains($slug, 'system-settings')) {
            return 'fa-users-cog';
        }

        return 'fa-circle';
    }
}
