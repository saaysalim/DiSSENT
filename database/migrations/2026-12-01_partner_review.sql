-- DiSSENT: partner organisations, invites and the report review workflow (01/12/2026).
--
-- Roles (users.role):
--   super_admin    technical role: manages the site, organisations and partner admins.
--                  Does NOT review reports. The existing 'admin' account becomes super_admin.
--   partner_admin  reviews reports of their organisation's journalists (and the shared queue),
--                  invites journalists to their organisation.
--   journalist     joined an organisation through an invite; submits reports.
--   user           everyone else (open registration). Their reports go to the shared queue,
--                  which the partner admins of every organisation can see.
--   deleted        deleted account (unchanged).
--
-- Safe to run again.
--
-- Run (PowerShell, from DiSSENT-clean), after backing up the database:
--   Get-Content .\database\migrations\2026-12-01_partner_review.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local

-- Partner organisations (MiCT and ECHO to start with). Created by the super admin later.
CREATE TABLE IF NOT EXISTS organisations (
    id INT NOT NULL AUTO_INCREMENT,
    slug VARCHAR(40) NOT NULL,
    name VARCHAR(120) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_organisation_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO organisations (slug, name) VALUES ('mict', 'MiCT'), ('echo', 'ECHO');

-- users.organisation_id: the partner organisation (NULL = none). Not the same as
-- users.organisation, which is the free-text professional category ("Journalist", ...).
SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'organisation_id');
SET @sql = IF(@has_col = 0,
    'ALTER TABLE users ADD COLUMN organisation_id INT NULL DEFAULT NULL,
        ADD KEY idx_users_organisation (organisation_id, role),
        ADD CONSTRAINT fk_users_organisation FOREIGN KEY (organisation_id) REFERENCES organisations (id) ON DELETE SET NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- reports.organisation_id: who reviews it, set when the report is submitted
-- (the author's organisation). NULL = shared review queue.
SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reports' AND COLUMN_NAME = 'organisation_id');
SET @sql = IF(@has_col = 0,
    'ALTER TABLE reports ADD COLUMN organisation_id INT NULL DEFAULT NULL,
        ADD KEY idx_reports_organisation (organisation_id, status),
        ADD CONSTRAINT fk_reports_organisation FOREIGN KEY (organisation_id) REFERENCES organisations (id) ON DELETE SET NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Invites: a single-use link for one email address, valid until expires_at.
-- Only a SHA-256 hash of the token is stored; the link itself is only in the email.
CREATE TABLE IF NOT EXISTS organisation_invites (
    id INT NOT NULL AUTO_INCREMENT,
    organisation_id INT NOT NULL,
    email VARCHAR(255) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    invited_by INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at TIMESTAMP NOT NULL,
    used_at TIMESTAMP NULL DEFAULT NULL,
    used_by INT NULL DEFAULT NULL,
    revoked_at TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_invite_token (token_hash),
    KEY idx_invites_organisation (organisation_id, created_at),
    KEY idx_invites_email (email),
    CONSTRAINT fk_invites_organisation FOREIGN KEY (organisation_id) REFERENCES organisations (id) ON DELETE CASCADE,
    CONSTRAINT fk_invites_inviter FOREIGN KEY (invited_by) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_invites_user FOREIGN KEY (used_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- AI check of a submitted report (same shape as message_ai_checks). The AI only helps:
-- a person always decides. flagged = the AI suggested REVIEW, or the check failed.
CREATE TABLE IF NOT EXISTS report_ai_checks (
    id INT NOT NULL AUTO_INCREMENT,
    report_id INT NOT NULL,
    status ENUM('ok', 'failed') NOT NULL,          -- failed: the AI did not answer correctly (report flagged)
    decision ENUM('ALLOW', 'REVIEW') NOT NULL,
    risk_level VARCHAR(20) NOT NULL,
    reasons JSON NOT NULL,
    citations JSON NOT NULL,
    steps JSON NOT NULL,
    model_name VARCHAR(60) NOT NULL,
    latency_ms INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    admin_decision ENUM('approved', 'rejected') NULL DEFAULT NULL,
    admin_agreed TINYINT(1) NULL DEFAULT NULL,
    admin_decided_at TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_ai_check_report (report_id),
    CONSTRAINT fk_report_ai_report FOREIGN KEY (report_id) REFERENCES reports (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Audit log: the reason for a decision and the reviewer's organisation.
SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_actions' AND COLUMN_NAME = 'reason');
SET @sql = IF(@has_col = 0,
    'ALTER TABLE admin_actions ADD COLUMN reason TEXT NULL DEFAULT NULL,
        ADD COLUMN organisation_id INT NULL DEFAULT NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- The existing administrator account(s) become super admin.
UPDATE users SET role = 'super_admin' WHERE role = 'admin';
