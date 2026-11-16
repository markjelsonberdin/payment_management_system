-- Q1-b: Core password_history table (main 986c648 relies on it). PREFLIGHT. READ ONLY.
-- CORE DATABASE ONLY (the database the app reaches through SMS2_DB_*). No USE statement:
-- run it while connected to the Core database you mean to check.
-- Target checked locally: MariaDB 10.4.32 (XAMPP). Needs a MariaDB 11.8 check before production.
-- Production: Core owner's change, with approval (CLAUDE.md section 11). Never run it against a Payment database.

-- 1. Which database and server is this?
SELECT DATABASE() AS connected_database, VERSION() AS server_version, @@SESSION.sql_mode AS session_sql_mode;

-- 2. This must be a Core database: the users table must exist (password_history.user_id refers to users.id).
SELECT COUNT(*) AS users_table_present
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users';

-- 3. A Payment database has billing tables. Expected 0 here; anything else means the wrong database.
SELECT COUNT(*) AS payment_tables_present_must_be_0
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('billing', 'payments', 'payment_allocations');

-- 4. Expected before the migration: 0 (the table is created only if missing).
--    If it is 1, compare its columns with the migration before going on; the migration will not change it.
SELECT COUNT(*) AS password_history_present
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_history';

-- 5. users.id type (the history keeps user_id INT UNSIGNED to match).
SELECT COLUMN_NAME, COLUMN_TYPE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'id';
