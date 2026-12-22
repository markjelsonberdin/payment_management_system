-- Q1-b: Core password_history table. ROLLBACK.
-- CORE DATABASE ONLY. No USE statement.
--
-- WARNING: main's login code (986c648) writes and reads this table. Remove it only together with a
-- code rollback to a version before 986c648, otherwise password changes fail.
-- The rows are password hashes kept to block reuse; dropping them loses that history. Back up first.
--
-- Step 1 (read only): how many rows would be lost?
SELECT COUNT(*) AS password_history_rows FROM password_history;

-- Step 2: only after the code rollback and a backup, remove the table.
DROP TABLE IF EXISTS `password_history`;
