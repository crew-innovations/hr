-- Migration 0058 - grant the new srm.manage permission to Super Admin and HR/Payroll Manager.
-- (The seeder also syncs this from config/permissions.php + config/roles.php on upgrade.)
INSERT INTO permissions (slug, name, module) VALUES
    ('srm.manage', 'Manage the Crew SRM (sales system) integration: switch, pilot list, API key, sync & checks', 'SRM integration')
ON DUPLICATE KEY UPDATE name = VALUES(name), module = VALUES(module);

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r CROSS JOIN permissions p
WHERE p.slug = 'srm.manage' AND r.slug IN ('super_admin', 'hr_manager');
