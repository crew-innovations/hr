-- Two currencies, kept separate (never converted into each other):
--   * OUTGOING (expenses, salaries, owner drawings) is the home currency, PKR.
--   * INCOMING (invoices, money received) lands in the UAE account, so it is AED; incoming in other
--     currencies (CAD, NZD...) is converted to AED.
-- Both can be changed later in Settings -> Invoicing & Finance.
INSERT INTO settings (setting_key, setting_value, setting_group, is_encrypted)
VALUES ('base_currency', 'PKR', 'finance', 0)
ON DUPLICATE KEY UPDATE setting_value = 'PKR';

INSERT INTO settings (setting_key, setting_value, setting_group, is_encrypted)
VALUES ('incoming_currency', 'AED', 'finance', 0)
ON DUPLICATE KEY UPDATE setting_value = 'AED';
