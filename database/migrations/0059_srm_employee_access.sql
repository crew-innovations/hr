-- Migration 0059 - per-employee SRM access + role (set on the employee form).
-- HR decides who is an SRM person and their SRM role; office hours come from the employee's shift
-- or the company hours. Inert until the SRM module is switched on.
ALTER TABLE employees
    ADD COLUMN srm_access TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN srm_role   VARCHAR(20) NOT NULL DEFAULT 'TEAM_MEMBER';

-- Carry over anyone already chosen in the interim "SRM employees" settings list (a JSON array of
-- ids like [12,34]). Matched by token to stay portable across MySQL/MariaDB (no JSON functions).
UPDATE employees e
JOIN (SELECT setting_value FROM settings WHERE setting_key = 'srm_pilot_ids') s
  ON CONCAT(',', REPLACE(REPLACE(REPLACE(s.setting_value, '[', ','), ']', ','), ' ', ''), ',')
     LIKE CONCAT('%,', e.id, ',%')
SET e.srm_access = 1;
