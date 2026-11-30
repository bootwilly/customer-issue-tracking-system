-- Display label only. Apply before deploying the reassignment feature.
INSERT INTO lookup_items (category, code, name, sort, is_active) VALUES
('event_label', 'assignee_changed', '改派負責人', 465, 1)
ON DUPLICATE KEY UPDATE code = VALUES(code);
