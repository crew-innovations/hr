-- Migration 0056 - ready-made "Invoice Staff" role.
-- A user with this role can create invoices and record INCOMING payments ONLY for the clients
-- assigned to them (Finance > Invoice staff access). They never see the money dashboard,
-- turnover, expenses, outgoing payments or any client that is not assigned to them.
-- (The seeder also keeps this role in sync from config/roles.php on fresh installs.)
INSERT IGNORE INTO roles (name, slug, description, is_system)
VALUES ('Invoice Staff', 'invoice_staff',
        'Create invoices & record incoming payments for assigned clients only (no dashboard, turnover or other clients).', 1);

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r CROSS JOIN permissions p
WHERE r.slug = 'invoice_staff' AND p.slug IN ('portal.access', 'finance.invoices');
