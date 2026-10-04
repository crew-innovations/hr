-- Migration 0016 - named work shifts (custom hours, overnight, weekly off, tracked hours).
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS shifts (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name               VARCHAR(80) NOT NULL,
    mode               ENUM('office','remote') NOT NULL DEFAULT 'office',
    start_time         TIME NOT NULL DEFAULT '09:00:00',
    end_time           TIME NOT NULL DEFAULT '18:00:00',
    weekly_off         VARCHAR(20) NOT NULL DEFAULT '7',
    grace_minutes      INT UNSIGNED NULL,
    opens_before_min   INT UNSIGNED NULL,
    full_day_minutes   INT UNSIGNED NOT NULL DEFAULT 0,
    break_flexible     TINYINT(1) NOT NULL DEFAULT 1,
    break_start        TIME NULL,
    break_end          TIME NULL,
    is_active          TINYINT(1) NOT NULL DEFAULT 1,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at         DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE employees
    ADD COLUMN shift_id INT UNSIGNED NULL AFTER attendance_provider,
    ADD CONSTRAINT fk_employees_shift FOREIGN KEY (shift_id) REFERENCES shifts (id) ON DELETE SET NULL;
