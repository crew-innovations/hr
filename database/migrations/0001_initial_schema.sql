-- =====================================================================
-- CREW INNOVATIONS HR, ATTENDANCE & PAYROLL SYSTEM
-- Migration 0001 - initial schema
-- Target: MySQL 8.0+ / MariaDB 10.4+ (InnoDB, utf8mb4)
--
-- Money is always DECIMAL(12,2). Leave/day quantities are DECIMAL(5,1)
-- and are always multiples of 0.5.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Migration bookkeeping
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS migrations (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    migration   VARCHAR(190) NOT NULL,
    applied_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_migrations_migration (migration)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Settings (key/value, grouped). Secrets are stored encrypted.
-- ---------------------------------------------------------------------
CREATE TABLE settings (
    setting_key    VARCHAR(100) NOT NULL PRIMARY KEY,
    setting_value  TEXT NULL,
    setting_group  VARCHAR(50) NOT NULL DEFAULT 'general',
    is_encrypted   TINYINT(1) NOT NULL DEFAULT 0,
    updated_by     INT UNSIGNED NULL,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Organisation
-- ---------------------------------------------------------------------
CREATE TABLE departments (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(150) NOT NULL,
    code         VARCHAR(30) NULL,
    description  VARCHAR(255) NULL,
    is_active    TINYINT(1) NOT NULL DEFAULT 1,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at   DATETIME NULL,
    UNIQUE KEY uq_departments_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Biometric integration (manufacturer-agnostic)
-- ---------------------------------------------------------------------
CREATE TABLE biometric_devices (
    id                      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name                    VARCHAR(150) NOT NULL,
    device_identifier       VARCHAR(100) NOT NULL COMMENT 'Serial / device ID reported by the machine',
    driver                  VARCHAR(50) NOT NULL DEFAULT 'push_api' COMMENT 'push_api | pull_http_json',
    api_url                 VARCHAR(255) NULL,
    api_key_encrypted       TEXT NULL,
    location                VARCHAR(150) NULL,
    status                  ENUM('active','inactive') NOT NULL DEFAULT 'active',
    sync_frequency_minutes  INT UNSIGNED NOT NULL DEFAULT 60,
    last_sync_at            DATETIME NULL,
    last_sync_status        VARCHAR(255) NULL,
    notes                   TEXT NULL,
    created_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_biometric_device_identifier (device_identifier)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employees (
    id                       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_code            VARCHAR(30) NOT NULL,
    full_name                VARCHAR(150) NOT NULL,
    father_name              VARCHAR(150) NULL,
    date_of_birth            DATE NULL,
    cnic                     VARCHAR(30) NULL,
    gender                   ENUM('male','female','other') NULL,
    phone                    VARCHAR(30) NULL,
    email                    VARCHAR(190) NULL,
    address                  VARCHAR(500) NULL,
    emergency_contact_name   VARCHAR(150) NULL,
    emergency_contact_phone  VARCHAR(30) NULL,
    emergency_contact_relation VARCHAR(60) NULL,
    photo_path               VARCHAR(255) NULL,
    joining_date             DATE NOT NULL,
    exit_date                DATE NULL,
    department_id            INT UNSIGNED NULL,
    designation              VARCHAR(150) NULL,
    employment_type          ENUM('full_time','part_time','contract','intern','probation') NOT NULL DEFAULT 'full_time',
    status                   ENUM('active','inactive','resigned','terminated') NOT NULL DEFAULT 'active',
    -- Payment details (current; payroll snapshots copy them at calculation time)
    payment_method           ENUM('bank_transfer','cash','other') NOT NULL DEFAULT 'bank_transfer',
    bank_name                VARCHAR(150) NULL,
    account_title            VARCHAR(150) NULL,
    account_number           VARCHAR(60) NULL,
    iban                     VARCHAR(40) NULL,
    -- Attendance integration
    biometric_id             VARCHAR(50) NULL COMMENT 'User ID enrolled on the biometric device',
    biometric_device_id      INT UNSIGNED NULL,
    attendance_provider      ENUM('manual','csv','biometric') NOT NULL DEFAULT 'manual',
    notes                    TEXT NULL,
    created_by               INT UNSIGNED NULL,
    updated_by               INT UNSIGNED NULL,
    created_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at               DATETIME NULL,
    UNIQUE KEY uq_employees_code (employee_code),
    UNIQUE KEY uq_employees_biometric (biometric_device_id, biometric_id),
    KEY idx_employees_department (department_id),
    KEY idx_employees_status (status),
    KEY idx_employees_name (full_name),
    KEY idx_employees_email (email),
    CONSTRAINT fk_employees_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
    CONSTRAINT fk_employees_device FOREIGN KEY (biometric_device_id) REFERENCES biometric_devices(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Access control
-- ---------------------------------------------------------------------
CREATE TABLE roles (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(100) NOT NULL,
    slug         VARCHAR(100) NOT NULL,
    description  VARCHAR(255) NULL,
    is_system    TINYINT(1) NOT NULL DEFAULT 0,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_roles_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE permissions (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug         VARCHAR(100) NOT NULL,
    name         VARCHAR(150) NOT NULL,
    module       VARCHAR(60)  NOT NULL,
    UNIQUE KEY uq_permissions_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE role_permissions (
    role_id        INT UNSIGNED NOT NULL,
    permission_id  INT UNSIGNED NOT NULL,
    PRIMARY KEY (role_id, permission_id),
    CONSTRAINT fk_rp_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
    CONSTRAINT fk_rp_perm FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
    id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    role_id              INT UNSIGNED NOT NULL,
    employee_id          INT UNSIGNED NULL COMMENT 'Links a login to an employee (employee portal)',
    name                 VARCHAR(150) NOT NULL,
    email                VARCHAR(190) NOT NULL,
    password_hash        VARCHAR(255) NOT NULL,
    status               ENUM('active','disabled') NOT NULL DEFAULT 'active',
    last_login_at        DATETIME NULL,
    last_login_ip        VARCHAR(45) NULL,
    password_changed_at  DATETIME NULL,
    created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at           DATETIME NULL,
    UNIQUE KEY uq_users_email (email),
    UNIQUE KEY uq_users_employee (employee_id),
    KEY idx_users_role (role_id),
    CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles(id),
    CONSTRAINT fk_users_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE remember_tokens (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED NOT NULL,
    selector        CHAR(24) NOT NULL,
    validator_hash  CHAR(64) NOT NULL,
    expires_at      DATETIME NOT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_remember_selector (selector),
    KEY idx_remember_user (user_id),
    CONSTRAINT fk_remember_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE password_resets (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    token_hash  CHAR(64) NOT NULL,
    expires_at  DATETIME NOT NULL,
    used_at     DATETIME NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_password_resets_token (token_hash),
    KEY idx_password_resets_user (user_id),
    CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email         VARCHAR(190) NOT NULL,
    ip_address    VARCHAR(45) NOT NULL,
    success       TINYINT(1) NOT NULL DEFAULT 0,
    attempted_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_login_attempts_email (email, attempted_at),
    KEY idx_login_attempts_ip (ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rate_limits (
    rate_key      VARCHAR(190) NOT NULL PRIMARY KEY,
    hits          INT UNSIGNED NOT NULL DEFAULT 0,
    window_start  DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE api_keys (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(150) NOT NULL,
    key_prefix    CHAR(8) NOT NULL,
    key_hash      CHAR(64) NOT NULL,
    scopes        VARCHAR(255) NOT NULL DEFAULT 'attendance:write',
    device_id     INT UNSIGNED NULL,
    last_used_at  DATETIME NULL,
    last_used_ip  VARCHAR(45) NULL,
    revoked_at    DATETIME NULL,
    created_by    INT UNSIGNED NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_api_keys_hash (key_hash),
    KEY idx_api_keys_prefix (key_prefix),
    CONSTRAINT fk_api_keys_device FOREIGN KEY (device_id) REFERENCES biometric_devices(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Salary history: a new row is inserted on every change, never overwritten.
-- The row whose effective_from is the latest date <= payroll month end applies.
CREATE TABLE salary_structures (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id     INT UNSIGNED NOT NULL,
    basic_salary    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    allowances      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    bonus           DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    commission      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    other_earnings  DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    effective_from  DATE NOT NULL,
    reason          VARCHAR(255) NULL,
    created_by      INT UNSIGNED NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_salary_employee_date (employee_id, effective_from),
    CONSTRAINT fk_salary_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Calendar
-- ---------------------------------------------------------------------
CREATE TABLE holidays (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    holiday_date  DATE NOT NULL,
    name          VARCHAR(150) NOT NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_holidays_date (holiday_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Leave
-- ---------------------------------------------------------------------
CREATE TABLE leave_types (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name             VARCHAR(100) NOT NULL,
    code             VARCHAR(20) NOT NULL,
    uses_balance     TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = paid while monthly balance lasts; 0 = always unpaid',
    is_active        TINYINT(1) NOT NULL DEFAULT 1,
    sort_order       INT NOT NULL DEFAULT 0,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_leave_types_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per employee per month. Used balance is always derived from
-- attendance_records; this table only records what was granted.
CREATE TABLE leave_allocations (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id      INT UNSIGNED NOT NULL,
    period           CHAR(7) NOT NULL COMMENT 'YYYY-MM',
    allocated        DECIMAL(5,1) NOT NULL DEFAULT 0.0,
    carried_forward  DECIMAL(5,1) NOT NULL DEFAULT 0.0,
    adjustment       DECIMAL(5,1) NOT NULL DEFAULT 0.0 COMMENT 'Manual +/- correction by HR',
    adjustment_note  VARCHAR(255) NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_leave_alloc (employee_id, period),
    CONSTRAINT fk_leave_alloc_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Attendance
-- ---------------------------------------------------------------------
-- status codes:
--   present          P    worked full day
--   absent           A    1.0 unpaid, does not use leave balance
--   leave            L    1.0 leave; paid from balance (per leave type), remainder unpaid
--   unpaid_leave     UL   1.0 unpaid leave, does not use leave balance
--   half_day_absent  HDA  0.5 unpaid, does not use leave balance
--   half_day_leave   HDL  0.5 leave; paid from balance, remainder unpaid
--   holiday          H    public holiday (paid)
--   weekly_off       WO   weekly off (paid)
-- paid_days / unpaid_days hold the resolved split and are recomputed
-- chronologically for the whole month by LeaveService::rebalanceMonth().
CREATE TABLE attendance_records (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id      INT UNSIGNED NOT NULL,
    attendance_date  DATE NOT NULL,
    status           ENUM('present','absent','leave','unpaid_leave','half_day_absent','half_day_leave','holiday','weekly_off') NOT NULL,
    leave_type_id    INT UNSIGNED NULL,
    paid_leave_days  DECIMAL(3,1) NOT NULL DEFAULT 0.0,
    unpaid_days      DECIMAL(3,1) NOT NULL DEFAULT 0.0,
    check_in         TIME NULL,
    check_out        TIME NULL,
    worked_minutes   INT UNSIGNED NULL,
    late_minutes     INT UNSIGNED NULL,
    source           ENUM('manual','csv','biometric','api') NOT NULL DEFAULT 'manual',
    remarks          VARCHAR(255) NULL,
    created_by       INT UNSIGNED NULL,
    updated_by       INT UNSIGNED NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_attendance_employee_date (employee_id, attendance_date),
    KEY idx_attendance_date_status (attendance_date, status),
    CONSTRAINT fk_attendance_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    CONSTRAINT fk_attendance_leave_type FOREIGN KEY (leave_type_id) REFERENCES leave_types(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE attendance_imports (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    original_name   VARCHAR(255) NOT NULL,
    provider        VARCHAR(30) NOT NULL DEFAULT 'csv',
    total_rows      INT UNSIGNED NOT NULL DEFAULT 0,
    imported_rows   INT UNSIGNED NOT NULL DEFAULT 0,
    skipped_rows    INT UNSIGNED NOT NULL DEFAULT 0,
    errors          JSON NULL,
    created_by      INT UNSIGNED NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE biometric_logs (
    id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    device_id             INT UNSIGNED NULL,
    device_key            INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'COALESCE(device_id, 0): NULL-safe duplicate detection',
    biometric_user_id     VARCHAR(50) NOT NULL,
    employee_id           INT UNSIGNED NULL,
    punch_time            DATETIME NOT NULL,
    punch_type            ENUM('in','out','unknown') NOT NULL DEFAULT 'unknown',
    raw_payload           JSON NULL,
    processed_at          DATETIME NULL,
    attendance_record_id  BIGINT UNSIGNED NULL,
    created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_biometric_punch (device_key, biometric_user_id, punch_time),
    KEY idx_biometric_unprocessed (processed_at, punch_time),
    KEY idx_biometric_employee (employee_id, punch_time),
    CONSTRAINT fk_biometric_logs_device FOREIGN KEY (device_id) REFERENCES biometric_devices(id) ON DELETE SET NULL,
    CONSTRAINT fk_biometric_logs_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Payroll
-- ---------------------------------------------------------------------
CREATE TABLE payroll_runs (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    period             CHAR(7) NOT NULL COMMENT 'YYYY-MM',
    status             ENUM('draft','calculated','reviewed','approved','finalized','paid','emailed') NOT NULL DEFAULT 'draft',
    needs_recalculation TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Inputs changed after calculation',
    working_days       DECIMAL(5,1) NOT NULL,
    settings_snapshot  JSON NULL COMMENT 'Payroll settings used for this calculation',
    employee_count     INT UNSIGNED NOT NULL DEFAULT 0,
    total_gross        DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    total_deductions   DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    total_net          DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    notes              TEXT NULL,
    calculated_at      DATETIME NULL,
    calculated_by      INT UNSIGNED NULL,
    reviewed_at        DATETIME NULL,
    reviewed_by        INT UNSIGNED NULL,
    approved_at        DATETIME NULL,
    approved_by        INT UNSIGNED NULL,
    finalized_at       DATETIME NULL,
    finalized_by       INT UNSIGNED NULL,
    paid_at            DATETIME NULL,
    paid_by            INT UNSIGNED NULL,
    reopened_at        DATETIME NULL,
    reopened_by        INT UNSIGNED NULL,
    reopen_reason      VARCHAR(255) NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_payroll_runs_period (period),
    KEY idx_payroll_runs_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every payroll item is a self-contained historical snapshot: payslips are
-- rendered only from these columns, never from the current employee profile.
CREATE TABLE payroll_items (
    id                       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payroll_run_id           INT UNSIGNED NOT NULL,
    employee_id              INT UNSIGNED NOT NULL,
    salary_structure_id      INT UNSIGNED NULL,
    -- employee snapshot
    employee_code            VARCHAR(30) NOT NULL,
    employee_name            VARCHAR(150) NOT NULL,
    employee_email           VARCHAR(190) NULL,
    department_name          VARCHAR(150) NULL,
    designation              VARCHAR(150) NULL,
    joining_date             DATE NULL,
    payment_method           VARCHAR(30) NULL,
    bank_name                VARCHAR(150) NULL,
    account_title            VARCHAR(150) NULL,
    account_number           VARCHAR(60) NULL,
    iban                     VARCHAR(40) NULL,
    -- salary snapshot
    basic_salary             DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    allowances               DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    bonus                    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    commission               DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    overtime                 DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    other_earnings           DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    gross_earnings           DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    -- attendance snapshot
    working_days             DECIMAL(5,1) NOT NULL,
    present_days             DECIMAL(5,1) NOT NULL DEFAULT 0.0,
    paid_leave_days          DECIMAL(5,1) NOT NULL DEFAULT 0.0,
    unpaid_leave_days        DECIMAL(5,1) NOT NULL DEFAULT 0.0 COMMENT 'Leave not covered by balance incl. unpaid leave type',
    absent_days              DECIMAL(5,1) NOT NULL DEFAULT 0.0,
    half_day_absent_days     DECIMAL(5,1) NOT NULL DEFAULT 0.0,
    not_employed_days        DECIMAL(5,1) NOT NULL DEFAULT 0.0 COMMENT 'Working days before joining / after exit',
    late_days                DECIMAL(5,1) NOT NULL DEFAULT 0.0 COMMENT 'Half-day units charged for repeated late arrivals',
    unmarked_days            DECIMAL(5,1) NOT NULL DEFAULT 0.0,
    total_unpaid_days        DECIMAL(5,1) NOT NULL DEFAULT 0.0,
    days_paid                DECIMAL(5,1) NOT NULL DEFAULT 0.0,
    leave_balance_opening    DECIMAL(5,1) NOT NULL DEFAULT 0.0,
    leave_balance_closing    DECIMAL(5,1) NOT NULL DEFAULT 0.0,
    daily_rate               DECIMAL(12,4) NOT NULL DEFAULT 0.0000 COMMENT 'Informational; deductions use exact fractions',
    -- deductions
    unpaid_leave_deduction   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    absence_deduction        DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    half_day_deduction       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    not_employed_deduction   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    late_deduction           DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    attendance_deduction     DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Sum of the five deductions above',
    income_tax               DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    advance_deduction        DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    other_deductions         DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    total_deductions         DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    net_salary               DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    rounding_adjustment      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    calculation_snapshot     JSON NULL COMMENT 'Full inputs & intermediate values used',
    warnings                 JSON NULL,
    remarks                  VARCHAR(500) NULL,
    payslip_path             VARCHAR(255) NULL COMMENT 'Relative to storage/payslips; never public',
    payslip_generated_at     DATETIME NULL,
    emailed_at               DATETIME NULL,
    created_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_payroll_items_run_employee (payroll_run_id, employee_id),
    KEY idx_payroll_items_employee (employee_id),
    CONSTRAINT fk_payroll_items_run FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs(id) ON DELETE CASCADE,
    CONSTRAINT fk_payroll_items_employee FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Itemised earning / deduction lines of a payroll item (payslip rows).
CREATE TABLE payroll_item_lines (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payroll_item_id  INT UNSIGNED NOT NULL,
    kind             ENUM('earning','deduction') NOT NULL,
    type             VARCHAR(40) NOT NULL,
    label            VARCHAR(150) NOT NULL,
    amount           DECIMAL(12,2) NOT NULL,
    source_type      VARCHAR(40) NULL COMMENT 'salary | adjustment | advance | attendance',
    source_id        INT UNSIGNED NULL,
    sort_order       INT NOT NULL DEFAULT 0,
    KEY idx_payroll_item_lines_item (payroll_item_id),
    CONSTRAINT fk_payroll_item_lines_item FOREIGN KEY (payroll_item_id) REFERENCES payroll_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-off earnings (bonus, overtime...) and deductions (tax, loan, penalty...)
-- entered for an employee and month. Picked up by the payroll calculation.
CREATE TABLE payroll_adjustments (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id  INT UNSIGNED NOT NULL,
    period       CHAR(7) NOT NULL,
    kind         ENUM('earning','deduction') NOT NULL,
    type         ENUM('allowance','bonus','commission','overtime','other_earning','income_tax','loan','penalty','other_deduction') NOT NULL,
    amount       DECIMAL(12,2) NOT NULL,
    reason       VARCHAR(255) NOT NULL,
    notes        TEXT NULL,
    created_by   INT UNSIGNED NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at   DATETIME NULL,
    KEY idx_payroll_adjustments_period (period, employee_id),
    CONSTRAINT fk_payroll_adjustments_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Salary advances
-- ---------------------------------------------------------------------
CREATE TABLE salary_advances (
    id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id          INT UNSIGNED NOT NULL,
    amount               DECIMAL(12,2) NOT NULL,
    advance_date         DATE NOT NULL,
    reason               VARCHAR(255) NULL,
    payment_method       ENUM('bank_transfer','cash','other') NOT NULL DEFAULT 'cash',
    reference            VARCHAR(100) NULL,
    settlement_start     CHAR(7) NOT NULL COMMENT 'First payroll month (YYYY-MM) to deduct from',
    installment_amount   DECIMAL(12,2) NULL COMMENT 'NULL = settle full remaining balance in one payroll',
    status               ENUM('active','settled','cancelled') NOT NULL DEFAULT 'active',
    notes                TEXT NULL,
    created_by           INT UNSIGNED NULL,
    created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_salary_advances_employee (employee_id, status),
    CONSTRAINT fk_salary_advances_employee FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Settlements are only written when a payroll is finalized (or manually).
CREATE TABLE advance_settlements (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    advance_id       INT UNSIGNED NOT NULL,
    payroll_item_id  INT UNSIGNED NULL,
    period           CHAR(7) NOT NULL,
    amount           DECIMAL(12,2) NOT NULL,
    method           ENUM('payroll','manual') NOT NULL DEFAULT 'payroll',
    notes            VARCHAR(255) NULL,
    created_by       INT UNSIGNED NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_advance_settlements_advance (advance_id),
    KEY idx_advance_settlements_item (payroll_item_id),
    CONSTRAINT fk_advance_settlements_advance FOREIGN KEY (advance_id) REFERENCES salary_advances(id) ON DELETE CASCADE,
    CONSTRAINT fk_advance_settlements_item FOREIGN KEY (payroll_item_id) REFERENCES payroll_items(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Email
-- ---------------------------------------------------------------------
CREATE TABLE email_batches (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payroll_run_id  INT UNSIGNED NULL,
    description     VARCHAR(255) NULL,
    total           INT UNSIGNED NOT NULL DEFAULT 0,
    status          ENUM('queued','processing','completed') NOT NULL DEFAULT 'queued',
    created_by      INT UNSIGNED NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at    DATETIME NULL,
    CONSTRAINT fk_email_batches_run FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE email_logs (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    batch_id         INT UNSIGNED NULL,
    employee_id      INT UNSIGNED NULL,
    payroll_item_id  INT UNSIGNED NULL,
    to_email         VARCHAR(190) NOT NULL,
    to_name          VARCHAR(150) NULL,
    subject          VARCHAR(255) NOT NULL,
    body             TEXT NOT NULL,
    attachment_path  VARCHAR(255) NULL,
    attachment_name  VARCHAR(255) NULL,
    status           ENUM('pending','sending','sent','failed') NOT NULL DEFAULT 'pending',
    attempts         INT UNSIGNED NOT NULL DEFAULT 0,
    claim_token      CHAR(32) NULL,
    claimed_at       DATETIME NULL,
    error_message    TEXT NULL,
    sent_at          DATETIME NULL,
    created_by       INT UNSIGNED NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_email_logs_status (status, id),
    KEY idx_email_logs_batch (batch_id, status),
    KEY idx_email_logs_claim (claim_token),
    KEY idx_email_logs_employee (employee_id),
    CONSTRAINT fk_email_logs_batch FOREIGN KEY (batch_id) REFERENCES email_batches(id) ON DELETE SET NULL,
    CONSTRAINT fk_email_logs_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE SET NULL,
    CONSTRAINT fk_email_logs_item FOREIGN KEY (payroll_item_id) REFERENCES payroll_items(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Audit log
-- ---------------------------------------------------------------------
CREATE TABLE audit_logs (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id      INT UNSIGNED NULL,
    user_name    VARCHAR(150) NULL,
    action       VARCHAR(80) NOT NULL,
    entity_type  VARCHAR(60) NULL,
    entity_id    VARCHAR(60) NULL,
    description  VARCHAR(500) NULL,
    old_values   JSON NULL,
    new_values   JSON NULL,
    ip_address   VARCHAR(45) NULL,
    user_agent   VARCHAR(255) NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_audit_entity (entity_type, entity_id),
    KEY idx_audit_user (user_id, created_at),
    KEY idx_audit_action (action, created_at),
    KEY idx_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Scheduled task bookkeeping (cron and "poor man's cron")
-- ---------------------------------------------------------------------
CREATE TABLE scheduled_tasks (
    task_name     VARCHAR(100) NOT NULL PRIMARY KEY,
    last_run_at   DATETIME NULL,
    last_status   VARCHAR(255) NULL,
    locked_until  DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET FOREIGN_KEY_CHECKS = 1;

INSERT IGNORE INTO migrations (migration) VALUES ('0001_initial_schema');
