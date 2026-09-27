-- =====================================================================
-- Migration 0002 - employee self-service, leave requests, web sign-in
-- (office network + live selfie), notifications, employee documents.
-- =====================================================================

SET NAMES utf8mb4;

-- Employee onboarding / profile workflow and face reference
ALTER TABLE employees
    ADD COLUMN education VARCHAR(255) NULL AFTER address,
    ADD COLUMN profile_status ENUM('pending','submitted','changes_requested','approved') NOT NULL DEFAULT 'approved' AFTER status,
    ADD COLUMN profile_submitted_at DATETIME NULL AFTER profile_status,
    ADD COLUMN profile_reviewed_at DATETIME NULL AFTER profile_submitted_at,
    ADD COLUMN profile_reviewed_by INT UNSIGNED NULL AFTER profile_reviewed_at,
    ADD COLUMN profile_review_note VARCHAR(500) NULL AFTER profile_reviewed_by,
    ADD COLUMN face_descriptor TEXT NULL COMMENT 'JSON array of 128 floats from the enrolment selfie' AFTER profile_review_note,
    ADD COLUMN face_selfie_path VARCHAR(255) NULL AFTER face_descriptor,
    ADD COLUMN face_enrolled_at DATETIME NULL AFTER face_selfie_path,
    ADD COLUMN pending_face_descriptor TEXT NULL COMMENT 'Submitted selfie awaiting HR approval' AFTER face_enrolled_at,
    ADD COLUMN pending_face_selfie_path VARCHAR(255) NULL AFTER pending_face_descriptor,
    MODIFY COLUMN attendance_provider ENUM('manual','csv','biometric','web') NOT NULL DEFAULT 'manual';

ALTER TABLE attendance_records
    MODIFY COLUMN source ENUM('manual','csv','biometric','api','web','request','auto') NOT NULL DEFAULT 'manual';

-- Minimum notice for leave requests (NULL = can be requested any time, e.g. sick leave)
ALTER TABLE leave_types
    ADD COLUMN min_notice_hours INT UNSIGNED NULL COMMENT 'Hours before the first day starts; NULL = any time' AFTER uses_balance,
    ADD COLUMN backdate_days INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'How many days in the past may be requested' AFTER min_notice_hours,
    ADD COLUMN requestable TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Employees may request it from the portal' AFTER backdate_days;

UPDATE leave_types SET min_notice_hours = 12, backdate_days = 0 WHERE code IN ('CL', 'OPL', 'UL');
UPDATE leave_types SET min_notice_hours = NULL, backdate_days = 7 WHERE code = 'SL';

CREATE TABLE IF NOT EXISTS employee_documents (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id    INT UNSIGNED NOT NULL,
    doc_type       VARCHAR(40) NOT NULL,
    title          VARCHAR(150) NULL,
    file_path      VARCHAR(255) NOT NULL COMMENT 'Relative to storage/uploads/documents',
    original_name  VARCHAR(255) NOT NULL,
    mime_type      VARCHAR(100) NOT NULL,
    file_size      INT UNSIGNED NOT NULL,
    uploaded_by    INT UNSIGNED NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at     DATETIME NULL,
    KEY idx_employee_documents_employee (employee_id),
    CONSTRAINT fk_employee_documents_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_requests (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id       INT UNSIGNED NOT NULL,
    kind              ENUM('leave','late_arrival') NOT NULL DEFAULT 'leave',
    leave_type_id     INT UNSIGNED NULL,
    start_date        DATE NOT NULL,
    end_date          DATE NOT NULL,
    day_part          ENUM('full','half') NOT NULL DEFAULT 'full',
    expected_arrival  TIME NULL,
    working_days      DECIMAL(5,1) NOT NULL DEFAULT 0.0,
    reason            VARCHAR(1000) NOT NULL,
    status            ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    review_note       VARCHAR(500) NULL,
    reviewed_by       INT UNSIGNED NULL,
    reviewed_at       DATETIME NULL,
    submitted_by      INT UNSIGNED NULL,
    submitted_ip      VARCHAR(45) NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_leave_requests_status (status, start_date),
    KEY idx_leave_requests_employee (employee_id, start_date),
    CONSTRAINT fk_leave_requests_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
    CONSTRAINT fk_leave_requests_type FOREIGN KEY (leave_type_id) REFERENCES leave_types(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance_punches (
    id                    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id           INT UNSIGNED NOT NULL,
    punch_type            ENUM('in','out') NOT NULL,
    punched_at            DATETIME NOT NULL,
    ip_address            VARCHAR(45) NOT NULL,
    user_agent            VARCHAR(255) NULL,
    selfie_path           VARCHAR(255) NULL,
    face_distance         DECIMAL(6,4) NULL,
    result                ENUM('accepted','rejected') NOT NULL,
    reject_reason         VARCHAR(255) NULL,
    attendance_record_id  BIGINT UNSIGNED NULL,
    created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_punches_employee (employee_id, punched_at),
    KEY idx_punches_date (punched_at),
    CONSTRAINT fk_punches_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    title       VARCHAR(190) NOT NULL,
    body        VARCHAR(500) NULL,
    url         VARCHAR(255) NULL,
    read_at     DATETIME NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_notifications_user (user_id, read_at, id),
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO migrations (migration) VALUES ('0002_self_service_attendance');
