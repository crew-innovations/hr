-- =====================================================================
-- Migration 0003 - allowance claims with receipts, Slack notifications,
-- sign-in liveness details.
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE employees
    ADD COLUMN slack_user_id VARCHAR(40) NULL COMMENT 'Slack member ID for direct messages' AFTER biometric_device_id;

ALTER TABLE attendance_punches
    ADD COLUMN liveness_passed TINYINT(1) NULL COMMENT '1 = head-turn challenge completed' AFTER face_distance,
    ADD COLUMN liveness_challenge VARCHAR(20) NULL AFTER liveness_passed;

CREATE TABLE IF NOT EXISTS allowance_types (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(100) NOT NULL,
    code        VARCHAR(20) NOT NULL,
    description VARCHAR(255) NULL,
    is_active   TINYINT(1) NOT NULL DEFAULT 1,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_allowance_types_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Allowance granted to an employee. requires_receipt = 0 -> paid automatically
-- every month; 1 -> paid only for approved claims (capped at monthly_amount).
CREATE TABLE IF NOT EXISTS employee_allowances (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id        INT UNSIGNED NOT NULL,
    allowance_type_id  INT UNSIGNED NOT NULL,
    monthly_amount     DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Fixed amount, or monthly limit when receipts are required (0 = no limit)',
    requires_receipt   TINYINT(1) NOT NULL DEFAULT 1,
    effective_from     CHAR(7) NOT NULL COMMENT 'First payroll month YYYY-MM',
    is_active          TINYINT(1) NOT NULL DEFAULT 1,
    notes              VARCHAR(255) NULL,
    created_by         INT UNSIGNED NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_employee_allowance (employee_id, allowance_type_id),
    CONSTRAINT fk_emp_allowances_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    CONSTRAINT fk_emp_allowances_type FOREIGN KEY (allowance_type_id) REFERENCES allowance_types(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS allowance_claims (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id        INT UNSIGNED NOT NULL,
    allowance_type_id  INT UNSIGNED NOT NULL,
    expense_date       DATE NOT NULL,
    amount             DECIMAL(12,2) NOT NULL,
    description        VARCHAR(500) NOT NULL,
    status             ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    approved_amount    DECIMAL(12,2) NULL,
    pay_period         CHAR(7) NULL COMMENT 'Payroll month the approved amount is paid in',
    review_note        VARCHAR(500) NULL,
    reviewed_by        INT UNSIGNED NULL,
    reviewed_at        DATETIME NULL,
    submitted_by       INT UNSIGNED NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_allowance_claims_status (status, created_at),
    KEY idx_allowance_claims_pay (employee_id, pay_period, status),
    CONSTRAINT fk_allowance_claims_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    CONSTRAINT fk_allowance_claims_type FOREIGN KEY (allowance_type_id) REFERENCES allowance_types(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS allowance_claim_receipts (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    claim_id       INT UNSIGNED NOT NULL,
    file_path      VARCHAR(255) NOT NULL COMMENT 'Relative to storage/uploads/receipts',
    original_name  VARCHAR(255) NOT NULL,
    mime_type      VARCHAR(100) NOT NULL,
    file_size      INT UNSIGNED NOT NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_claim_receipts_claim (claim_id),
    CONSTRAINT fk_claim_receipts_claim FOREIGN KEY (claim_id) REFERENCES allowance_claims(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Outgoing Slack messages (sent by the scheduler, never blocking a request)
CREATE TABLE IF NOT EXISTS slack_messages (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    target      ENUM('channel','dm') NOT NULL,
    recipient   VARCHAR(60) NULL COMMENT 'Slack member ID for DMs',
    text        TEXT NOT NULL,
    status      ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
    attempts    INT UNSIGNED NOT NULL DEFAULT 0,
    error       VARCHAR(255) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at     DATETIME NULL,
    KEY idx_slack_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO allowance_types (name, code, description) VALUES
    ('Health Allowance', 'HEALTH', 'Medical expenses (doctor, medicines, lab tests)'),
    ('Travel Allowance', 'TRAVEL', 'Fuel, ride-hailing and travel for work');

INSERT IGNORE INTO migrations (migration) VALUES ('0003_allowances_slack_liveness');
