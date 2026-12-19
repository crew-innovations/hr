-- Migration 0061 - Out-of-pocket reimbursements.
-- An allowed employee logs money they spent from their own pocket for the company
-- (tea, food for the team, small supplies). It goes to HR for approval; once approved it
-- shows as "the company owes you" on both the employee and HR screens; HR taps Paid to
-- clear it (owed drops to zero on both sides). Access is per-employee, off by default,
-- set on the employee form like SRM access.
ALTER TABLE employees
    ADD COLUMN reimbursement_access TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS reimbursements (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id  INT UNSIGNED NOT NULL,
    spent_on     DATE NOT NULL,
    amount       DECIMAL(12,2) NOT NULL,
    category     VARCHAR(30) NOT NULL DEFAULT 'other',
    note         VARCHAR(500) NULL,
    status       ENUM('pending','approved','rejected','paid','cancelled') NOT NULL DEFAULT 'pending',
    review_note  VARCHAR(500) NULL,
    reviewed_by  INT UNSIGNED NULL,
    reviewed_at  DATETIME NULL,
    paid_by      INT UNSIGNED NULL,
    paid_at      DATETIME NULL,
    submitted_by INT UNSIGNED NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_reimb_status (status, created_at),
    KEY idx_reimb_emp (employee_id, status),
    CONSTRAINT fk_reimb_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
