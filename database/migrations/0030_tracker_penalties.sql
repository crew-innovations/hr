-- Migration 0030 - hidden tracker penalties (long idle, low activity) subtracted from worked minutes.
ALTER TABLE time_sessions
    ADD COLUMN idle_run_seconds   INT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN idle_penalty_blocks INT UNSIGNED NOT NULL DEFAULT 0;

CREATE TABLE tracker_penalties (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    employee_id  INT UNSIGNED NOT NULL,
    work_date    DATE NOT NULL,
    minutes      INT UNSIGNED NOT NULL,
    reason       VARCHAR(160) NOT NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_penalty_emp (employee_id, work_date),
    CONSTRAINT fk_penalty_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
