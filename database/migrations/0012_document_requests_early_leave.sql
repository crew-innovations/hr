-- Migration 0012 - HR asks for documents; leaving early needs HR approval.
SET NAMES utf8mb4;

-- HR asks an employee for a (new or replacement) document
CREATE TABLE IF NOT EXISTS document_requests (
    id                     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id            INT UNSIGNED NOT NULL,
    doc_type               VARCHAR(30) NOT NULL,
    note                   VARCHAR(500) NULL,
    replace_document_id    INT UNSIGNED NULL COMMENT 'Document to be replaced (re-upload)',
    status                 ENUM('open','done','cancelled') NOT NULL DEFAULT 'open',
    requested_by           INT UNSIGNED NULL,
    fulfilled_document_id  INT UNSIGNED NULL,
    fulfilled_at           DATETIME NULL,
    created_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_document_requests_employee (employee_id, status),
    CONSTRAINT fk_document_requests_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "Leave early" requests: the time the employee wants to leave
ALTER TABLE leave_requests
    MODIFY COLUMN kind ENUM('leave','late_arrival','early_leave') NOT NULL DEFAULT 'leave',
    ADD COLUMN leave_at TIME NULL COMMENT 'Early leave: time the employee leaves' AFTER expected_arrival;

INSERT IGNORE INTO migrations (migration) VALUES ('0012_document_requests_early_leave');
