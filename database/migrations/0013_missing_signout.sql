-- Migration 0013 - reminder and penalty when an employee leaves without signing out.
SET NAMES utf8mb4;

ALTER TABLE attendance_records
    ADD COLUMN signout_reminder_at DATETIME NULL AFTER absence_alert_at,
    ADD COLUMN missing_signout_at DATETIME NULL AFTER signout_reminder_at,
    ADD COLUMN status_before_missing_signout VARCHAR(30) NULL AFTER missing_signout_at,
    ADD COLUMN leave_type_before_missing_signout INT UNSIGNED NULL AFTER status_before_missing_signout;
