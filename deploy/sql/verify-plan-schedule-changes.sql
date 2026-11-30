-- Expected before first deployment: 1 | 6 | 2 | 1 | 0.
SELECT
 (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='plan_schedule_changes' AND ENGINE='InnoDB') AS innodb_table,
 (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='plan_schedule_changes' AND (
     (COLUMN_NAME='id' AND COLUMN_TYPE LIKE '%unsigned' AND DATA_TYPE='bigint' AND COLUMN_KEY='PRI' AND EXTRA LIKE '%auto_increment%') OR
     (COLUMN_NAME IN ('plan_id','changed_by') AND DATA_TYPE='bigint' AND COLUMN_TYPE LIKE '%unsigned' AND IS_NULLABLE='NO') OR
     (COLUMN_NAME='changed_at' AND DATA_TYPE='datetime' AND IS_NULLABLE='NO') OR
     (COLUMN_NAME='reason' AND DATA_TYPE='text' AND IS_NULLABLE='YES') OR
     (COLUMN_NAME='changes' AND DATA_TYPE IN ('json','longtext') AND IS_NULLABLE='NO')
   )) AS matched_columns,
 (SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='plan_schedule_changes' AND REFERENCED_TABLE_SCHEMA=TABLE_SCHEMA AND REFERENCED_COLUMN_NAME='id'
    AND ((COLUMN_NAME='plan_id' AND REFERENCED_TABLE_NAME='implementation_plans') OR
         (COLUMN_NAME='changed_by' AND REFERENCED_TABLE_NAME='users'))) AS foreign_keys_matched,
 (SELECT COUNT(*) FROM migrations WHERE migration='2026_12_06_000300_create_plan_schedule_changes') AS migration_rows,
 (SELECT COUNT(*) FROM plan_schedule_changes) AS history_rows;
