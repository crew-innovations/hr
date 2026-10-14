-- Migration 0023 - interns can be paid ('intern') or unpaid ('intern_unpaid'). Existing interns stay paid.
ALTER TABLE employees MODIFY employment_type ENUM('full_time','part_time','contract','intern','intern_unpaid','probation') NOT NULL DEFAULT 'full_time';
