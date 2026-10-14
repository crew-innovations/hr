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
            'employment_type' => in_array($request->query('employment_type'), ['full_time', 'part_time', 'contract', 'intern', 'intern_unpaid', 'probation'], true) ? $request->query('employment_type') : null,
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
        if (!$request->query('full')) {
            return $this->view('employees/new', [
                'title' => 'Add employee',
                'roles' => $this->db()->fetchAll('SELECT id, name, slug FROM roles ORDER BY id'),
                'defaultRole' => (int) $this->db()->fetchValue("SELECT id FROM roles WHERE slug = 'employee'"),
                'password' => OnboardingService::temporaryPassword(),
            ]);
        }
        return $this->view('employees/form', [
            'title' => 'Add employee',
            'employee' => ['employee_code' => $this->employees->nextCode(), 'status' => 'active', 'employment_type' => 'full_time',
                'payment_method' => 'bank_transfer', 'attendance_provider' => setting('web_attendance_enabled', '1') ? 'web' : 'manual', 'joining_date' => date('Y-m-d')],
            'salary' => null,
            'allowanceTypes' => App::get(\App\Services\AllowanceService::class)->types(true),
            'departments' => $this->departments(true),
            'devices' => $this->devices(),
        ]);
    }

    public function store(Request $request): Response
    {
        if ($request->input('quick')) {
            if ($request->input('role_id') && !App::auth()->can('users.manage')
                && $this->db()->fetchValue('SELECT slug FROM roles WHERE id = :id', ['id' => (int) $request->input('role_id')]) !== 'employee') {
                throw new \App\Core\HttpException(403, 'Only users with "Users & Roles" access can give a role other than Employee.');
            }
            $account = App::get(OnboardingService::class)->createAccount($request->all(), $this->userId());
            \App\Core\Session::flash('info', 'Login details were emailed to ' . $account['email'] . '. If the email does not arrive, share them directly — email: '
                . $account['email'] . ' · temporary password: ' . $account['password'] . ' · sign in at ' . rtrim((string) \App\Core\Config::get('app.url'), '/') . '/login');
            return $this->redirect('/employees/' . $account['employee_id'] . '?tab=onboarding', 'Employee created. They will complete their profile and send it to you for approval.');
        }
        $data = $this->validate($request, EmployeeService::RULES);
        $salary = null;
        if (App::auth()->can('employees.salary')) {
            $salary = Validator::validate($request->all(), [
                'basic_salary' => 'required|money', 'bonus' => 'nullable|money',
                'commission' => 'nullable|money', 'other_earnings' => 'nullable|money', 'salary_effective_from' => 'nullable|date',
            ]);
            $salary['effective_from'] = $salary['salary_effective_from'] ?? null;
            $salary['_allowances'] = SalaryService::allowancesFromInput($request->input('allowances'));
        }
        if ($file = $request->file('photo')) {
            $data['photo_path'] = App::get(UploadService::class)->storeImage($file, 'photos');
        }
        $id = $this->employees->create($data, $salary, $this->userId());
        if ($request->input('send_invite') && $data['email']) {
            try {
                $invite = App::get(OnboardingService::class)->invite($id, $this->userId());
                \App\Core\Session::flash('info', 'Login details emailed to ' . $invite['email'] . '. If the email does not arrive, share them directly — temporary password: ' . $invite['password']);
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
                $latest = App::get(SalaryService::class)->latest($employeeId);
                $data['latest'] = $latest;
                $data['lines'] = $latest ? array_column(App::get(SalaryService::class)->allowances((int) $latest['id']), null, 'allowance_type_id') : [];
                $data['allowanceTypes'] = App::get(\App\Services\AllowanceService::class)->types();
                $data['departments'] = $this->departments(true);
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
                $data['docRequests'] = App::get(OnboardingService::class)->openDocumentRequests($employeeId);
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
        $employee = $this->load($id);
        return $this->view('employees/form', [
            'title' => empty($employee['joining_date']) ? 'Employment details' : 'Edit employee',
            'employee' => $employee,
            'salary' => null,
            'needsSalary' => App::get(SalaryService::class)->current((int) $employee['id']) === null,
            'allowanceTypes' => App::get(\App\Services\AllowanceService::class)->types(true),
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
        $salary = null;
        if (App::auth()->can('employees.salary') && App::get(SalaryService::class)->current((int) $employee['id']) === null && trim((string) $request->input('basic_salary', '')) !== '') {
            $salary = Validator::validate($request->all(), [
                'basic_salary' => 'required|money', 'bonus' => 'nullable|money',
                'commission' => 'nullable|money', 'other_earnings' => 'nullable|money', 'salary_effective_from' => 'nullable|date',
            ]);
        }
        $this->employees->update((int) $employee['id'], $data, $this->userId());
        if ($salary !== null) {
            App::get(SalaryService::class)->change((int) $employee['id'], $salary, $salary['salary_effective_from'] ?: $data['joining_date'], 'Initial salary', $this->userId(),
                SalaryService::allowancesFromInput($request->input('allowances')), ['change_type' => 'initial']);
        }
        if (empty($employee['joining_date']) && !empty($data['joining_date'])) {
            App::get(\App\Services\NotifyService::class)->toEmployee((int) $employee['id'], 'Welcome aboard! Your account is fully active',
                'HR has completed your employment details. Attendance sign-in, leave, payslips and the rest of the app are now available.', '/portal');
            return $this->redirect('/employees/' . $employee['id'], 'Employment details saved. ' . $employee['full_name'] . "'s app is now fully unlocked.");
        }
        return $this->redirect('/employees/' . $employee['id'], 'Employee updated.');
    }

    public function status(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        $data = $this->validate($request, ['status' => 'required|in:active,inactive,resigned,terminated', 'exit_date' => 'nullable|date']);
        $this->employees->setStatus((int) $employee['id'], $data['status'], $data['exit_date'], $this->userId());
        return $this->redirect('/employees/' . $employee['id'], 'Employee status changed to ' . $data['status'] . '.');
    }

    public function destroy(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        $typed = trim((string) $request->input('confirm_name'));
        if ($typed === '' || mb_strtolower($typed) !== mb_strtolower((string) $employee['full_name'])) {
            \App\Core\Session::flash('error', 'To delete permanently, type the employee\'s exact full name to confirm.');
            return $this->redirect('/employees/' . $employee['id']);
        }
        App::get(\App\Services\EmployeeService::class)->deleteForever((int) $employee['id'], $this->userId());
        return $this->redirect('/employees', $employee['full_name'] . ' and all their records were permanently deleted.');
    }

    public function salary(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        $data = $this->validate($request, [
            'basic_salary' => 'required|money', 'bonus' => 'nullable|money', 'commission' => 'nullable|money', 'other_earnings' => 'nullable|money',
            'effective_from' => 'required|date', 'reason' => 'nullable|max:255',
            'change_type' => 'required|in:increment,promotion,revision,correction', 'designation' => 'nullable|max:150', 'department_id' => 'nullable|int',
        ], ['change_type' => 'Type of change']);
        App::get(SalaryService::class)->change((int) $employee['id'], $data, $data['effective_from'], $data['reason'], $this->userId(),
            SalaryService::allowancesFromInput($request->input('allowances')),
            ['change_type' => $data['change_type'], 'designation' => $data['change_type'] === 'promotion' ? $data['designation'] : null,
             'department_id' => $data['change_type'] === 'promotion' ? $data['department_id'] : null]);
        $message = match ($data['change_type']) {
            'promotion' => $employee['full_name'] . ' promoted to ' . $data['designation'] . ' from ' . format_date($data['effective_from']) . '. The employee has been notified.',
            'increment' => 'Increment saved from ' . format_date($data['effective_from']) . '. The employee has been notified.',
            default => 'Salary updated from ' . format_date($data['effective_from']) . '. Earlier salary records are kept in history.',
        };
        if ($data['effective_from'] > date('Y-m-d')) {
            $message .= ' Until then the current salary stays; the new one is shown under "From ' . format_date($data['effective_from']) . '".';
        }
        return $this->redirect('/employees/' . $employee['id'] . '?tab=salary', $message);
    }

    public function cancelSalary(Request $request, string $id, string $salaryId): Response
    {
        $employee = $this->load($id);
        App::get(SalaryService::class)->cancelUpcoming((int) $employee['id'], $this->intParam($salaryId), $this->userId());
        return $this->redirect('/employees/' . $employee['id'] . '?tab=salary', 'Upcoming salary change cancelled. The current salary stays as it is.');
    }

    public function invite(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        $invite = App::get(OnboardingService::class)->invite((int) $employee['id'], $this->userId());
        \App\Core\Session::flash('info', 'If the email does not arrive, share these details with ' . $employee['full_name'] . ' — email: ' . $invite['email'] . ' · temporary password: ' . $invite['password']);
        return $this->redirect('/employees/' . $employee['id'] . '?tab=onboarding', 'Login details ' . ($invite['created'] ? 'sent' : 're-sent with a new temporary password') . ' to ' . $invite['email'] . '.');
    }

    public function approveProfile(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        App::get(OnboardingService::class)->approve((int) $employee['id'], $this->userId());
        if (empty($employee['joining_date'])) {
            return $this->redirect('/employees/' . $employee['id'] . '/edit', 'Profile approved. Now add the employment details — joining date, department, designation and salary — to activate the employee.');
        }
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
        App::get(OnboardingService::class)->addDocumentFromForm((int) $employee['id'], (string) $request->input('doc_type'), $request->input('title'),
            fn (string $name) => $request->file($name), $this->userId());
        return $this->redirect('/employees/' . $employee['id'] . '?tab=onboarding', 'Document uploaded.');
    }

    /** Employee profile as a designed PDF (personal, job, contact, bank, salary if allowed, leave, attendance, documents). */
    public function profilePdf(Request $request, string $id): Response
    {
        $e = $this->load($id);
        $employeeId = (int) $e['id'];
        $photo = null;
        if ($e['photo_path'] && is_file($path = storage_path('uploads/photos/' . basename((string) $e['photo_path'])))) {
            $photo = 'data:' . ((new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'image/jpeg') . ';base64,' . base64_encode((string) file_get_contents($path));
        }
        $salary = null;
        if (App::auth()->can('employees.salary') && ($current = App::get(SalaryService::class)->current($employeeId))) {
            $current['allowance_lines'] = App::get(SalaryService::class)->allowances((int) $current['id']);
            $current['monthly_total'] = \App\Support\Money::fromMinor(App::get(SalaryService::class)->fixedMonthly($current));
            $salary = $current;
        }
        $period = Period::current();
        $attendance = array_column($this->db()->fetchAll(
            'SELECT status, COUNT(*) AS n FROM attendance_records WHERE employee_id = :e AND attendance_date BETWEEN :a AND :b GROUP BY status',
            ['e' => $employeeId, 'a' => $period->start()->format('Y-m-d'), 'b' => date('Y-m-d')]
        ), 'n', 'status');
        // Image documents (CNIC, transcript, …) are appended, each on its own page after the profile.
        $onb = App::get(OnboardingService::class);
        $documents = $onb->documents($employeeId);
        $docImages = [];
        $otherDocs = [];
        foreach ($documents as $d) {
            $label = OnboardingService::DOC_TYPES[$d['doc_type']] ?? ($d['title'] ?: $d['doc_type']);
            if (!str_starts_with((string) $d['mime_type'], 'image/')) {
                $otherDocs[] = $label . ' (' . ($d['original_name'] ?: 'file') . ')';
                continue;
            }
            $p = $onb->documentPath($d);
            if ($p === null || !is_file($p)) {
                continue;
            }
            $bytes = (string) file_get_contents($p);
            if ((int) ($d['stored_gzip'] ?? 0) === 1) {
                $bytes = (string) @gzdecode($bytes);
            }
            if ($bytes !== '') {
                $docImages[] = ['title' => $label, 'src' => 'data:' . $d['mime_type'] . ';base64,' . base64_encode($bytes)];
            }
        }
        $html = \App\Core\View::render('pdf/employee_profile', [
            'e' => $e,
            'photo' => $photo,
            'docImages' => $docImages,
            'otherDocs' => $otherDocs,
            'logo' => App::get(\App\Services\PayslipService::class)->logoDataUri(),
            'company' => (string) App::settings()->get('company_name', 'CREW INNOVATIONS'),
            'salary' => $salary,
            'leave' => App::get(LeaveService::class)->summary($employeeId, $period),
            'period' => $period,
            'attendance' => $attendance,
            'documents' => App::get(OnboardingService::class)->documents($employeeId),
            'docTypes' => OnboardingService::DOC_TYPES,
            'generatedBy' => (string) (App::auth()->user()['name'] ?? ''),
        ], null);
        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('chroot', base_path());
        $options->set('tempDir', storage_path('cache'));
        $options->set('fontCache', storage_path('cache'));
        $pdf = new \Dompdf\Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();
        App::audit()->log('employee.profile_pdf', 'employee', $employeeId, 'Profile PDF downloaded: ' . $e['full_name']);
        $file = 'Profile-' . preg_replace('/[^A-Za-z0-9]+/', '-', $e['full_name']) . '-' . $e['employee_code'] . '.pdf';
        return new Response((string) $pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $file . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function requestDocument(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        $replace = $request->input('replace_document_id') ? (int) $request->input('replace_document_id') : null;
        App::get(OnboardingService::class)->requestDocument((int) $employee['id'], (string) $request->input('doc_type'), $request->input('note'), $replace, $this->userId());
        return $this->redirect('/employees/' . $employee['id'] . '?tab=onboarding', $employee['full_name'] . ' has been asked by app notification and email. You will be notified when it is uploaded.');
    }

    public function grantRemoteDay(Request $request, string $id): Response
    {
        $employee = $this->load($id);
        App::get(\App\Services\LeaveRequestService::class)->grantRemoteDay((int) $employee['id'], (string) $request->input('date'), (string) $request->input('note', ''), $this->userId());
        return $this->redirect('/employees/' . $employee['id'], $employee['full_name'] . ' may work from home on ' . format_date((string) $request->input('date')) . ' and has been notified.');
    }

    public function cancelDocumentRequest(Request $request, string $id, string $req): Response
    {
        $employee = $this->load($id);
        App::get(OnboardingService::class)->cancelDocumentRequest($this->intParam($req), (int) $employee['id'], $this->userId());
        return $this->redirect('/employees/' . $employee['id'] . '?tab=onboarding', 'Request cancelled.');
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
        return Response::storedFile($path, (int) $row['stored_gzip'] === 1, $row['original_name'], $row['mime_type']);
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
