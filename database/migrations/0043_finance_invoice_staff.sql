-- Migration 0043 - restricted "accounts person" access to invoicing.
-- A user with the finance.invoices permission (but not finance.view) can create invoices ONLY for
-- the clients assigned to them here, and never sees the money dashboard, payments or other clients.
CREATE TABLE IF NOT EXISTS finance_user_clients (
    user_id   INT NOT NULL,
    client_id INT NOT NULL,
    PRIMARY KEY (user_id, client_id),
    KEY idx_fuc_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
