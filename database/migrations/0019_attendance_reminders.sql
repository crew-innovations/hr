-- Migration 0019 - "Your attendance is not marked" reminders.
-- Tracks how many sign-in reminders each employee has been sent on a given day,
-- so the hourly job sends at most the configured number (default 2) and never
-- repeats within the interval. Employees on (pending or approved) leave are skipped.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS attendance_reminders (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id   INT UNSIGNED NOT NULL,
    remind_date   DATE NOT NULL,
    sent_count    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_sent_at  DATETIME NULL,
    UNIQUE KEY uq_attendance_reminder (employee_id, remind_date),
    CONSTRAINT fk_attendance_reminder_employee FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
