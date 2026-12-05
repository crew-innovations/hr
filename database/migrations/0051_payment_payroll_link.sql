-- When a payroll run is marked PAID, each employee's net salary is written as an outgoing expense
-- (category 'salary', dated on the pay date, one row per person). These columns link each such
-- payment back to its payroll run and employee so they can be regenerated/removed together.
ALTER TABLE payments
    ADD COLUMN payroll_run_id INT NULL AFTER payee_id,
    ADD COLUMN employee_id INT NULL AFTER payroll_run_id,
    ADD KEY idx_payments_payroll (payroll_run_id);
