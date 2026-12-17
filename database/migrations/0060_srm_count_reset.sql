-- Migration 0060 - support an SRM Admin resetting a person's monthly warnings.
-- When a reset day arrives (warning = null, countReset = true) HR withdraws the warning but keeps
-- the day on record. (srm_email already exists from 0057; it is now exposed on the employee form.)
ALTER TABLE srm_attendance_days
    ADD COLUMN count_reset TINYINT(1) NOT NULL DEFAULT 0;
