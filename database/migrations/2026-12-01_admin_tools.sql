-- DiSSENT: super admin tools (01/12/2026).
--   1. admin_actions becomes the audit log for every admin action, not only report decisions:
--      report_id may be empty, and target_type / target_id / details say what the action was about
--      (for example an organisation, a partner admin or a contact message).
--   2. contact_messages get a status: new or handled (who and when).
-- Safe to run again.
--
-- Run (PowerShell, from DiSSENT-clean), after backing up the database:
--   Get-Content .\database\migrations\2026-12-01_admin_tools.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local

-- 1. Audit log
SET @nullable = (SELECT IS_NULLABLE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_actions' AND COLUMN_NAME = 'report_id');
SET @sql = IF(@nullable = 'NO',
    'ALTER TABLE admin_actions MODIFY report_id INT NULL DEFAULT NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_actions' AND COLUMN_NAME = 'target_type');
SET @sql = IF(@has_col = 0,
    'ALTER TABLE admin_actions
        ADD COLUMN target_type VARCHAR(30) NULL DEFAULT NULL,
        ADD COLUMN target_id INT NULL DEFAULT NULL,
        ADD COLUMN details VARCHAR(255) NULL DEFAULT NULL,
        ADD KEY idx_admin_actions_time (action_at),
        ADD KEY idx_admin_actions_action (action)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Contact messages: New / Handled
SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contact_messages' AND COLUMN_NAME = 'status');
SET @sql = IF(@has_col = 0,
    'ALTER TABLE contact_messages
        ADD COLUMN status ENUM(''new'', ''handled'') NOT NULL DEFAULT ''new'',
        ADD COLUMN handled_at TIMESTAMP NULL DEFAULT NULL,
        ADD COLUMN handled_by INT NULL DEFAULT NULL,
        ADD KEY idx_contact_status (status, created_at)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
