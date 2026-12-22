-- Q1-b: append-only triggers on Core activity_logs. ROLLBACK.
-- CORE DATABASE ONLY. No USE statement.
-- WARNING: this makes the audit trail editable again. main's MIS Admin audit view (c2cbde0) and
-- database/README.txt assume activity_logs is append-only. Use only with the owner's approval.
DROP TRIGGER IF EXISTS `trg_activity_logs_no_update`;
DROP TRIGGER IF EXISTS `trg_activity_logs_no_delete`;
