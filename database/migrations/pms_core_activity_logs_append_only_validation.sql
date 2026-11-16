-- Q1-b: append-only triggers on Core activity_logs. VALIDATION. READ ONLY. Every row must say PASS.
-- CORE DATABASE ONLY. No USE statement.
-- The behaviour (UPDATE and DELETE refused with SQLSTATE 45000, INSERT allowed) is also proven inside a
-- rolled-back transaction by the Q1-b report run; it is not repeated here so this file never writes.

SELECT 'trg_activity_logs_no_update: BEFORE UPDATE on activity_logs' AS check_name,
       IF(COUNT(*) = 1, 'PASS', 'FAIL') AS result
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'trg_activity_logs_no_update'
  AND EVENT_OBJECT_TABLE = 'activity_logs' AND EVENT_MANIPULATION = 'UPDATE' AND ACTION_TIMING = 'BEFORE'
UNION ALL
SELECT 'trg_activity_logs_no_delete: BEFORE DELETE on activity_logs',
       IF(COUNT(*) = 1, 'PASS', 'FAIL')
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'trg_activity_logs_no_delete'
  AND EVENT_OBJECT_TABLE = 'activity_logs' AND EVENT_MANIPULATION = 'DELETE' AND ACTION_TIMING = 'BEFORE'
UNION ALL
SELECT 'both triggers signal SQLSTATE 45000',
       IF(SUM(ACTION_STATEMENT LIKE '%SIGNAL SQLSTATE ''45000''%') = 2, 'PASS', 'FAIL')
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME IN ('trg_activity_logs_no_update', 'trg_activity_logs_no_delete')
UNION ALL
SELECT 'no INSERT trigger was added (logging still works)',
       IF(COUNT(*) = 0, 'PASS', 'FAIL')
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'activity_logs' AND EVENT_MANIPULATION = 'INSERT';
