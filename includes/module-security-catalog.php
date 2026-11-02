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
    ];
}

function smsModuleSecurityInfo(string $moduleKey): ?array
{
    $catalog = smsModuleSecurityCatalog();
    return $catalog[$moduleKey] ?? null;
}
