-- Migration 0042 - make the invoice fully editable per-invoice.
-- bill_to     : overrides the "Bill To" name/address shown on the PDF (blank = use the client's).
-- bank_details: the account details printed in the footer (blank = use the company default setting).
ALTER TABLE invoices
    ADD COLUMN bill_to      VARCHAR(500) NULL AFTER client_id,
    ADD COLUMN bank_details TEXT         NULL AFTER notes;
