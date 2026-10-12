-- Migration 0021 - Optional proof attachment on a "Fix my attendance" request.
SET NAMES utf8mb4;
ALTER TABLE leave_requests ADD COLUMN proof_path VARCHAR(255) NULL AFTER corr_check_out;
