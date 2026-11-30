-- Run with the CITS database selected (phpMyAdmin: pick it in the left panel first).
CREATE TABLE IF NOT EXISTS plan_schedule_changes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    plan_id BIGINT UNSIGNED NOT NULL,
    changed_by BIGINT UNSIGNED NOT NULL,
    changed_at DATETIME NOT NULL,
    reason TEXT NULL,
    changes JSON NOT NULL,
    FOREIGN KEY (plan_id) REFERENCES implementation_plans(id),
    FOREIGN KEY (changed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO migrations (migration, batch)
SELECT '2026_12_06_000300_create_plan_schedule_changes', (SELECT COALESCE(MAX(batch),0)+1 FROM migrations)
WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration='2026_12_06_000300_create_plan_schedule_changes');
