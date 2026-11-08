-- Migration 0039 - per-employee monthly paid-leave allowance. NULL = use the company default
-- (Settings → Leave → "monthly_paid_leave"); a value overrides it for this employee only
-- (e.g. 1 paid leave per month instead of 2). Applied when a month's allocation is first created.
ALTER TABLE employees
    ADD COLUMN monthly_paid_leave DECIMAL(4,1) NULL DEFAULT NULL AFTER allowed_distractions;
