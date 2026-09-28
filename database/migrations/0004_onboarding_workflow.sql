-- =====================================================================
-- Migration 0004 - simplified onboarding: HR creates the account with
-- name + email + temporary password; the employee completes the profile;
-- HR fills in employment details (joining date, salary, ...) after approval.
-- =====================================================================

SET NAMES utf8mb4;

-- joining date is set by HR after the profile is approved (NULL = setup pending)
ALTER TABLE employees
    MODIFY joining_date DATE NULL;

ALTER TABLE users
    ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0 AFTER password_changed_at;

-- stored files may be gzip-compressed at rest (PDFs); served decompressed
ALTER TABLE employee_documents
    ADD COLUMN stored_gzip TINYINT(1) NOT NULL DEFAULT 0 AFTER file_size;

ALTER TABLE allowance_claim_receipts
    ADD COLUMN stored_gzip TINYINT(1) NOT NULL DEFAULT 0 AFTER file_size;

INSERT IGNORE INTO migrations (migration) VALUES ('0004_onboarding_workflow');
