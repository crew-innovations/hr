-- =====================================================================
-- Migration 0005 - exception leave: paid leave that does NOT use the
-- monthly paid-leave balance (bad weather, personal matters, extra leave
-- approved by management). HR only; a reason is required.
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE leave_types
    ADD COLUMN always_paid TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = paid without using the monthly balance (exception leave)' AFTER uses_balance;

INSERT IGNORE INTO leave_types (name, code, uses_balance, always_paid, sort_order, requestable)
VALUES ('Exception Leave (paid, not from balance)', 'EX', 0, 1, 5, 0);

INSERT IGNORE INTO migrations (migration) VALUES ('0005_exception_leave');
