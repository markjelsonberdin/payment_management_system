-- Makes the audit trail append-only for a database that already exists.
-- pms_core_schema.sql already has these triggers, so a new database does not need this file.
-- Run only on a chosen database, after a backup, and with approval for production.
-- The account needs the TRIGGER privilege. If binary logging is on, it may also need
-- log_bin_trust_function_creators=1 or SUPER.
--
-- This blocks changes through normal SQL, including from the application account.
-- It does not stop someone with full database control, who can drop the triggers,
-- so keep database administrator access limited and keep backups elsewhere.

CREATE TRIGGER `trg_activity_logs_no_update` BEFORE UPDATE ON `activity_logs`
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activity_logs is append-only';

CREATE TRIGGER `trg_activity_logs_no_delete` BEFORE DELETE ON `activity_logs`
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activity_logs is append-only';
