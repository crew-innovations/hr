-- Migration 0035 - new permission: delete audit logs. Registered here so it exists on deploy,
-- and granted to the Super Admin and Admin roles. (The seeder also re-syncs permissions.)
INSERT INTO permissions (slug, name, module) VALUES ('audit_logs.delete', 'Delete audit logs', 'Logs')
    ON DUPLICATE KEY UPDATE name = VALUES(name), module = VALUES(module);

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r CROSS JOIN permissions p
WHERE p.slug = 'audit_logs.delete' AND r.slug IN ('super_admin', 'admin');
