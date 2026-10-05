-- Migration 0017 - mark an allowance type as medical (tax-exempt up to a % of basic salary).
SET NAMES utf8mb4;

ALTER TABLE allowance_types
    ADD COLUMN tax_exempt_medical TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active;
