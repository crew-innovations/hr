<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;

final class DepartmentController extends Controller
{
    public function index(Request $request): Response
    {
        $departments = $this->db()->fetchAll(
            "SELECT d.*, (SELECT COUNT(*) FROM employees e WHERE e.department_id = d.id AND e.deleted_at IS NULL AND e.status = 'active') AS employees
             FROM departments d WHERE d.deleted_at IS NULL ORDER BY d.is_active DESC, d.name"
        );
        return $this->view('departments/index', ['title' => 'Departments', 'departments' => $departments]);
    }

    public function show(Request $request, string $id): Response
    {
        $department = $this->findOrFail('SELECT * FROM departments WHERE id = :id AND deleted_at IS NULL', ['id' => $this->intParam($id)]);
        $employees = $this->db()->fetchAll(
            'SELECT id, employee_code, full_name, designation, email, status, joining_date, photo_path FROM employees
             WHERE department_id = :d AND deleted_at IS NULL ORDER BY status = \'active\' DESC, full_name',
            ['d' => $department['id']]
        );
        return $this->view('departments/show', ['title' => $department['name'], 'department' => $department, 'employees' => $employees]);
    }

    private function data(Request $request, ?int $ignoreId = null): array
    {
        $data = $this->validate($request, ['name' => 'required|max:150', 'code' => 'nullable|max:30', 'description' => 'nullable|max:255']);
        $exists = $this->db()->fetchValue(
            'SELECT id FROM departments WHERE name = :n AND deleted_at IS NULL' . ($ignoreId ? ' AND id <> :id' : ''),
            ['n' => $data['name']] + ($ignoreId ? ['id' => $ignoreId] : [])
        );
        if ($exists) {
            throw new ValidationException(['name' => 'A department with this name already exists.']);
        }
        return $data;
    }

    public function store(Request $request): Response
    {
        $data = $this->data($request);
        $id = $this->db()->insert('departments', $data);
        App::audit()->log('department.created', 'department', $id, "Department {$data['name']} created", null, $data);
        return $this->redirect('/departments', 'Department added.');
    }

    public function update(Request $request, string $id): Response
    {
        $department = $this->findOrFail('SELECT * FROM departments WHERE id = :id', ['id' => $this->intParam($id)]);
        $data = $this->data($request, (int) $department['id']);
        $this->db()->update('departments', $data, ['id' => $department['id']]);
        App::audit()->log('department.updated', 'department', $department['id'], "Department {$data['name']} updated", $department, $data);
        return $this->redirect('/departments', 'Department updated.');
    }

    public function toggle(Request $request, string $id): Response
    {
        $department = $this->findOrFail('SELECT * FROM departments WHERE id = :id', ['id' => $this->intParam($id)]);
        $active = $department['is_active'] ? 0 : 1;
        $this->db()->update('departments', ['is_active' => $active], ['id' => $department['id']]);
        App::audit()->log('department.' . ($active ? 'enabled' : 'disabled'), 'department', $department['id'], "Department {$department['name']} " . ($active ? 'enabled' : 'disabled'));
        return $this->redirect('/departments', 'Department ' . ($active ? 'enabled' : 'disabled') . '.');
    }
}
