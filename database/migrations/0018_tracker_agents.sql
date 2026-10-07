-- Migration 0018 - Desktop time-tracker agents.
-- The in-browser screen-share tracker is replaced by the Crew Tracker desktop app.
-- Each remote worker's computer runs the app, authenticated by its own agent token
-- (only a SHA-256 hash is stored here), and posts to the /api/tracker/* endpoints.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS tracker_agents (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id   INT UNSIGNED NOT NULL,
    label         VARCHAR(100) NULL,
    token_prefix  CHAR(12) NOT NULL,
    token_hash    CHAR(64) NOT NULL,
    platform      VARCHAR(20) NULL,
    app_version   VARCHAR(20) NULL,
    last_seen_at  DATETIME NULL,
    last_seen_ip  VARCHAR(45) NULL,
    revoked_at    DATETIME NULL,
    created_by    INT UNSIGNED NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_tracker_agents_hash (token_hash),
    KEY idx_tracker_agents_emp (employee_id),
    KEY idx_tracker_agents_prefix (token_prefix),
    CONSTRAINT fk_tracker_agents_employee FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
