-- Migration 0038 - per-employee allowed apps. A comma-separated list of window-title words
-- (e.g. "whatsapp") that are NOT flagged as a distraction for this employee — for roles such as
-- customer support who legitimately use WhatsApp while working.
ALTER TABLE employees
    ADD COLUMN allowed_distractions VARCHAR(255) NULL DEFAULT NULL AFTER attendance_provider;
