-- ============================================================================
-- SMS2 Payment Management System — Phase 14 Stage E: Fee Setup Hardening
-- Target DB: `payment_db` (HostForge Production: `hf_db_bfim0j6t`)
-- Engine: MariaDB 11.8.8 (strictly additive, zero destructive statements, 100% idempotent)
--
-- IMPORTANT:
--   - Do NOT include a `USE` statement (works on any target database name).
--   - When importing in HostForge phpMyAdmin, keep "Empty the database first" UNCHECKED.
--   - Safe to re-run multiple times with zero data loss.
--   - Batch A seeds the singleton `academic_calendar_lock` row (`lock_id = 1`).
--   - Batch B adds `fee_catalog_groups.billing_basis` + deterministic Tuition backfill.
--
-- PRE-FLIGHT TUITION AUDIT (Run read-only BEFORE importing on Staging/Production):
--   SELECT fee_catalog_group_id, group_code, category_code, group_name,
--          excluded_from_enrollment_priority, status
--   FROM fee_catalog_groups
--   WHERE excluded_from_enrollment_priority = 1
--      OR LOWER(group_name) LIKE '%tuition%'
--   ORDER BY status, fee_catalog_group_id;
-- ============================================================================

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

-- C-2: Ensure singleton lock row exists for AcademicTermService (`SELECT ... FOR UPDATE`)
INSERT IGNORE INTO `academic_calendar_lock` (`lock_id`) VALUES (1);

-- H-4 (Option B1): Separate billing eligibility (`billing_basis`) from enrollment payment priority
ALTER TABLE `fee_catalog_groups`
  ADD COLUMN IF NOT EXISTS `billing_basis` ENUM('FIXED','PER_UNIT') NOT NULL DEFAULT 'FIXED'
  AFTER `excluded_from_enrollment_priority`;

-- Deterministic backfill: preserve PER_UNIT deferral only for existing Tuition groups
-- that were previously flagged excluded_from_enrollment_priority = 1.
UPDATE `fee_catalog_groups`
SET `billing_basis` = 'PER_UNIT'
WHERE `billing_basis` = 'FIXED'
  AND `excluded_from_enrollment_priority` = 1
  AND LOWER(TRIM(`group_name`)) LIKE '%tuition%';
