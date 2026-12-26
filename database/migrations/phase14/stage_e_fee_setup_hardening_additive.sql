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
--     Batch B will append `fee_catalog_groups.billing_basis` additive DDL + Tuition backfill.
-- ============================================================================

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

-- C-2: Ensure singleton lock row exists for AcademicTermService (`SELECT ... FOR UPDATE`)
INSERT IGNORE INTO `academic_calendar_lock` (`lock_id`) VALUES (1);
