<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Config;

/**
 * Keeps the permissions table and the default roles in sync with
 * config/permissions.php and config/roles.php. Idempotent.
 */
final class PermissionService
{
    public function sync(): void
    {
        $db = App::db();
        $db->transaction(function () use ($db): void {
            $existing = array_flip($db->fetchColumn('SELECT slug FROM permissions'));
            $isUpgrade = $existing !== [];
            $new = [];
            foreach (Config::get('permissions', []) as $module => $permissions) {
                foreach ($permissions as $slug => $name) {
                    if (!isset($existing[$slug])) {
                        $new[] = $slug;
                    }
                    $db->query(
                        'INSERT INTO permissions (slug, name, module) VALUES (:s, :n, :m)
                         ON DUPLICATE KEY UPDATE name = VALUES(name), module = VALUES(module)',
                        ['s' => $slug, 'n' => $name, 'm' => $module]
                    );
                }
            }
            foreach (Config::get('roles', []) as $slug => $role) {
                $roleId = $db->fetchValue('SELECT id FROM roles WHERE slug = :s', ['s' => $slug]);
                if ($roleId === null) {
                    $roleId = $db->insert('roles', [
                        'name' => $role['name'],
                        'slug' => $slug,
                        'description' => $role['description'],
                        'is_system' => 1,
                    ]);
                    // Default permissions are only applied when the role is first created,
                    // so later customisations made in the UI are preserved.
                    $this->grant((int) $roleId, $role['permissions']);
                } elseif ($isUpgrade && $new) {
                    // Permissions introduced by an upgrade go to the built-in roles that list them.
                    $this->grant((int) $roleId, in_array('*', $role['permissions'], true) ? $new : array_values(array_intersect($new, $role['permissions'])));
                }
            }
        });
    }

    /** @param list<string> $slugs */
    public function grant(int $roleId, array $slugs): void
    {
        $db = App::db();
        if (in_array('*', $slugs, true)) {
            $db->query('INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT :r, id FROM permissions', ['r' => $roleId]);
            return;
        }
        foreach ($slugs as $slug) {
            $db->query(
                'INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT :r, id FROM permissions WHERE slug = :s',
                ['r' => $roleId, 's' => $slug]
            );
        }
    }

    /** @param list<string> $slugs */
    public function setRolePermissions(int $roleId, array $slugs): void
    {
        App::db()->transaction(function ($db) use ($roleId, $slugs): void {
            $db->delete('role_permissions', ['role_id' => $roleId]);
            $this->grant($roleId, $slugs);
        });
    }
}
