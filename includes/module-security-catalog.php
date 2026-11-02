<?php
/**
 * SMS 2 – Per-module security guidance (shared catalog)
 */

declare(strict_types=1);

/**
 * Security checklist / notes for each office module.
 *
 * @return array<string, array{label:string,icon:string,summary:string,checks:list<string>,tips:list<string>}>
 */
function smsModuleSecurityCatalog(): array
{
    return [
        'payment' => [
            'label'   => 'Payment Management',
            'icon'    => 'fa-credit-card',
            'summary' => 'Financial data requires the strictest handling and audit trail.',
            'checks'  => [
                'Only finance roles can collect or adjust payments',
                'Void/adjust actions must leave an audit reason',
                'Never store card numbers in notes or uploads',
            ],
            'tips' => [
                'Change your password if you suspect account misuse',
                'Do not process payments while another user is logged in',
                'Report mismatched ledgers immediately to Super Admin',
            ],
        ],
        'user-management' => [
            'label'   => 'User Management',
            'icon'    => 'fa-users-cog',
            'summary' => 'Highest privilege area — account creation, RBAC, and audit logs.',
            'checks'  => [
                'Super Admin only',
                'Permission changes are logged',
                'Password resets for other users are admin-controlled',
            ],
            'tips' => [
                'Use a unique strong password for Super Admin',
                'Review activity logs after major access changes',
            ],
        ],
        'student_portal' => [
            'label'   => 'Student Portal',
            'icon'    => 'fa-user-graduate',
            'summary' => 'Students can only view their own records and submissions.',
            'checks'  => [
                'Your account shows only your student data',
                'Document uploads are tied to your student ID',
            ],
            'tips' => [
                'Never share your student login with classmates',
                'Change password immediately if someone else used your account',
            ],
        ],
    ];
}

function smsModuleSecurityInfo(string $moduleKey): ?array
{
    $catalog = smsModuleSecurityCatalog();
    return $catalog[$moduleKey] ?? null;
}
