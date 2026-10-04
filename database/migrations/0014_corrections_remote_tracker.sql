-- Migration 0014 - "Fix my attendance" requests and the remote work time tracker.
SET NAMES utf8mb4;

-- "Fix my attendance": the employee proposes sign-in / sign-out times, HR approves
ALTER TABLE leave_requests
    MODIFY COLUMN kind ENUM('leave','late_arrival','early_leave','correction','remote_day') NOT NULL DEFAULT 'leave',
    ADD COLUMN corr_check_in TIME NULL AFTER leave_at,
    ADD COLUMN corr_check_out TIME NULL AFTER corr_check_in;

-- remote workers (and office staff on an approved work-from-home day) track time on their PC
ALTER TABLE attendance_records
    MODIFY COLUMN source ENUM('manual','csv','biometric','api','web','request','auto','remote') NOT NULL DEFAULT 'manual';

ALTER TABLE employees
    MODIFY COLUMN attendance_provider ENUM('manual','csv','biometric','web','remote') NOT NULL DEFAULT 'manual';

CREATE TABLE IF NOT EXISTS time_sessions (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id      INT UNSIGNED NOT NULL,
    work_date        DATE NOT NULL,
    token            CHAR(32) NOT NULL,
    started_at       DATETIME NOT NULL,
    last_beat_at     DATETIME NOT NULL,
    ended_at         DATETIME NULL,
    end_reason       VARCHAR(40) NULL,
    active_seconds   INT UNSIGNED NOT NULL DEFAULT 0,
    idle_seconds     INT UNSIGNED NOT NULL DEFAULT 0,
    activity_check   TINYINT(1) NOT NULL DEFAULT 0,
    last_active_at   DATETIME NULL,
    ip_address       VARCHAR(45) NULL,
    user_agent       VARCHAR(255) NULL,
    UNIQUE KEY uq_time_session_token (token),
    KEY idx_time_sessions_emp_date (employee_id, work_date),
    CONSTRAINT fk_time_sessions_employee FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS time_screenshots (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id      INT UNSIGNED NOT NULL,
    session_id       BIGINT UNSIGNED NOT NULL,
    work_date        DATE NOT NULL,
    taken_at         DATETIME NOT NULL,
    file_path        VARCHAR(255) NULL,
    file_size        INT UNSIGNED NOT NULL DEFAULT 0,
    activity         VARCHAR(10) NOT NULL DEFAULT 'active',
    deleted_at       DATETIME NULL,
    KEY idx_time_shots_emp_date (employee_id, work_date),
    KEY idx_time_shots_taken (taken_at),
    CONSTRAINT fk_time_shots_employee FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE CASCADE,
    CONSTRAINT fk_time_shots_session FOREIGN KEY (session_id) REFERENCES time_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "not available for over an hour" warnings to remote workers (once per stretch)
CREATE TABLE IF NOT EXISTS remote_availability_alerts (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id      INT UNSIGNED NOT NULL,
    work_date        DATE NOT NULL,
    away_since       DATETIME NOT NULL,
    sent_at          DATETIME NOT NULL,
    UNIQUE KEY uq_remote_alert (employee_id, work_date, away_since),
    CONSTRAINT fk_remote_alert_employee FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
