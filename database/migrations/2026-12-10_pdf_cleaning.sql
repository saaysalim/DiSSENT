-- DiSSENT: removing metadata from report PDFs (plan phase 1, 10/12/2026).
--
-- report_documents.cleaned_at    when the metadata (author name, software, dates, XMP) was
--                                removed with exiftool and the file rewritten with qpdf.
--                                NULL = not cleaned yet (older uploads are cleaned when the report
--                                is published or the author chooses to publish the PDF).
-- report_documents.clean_failed  1 = the PDF could not be cleaned. The original is kept for the
--                                reviewers, but it is never published.
-- A PDF is only public when the report is approved, the author agreed (reports.pdf_public)
-- AND cleaned_at is set.
--
-- Needs exiftool and qpdf in the web container (docker/web/Dockerfile; rebuild dissent-web).
-- Safe to run again.
--
-- Run (PowerShell, from DiSSENT-clean), after backing up the database:
--   Get-Content .\database\migrations\2026-12-10_pdf_cleaning.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local

SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'report_documents' AND COLUMN_NAME = 'cleaned_at');
SET @sql = IF(@has_col = 0,
    'ALTER TABLE report_documents ADD COLUMN cleaned_at TIMESTAMP NULL DEFAULT NULL, ADD COLUMN clean_failed TINYINT(1) NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
