<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Attendance\AttendanceImporter;
use App\Attendance\Providers\CsvAttendanceProvider;
use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Exceptions\BusinessRuleException;
use App\Models\AttendanceStatus;
use App\Services\AttendanceService;
use App\Services\CalendarService;
use App\Services\LeaveService;
use App\Services\PayrollLockService;
use App\Services\UploadService;
use App\Support\Days;
use App\Support\Period;

final class AttendanceController extends Controller
{
    private AttendanceService $attendance;

    public function __construct()
    {
        $this->attendance = App::get(AttendanceService::class);
    }

    private function period(Request $request): Period
    {
        return Period::isValid($request->query('period')) ? Period::fromString($request->query('period')) : Period::current();
    }

    public function index(Request $request): Response
    {
        $period = $this->period($request);
        $filters = [
            'department_id' => ctype_digit((string) $request->query('department_id', '')) ? (int) $request->query('department_id') : null,
            'employee_id' => ctype_digit((string) $request->query('employee_id', '')) ? (int) $request->query('employee_id') : null,
            'search' => mb_substr((string) $request->query('search', ''), 0, 100),
            'status' => AttendanceStatus::isValid($request->query('status')) ? $request->query('status') : null,
        ];
        $grid = $this->attendance->grid($period, $filters);
        $balances = App::get(LeaveService::class)->summaries($grid['employees'], $period);
        return $this->view('attendance/index', [
            'title' => 'Attendance',
            'period' => $period,
            'filters' => $filters,
            'grid' => $grid,
            'balances' => $balances,
            'locked' => App::get(PayrollLockService::class)->isLocked($period),
            'calendar' => App::get(CalendarService::class),
            'departments' => $this->db()->fetchAll('SELECT id, name FROM departments WHERE deleted_at IS NULL ORDER BY name'),
            'leaveTypes' => $this->leaveTypes(),
            'employeeOptions' => $this->db()->fetchAll("SELECT id, full_name, employee_code FROM employees WHERE deleted_at IS NULL AND status = 'active' AND joining_date IS NOT NULL ORDER BY full_name"),
        ]);
    }

    private function leaveTypes(): array
    {
        return $this->db()->fetchAll('SELECT id, name, code, uses_balance, always_paid FROM leave_types WHERE is_active = 1 ORDER BY sort_order, name');
    }

    /** AJAX: mark or clear one cell. */
    public function mark(Request $request): Response
    {
        $data = $this->validate($request, [
            'employee_id' => 'required|int', 'date' => 'required|date', 'status' => 'nullable|in:' . implode(',', array_keys(AttendanceStatus::ALL)),
            'leave_type_id' => 'nullable|int', 'remarks' => 'nullable|max:255',
        ]);
        if ($data['status'] === null) {
            $this->attendance->clear((int) $data['employee_id'], $data['date'], $this->userId());
            $record = null;
        } else {
            $record = $this->attendance->mark((int) $data['employee_id'], $data['date'], $data['status'], $data['leave_type_id'], ['remarks' => $data['remarks']], 'manual', $this->userId());
            $record['split_note'] = $this->splitNote($record);
        }
        $summary = App::get(LeaveService::class)->summary((int) $data['employee_id'], Period::fromDate($data['date']));
        return $this->json(['ok' => true, 'record' => $record, 'balance' => Days::format($summary['remaining'])]);
    }

    private function splitNote(array $record): ?string
    {
        if (!AttendanceStatus::isLeave($record['status'])) {
            return null;
        }
        $paid = (float) $record['paid_leave_days'];
        $unpaid = (float) $record['unpaid_days'];
        if ($unpaid > 0 && $paid > 0) {
            return days($record['paid_leave_days']) . ' paid + ' . days($record['unpaid_days']) . ' unpaid (insufficient balance)';
        }
        if ($unpaid > 0) {
            return 'Unpaid — no paid leave balance left';
        }
        return null;
    }

    public function day(Request $request): Response
    {
        $date = (string) $request->query('date', date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) {
            $date = date('Y-m-d');
        }
        $departmentId = ctype_digit((string) $request->query('department_id', '')) ? (int) $request->query('department_id') : null;
        $params = ['d' => $date, 'd2' => $date, 'd3' => $date];
        $deptSql = '';
        if ($departmentId) {
            $deptSql = ' AND e.department_id = :dept';
            $params['dept'] = $departmentId;
        }
        $rows = $this->db()->fetchAll(
            "SELECT e.id, e.employee_code, e.full_name, e.designation, d.name AS department, a.status, a.leave_type_id, a.remarks, a.check_in, a.check_out,
                    a.paid_leave_days, a.unpaid_days
             FROM employees e LEFT JOIN departments d ON d.id = e.department_id
             LEFT JOIN attendance_records a ON a.employee_id = e.id AND a.attendance_date = :d
             WHERE e.deleted_at IS NULL AND e.joining_date <= :d2 AND (e.exit_date IS NULL OR e.exit_date >= :d3)
               AND (e.status = 'active' OR a.id IS NOT NULL) $deptSql
             ORDER BY e.full_name",
            $params
        );
        $calendar = App::get(CalendarService::class);
        return $this->view('attendance/day', [
            'title' => 'Daily attendance',
            'date' => $date,
            'rows' => $rows,
            'departmentId' => $departmentId,
            'departments' => $this->db()->fetchAll('SELECT id, name FROM departments WHERE deleted_at IS NULL ORDER BY name'),
            'leaveTypes' => $this->leaveTypes(),
            'locked' => App::get(PayrollLockService::class)->isLocked(Period::fromDate($date)),
            'isWorking' => $calendar->isWorkingDate($date),
            'holiday' => $calendar->holidays(Period::fromDate($date))[$date] ?? null,
        ]);
    }

    public function saveDay(Request $request): Response
    {
        $data = $this->validate($request, ['date' => 'required|date']);
        $statuses = $request->array('status');
        $leaveTypes = $request->array('leave_type');
        $remarks = $request->array('remarks');
        $rows = [];
        foreach ($statuses as $employeeId => $status) {
            if (!ctype_digit((string) $employeeId) || $status === '' || $status === null) {
                continue;
            }
            if (!AttendanceStatus::isValid((string) $status)) {
                throw new ValidationException(['status' => 'Invalid status submitted.']);
            }
            $rows[] = [
                'employee_id' => (int) $employeeId,
                'date' => $data['date'],
                'status' => (string) $status,
                'leave_type_id' => ctype_digit((string) ($leaveTypes[$employeeId] ?? '')) ? (int) $leaveTypes[$employeeId] : null,
                'remarks' => mb_substr(trim((string) ($remarks[$employeeId] ?? '')), 0, 255) ?: null,
            ];
        }
        if (!$rows) {
            throw new BusinessRuleException('Nothing to save — choose a status for at least one employee.');
        }
        App::get(PayrollLockService::class)->assertDateUnlocked($data['date']);
        $result = $this->attendance->importRows($rows, 'manual', $this->userId());
        if ($result['errors']) {
            \App\Core\Session::flash('warning', implode(' ', array_slice($result['errors'], 0, 5)));
        }
        return $this->redirect('/attendance/day?date=' . $data['date'], "Attendance saved for {$result['saved']} employee(s).");
    }

    public function bulk(Request $request): Response
    {
        $data = $this->validate($request, [
            'from' => 'required|date', 'to' => 'required|date', 'status' => 'required|in:' . implode(',', array_keys(AttendanceStatus::ALL)),
            'leave_type_id' => 'nullable|int', 'overwrite' => 'boolean', 'remarks' => 'nullable|max:255', 'scope' => 'required|in:all,department,selected',
            'department_id' => 'nullable|int',
        ]);
        if ($data['to'] < $data['from']) {
            throw new ValidationException(['to' => 'The end date must be on or after the start date.']);
        }
        if ((strtotime($data['to']) - strtotime($data['from'])) / 86400 > 62) {
            throw new ValidationException(['to' => 'Bulk updates are limited to 62 days at a time.']);
        }
        $ids = match ($data['scope']) {
            'selected' => array_values(array_filter(array_map('intval', $request->array('employee_ids')))),
            'department' => array_map('intval', $this->db()->fetchColumn("SELECT id FROM employees WHERE deleted_at IS NULL AND status = 'active' AND department_id = :d", ['d' => (int) $data['department_id']])),
            default => array_map('intval', $this->db()->fetchColumn("SELECT id FROM employees WHERE deleted_at IS NULL AND status = 'active'")),
        };
        if (!$ids) {
            throw new BusinessRuleException('No employees selected.');
        }
        $dates = [];
        for ($t = strtotime($data['from']); $t <= strtotime($data['to']); $t += 86400) {
            $dates[] = date('Y-m-d', $t);
        }
        $result = $this->attendance->bulkMark($ids, $dates, $data['status'], $data['leave_type_id'], (bool) $data['overwrite'], $this->userId(), (string) $data['remarks']);
        return $this->back($request, "Bulk update complete: {$result['saved']} saved, {$result['skipped']} skipped (non-working days, existing entries or outside employment).");
    }

    public function importForm(Request $request): Response
    {
        $result = \App\Core\Session::get('_import_result');
        \App\Core\Session::forget('_import_result');
        return $this->view('attendance/import', [
            'title' => 'Import attendance',
            'imports' => $this->db()->fetchAll('SELECT i.*, u.name AS user_name FROM attendance_imports i LEFT JOIN users u ON u.id = i.created_by ORDER BY i.id DESC LIMIT 15'),
            'result' => $result,
            'zip' => class_exists(\ZipArchive::class),
        ]);
    }

    public function import(Request $request): Response
    {
        $file = $request->file('file');
        if ($file === null) {
            throw new ValidationException(['file' => 'Please choose a CSV or Excel file.']);
        }
        $month = Period::isValid($request->input('month')) ? (string) $request->input('month') : null;
        $stored = App::get(UploadService::class)->storeSpreadsheet($file);
        try {
            $provider = new CsvAttendanceProvider($stored['path'], $stored['name'], $month);
            $result = (new AttendanceImporter($this->attendance))->import($provider, $this->userId(), $stored['name'], (bool) $request->input('keep_manual'));
        } finally {
            @unlink($stored['path']);
        }
        \App\Core\Session::put('_import_result', $result);
        \App\Core\Session::flash($result['errors'] ? 'warning' : 'success', "Imported {$result['imported']} of {$result['total']} row(s)." . ($result['errors'] ? ' Some rows were skipped — see details below.' : ''));
        return $this->redirect('/attendance/import');
    }

    /** HR enters sign-in / sign-out times for an employee (phone or camera problem, forgot to sign out, …). */
    public function runAbsentees(Request $request): Response
    {
        $svc = App::get(\App\Services\WebAttendanceService::class);
        $n = $svc->markAbsentees(null, 3, true); // force: run even if the automatic toggle is off
        $reasons = $svc->absenteeReasons();
        if ($n > 0) {
            $msg = "$n employee(s) who had not signed in were marked Absent.";
        } elseif ($reasons === []) {
            $msg = 'Nobody to mark — everyone has a record for today.';
        } else {
            $msg = 'No one was marked. ' . implode(' | ', array_map(fn ($r) => ($r['name'] !== '' ? $r['name'] . ': ' : '') . $r['reason'], array_slice($reasons, 0, 6)));
        }
        return $this->back($request, $msg, '/attendance');
    }

    public function manual(Request $request): Response
    {
        $data = $this->validate($request, [
            'employee_id' => 'required|int', 'date' => 'required|date', 'check_in' => 'nullable|time', 'check_out' => 'nullable|time',
            'status' => 'required|max:30', 'reason' => 'required|max:255',
        ], ['check_in' => 'Sign-in time', 'check_out' => 'Sign-out time']);
        App::get(\App\Services\WebAttendanceService::class)->manualEntry(
            $data['employee_id'], $data['date'], $data['check_in'], $data['check_out'], (string) $data['status'], (string) $data['reason'], $this->userId()
        );
        $name = (string) $this->db()->fetchValue('SELECT full_name FROM employees WHERE id = :id', ['id' => $data['employee_id']]);
        return $this->back($request, 'Attendance saved for ' . $name . ' on ' . format_date($data['date']) . '. The employee has been notified.', '/attendance/day?date=' . $data['date']);
    }

    /** @return list<array<string,mixed>> active employees for the manual-entry form */
    public static function manualEmployees(): array
    {
        return App::db()->fetchAll("SELECT id, full_name, employee_code FROM employees WHERE deleted_at IS NULL AND status = 'active' AND joining_date IS NOT NULL ORDER BY full_name");
    }

    public function signIns(Request $request): Response
    {
        $filters = [
            'employee_id' => ctype_digit((string) $request->query('employee_id', '')) ? (int) $request->query('employee_id') : null,
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('date', '')) ? $request->query('date') : null,
            'result' => in_array($request->query('result'), ['accepted', 'rejected'], true) ? $request->query('result') : null,
        ];
        return $this->view('attendance/sign_ins', [
            'title' => 'Sign-in log',
            'rows' => App::get(\App\Services\WebAttendanceService::class)->log($filters, 200),
            'filters' => $filters,
            'employees' => $this->db()->fetchAll("SELECT id, full_name FROM employees WHERE deleted_at IS NULL ORDER BY full_name"),
            'officeIps' => App::get(\App\Services\WebAttendanceService::class)->officeIps(),
        ]);
    }

    public function punchSelfie(Request $request, string $id): Response
    {
        $punch = $this->findOrFail('SELECT selfie_path FROM attendance_punches WHERE id = :id', ['id' => $this->intParam($id)]);
        $path = App::get(\App\Services\SelfieStorage::class)->path($punch['selfie_path']);
        if ($path === null) {
            throw new \App\Core\HttpException(404);
        }
        return Response::download($path, 'selfie.jpg', 'image/jpeg', true)->withHeader('Cache-Control', 'private, max-age=300');
    }

    public function template(Request $request): Response
    {
        $rows = [['employee_id', 'date', 'status', 'leave_type', 'check_in', 'check_out', 'remarks']];
        $sample = $this->db()->fetchAll("SELECT employee_code FROM employees WHERE deleted_at IS NULL AND status = 'active' AND joining_date IS NOT NULL ORDER BY employee_code LIMIT 3");
        $codes = $sample ? array_column($sample, 'employee_code') : ['CI-0001'];
        $today = date('Y-m-d');
        $examples = [['P', '', '09:02', '18:05', ''], ['L', 'CL', '', '', 'Family event'], ['HDL', 'SL', '09:00', '13:00', 'Doctor visit'], ['HDA', '', '13:30', '18:00', 'Arrived late']];
        foreach ($codes as $i => $code) {
            $ex = $examples[$i % count($examples)];
            $rows[] = [$code, $today, ...$ex];
        }
        $csv = App::get(\App\Services\ExportService::class)->csv(array_shift($rows), $rows);
        return Response::file($csv, 'attendance_import_template.csv', 'text/csv; charset=UTF-8');
    }
}
