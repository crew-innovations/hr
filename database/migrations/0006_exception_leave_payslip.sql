-- Migration 0006 - exception leave shown separately on payroll items / payslips.
SET NAMES utf8mb4;

ALTER TABLE payroll_items
    ADD COLUMN exception_leave_days DECIMAL(5,1) NOT NULL DEFAULT 0.0 COMMENT 'Paid exception leave (not from the balance)' AFTER paid_leave_days;

INSERT IGNORE INTO migrations (migration) VALUES ('0006_exception_leave_payslip');
