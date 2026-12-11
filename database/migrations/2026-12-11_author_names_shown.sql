-- DiSSENT: author names shown by default for NEW reports (11/12/2026).
--
-- The report form now asks "Hide my name (show 'DiSSENT contributor' instead)", off by default,
-- so the author's name is shown on new reports unless they tick it.
--
-- reports.show_author_name        default becomes 1 (name shown) for new reports.
-- reports.author_name_choice_at   NEW: when the author last chose (on the form or under
--                                 "My reports"). NULL = never chose explicitly.
--
-- Existing reports: their authors sent them under the old rule (name hidden unless they ticked
-- "Show my name publicly"), so their names are NOT made public without their agreement.
-- Only reports written by a super_admin or partner_admin account (DiSSENT and partner staff)
-- are set to show the name. Every other existing report keeps the value it had.
-- A report with an explicit choice (author_name_choice_at set) is never changed, so running
-- this again cannot undo anyone's choice.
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

UPDATE reports r
JOIN users u ON u.id = r.user_id
SET r.show_author_name = 1
WHERE r.author_name_choice_at IS NULL
  AND r.show_author_name = 0
  AND u.role IN ('super_admin', 'partner_admin');
