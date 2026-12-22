-- Q1-b: Core password_history table. MIGRATION.
-- Source of truth: database/pms_core_schema.sql (main 986c648, "block reused passwords"); the
-- definition below is copied from it unchanged so an existing Core database matches a new one.
-- Why: main's login code records each password hash here and refuses a reused password. A Core
-- database created before 986c648 does not have the table.
--
-- CORE DATABASE ONLY. No USE statement. Additive: creates one empty table and changes no existing data.
-- Safe to run again (IF NOT EXISTS). Preconditions: preflight passed; Core backup completed.
-- Applied on LOCAL dev pms_core_db only (Q1-b, 2026-11-16). Production: Core owner, with approval.
-- Needs a MariaDB 11.8 check before production.
CREATE TABLE IF NOT EXISTS `password_history` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_password_history_user` (`user_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
