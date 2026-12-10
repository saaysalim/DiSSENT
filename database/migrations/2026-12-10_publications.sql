-- DiSSENT: public Publications pages (plan phase 1, 10/12/2026).
--
-- reports.show_author_name  1 = the author's name is shown on the published report;
--                           0 = the byline is "DiSSENT contributor". Existing reports: 0.
-- reports.pdf_public        1 = the PDF is published with the approved report (embedded and
--                           downloadable). Existing reports: 0, because their PDFs were uploaded
--                           when the site promised that approval does not make the PDF public.
--                           New reports: the author chooses on the form (default on).
-- reports.approved_at       when the report was approved (shown on the Publications page).
--                           Filled from the audit log for reports that are already approved.
--
-- Safe to run again.
--
-- Run (PowerShell, from DiSSENT-clean), after backing up the database:
--   Get-Content .\database\migrations\2026-12-10_publications.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local

SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reports' AND COLUMN_NAME = 'show_author_name');
SET @sql = IF(@has_col = 0,
    'ALTER TABLE reports ADD COLUMN show_author_name TINYINT(1) NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reports' AND COLUMN_NAME = 'pdf_public');
SET @sql = IF(@has_col = 0,
    'ALTER TABLE reports ADD COLUMN pdf_public TINYINT(1) NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reports' AND COLUMN_NAME = 'approved_at');
SET @sql = IF(@has_col = 0,
    'ALTER TABLE reports ADD COLUMN approved_at TIMESTAMP NULL DEFAULT NULL, ADD KEY idx_reports_published (status, approved_at)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Approval time of reports that are already approved: the first "Approved" decision in the
-- audit log, otherwise the submission time.
UPDATE reports r
SET r.approved_at = COALESCE(
    (SELECT MIN(a.action_at) FROM admin_actions a WHERE a.report_id = r.id AND a.action = 'Approved'),
    r.created_at)
WHERE r.status = 'Approved' AND r.approved_at IS NULL;
