-- Read-only. Expected: 1 | 7 | 1 | 3 | 1 | 0 before application deployment.
SELECT
 (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='plan_archives' AND ENGINE='InnoDB') AS innodb_table,
 (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='plan_archives' AND (
    (COLUMN_NAME='id' AND DATA_TYPE='bigint' AND COLUMN_TYPE LIKE '%unsigned' AND COLUMN_KEY='PRI' AND EXTRA LIKE '%auto_increment%') OR
    (COLUMN_NAME IN ('plan_id','archived_by','restored_by') AND DATA_TYPE='bigint' AND COLUMN_TYPE LIKE '%unsigned' AND IS_NULLABLE=IF(COLUMN_NAME='restored_by','YES','NO')) OR
    (COLUMN_NAME IN ('archived_at','restored_at') AND DATA_TYPE='datetime' AND IS_NULLABLE=IF(COLUMN_NAME='restored_at','YES','NO')) OR
    (COLUMN_NAME='restore_reason' AND DATA_TYPE='text' AND IS_NULLABLE='YES'))) AS matched_columns,
 (SELECT COUNT(*) FROM (SELECT INDEX_NAME FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='plan_archives'
  GROUP BY INDEX_NAME HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)='plan_id,restored_at') AS idx) AS lookup_index,
 (SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='plan_archives' AND REFERENCED_TABLE_SCHEMA=TABLE_SCHEMA AND REFERENCED_COLUMN_NAME='id'
  AND ((COLUMN_NAME='plan_id' AND REFERENCED_TABLE_NAME='implementation_plans') OR
       (COLUMN_NAME IN ('archived_by','restored_by') AND REFERENCED_TABLE_NAME='users'))) AS foreign_keys_matched,
 (SELECT COUNT(*) FROM migrations WHERE migration='2026_12_06_000200_create_plan_archives') AS migration_rows,
 (SELECT COUNT(*) FROM plan_archives) AS archive_history_rows;
