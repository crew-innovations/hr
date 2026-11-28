-- Migration 0044 - encrypt client data at rest (AES-256-GCM via App\Support\Crypto).
-- Client name, company, email, phone, address, tax number and notes are stored encrypted, so a
-- database leak never exposes who the clients are. The columns are widened to TEXT to hold the
-- ciphertext, and a separate "company" field is added (often the same as the name).
ALTER TABLE clients DROP INDEX idx_clients_name;
ALTER TABLE clients
    ADD COLUMN company TEXT NULL AFTER name,
    MODIFY COLUMN name       TEXT NOT NULL,
    MODIFY COLUMN email      TEXT NULL,
    MODIFY COLUMN phone      TEXT NULL,
    MODIFY COLUMN address    TEXT NULL,
    MODIFY COLUMN tax_number TEXT NULL,
    MODIFY COLUMN notes      TEXT NULL;
