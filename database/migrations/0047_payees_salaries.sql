-- People we pay OUTSIDE the payroll run: the CEO (no payroll salary set), a cleaner who takes
-- his pay in bits (1000 here, 2000 there), a terminated employee still owed their last salary.
-- Each payout is still an outgoing payment (category 'salary') linked to the payee, so the money
-- shows in the outgoing totals and every payout to a person can be summed easily.
CREATE TABLE IF NOT EXISTS payees (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    name           VARCHAR(190) NOT NULL,
    role           VARCHAR(120) NULL,                 -- e.g. CEO, Cleaner, Ex-employee
    monthly_amount DECIMAL(15,2) NULL,                -- expected pay per month, if fixed (blank = ad-hoc)
    currency       CHAR(3) NOT NULL DEFAULT 'PKR',
    active         TINYINT NOT NULL DEFAULT 1,
    notes          VARCHAR(500) NULL,
    created_by     INT NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NULL,
    KEY idx_payees_active (active, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE payments
    ADD COLUMN payee_id INT NULL AFTER client_id,
    ADD KEY idx_payments_payee (payee_id);
