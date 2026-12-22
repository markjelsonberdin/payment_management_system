-- Q1-b: append-only triggers on Core activity_logs (main c2cbde0 relies on them). PREFLIGHT. READ ONLY.
-- The migration itself is main's file database/pms_core_audit_append_only.sql (used as is, not copied).
-- CORE DATABASE ONLY. No USE statement. Target checked locally: MariaDB 10.4.32. Needs a 11.8 check
-- before production. Production: Core owner, with approval.

-- 1. Which database and server is this? Binary logging matters for CREATE TRIGGER privileges.
SELECT DATABASE() AS connected_database, VERSION() AS server_version, @@GLOBAL.log_bin AS binary_logging,
       @@GLOBAL.log_bin_trust_function_creators AS trust_function_creators;

-- 2. activity_logs must exist; a Payment database must not be targeted.
SELECT COUNT(*) AS activity_logs_present
FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_logs';
SELECT COUNT(*) AS payment_tables_present_must_be_0
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('billing', 'payments', 'payment_allocations');

-- 3. Expected before the migration: no triggers with these names, and no other UPDATE/DELETE triggers
--    on activity_logs (CREATE TRIGGER fails if the name exists; MariaDB 10.4 allows several per event).
SELECT TRIGGER_NAME, EVENT_MANIPULATION, ACTION_TIMING
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'activity_logs';

-- 4. Impact: after the migration nothing can UPDATE or DELETE activity_logs through normal SQL,
--    including the application account and any cleanup script. Rows that exist today stay as they are.
SELECT COUNT(*) AS activity_log_rows, MIN(id) AS first_id, MAX(id) AS last_id FROM activity_logs;

-- 5. The connected account needs the TRIGGER privilege on this database.
SHOW GRANTS FOR CURRENT_USER();
