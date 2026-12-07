-- Optional discount on an invoice, applied to the subtotal before tax.
-- total = (subtotal - discount) + tax on (subtotal - discount).
ALTER TABLE invoices
    ADD COLUMN discount_amount DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER subtotal;
ALTER TABLE recurring_invoices
    ADD COLUMN discount_amount DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER tax_percent;
