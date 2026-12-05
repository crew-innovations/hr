-- One-time backfill: payrolls that were marked PAID before salary-to-expense recording existed have
-- no expense rows. Create one outgoing "salary" expense per employee for each such run, in PKR, dated
-- to when the run was marked paid (falling back to today). Idempotent via NOT EXISTS, so runs that
-- already have salary expenses (anything paid after this feature shipped) are skipped.
INSERT INTO payments (direction, payroll_run_id, employee_id, paid_on, currency, amount, rate_to_base, base_amount, category, counter, note, created_by)
SELECT 'out', r.id, i.employee_id, DATE(COALESCE(r.paid_at, NOW())), 'PKR',
       i.net_salary, 1.00000000, i.net_salary, 'salary', LEFT(e.full_name, 80), CONCAT('Salary ', r.period), r.paid_by
FROM payroll_runs r
JOIN payroll_items i ON i.payroll_run_id = r.id
JOIN employees e ON e.id = i.employee_id
WHERE r.status = 'paid'
  AND i.net_salary > 0
  AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.payroll_run_id = r.id);
