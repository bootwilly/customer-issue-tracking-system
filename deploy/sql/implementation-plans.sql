-- Operator-run MariaDB upgrade for the implementation plan module.
CREATE TABLE IF NOT EXISTS implementation_plans (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    project_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(255) NOT NULL,
    request_key CHAR(36) NOT NULL,
    UNIQUE (project_id, request_key),
    buffer_days INT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    FOREIGN KEY (project_id) REFERENCES projects(id),
    FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plan_phases (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    plan_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(255) NOT NULL,
    FOREIGN KEY (plan_id) REFERENCES implementation_plans(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plan_tasks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    plan_id BIGINT UNSIGNED NOT NULL,
    phase_id BIGINT UNSIGNED NOT NULL,
    kind VARCHAR(32) NOT NULL,
    title VARCHAR(255) NOT NULL,
    owner_id BIGINT UNSIGNED NOT NULL,
    starts_on DATE NOT NULL,
    ends_on DATE NOT NULL,
    criterion TEXT NOT NULL,
    forecast_on DATE NULL,
    actual_on DATE NULL,
    risk_note TEXT NULL,
    exception_days JSON NULL,
    participation_days JSON NULL,
    FOREIGN KEY (plan_id) REFERENCES implementation_plans(id),
    FOREIGN KEY (phase_id) REFERENCES plan_phases(id),
    FOREIGN KEY (owner_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plan_dependencies (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    task_id BIGINT UNSIGNED NOT NULL,
    predecessor_id BIGINT UNSIGNED NOT NULL,
    UNIQUE (task_id, predecessor_id),
    FOREIGN KEY (task_id) REFERENCES plan_tasks(id),
    FOREIGN KEY (predecessor_id) REFERENCES plan_tasks(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plan_issue_assignments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    issue_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    task_id BIGINT UNSIGNED NULL,
    decision VARCHAR(32) NOT NULL,
    scope_added TINYINT(1) NOT NULL,
    reason TEXT NULL,
    meeting_item_id BIGINT UNSIGNED NULL,
    decided_by BIGINT UNSIGNED NOT NULL,
    UNIQUE (issue_id),
    FOREIGN KEY (issue_id) REFERENCES issues(id) ON DELETE CASCADE,
    FOREIGN KEY (plan_id) REFERENCES implementation_plans(id),
    FOREIGN KEY (task_id) REFERENCES plan_tasks(id),
    FOREIGN KEY (meeting_item_id) REFERENCES meeting_items(id) ON DELETE SET NULL,
    FOREIGN KEY (decided_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plan_issue_impacts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    task_id BIGINT UNSIGNED NOT NULL,
    issue_id BIGINT UNSIGNED NOT NULL,
    kind VARCHAR(32) NOT NULL,
    waiver_reason TEXT NULL,
    waived_by BIGINT UNSIGNED NULL,
    waived_at DATETIME NULL,
    UNIQUE (task_id, issue_id),
    FOREIGN KEY (task_id) REFERENCES plan_tasks(id),
    FOREIGN KEY (issue_id) REFERENCES issues(id) ON DELETE CASCADE,
    FOREIGN KEY (waived_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plan_waivers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    task_id BIGINT UNSIGNED NOT NULL,
    issue_no VARCHAR(255) NOT NULL,
    reason TEXT NOT NULL,
    approved_by BIGINT UNSIGNED NOT NULL,
    approved_at DATETIME NOT NULL,
    FOREIGN KEY (task_id) REFERENCES plan_tasks(id),
    FOREIGN KEY (approved_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plan_baselines (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    plan_id BIGINT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    reason TEXT NOT NULL,
    published_by BIGINT UNSIGNED NOT NULL,
    published_at DATETIME NOT NULL,
    snapshot JSON NOT NULL,
    UNIQUE (plan_id, version),
    FOREIGN KEY (plan_id) REFERENCES implementation_plans(id),
    FOREIGN KEY (published_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plan_actions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    task_id BIGINT UNSIGNED NOT NULL,
    contact VARCHAR(255) NOT NULL,
    next_action TEXT NOT NULL,
    owner_id BIGINT UNSIGNED NOT NULL,
    follow_on DATE NOT NULL,
    outcome TEXT NULL,
    recorded_by BIGINT UNSIGNED NOT NULL,
    recorded_at DATETIME NOT NULL,
    closed_at DATETIME NULL,
    FOREIGN KEY (task_id) REFERENCES plan_tasks(id),
    FOREIGN KEY (owner_id) REFERENCES users(id),
    FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO migrations (migration, batch)
SELECT '2026_12_06_000100_create_implementation_plans', (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations)
WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_06_000100_create_implementation_plans');
