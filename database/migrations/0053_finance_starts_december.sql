-- The finance module is used from December 2026 onward. Any auto-created payroll salary expense that
-- the backfill dated before December (i.e. salaries paid before finance started) is removed, so the
-- expenses begin cleanly in December. Only payroll-linked salary rows are touched; manually entered
-- expenses (payroll_run_id IS NULL) are never affected.
DELETE FROM payments
WHERE payroll_run_id IS NOT NULL
  AND direction = 'out'
  AND category = 'salary'
  AND paid_on < '2026-12-01';
