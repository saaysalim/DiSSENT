-- DiSSENT: author names shown by default (11/12/2026).
--
-- The report form now asks "Hide my name (show 'DiSSENT contributor' instead)", off by default,
-- so the author's name is shown unless they tick it.
--
-- reports.show_author_name        default becomes 1 (name shown).
-- reports.author_name_choice_at   NEW: when the author last chose (on the form or under
--                                 "My reports"). NULL = never chose explicitly.
-- Existing reports with no explicit choice are set to show the name. A report whose author
-- explicitly chose (author_name_choice_at is set) is never changed, so running this again
-- cannot undo a "Hide my name". On 11/12/2026 no report had an explicit choice recorded
-- (all were sent before 10/12/2026 and none was changed since), so all were set to show.
--
-- Safe to run again.
--
-- Run (PowerShell, from DiSSENT-clean), after backing up the database:
--   Get-Content .\database\migrations\2026-12-11_author_names_shown.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local

SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reports' AND COLUMN_NAME = 'author_name_choice_at');
SET @sql = IF(@has_col = 0,
    'ALTER TABLE reports ADD COLUMN author_name_choice_at TIMESTAMP NULL DEFAULT NULL AFTER show_author_name',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

ALTER TABLE reports MODIFY COLUMN show_author_name TINYINT(1) NOT NULL DEFAULT 1;

UPDATE reports SET show_author_name = 1
WHERE author_name_choice_at IS NULL AND show_author_name = 0;
