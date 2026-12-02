-- Recurring invoice templates: a client + line items that generate a fresh DRAFT invoice
-- on a schedule (e.g. monthly). The scheduler creates the draft and notifies finance admins
-- to review and send it; nothing is emailed to the customer automatically.
CREATE TABLE IF NOT EXISTS recurring_invoices (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    client_id       INT NOT NULL,
    title           VARCHAR(160) NULL,                 -- a label for the list, e.g. "Monthly retainer"
    currency        CHAR(3) NOT NULL,
    tax_percent     DECIMAL(6,3) NOT NULL DEFAULT 0,
    payment_terms   VARCHAR(60) NULL,
    bill_to         VARCHAR(500) NULL,
    bank_details    TEXT NULL,
    notes           TEXT NULL,
    day_of_month    TINYINT NOT NULL DEFAULT 1,        -- 1..28, the day the invoice is raised
    interval_months TINYINT NOT NULL DEFAULT 1,        -- 1 = monthly, 3 = quarterly, 12 = yearly
    due_days        SMALLINT NULL,                     -- due_date = issue + this many days (null = none)
    auto_send       TINYINT NOT NULL DEFAULT 0,        -- 0 = leave as draft, 1 = mark sent automatically
    active          TINYINT NOT NULL DEFAULT 1,
    next_run_on     DATE NOT NULL,
    last_run_on     DATE NULL,
    last_invoice_id INT NULL,
    created_by      INT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NULL,
    KEY idx_recurring_due (active, next_run_on),
    CONSTRAINT fk_recurring_client FOREIGN KEY (client_id) REFERENCES clients(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS recurring_invoice_items (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    recurring_id  INT NOT NULL,
    description   VARCHAR(500) NOT NULL,
    quantity      DECIMAL(12,3) NOT NULL DEFAULT 1,
    unit_price    DECIMAL(15,2) NOT NULL DEFAULT 0,
    sort_order    INT NOT NULL DEFAULT 0,
    KEY idx_recurring_items (recurring_id),
    CONSTRAINT fk_recurring_items FOREIGN KEY (recurring_id) REFERENCES recurring_invoices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
