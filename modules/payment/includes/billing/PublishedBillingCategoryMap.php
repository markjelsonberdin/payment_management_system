<?php
declare(strict_types=1);

/**
 * FS-T13a L4 compatibility, shared by Cashier fetch and category-based online validation.
 * ACADEMIC uses legacy id 1 (handoff). NON_ACADEMIC resolves the one active category
 * labelled Non-Academic or Non-Academic Fees (spaces/hyphens ignored). Missing or
 * ambiguous reference data maps to NULL, never an arbitrary financial category.
 * Legacy items retain fees.category_id. This does not choose allocation order (FS-T14).
 */
final class PublishedBillingCategoryMap
{
    public static function sql(): string
    {
        return "CASE bi.category_code_snapshot WHEN 'ACADEMIC' THEN 1 WHEN 'NON_ACADEMIC' THEN
            (SELECT CASE WHEN COUNT(*)=1 THEN MIN(pb_category.category_id) ELSE NULL END FROM fee_categories pb_category
             WHERE pb_category.status='Active' AND LOWER(REPLACE(REPLACE(pb_category.category_name,'-',''),' ','')) IN ('nonacademic','nonacademicfees'))
            ELSE f.category_id END";
    }
}
