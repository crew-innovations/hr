-- Migration 0064 - conditional approval for allowance (receipt) claims.
-- HR can approve a claim "on condition" — typically that the employee hands in the ORIGINAL
-- hard bills — which accepts it in principle but does NOT add it to salary yet. Only a later
-- full approval (once the originals are received) pays it with the salary.
--   pending -> conditional -> approved (in salary)
--   pending/conditional -> rejected
-- The new 'conditional' status sits between pending and approved; condition_note holds what the
-- employee must do (shown to them in the app).
ALTER TABLE allowance_claims
    MODIFY COLUMN status ENUM('pending','conditional','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    ADD COLUMN condition_note VARCHAR(500) NULL AFTER review_note;
