<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Exceptions\BusinessRuleException;

final class UserController extends Controller
{
    public function index(Request $request): Response
    {
        $users = $this->db()->fetchAll(
            'SELECT u.*, r.name AS role_name, e.full_name AS employee_name FROM users u JOIN roles r ON r.id = u.role_id
             LEFT JOIN employees e ON e.id = u.employee_id WHERE u.deleted_at IS NULL ORDER BY u.status, u.name'
        );
        return $this->view('users/index', ['title' => 'Users', 'users' => $users]);
    }

    public function create(Request $request): Response
    {
        return $this->form(['status' => 'active', 'employee_id' => $request->query('employee_id')]);
    }

    public function edit(Request $request, string $id): Response
    {
        return $this->form($this->findOrFail('SELECT * FROM users WHERE id = :id AND deleted_at IS NULL', ['id' => $this->intParam($id)]));
    }

    private function form(array $user): Response
    {
        return $this->view('users/form', [
            'title' => empty($user['id']) ? 'New user' : 'Edit user',
            'user' => $user,
            'roles' => $this->db()->fetchAll('SELECT id, name, slug FROM roles ORDER BY id'),
            'employees' => $this->db()->fetchAll(
                'SELECT e.id, e.full_name, e.employee_code FROM employees e WHERE e.deleted_at IS NULL
                 AND (NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id = e.id AND u.deleted_at IS NULL) OR e.id = :cur) ORDER BY e.full_name',
                ['cur' => (int) ($user['employee_id'] ?? 0)]
            ),
        ]);
    }

    private function data(Request $request, ?int $ignoreId): array
    {
        $rules = ['name' => 'required|max:150', 'email' => 'required|email|max:190', 'role_id' => 'required|int', 'employee_id' => 'nullable|int', 'status' => 'required|in:active,disabled'];
        $rules['password'] = $ignoreId ? 'nullable|password' : 'required|password';
        $data = $this->validate($request, $rules);
        if ($this->db()->fetchValue('SELECT id FROM users WHERE email = :e' . ($ignoreId ? ' AND id <> :id' : ''), ['e' => $data['email']] + ($ignoreId ? ['id' => $ignoreId] : []))) {
            throw new ValidationException(['email' => 'This email already has an account.']);
        }
        if (!$this->db()->fetchValue('SELECT id FROM roles WHERE id = :id', ['id' => $data['role_id']])) {
            throw new ValidationException(['role_id' => 'Choose a valid role.']);
        }
        if ($data['password'] !== null && $data['password'] !== $request->input('password_confirmation')) {
            throw new ValidationException(['password' => 'The passwords do not match.']);
        }
        return $data;
    }

    public function store(Request $request): Response
    {
        $data = $this->data($request, null);
        $id = $this->db()->insert('users', [
            'name' => $data['name'], 'email' => $data['email'], 'role_id' => $data['role_id'], 'employee_id' => $data['employee_id'],
            'status' => $data['status'], 'password_hash' => password_hash($data['password'], PASSWORD_DEFAULT),
            'password_changed_at' => $request->input('email_login') ? null : date('Y-m-d H:i:s'),
            'must_change_password' => $request->input('email_login') ? 1 : 0,
        ]);
        App::audit()->log('user.created', 'user', $id, "User {$data['email']} created", null, array_diff_key($data, ['password' => 1]));
        // email_login users choose their own password at first sign-in (synced then), so don't push the temp one
        if (!$request->input('email_login')) {
            App::get(\App\Services\Srm\SrmService::class)->syncPasswordByUser((int) $id, (string) $data['password']);
        }
        if ($request->input('email_login')) {
            App::get(\App\Services\OnboardingService::class)->sendCredentials($id, $data['password'], $this->userId());
            return $this->redirect('/users', 'User created. The login details were emailed to ' . $data['email'] . '; they must choose a new password at first sign-in.');
        }
        return $this->redirect('/users', 'User created.');
    }

    public function update(Request $request, string $id): Response
    {
        $user = $this->findOrFail('SELECT * FROM users WHERE id = :id AND deleted_at IS NULL', ['id' => $this->intParam($id)]);
        $data = $this->data($request, (int) $user['id']);
        $superId = (int) $this->db()->fetchValue("SELECT id FROM roles WHERE slug = 'super_admin'");
        $activeSupers = (int) $this->db()->fetchValue("SELECT COUNT(*) FROM users WHERE role_id = :r AND status = 'active' AND deleted_at IS NULL", ['r' => $superId]);
        if ((int) $user['role_id'] === $superId && $user['status'] === 'active' && $activeSupers <= 1 && ((int) $data['role_id'] !== $superId || $data['status'] !== 'active')) {
            throw new BusinessRuleException('You cannot remove or disable the last active Super Admin.');
        }
        $fields = ['name' => $data['name'], 'email' => $data['email'], 'role_id' => $data['role_id'], 'employee_id' => $data['employee_id'], 'status' => $data['status']];
        if ($data['password']) {
            $fields['password_hash'] = password_hash($data['password'], PASSWORD_DEFAULT);
            $fields['password_changed_at'] = date('Y-m-d H:i:s');
        }
        $this->db()->update('users', $fields, ['id' => $user['id']]);
        if ($data['password'] || $data['status'] !== 'active') {
            $this->db()->delete('remember_tokens', ['user_id' => $user['id']]);
        }
        App::audit()->log('user.updated', 'user', $user['id'], "User {$data['email']} updated", array_intersect_key($user, $fields), array_diff_key($fields, ['password_hash' => 1]) + ($data['password'] ? ['password' => 'changed'] : []));
        if ($data['password']) {
            App::get(\App\Services\Srm\SrmService::class)->syncPasswordByUser((int) $user['id'], (string) $data['password']);
        }
        return $this->redirect('/users', 'User updated.');
    }
}
