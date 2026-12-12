-- Migration 0057 - Crew SRM (sales system) integration.
-- The whole module ships behind the "srm_enabled" setting (OFF by default) and a pilot list.
-- These tables/columns are inert until the module is switched on.

-- Allow attendance records to be sourced from the SRM (auto sign-out / status downgrade).
ALTER TABLE attendance_records
    MODIFY COLUMN source ENUM('manual','csv','biometric','api','web','request','auto','remote','srm') NOT NULL DEFAULT 'manual';

-- Per-employee link to the SRM account (matched by email).
ALTER TABLE employees
    ADD COLUMN srm_email             VARCHAR(190) NULL,
    ADD COLUMN srm_linked            TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN srm_last_sync_at      DATETIME NULL,
    ADD COLUMN srm_password_synced_at DATETIME NULL,
    ADD COLUMN srm_last_error        VARCHAR(255) NULL;

-- One row per SRM attendance Day (the SRM "id" is the upsert key; always keep the latest copy).
CREATE TABLE IF NOT EXISTS srm_attendance_days (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    srm_day_id        VARCHAR(64) NOT NULL,
    employee_id       INT NULL,                       -- resolved from email, may be null if unmatched
    email             VARCHAR(190) NOT NULL,
    srm_date          DATE NOT NULL,                  -- the staff day in Asia/Karachi
    target            INT NULL,
    submitted         INT NULL,
    rows_left         INT NULL,                       -- "left" in the API ("left" is a reserved word)
    deadline          DATETIME NULL,                  -- UTC
    deadline_time     VARCHAR(5) NULL,                -- HH:MM Pakistan time
    extended          TINYINT(1) NOT NULL DEFAULT 0,
    check_in          DATETIME NULL,                  -- UTC
    check_out         DATETIME NULL,                  -- UTC
    result            VARCHAR(16) NULL,               -- OPEN | COMPLETED | MISSED | EXCUSED
    srm_mark          VARCHAR(16) NULL,               -- PENDING | PRESENT | HALF_DAY
    miss_no           INT NULL,
    warning           TINYINT NULL,                   -- 1 or 2 when a warning, else null
    half_day          TINYINT(1) NOT NULL DEFAULT 0,
    -- how HR applied it
    applied           TINYINT(1) NOT NULL DEFAULT 0,  -- the HALF_DAY downgrade has been applied to HR
    pre_status        VARCHAR(32) NULL,               -- HR status before the SRM downgrade (for restore)
    pre_leave_type_id INT NULL,
    auto_signout_at   DATETIME NULL,                  -- when HR auto-signed-out from this closed day
    warning_notified  TINYINT(1) NOT NULL DEFAULT 0,  -- the warning/half-day notice was sent once
    raw               JSON NULL,
    received_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_srm_day (srm_day_id),
    KEY idx_srm_day_email_date (email, srm_date),
    KEY idx_srm_day_emp_date (employee_id, srm_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Audit of every SRM call / webhook (never stores passwords).
CREATE TABLE IF NOT EXISTS srm_sync_log (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    employee_id INT NULL,
    email       VARCHAR(190) NULL,
    action      VARCHAR(40) NOT NULL,                 -- put_employee | get_employees | get_attendance | sign_out_check | webhook
    direction   VARCHAR(10) NOT NULL DEFAULT 'out',   -- out (HR->SRM) | in (SRM->HR)
    http_status INT NULL,
    ok          TINYINT(1) NOT NULL DEFAULT 0,
    error_code  VARCHAR(40) NULL,
    changed     VARCHAR(190) NULL,                    -- e.g. "password" or "name,active"
    message     VARCHAR(255) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_srm_log_emp (employee_id),
    KEY idx_srm_log_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Outbox for NON-password field syncs (name / active). Passwords are never queued (never stored):
-- they are sent inline at the moment they are set/changed/signed-in.
CREATE TABLE IF NOT EXISTS srm_sync_queue (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    employee_id     INT NOT NULL,
    email           VARCHAR(190) NOT NULL,
    payload         JSON NOT NULL,                    -- {name?, active?} only — never a password
    attempts        INT NOT NULL DEFAULT 0,
    next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status          VARCHAR(12) NOT NULL DEFAULT 'pending', -- pending | done | failed
    last_error      VARCHAR(255) NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_srm_queue_due (status, next_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
