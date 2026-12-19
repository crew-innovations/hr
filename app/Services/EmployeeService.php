<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Database;
use App\Core\ValidationException;

class EmployeeService
{
    public const FIELDS = [
        'employee_code', 'full_name', 'father_name', 'date_of_birth', 'cnic', 'gender', 'phone', 'email', 'address',
        'emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relation',
        'joining_date', 'exit_date', 'department_id', 'manager_id', 'designation', 'employment_type', 'status',
        'payment_method', 'bank_name', 'account_title', 'account_number', 'iban',
        'biometric_id', 'biometric_device_id', 'slack_user_id', 'attendance_provider', 'allowed_distractions', 'active_apps', 'monthly_paid_leave', 'shift_id', 'notes', 'photo_path',
        'srm_access', 'srm_role', 'srm_email',
        'reimbursement_access',
    ];

    public const RULES = [
        'employee_code' => 'nullable|max:30|alpha_dash',
        'full_name' => 'required|max:150',
        'father_name' => 'nullable|max:150',
        'date_of_birth' => 'nullable|date',
        'cnic' => 'nullable|max:30',
        'gender' => 'nullable|in:male,female,other',
        'phone' => 'nullable|phone',
        'email' => 'nullable|email|max:190',
        'address' => 'nullable|max:500',
        'emergency_contact_name' => 'nullable|max:150',
        'emergency_contact_phone' => 'nullable|phone',
        'emergency_contact_relation' => 'nullable|max:60',
        'joining_date' => 'required|date',
        'exit_date' => 'nullable|date',
        'department_id' => 'nullable|int',
        'manager_id' => 'nullable|int',
        'designation' => 'nullable|max:150',
        'employment_type' => 'required|in:full_time,part_time,contract,intern,intern_unpaid,probation',
        'status' => 'required|in:active,inactive,resigned,terminated',
        'payment_method' => 'required|in:bank_transfer,cash,other',
        'bank_name' => 'nullable|max:150',
        'account_title' => 'nullable|max:150',
        'account_number' => 'nullable|max:60',
        'iban' => 'nullable|max:40',
        'biometric_id' => 'nullable|max:50',
        'slack_user_id' => 'nullable|max:40',
        'biometric_device_id' => 'nullable|int',
        'attendance_provider' => 'required|in:manual,csv,biometric,web,remote',
        'allowed_distractions' => 'nullable|max:255',
        'active_apps' => 'nullable|max:255',
        'monthly_paid_leave' => 'nullable|half_step|min_value:0|max_value:31',
        'shift_id' => 'nullable|int',
        'notes' => 'nullable|max:5000',
        'srm_access' => 'nullable|boolean',
        'srm_role' => 'nullable|in:TEAM_MEMBER,ADMIN',
        'srm_email' => 'nullable|email|max:190',
        'reimbursement_access' => 'nullable|boolean',
    ];

    public function nextCode(): string
    {
        $codes = App::db()->fetchColumn("SELECT employee_code FROM employees WHERE employee_code REGEXP '^CI-[0-9]+$'");
        $max = 0;
        foreach ($codes as $code) {
            $max = max($max, (int) substr((string) $code, 3));
        }
        return sprintf('CI-%04d', $max + 1);
    }

    /** @param array<string,mixed> $data */
    private function normalise(array $data): array
    {
        if (!empty($data['slack_user_id'])) {
            $data['slack_user_id'] = strtoupper(trim((string) $data['slack_user_id']));
        }
        // blank = "use the company default", stored as NULL (not 0, which would mean "no paid leave")
        if (array_key_exists('monthly_paid_leave', $data)) {
            $data['monthly_paid_leave'] = trim((string) $data['monthly_paid_leave']) === '' ? null : $data['monthly_paid_leave'];
        }
        // team lead ("Reports to"): blank -> NULL; never let someone be their own manager
        if (array_key_exists('manager_id', $data)) {
            $mid = (int) $data['manager_id'];
            $data['manager_id'] = $mid > 0 ? $mid : null;
        }
        // SRM access checkbox -> 0/1; role defaults to Team member
        if (array_key_exists('srm_access', $data)) {
            $data['srm_access'] = in_array((string) $data['srm_access'], ['1', 'on', 'true', 'yes'], true) ? 1 : 0;
        }
        if (array_key_exists('srm_role', $data)) {
            $data['srm_role'] = $data['srm_role'] === 'ADMIN' ? 'ADMIN' : 'TEAM_MEMBER';
        }
        // SRM email: blank -> NULL (falls back to the HR login email)
        if (array_key_exists('srm_email', $data)) {
            $data['srm_email'] = trim((string) $data['srm_email']) !== '' ? strtolower(trim((string) $data['srm_email'])) : null;
        }
        // Reimbursement access checkbox -> 0/1
        if (array_key_exists('reimbursement_access', $data)) {
            $data['reimbursement_access'] = in_array((string) $data['reimbursement_access'], ['1', 'on', 'true', 'yes'], true) ? 1 : 0;
        }
        return $data;
    }

    /** @param array<string,mixed> $data */
    public function assertUnique(array $data, ?int $ignoreId = null): void
    {
        $db = App::db();
        $errors = [];
        $checks = ['employee_code' => 'Employee ID', 'email' => 'Email', 'cnic' => 'CNIC'];
        foreach ($checks as $field => $label) {
            if (empty($data[$field])) {
                continue;
            }
            $exists = $db->fetchValue(
                "SELECT id FROM employees WHERE $field = :v AND deleted_at IS NULL" . ($ignoreId ? ' AND id <> :id' : ''),
                ['v' => $data[$field]] + ($ignoreId ? ['id' => $ignoreId] : [])
            );
            if ($exists) {
                $errors[$field] = "$label is already used by another employee.";
            }
        }
        if (!empty($data['slack_user_id'])) {
            if (!preg_match('/^[UW][A-Z0-9]{5,}$/', (string) $data['slack_user_id'])) {
                $errors['slack_user_id'] = 'A Slack member ID looks like U04ABC123 (Slack → profile → ⋮ → Copy member ID).';
            }
        }
        if (!empty($data['biometric_id'])) {
            $exists = $db->fetchValue(
                'SELECT id FROM employees WHERE biometric_id = :b AND deleted_at IS NULL AND (biometric_device_id <=> :d)' . ($ignoreId ? ' AND id <> :id' : ''),
                ['b' => $data['biometric_id'], 'd' => $data['biometric_device_id'] ?? null] + ($ignoreId ? ['id' => $ignoreId] : [])
            );
            if ($exists) {
                $errors['biometric_id'] = 'This biometric ID is already mapped to another employee on this device.';
            }
        }
        if (!empty($data['exit_date']) && !empty($data['joining_date']) && $data['exit_date'] < $data['joining_date']) {
            $errors['exit_date'] = 'Exit date cannot be before the joining date.';
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
    }

    /**
     * @param array<string,mixed> $data validated employee fields
     * @param array<string,mixed>|null $salary salary components (+ effective_from)
     */
    public function create(array $data, ?array $salary, ?int $userId): int
    {
        $data['employee_code'] = $data['employee_code'] ?: $this->nextCode();
        $data = $this->normalise($data);
        $this->assertUnique($data);
        return App::db()->transaction(function (Database $db) use ($data, $salary, $userId) {
            $id = $db->insert('employees', array_intersect_key($data, array_flip(self::FIELDS)) + ['created_by' => $userId, 'updated_by' => $userId]);
            if ($salary !== null) {
                App::get(SalaryService::class)->change($id, $salary, $salary['effective_from'] ?: $data['joining_date'], 'Initial salary', $userId,
                    $salary['_allowances'] ?? [], ['change_type' => 'initial']);
            }
            App::audit()->log('employee.created', 'employee', $id, "Employee {$data['full_name']} ({$data['employee_code']}) created", null, $data);
            return $id;
        });
    }

    /** @param array<string,mixed> $data */
    public function update(int $id, array $data, ?int $userId): void
    {
        $existing = App::db()->fetch('SELECT * FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
        if ($existing === null) {
            throw new ValidationException(['id' => 'Employee not found.']);
        }
        $data['employee_code'] = $data['employee_code'] ?: $existing['employee_code'];
        $data = $this->normalise($data);
        $this->assertUnique($data, $id);
        $fields = array_intersect_key($data, array_flip(self::FIELDS));
        App::db()->update('employees', $fields + ['updated_by' => $userId], ['id' => $id]);
        App::get(PayrollLockService::class)->markDirty();
        App::audit()->log('employee.updated', 'employee', $id, "Employee {$fields['full_name']} updated", $existing, $fields);
        // Push SRM access / role / name / hours / status changes to the SRM (queued; never a password).
        $watch = ['srm_access', 'srm_role', 'srm_email', 'full_name', 'status', 'shift_id'];
        $changed = false;
        foreach ($watch as $f) {
            if (array_key_exists($f, $fields) && (string) $fields[$f] !== (string) ($existing[$f] ?? '')) {
                $changed = true;
            }
        }
        if ($changed) {
            App::get(\App\Services\Srm\SrmService::class)->syncEmployee($id);
        }
    }

    /**
     * Permanently deletes an employee and ALL their records (attendance, payroll, documents,
     * salary, advances, tracker data, login) and the files on disk. Cannot be undone.
     * Finalized payroll run totals are refreshed afterwards.
     */
    public function deleteForever(int $id, ?int $userId): void
    {
        $db = App::db();
        $employee = $db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $id]);
        if ($employee === null) {
            throw new \App\Exceptions\BusinessRuleException('Employee not found.');
        }
        // gather files to remove after the rows are gone
        $files = [];
        foreach (['photo_path' => 'uploads/photos/', 'face_selfie_path' => null, 'pending_face_selfie_path' => null] as $col => $prefix) {
            if (!empty($employee[$col])) {
                $files[] = $col === 'photo_path' ? storage_path('uploads/photos/' . basename((string) $employee[$col])) : (App::get(SelfieStorage::class)->path((string) $employee[$col]) ?? '');
            }
        }
        foreach ($db->fetchColumn('SELECT file_path FROM employee_documents WHERE employee_id = :e', ['e' => $id]) as $fp) {
            if ($fp && !str_contains((string) $fp, '..')) {
                $files[] = storage_path('uploads/documents/' . $fp);
            }
        }
        foreach ($db->fetchColumn('SELECT selfie_path FROM attendance_punches WHERE employee_id = :e AND selfie_path IS NOT NULL', ['e' => $id]) as $sp) {
            $files[] = App::get(SelfieStorage::class)->path((string) $sp) ?? '';
        }
        foreach ($db->fetchColumn('SELECT file_path FROM time_screenshots WHERE employee_id = :e AND file_path IS NOT NULL', ['e' => $id]) as $fp) {
            if ($fp && !str_contains((string) $fp, '..')) {
                $files[] = storage_path('uploads/screens/' . $fp);
            }
        }
        $runIds = array_map('intval', $db->fetchColumn('SELECT DISTINCT payroll_run_id FROM payroll_items WHERE employee_id = :e', ['e' => $id]));

        $db->transaction(function (Database $db) use ($id): void {
            $db->query('DELETE FROM payroll_items WHERE employee_id = :e', ['e' => $id]); // lines cascade
            $db->query('DELETE FROM salary_advances WHERE employee_id = :e', ['e' => $id]); // settlements cascade
            $db->query('DELETE FROM users WHERE employee_id = :e', ['e' => $id]); // notifications etc. cascade
            $db->query('DELETE FROM employees WHERE id = :e', ['e' => $id]); // attendance, docs, leave, tracker cascade
        });

        foreach (array_filter($files) as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir(storage_path('uploads/documents/' . $id));
        foreach ($runIds as $runId) {
            App::get(PayrollService::class)->refreshTotals($runId);
        }
        App::audit()->log('employee.deleted_forever', 'employee', $id, 'Permanently deleted ' . $employee['full_name'] . ' (' . ($employee['employee_code'] ?? '') . ') and all records', $employee, null, $userId);
    }

    public function setStatus(int $id, string $status, ?string $exitDate, ?int $userId): void
    {
        $existing = App::db()->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $id]);
        if ($existing === null) {
            throw new ValidationException(['id' => 'Employee not found.']);
        }
        $data = ['status' => $status, 'updated_by' => $userId];
        if ($status !== 'active') {
            $data['exit_date'] = $exitDate ?: ($existing['exit_date'] ?: null);
        } else {
            $data['exit_date'] = null;
        }
        App::db()->update('employees', $data, ['id' => $id]);
        App::get(PayrollLockService::class)->markDirty();
        if ($status !== 'active') {
            App::db()->query("UPDATE users SET status = 'disabled' WHERE employee_id = :e", ['e' => $id]);
        }
        App::audit()->log('employee.status', 'employee', $id, "{$existing['full_name']} marked $status",
            ['status' => $existing['status'], 'exit_date' => $existing['exit_date']], ['status' => $status, 'exit_date' => $data['exit_date']]);
        if ($status !== $existing['status']) {
            App::get(\App\Services\Srm\SrmService::class)->queueFieldSync($id, ['active' => $status === 'active']);
        }
    }

    /**
     * @param array{search?:?string,department_id?:?int,status?:?string,employment_type?:?string} $filters
     * @return array{rows:list<array<string,mixed>>,total:int}
     */
    public function search(array $filters, int $page = 1, int $perPage = 25): array
    {
        $where = ['e.deleted_at IS NULL'];
        $params = [];
        if (!empty($filters['search'])) {
            $where[] = '(e.full_name LIKE :q1 OR e.employee_code LIKE :q2 OR e.email LIKE :q3 OR e.phone LIKE :q4 OR d.name LIKE :q5 OR e.designation LIKE :q6)';
            for ($i = 1; $i <= 6; $i++) {
                $params["q$i"] = '%' . $filters['search'] . '%';
            }
        }
        if (!empty($filters['department_id'])) {
            $where[] = 'e.department_id = :d';
            $params['d'] = (int) $filters['department_id'];
        }
        if (!empty($filters['status'])) {
            $where[] = 'e.status = :s';
            $params['s'] = $filters['status'];
        }
        if (!empty($filters['employment_type'])) {
            $where[] = 'e.employment_type = :t';
            $params['t'] = $filters['employment_type'];
        }
        $sqlWhere = implode(' AND ', $where);
        $db = App::db();
        $total = (int) $db->fetchValue("SELECT COUNT(*) FROM employees e LEFT JOIN departments d ON d.id = e.department_id WHERE $sqlWhere", $params);
        $offset = max(0, ($page - 1) * $perPage);
        $rows = $db->fetchAll(
            "SELECT e.*, d.name AS department,
                (SELECT s.basic_salary FROM salary_structures s WHERE s.employee_id = e.id AND s.effective_from <= CURDATE() ORDER BY s.effective_from DESC, s.id DESC LIMIT 1) AS basic_salary
             FROM employees e LEFT JOIN departments d ON d.id = e.department_id
             WHERE $sqlWhere ORDER BY e.status = 'active' DESC, e.full_name LIMIT $perPage OFFSET $offset",
            $params
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /** @return list<array{id:int,full_name:string,employee_code:string}> */
    public function options(bool $activeOnly = true): array
    {
        return App::db()->fetchAll(
            'SELECT id, full_name, employee_code, department_id, email FROM employees WHERE deleted_at IS NULL'
            . ($activeOnly ? " AND status = 'active'" : '') . ' ORDER BY full_name'
        );
    }
}
