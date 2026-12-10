-- DiSSENT: email confirmation and independent journalists (phase 7, 10/12/2026).
--
-- 1. users.email_confirmed_at: when the member confirmed their email address. NULL = not
--    confirmed yet (they can log in, but cannot submit reports or send message requests).
--    Accounts that exist when this migration first runs count as confirmed.
-- 2. email_confirmations: the confirmation links (valid 24 hours, single use). Only a SHA-256
--    hash of the link's token is stored, like organisation invites.
-- 3. journalist_applications: "Apply for verification" by independent journalists. The row
--    (pen name, outlets, links, referee, note) is deleted 30 days after the decision; the
--    decision itself stays in admin_actions ('Verification approved' / 'Verification declined').
--
-- New role (users.role is VARCHAR, so no schema change is needed):
--   independent_journalist  verified by the DiSSENT team; like 'journalist' but with no
--                           organisation, so their reports go to the shared review queue.
--
-- Safe to run again.
--
-- Run (PowerShell, from DiSSENT-clean), after backing up the database:
--   Get-Content .\database\migrations\2026-12-10_independent_journalists.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local

SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'email_confirmed_at');
SET @sql = IF(@has_col = 0,
    'ALTER TABLE users ADD COLUMN email_confirmed_at TIMESTAMP NULL DEFAULT NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Only the first time (when the column was just added): existing accounts count as confirmed.
SET @sql = IF(@has_col = 0,
    'UPDATE users SET email_confirmed_at = COALESCE(consent_at, created_at, CURRENT_TIMESTAMP) WHERE email_confirmed_at IS NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS email_confirmations (
    id INT NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    token_hash CHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at TIMESTAMP NOT NULL,
    used_at TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_email_confirmation_token (token_hash),
    KEY idx_email_confirmations_user (user_id, created_at),
    CONSTRAINT fk_email_confirmations_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS journalist_applications (
    id INT NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    display_name VARCHAR(100) NOT NULL,          -- display name or pen name
    outlets VARCHAR(500) NOT NULL,               -- outlets they worked for
    links JSON NOT NULL,                         -- 1-3 links to published work
    referee_name VARCHAR(150) NULL DEFAULT NULL,
    referee_contact VARCHAR(200) NULL DEFAULT NULL,
    note VARCHAR(1000) NULL DEFAULT NULL,
    status ENUM('pending', 'approved', 'declined') NOT NULL DEFAULT 'pending',
    decision_reason TEXT NULL DEFAULT NULL,      -- shown to the applicant
    decided_by INT NULL DEFAULT NULL,
    decided_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_applications_status (status, created_at),
    KEY idx_applications_user (user_id, created_at),
    KEY idx_applications_decided (decided_at),
    CONSTRAINT fk_applications_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_applications_decider FOREIGN KEY (decided_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
