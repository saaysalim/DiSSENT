-- DiSSENT: find people by name in Messaging (plan phase 3, 10/12/2026).
--
-- user_settings.hide_from_name_search  1 = this member does not appear when others search by
--                                      name; they can still be found by their exact email address.
--                                      Default 0 (members without a settings row count as 0).
--
-- Safe to run again.
--
-- Run (PowerShell, from DiSSENT-clean), after backing up the database:
--   Get-Content .\database\migrations\2026-12-10_name_search.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local

SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_settings' AND COLUMN_NAME = 'hide_from_name_search');
SET @sql = IF(@has_col = 0,
    'ALTER TABLE user_settings ADD COLUMN hide_from_name_search TINYINT(1) NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
