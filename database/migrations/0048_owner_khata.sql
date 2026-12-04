-- Owner "khata": a running personal account for each CEO/owner who withdraws company money for
-- personal use. These are drawings, NOT company expenses, so they are kept entirely separate from
-- payments/expenses and never affect the incoming/outgoing totals. Each owner can be linked to a
-- user login so they can add their own entries. Balance = withdrawn − returned (what they owe back).
CREATE TABLE IF NOT EXISTS owner_accounts (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(190) NOT NULL,
    user_id     INT NULL,                          -- the owner's login, so they can self-add entries
    active      TINYINT NOT NULL DEFAULT 1,
    created_by  INT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NULL,
    KEY idx_owner_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS owner_entries (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    owner_id    INT NOT NULL,
    kind        VARCHAR(10) NOT NULL DEFAULT 'withdraw',  -- withdraw (took money) | deposit (returned money)
    amount      DECIMAL(15,2) NOT NULL,
    currency    CHAR(3) NOT NULL DEFAULT 'PKR',
    entry_date  DATE NOT NULL,
    note        VARCHAR(500) NULL,
    created_by  INT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_owner_entries (owner_id, entry_date),
    CONSTRAINT fk_owner_entries FOREIGN KEY (owner_id) REFERENCES owner_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
