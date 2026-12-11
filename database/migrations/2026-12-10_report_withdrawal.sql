-- DiSSENT: deleting and withdrawing reports (addition A, 10/12/2026).
--
-- reports.status gets a new value 'Withdrawn' (the column is VARCHAR, no change needed):
-- an approved report taken off Publications, the Media Centre and search after the author asked.
-- Its blockchain record stays; the article address shows "This report was withdrawn".
-- reports.withdrawn_at   when it was withdrawn.
--
-- report_removal_requests: the author's request to remove an approved report, with a reason.
--   status pending | withdrawn (the reviewer withdrew the report) | kept (kept published, with a
--   reason the author sees). Decided by a partner admin of the report's organisation, or by the
--   super admin for the shared queue. Every decision is also logged in admin_actions.
--
-- Safe to run again.
--
-- Run (PowerShell, from DiSSENT-clean), after backing up the database:
--   Get-Content .\database\migrations\2026-12-10_report_withdrawal.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local

SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reports' AND COLUMN_NAME = 'withdrawn_at');
SET @sql = IF(@has_col = 0,
    'ALTER TABLE reports ADD COLUMN withdrawn_at TIMESTAMP NULL DEFAULT NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS report_removal_requests (
    id INT NOT NULL AUTO_INCREMENT,
    report_id INT NOT NULL,
    user_id INT NOT NULL,
    reason VARCHAR(500) NOT NULL,
    status ENUM('pending', 'withdrawn', 'kept') NOT NULL DEFAULT 'pending',
    decision_reason VARCHAR(2000) NULL DEFAULT NULL,
    decided_by INT NULL DEFAULT NULL,
    decided_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_removal_status (status, created_at),
    KEY idx_removal_report (report_id),
    CONSTRAINT fk_removal_report FOREIGN KEY (report_id) REFERENCES reports (id) ON DELETE CASCADE,
    CONSTRAINT fk_removal_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_removal_decider FOREIGN KEY (decided_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
