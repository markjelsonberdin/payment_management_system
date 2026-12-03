<?php
declare(strict_types=1);

/**
 * FS-T14 / FT-1: a schedule group is never a legacy category, including Tuition (legacy id 1).
 * Cashier and the unused legacy online category validator share this distinction.
 * Legacy items retain fees.category_id; schedule items always expose NULL.
 */
final class PublishedBillingCategoryMap
{
    public static function sql(): string
    {
        return 'CASE WHEN bi.fee_group_version_id IS NOT NULL THEN NULL ELSE f.category_id END';
    }
}
