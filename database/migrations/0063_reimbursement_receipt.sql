-- Migration 0063 - optional receipt photo/PDF on a reimbursement.
-- The employee may attach one photo of the bill (or a PDF) when logging a spend; it is
-- stored under storage/uploads/receipts/<employee_id>/ like allowance receipts. Optional.
ALTER TABLE reimbursements
    ADD COLUMN receipt_path VARCHAR(255) NULL,
    ADD COLUMN receipt_mime VARCHAR(100) NULL,
    ADD COLUMN receipt_name VARCHAR(255) NULL,
    ADD COLUMN receipt_gzip TINYINT(1) NOT NULL DEFAULT 0;
