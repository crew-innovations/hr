-- Migration 0041 - Invoicing & finance module (ships OFF; gated by "invoicing_enabled").
-- Multi-currency: every payment stores its original currency + amount and a rate to the base
-- currency, so dashboards can total in the base currency while keeping the original on record.
-- Access to this module additionally requires the user to pass Google-Authenticator (TOTP) 2FA.

CREATE TABLE IF NOT EXISTS clients (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(190) NOT NULL,
    email       VARCHAR(190) NULL,
    phone       VARCHAR(40)  NULL,
    address     VARCHAR(500) NULL,
    country     VARCHAR(80)  NULL,
    currency    CHAR(3)      NULL,
    tax_number  VARCHAR(60)  NULL,
    notes       VARCHAR(1000) NULL,
    created_by  INT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NULL,
    deleted_at  DATETIME NULL,
    KEY idx_clients_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invoices (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    invoice_number VARCHAR(40) NOT NULL,
    client_id      INT NOT NULL,
    currency       CHAR(3) NOT NULL,
    issue_date     DATE NOT NULL,
    due_date       DATE NULL,
    payment_terms  VARCHAR(60) NULL,
    status         VARCHAR(20) NOT NULL DEFAULT 'draft',
    subtotal       DECIMAL(15,2) NOT NULL DEFAULT 0,
    tax_percent    DECIMAL(6,3)  NOT NULL DEFAULT 0,
    tax_amount     DECIMAL(15,2) NOT NULL DEFAULT 0,
    total          DECIMAL(15,2) NOT NULL DEFAULT 0,
    amount_paid    DECIMAL(15,2) NOT NULL DEFAULT 0,
    notes          VARCHAR(1000) NULL,
    created_by     INT NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NULL,
    deleted_at     DATETIME NULL,
    UNIQUE KEY uq_invoice_number (invoice_number),
    KEY idx_invoices_client (client_id),
    KEY idx_invoices_status (status, issue_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invoice_items (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    invoice_id  INT NOT NULL,
    description VARCHAR(500) NOT NULL,
    quantity    DECIMAL(12,3) NOT NULL DEFAULT 1,
    unit_price  DECIMAL(15,2) NOT NULL DEFAULT 0,
    amount      DECIMAL(15,2) NOT NULL DEFAULT 0,
    sort_order  INT NOT NULL DEFAULT 0,
    KEY idx_invoice_items_invoice (invoice_id),
    CONSTRAINT fk_invoice_items_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS payments (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    direction    VARCHAR(10) NOT NULL,              -- 'in' (received) or 'out' (paid)
    invoice_id   INT NULL,
    client_id    INT NULL,
    paid_on      DATE NOT NULL,
    currency     CHAR(3) NOT NULL,
    amount       DECIMAL(15,2) NOT NULL,            -- in `currency`
    rate_to_base DECIMAL(18,8) NOT NULL DEFAULT 1,  -- 1 unit of `currency` = this many base units
    base_amount  DECIMAL(15,2) NOT NULL,            -- amount converted to the base currency
    method       VARCHAR(40) NULL,
    counter      VARCHAR(80) NULL,                  -- which office / counter received or paid
    category     VARCHAR(40) NULL,                  -- outgoing bucket: salary, rent, vendor, tax, other
    reference    VARCHAR(120) NULL,
    note         VARCHAR(500) NULL,
    created_by   INT NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_payments_dir_date (direction, paid_on),
    KEY idx_payments_invoice (invoice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- cached exchange rates (1 unit of `quote` = `rate` units of `base`)
CREATE TABLE IF NOT EXISTS currency_rates (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    base       CHAR(3) NOT NULL,
    quote      CHAR(3) NOT NULL,
    rate       DECIMAL(18,8) NOT NULL,
    as_of      DATE NOT NULL,
    fetched_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_rate (base, quote, as_of)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Google Authenticator (TOTP) two-factor, used to open the finance module
ALTER TABLE users
    ADD COLUMN totp_secret       VARCHAR(64) NULL,
    ADD COLUMN totp_enabled      TINYINT NOT NULL DEFAULT 0,
    ADD COLUMN totp_confirmed_at DATETIME NULL;
