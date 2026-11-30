-- Operator-run MariaDB upgrade for existing CITS installations.
ALTER TABLE issues ADD COLUMN IF NOT EXISTS development_brief JSON NULL;

INSERT INTO migrations (migration, batch)
SELECT '2026_12_07_000100_add_development_brief_to_issues', (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations)
WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_07_000100_add_development_brief_to_issues');
