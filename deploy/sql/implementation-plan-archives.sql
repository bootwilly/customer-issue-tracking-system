-- Run in the CITS database after the implementation plan module migration.
CREATE TABLE IF NOT EXISTS plan_archives (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    plan_id BIGINT UNSIGNED NOT NULL,
    archived_by BIGINT UNSIGNED NOT NULL,
    archived_at DATETIME NOT NULL,
    restored_by BIGINT UNSIGNED NULL,
    restored_at DATETIME NULL,
    restore_reason TEXT NULL,
    INDEX plan_archives_plan_id_restored_at_index (plan_id, restored_at),
    FOREIGN KEY (plan_id) REFERENCES implementation_plans(id),
    FOREIGN KEY (archived_by) REFERENCES users(id),
    FOREIGN KEY (restored_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO migrations (migration, batch)
SELECT '2026_12_06_000200_create_plan_archives', (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations)
WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_06_000200_create_plan_archives');
