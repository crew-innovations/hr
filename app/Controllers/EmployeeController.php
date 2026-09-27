<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\AdvanceService;
use App\Services\EmployeeService;
use App\Services\ExportService;
use App\Services\LeaveService;
use App\Services\OnboardingService;
use App\Services\SalaryService;
use App\Services\UploadService;
use App\Support\Period;

final class EmployeeController extends Controller
{
    private EmployeeService $employees;

    public function __construct()
    {
        $this->employees = App::get(EmployeeService::class);
    }

    private function filters(Request $request): array
    {
        return [
            'search' => mb_substr((string) $request->query('search', ''), 0, 100),
            'department_id' => ctype_digit((string) $request->query('department_id', '')) ? (int) $request->query('department_id') : null,
            'status' => in_array($request->query('status'), ['active', 'inactive', 'resigned', 'terminated'], true) ? $request->query('status') : null,
            'employment_type' => in_array($request->query('employment_type'), ['full_time', 'part_time', 'contract', 'intern', 'probation'], true) ? $request->query('employment_type') : null,
        ];
    }

    public function index(Request $request): Response
    {
        $filters = $this->filters($request);
        $page = max(1, (int) $request->query('page', 1));
        $result = $this->employees->search($filters, $page, 25);
        return $this->view('employees/index', [
            'title' => 'Employees',
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'filters' => $filters,
            'departments' => $this->departments(),
            'anyEmployees' => (bool) $this->db()->fetchValue('SELECT id FROM employees WHERE deleted_at IS NULL LIMIT 1'),
        ]);
    }

    public function export(Request $request): Response
    {
        $result = $this->employees->search($this->filters($request), 1, 100000);
        $canSalary = App::auth()->can('employees.salary');
        $headers = ['Employee ID', 'Name', 'Email', 'Phone', 'Department', 'Designation', 'Joining Date', 'Status'];
        if ($canSalary) {
            $headers[] = 'Basic Salary';
        }
        $rows = array_map(function ($e) use ($canSalary) {
            $row = [$e['employee_code'], $e['full_name'], $e['email'], $e['phone'], $e['department'], $e['designation'], $e['joining_date'], $e['status']];
            if ($canSalary) {
                $row[] = $e['basic_salary'];
            }
            return $row;
        }, $result['rows']);
        return App::get(ExportService::class)->download((string) $request->query('format', 'csv'), 'Employees', 'Employees_' . date('Y-m-d'), $headers, $rows);
    }

    public function create(Request $request): Response
    {
        return $this->view('employees/form', [
            'title' => 'Add employee',
            'employee' => ['employee_code' => $this->employees->nextCode(), 'status' => 'active', 'employment_type' => 'full_time',
                'payment_method' => 'bank_transfer', 'attendance_provider' => setting('web_attendance_enabled', '1') ? 'web' : 'manual', 'joining_date' => date('Y-m-d')],
            'salary' => null,
            'departments' => $this->departments(true),
            'devices' => $this->devices(),
        ]);
    }

    public function store(Request $request): Response
    {
        $data = $this->validate($request, EmployeeService::RULES);
        $salary = null;
        if (App::auth()->can('employees.salary')) {
            $salary = Validator::validate($request->all(), [
                'basic_salary' => 'required|money', 'allowances' => 'nullable|money', 'bonus' => 'nullable|money',
                'commission' => 'nullable|money', 'other_earnings' => 'nullable|money', 'salary_effective_from' => 'nullable|date',
            ]);
            $salary['effective_from'] = $salary['salary_effective_from'] ?? null;
        }
        if ($file = $request->file('photo')) {
            $data['photo_path'] = App::get(UploadService::class)->storeImage($file, 'photos');
        }
        $id = $this->employees->create($data, $salary, $this->userId());
        if ($request->input('send_invite') && $data['email']) {
            try {
                $invite = App::get(OnboardingService::class)->invite($id, $this->userId());
                \App\Core\Session::flash('info', 'Invitation queued to ' . $invite['email'] . '. If the email does not arrive, share this link (valid 72 hours): ' . $invite['link']);
            } catch (\App\Exceptions\BusinessRuleException $e) {
                \App\Core\Session::flash('warning', 'Employee created, but the invitation was not sent: ' . $e->getMessage());
            }
        }
        return $this->redirect('/employees/' . $id, 'Employee created successfully.');
    }

    private function load(string $id): array
    {
        return $this->findOrFail(
            'SELECT e.*, d.name AS department, bd.name AS device_name FROM employees e
             LEFT JOIN departments d ON d.id = e.department_id LEFT JOIN biometric_devices bd ON bd.id = e.biometric_device_id
             WHERE e.id = :id AND e.deleted_at IS NULL',
            ['id' => $this->intParam($id)]
        );
    }

    public function show(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        $employeeId = (int) $employee['id'];
        $tab = (string) $request->query('tab', 'overview');
        $period = Period::isValid($request->query('period')) ? Period::fromString($request->query('period')) : Period::current();
        $data = ['title' => $employee['full_name'], 'employee' => $employee, 'tab' => $tab, 'period' => $period];
        $canSalary = App::auth()->can('employees.salary');
        $data['canSalary'] = $canSalary;
        $data['salary'] = $canSalary ? App::get(SalaryService::class)->current($employeeId) : null;
        $data['leave'] = App::get(LeaveService::class)->summary($employeeId, Period::current());

        switch ($tab) {
            case 'salary':
                $data['history'] = $canSalary ? App::get(SalaryService::class)->history($employeeId) : [];
                break;
            case 'attendance':
                $data['grid'] = App::get(\App\Services\AttendanceService::class)->grid($period, ['employee_id' => $employeeId]);
                $data['monthLeave'] = App::get(LeaveService::class)->summary($employeeId, $period);
                break;
            case 'leave':
                $data['history'] = App::get(LeaveService::class)->history($employeeId);
                break;
            case 'payroll':
                $data['items'] = $canSalary || App::auth()->can('payroll.view') ? $this->db()->fetchAll(
                    'SELECT i.*, r.period, r.status AS run_status FROM payroll_items i JOIN payroll_runs r ON r.id = i.payroll_run_id
                     WHERE i.employee_id = :e ORDER BY r.period DESC', ['e' => $employeeId]) : [];
                break;
            case 'onboarding':
                $data['documents'] = App::get(OnboardingService::class)->documents($employeeId);
                $data['docTypes'] = OnboardingService::DOC_TYPES;
                $data['login'] = $this->db()->fetch('SELECT id, email, status, last_login_at FROM users WHERE employee_id = :e AND deleted_at IS NULL', ['e' => $employeeId]);
                $data['punches'] = App::get(\App\Services\WebAttendanceService::class)->log(['employee_id' => $employeeId], 10);
                break;
            case 'allowances':
                if (!App::auth()->can('allowances.manage')) {
                    $data['tab'] = 'overview';
                    break;
                }
                $data['allowances'] = App::get(\App\Services\AllowanceService::class)->forEmployee($employeeId);
                $data['allowanceTypes'] = App::get(\App\Services\AllowanceService::class)->types(true);
                $data['claims'] = App::get(\App\Services\AllowanceService::class)->claims(['employee_id' => $employeeId], 50);
                break;
            case 'advances':
                $data['advances'] = App::auth()->can('advances.view') ? App::get(AdvanceService::class)->list(['employee_id' => $employeeId]) : [];
                break;
            default:
                $data['tab'] = 'overview';
        }
        return $this->view('employees/show', $data);
    }

    public function edit(Request $request, string $id): Response
    {
        return $this->view('employees/form', [
            'title' => 'Edit employee',
            'employee' => $this->load($id),
            'salary' => null,
            'departments' => $this->departments(true),
            'devices' => $this->devices(),
        ]);
    }

    public function update(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        $data = $this->validate($request, EmployeeService::RULES);
        if ($file = $request->file('photo')) {
            $uploads = App::get(UploadService::class);
            $data['photo_path'] = $uploads->storeImage($file, 'photos');
            $uploads->delete('photos', $employee['photo_path']);
        }
        $this->employees->update((int) $employee['id'], $data, $this->userId());
        return $this->redirect('/employees/' . $employee['id'], 'Employee updated.');
    }

    public function status(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        $data = $this->validate($request, ['status' => 'required|in:active,inactive,resigned,terminated', 'exit_date' => 'nullable|date']);
        $this->employees->setStatus((int) $employee['id'], $data['status'], $data['exit_date'], $this->userId());
        return $this->redirect('/employees/' . $employee['id'], 'Employee status changed to ' . $data['status'] . '.');
    }

    public function salary(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        $data = $this->validate($request, [
            'basic_salary' => 'required|money', 'allowances' => 'nullable|money', 'bonus' => 'nullable|money',
            'commission' => 'nullable|money', 'other_earnings' => 'nullable|money', 'effective_from' => 'required|date', 'reason' => 'nullable|max:255',
        ]);
        App::get(SalaryService::class)->change((int) $employee['id'], $data, $data['effective_from'], $data['reason'], $this->userId());
        return $this->redirect('/employees/' . $employee['id'] . '?tab=salary', 'Salary updated. Previous salary records are preserved in history.');
    }

    public function invite(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        $invite = App::get(OnboardingService::class)->invite((int) $employee['id'], $this->userId());
        \App\Core\Session::flash('info', 'If the email does not arrive, share this link with ' . $employee['full_name'] . ' (valid 72 hours): ' . $invite['link']);
        return $this->redirect('/employees/' . $employee['id'] . '?tab=onboarding', 'Invitation ' . ($invite['created'] ? 'sent' : 're-sent') . ' to ' . $invite['email'] . '.');
    }

    public function approveProfile(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        App::get(OnboardingService::class)->approve((int) $employee['id'], $this->userId());
        return $this->redirect('/employees/' . $employee['id'] . '?tab=onboarding', 'Profile approved. The employee can now sign in for attendance.');
    }

    public function requestChanges(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        $data = $this->validate($request, ['note' => 'required|max:500']);
        App::get(OnboardingService::class)->requestChanges((int) $employee['id'], $data['note'], $this->userId());
        return $this->redirect('/employees/' . $employee['id'] . '?tab=onboarding', 'The employee has been asked to update their profile.');
    }

    public function uploadDocument(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        $file = $request->file('document');
        if ($file === null) {
            throw \App\Core\ValidationException::withMessage('document', 'Choose a file to upload.');
        }
        App::get(OnboardingService::class)->addDocument((int) $employee['id'], $file, (string) $request->input('doc_type'), $request->input('title'), $this->userId());
        return $this->redirect('/employees/' . $employee['id'] . '?tab=onboarding', 'Document uploaded.');
    }

    public function deleteDocument(Request $request, string $id, string $doc): Response
    {
        $employee = $this->load($id);
        App::get(OnboardingService::class)->deleteDocument($this->intParam($doc), (int) $employee['id'], $this->userId());
        return $this->redirect('/employees/' . $employee['id'] . '?tab=onboarding', 'Document removed.');
    }

    public function document(Request $request, string $id, string $doc): Response
    {
        $row = $this->findOrFail('SELECT * FROM employee_documents WHERE id = :d AND employee_id = :e AND deleted_at IS NULL', ['d' => $this->intParam($doc), 'e' => $this->intParam($id)]);
        $path = App::get(OnboardingService::class)->documentPath($row);
        if ($path === null) {
            throw new \App\Core\HttpException(404);
        }
        App::audit()->log('employee.document_viewed', 'employee', $row['employee_id'], 'Viewed document ' . $row['original_name']);
        return Response::download($path, $row['original_name'], $row['mime_type'], true);
    }

    /** Enrolled (or pending) face reference selfie. */
    public function selfie(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        $relative = $request->query('pending') ? $employee['pending_face_selfie_path'] : $employee['face_selfie_path'];
        $path = App::get(\App\Services\SelfieStorage::class)->path($relative);
        if ($path === null) {
            throw new \App\Core\HttpException(404);
        }
        return Response::download($path, 'selfie.jpg', 'image/jpeg', true)->withHeader('Cache-Control', 'private, max-age=300');
    }

    private function departments(bool $activeOnly = false): array
    {
        return $this->db()->fetchAll('SELECT id, name FROM departments WHERE deleted_at IS NULL' . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY name');
    }

    private function devices(): array
    {
        return $this->db()->fetchAll('SELECT id, name FROM biometric_devices ORDER BY name');
    }
}
