<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Exceptions\BusinessRuleException;
use App\Services\PermissionService;

final class RoleController extends Controller
{
    public function index(Request $request): Response
    {
        $roles = $this->db()->fetchAll(
            'SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id AND u.deleted_at IS NULL) AS users,
                    (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) AS permissions FROM roles r ORDER BY r.id'
        );
        return $this->view('roles/index', ['title' => 'Roles', 'roles' => $roles]);
    }

    public function create(Request $request): Response
    {
        return $this->form([]);
    }

    public function edit(Request $request, string $id): Response
    {
        return $this->form($this->findOrFail('SELECT * FROM roles WHERE id = :id', ['id' => $this->intParam($id)]));
    }

    private function form(array $role): Response
    {
        $granted = empty($role['id']) ? [] : $this->db()->fetchColumn(
            'SELECT p.slug FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = :r',
            ['r' => $role['id']]
        );
        return $this->view('roles/form', ['title' => empty($role['id']) ? 'New role' : 'Edit role', 'role' => $role, 'granted' => $granted, 'catalogue' => Config::get('permissions')]);
    }

    private function save(Request $request, ?array $role): Response
    {
        $data = $this->validate($request, ['name' => 'required|max:100', 'description' => 'nullable|max:255']);
        if (($role['slug'] ?? '') === 'super_admin') {
            throw new BusinessRuleException('The Super Admin role always has every permission and cannot be edited.');
        }
        $slug = $role['slug'] ?? trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($data['name'])), '_');
        if (!$role && $this->db()->fetchValue('SELECT id FROM roles WHERE slug = :s', ['s' => $slug])) {
            throw new ValidationException(['name' => 'A role with this name already exists.']);
        }
        $valid = [];
        foreach (Config::get('permissions') as $perms) {
            $valid = array_merge($valid, array_keys($perms));
        }
        $permissions = array_values(array_intersect(array_map('strval', $request->array('permissions')), $valid));
        $id = $this->db()->transaction(function ($db) use ($role, $data, $slug, $permissions) {
            if ($role) {
                $db->update('roles', ['name' => $data['name'], 'description' => $data['description']], ['id' => $role['id']]);
                $id = (int) $role['id'];
            } else {
                $id = $db->insert('roles', ['name' => $data['name'], 'slug' => $slug, 'description' => $data['description']]);
            }
            (new PermissionService())->setRolePermissions($id, $permissions);
            return $id;
        });
        App::audit()->log($role ? 'role.updated' : 'role.created', 'role', $id, "Role {$data['name']} saved", null, ['permissions' => $permissions]);
        return $this->redirect('/roles', 'Role saved.');
    }

    public function store(Request $request): Response
    {
        return $this->save($request, null);
    }

    public function update(Request $request, string $id): Response
    {
        return $this->save($request, $this->findOrFail('SELECT * FROM roles WHERE id = :id', ['id' => $this->intParam($id)]));
    }
}
