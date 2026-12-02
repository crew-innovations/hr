-- The TOTP secret is stored encrypted (AES-256-GCM), which makes it ~83 characters:
-- 'v1:' + base64(12-byte IV + 16-byte tag + ciphertext). The original VARCHAR(64) was
-- too small, so enabling 2FA on a strict-mode MySQL/MariaDB failed with "Data too long"
-- (an Error 500 on the 2FA setup screen). Widen it so the ciphertext fits.
ALTER TABLE users
    MODIFY COLUMN totp_secret VARCHAR(255) NULL;
