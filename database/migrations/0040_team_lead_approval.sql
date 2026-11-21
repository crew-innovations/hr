-- Migration 0040 - two-level approval (team lead -> HR) for leave and early-go requests.
-- employees.manager_id    = the team lead (another employee) who approves this person's
--                           leave / early-go requests first, before it reaches HR.
-- The leave_requests.manager_* columns track that first stage; they stay NULL for requests
-- that do not go through a team lead (feature off, or the employee has no manager). The whole
-- feature is gated by the "team_approval_enabled" setting, which ships OFF.
ALTER TABLE employees
    ADD COLUMN manager_id INT NULL DEFAULT NULL AFTER department_id;

ALTER TABLE leave_requests
    ADD COLUMN manager_status      VARCHAR(20)  NULL DEFAULT NULL,
    ADD COLUMN manager_id          INT          NULL DEFAULT NULL,
    ADD COLUMN manager_reviewed_by INT          NULL DEFAULT NULL,
    ADD COLUMN manager_reviewed_at DATETIME     NULL DEFAULT NULL,
    ADD COLUMN manager_note        VARCHAR(500) NULL DEFAULT NULL;

CREATE INDEX idx_leave_requests_manager ON leave_requests (manager_id, manager_status);
