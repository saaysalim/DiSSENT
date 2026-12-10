-- DiSSENT: help assistant counts (plan phase 2, 10/12/2026).
--
-- help_stats: one row per day (UTC) with the number of questions asked in the help assistant,
-- how many were answered by the AI service or by the keyword search, and how many got no
-- answer. The question text itself is NEVER stored.
--
-- Safe to run again.
--
-- Run (PowerShell, from DiSSENT-clean), after backing up the database:
--   Get-Content .\database\migrations\2026-12-10_help.sql | docker exec -i dissent-mysql mysql -udissent -pdissent_dev dissent_local

CREATE TABLE IF NOT EXISTS help_stats (
    day DATE NOT NULL,
    asked INT UNSIGNED NOT NULL DEFAULT 0,
    answered_ai INT UNSIGNED NOT NULL DEFAULT 0,
    answered_keywords INT UNSIGNED NOT NULL DEFAULT 0,
    unanswered INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
