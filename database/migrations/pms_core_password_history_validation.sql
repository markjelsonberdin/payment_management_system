-- Q1-b: Core password_history table. VALIDATION. READ ONLY. Every row must say PASS.
-- CORE DATABASE ONLY. No USE statement.

SELECT 'password_history exists, InnoDB, utf8mb4_unicode_ci' AS check_name,
       IF(COUNT(*) = 1, 'PASS', 'FAIL') AS result
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_history'
  AND ENGINE = 'InnoDB' AND TABLE_COLLATION = 'utf8mb4_unicode_ci'
UNION ALL
SELECT 'columns match pms_core_schema.sql (4, in order, NOT NULL)',
       IF(GROUP_CONCAT(CONCAT(COLUMN_NAME, ':', COLUMN_TYPE, ':', IS_NULLABLE) ORDER BY ORDINAL_POSITION SEPARATOR ',')
          = 'id:bigint(20) unsigned:NO,user_id:int(10) unsigned:NO,password_hash:varchar(255):NO,created_at:datetime:NO', 'PASS', 'FAIL')
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_history'
UNION ALL
SELECT 'primary key on id',
       IF(GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) = 'id', 'PASS', 'FAIL')
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_history' AND INDEX_NAME = 'PRIMARY'
UNION ALL
SELECT 'index idx_password_history_user (user_id, id)',
       IF(GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) = 'user_id,id', 'PASS', 'FAIL')
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_history' AND INDEX_NAME = 'idx_password_history_user'
UNION ALL
SELECT 'not a Payment database',
       IF(COUNT(*) = 0, 'PASS', 'FAIL')
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('billing', 'payments', 'payment_allocations');
