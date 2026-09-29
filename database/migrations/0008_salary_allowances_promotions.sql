-- Migration 0008 - allowances become part of the salary record; promotions & salary revisions.
--  * Each salary record lists its allowances (fixed = paid every month, receipts = paid from
--    the employee's receipts up to the amount). No separate lump "Allowances" amount any more,
--    so nothing can be paid twice.
--  * Salary records carry the type of change (increment, promotion, ...) and, for a promotion,
--    the new designation / department.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS salary_structure_allowances (
    id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    salary_structure_id  INT UNSIGNED NOT NULL,
    allowance_type_id    INT UNSIGNED NOT NULL,
    amount               DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Fixed monthly amount, or monthly limit when receipts are required (0 = no limit)',
    requires_receipt     TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY uq_structure_allowance (salary_structure_id, allowance_type_id),
    CONSTRAINT fk_ssa_structure FOREIGN KEY (salary_structure_id) REFERENCES salary_structures(id) ON DELETE CASCADE,
    CONSTRAINT fk_ssa_type FOREIGN KEY (allowance_type_id) REFERENCES allowance_types(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE salary_structures
    ADD COLUMN change_type ENUM('initial','increment','promotion','revision','correction') NOT NULL DEFAULT 'revision' AFTER effective_from,
    ADD COLUMN designation VARCHAR(150) NULL COMMENT 'New designation (promotion)' AFTER change_type,
    ADD COLUMN previous_designation VARCHAR(150) NULL AFTER designation,
    ADD COLUMN department_id INT UNSIGNED NULL COMMENT 'New department (promotion / transfer)' AFTER previous_designation,
    ADD COLUMN applied_at DATETIME NULL COMMENT 'When the new designation/department was applied to the employee' AFTER department_id;

UPDATE salary_structures SET change_type = 'initial' WHERE reason = 'Initial salary';
UPDATE salary_structures s
    JOIN (SELECT employee_id, MIN(id) AS first_id FROM salary_structures GROUP BY employee_id) f ON f.first_id = s.id
    SET s.change_type = 'initial';

-- The old lump "Allowances" amount becomes a "General Allowance" line (same amount, paid the same way).
INSERT INTO allowance_types (name, code, description, is_active)
    SELECT 'General Allowance', 'GENERAL', 'Fixed allowance moved from the old salary "Allowances" amount', 1
    FROM DUAL WHERE EXISTS (SELECT 1 FROM salary_structures WHERE allowances > 0)
      AND NOT EXISTS (SELECT 1 FROM allowance_types WHERE code = 'GENERAL');
INSERT IGNORE INTO salary_structure_allowances (salary_structure_id, allowance_type_id, amount, requires_receipt)
    SELECT s.id, t.id, s.allowances, 0 FROM salary_structures s JOIN allowance_types t ON t.code = 'GENERAL' WHERE s.allowances > 0;
UPDATE salary_structures SET allowances = 0 WHERE allowances > 0;

-- Allowances assigned separately before: copied into the salary record in force when they
-- started and every later one.
INSERT IGNORE INTO salary_structure_allowances (salary_structure_id, allowance_type_id, amount, requires_receipt)
    SELECT s.id, a.allowance_type_id, a.monthly_amount, a.requires_receipt
    FROM employee_allowances a
    JOIN salary_structures s ON s.employee_id = a.employee_id
    WHERE a.is_active = 1 AND (
        s.effective_from >= CONCAT(a.effective_from, '-01')
        OR s.id = (SELECT s2.id FROM salary_structures s2 WHERE s2.employee_id = a.employee_id AND s2.effective_from <= CONCAT(a.effective_from, '-01')
                   ORDER BY s2.effective_from DESC, s2.id DESC LIMIT 1)
    );

INSERT IGNORE INTO migrations (migration) VALUES ('0008_salary_allowances_promotions');
