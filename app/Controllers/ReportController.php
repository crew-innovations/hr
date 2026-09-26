<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\AttendanceStatus;
use App\Services\ExportService;
use App\Services\ReportService;
use App\Support\Period;

final class ReportController extends Controller
{
    private const TYPES = [
        'attendance' => ['Attendance report', 'Present, absent, leave and half-day counts per employee.', 'calendar-check'],
        'payroll' => ['Payroll report', 'Salary, earnings, deductions and net pay per employee.', 'wallet'],
        'leave' => ['Leave report', 'Allocation, used, unpaid and remaining leave by type.', 'leave'],
        'advances' => ['Advance report', 'Advances given, settled and outstanding.', 'coins'],
    ];

    public function index(Request $request): Response
    {
        return $this->view('reports/index', ['title' => 'Reports', 'types' => self::TYPES]);
    }

    public function show(Request $request, string $type): Response
    {
        if (!isset(self::TYPES[$type])) {
            throw new HttpException(404);
        }
        $period = Period::isValid($request->query('period')) ? Period::fromString($request->query('period')) : Period::current();
        $filters = [
            'department_id' => ctype_digit((string) $request->query('department_id', '')) ? (int) $request->query('department_id') : null,
            'employee_id' => ctype_digit((string) $request->query('employee_id', '')) ? (int) $request->query('employee_id') : null,
            'status' => (string) $request->query('status', '') ?: null,
        ];
        $service = App::get(ReportService::class);
        $report = match ($type) {
            'attendance' => $service->attendance($period, ['department_id' => $filters['department_id'], 'employee_id' => $filters['employee_id'], 'status' => AttendanceStatus::isValid($filters['status']) ? $filters['status'] : null]),
            'payroll' => $service->payroll($period, $filters),
            'leave' => $service->leave($period, $filters),
            'advances' => $service->advances(['department_id' => $filters['department_id'], 'employee_id' => $filters['employee_id'], 'status' => in_array($filters['status'], ['active', 'settled', 'cancelled'], true) ? $filters['status'] : null]),
        };
        [$title] = self::TYPES[$type];
        $format = (string) $request->query('export', '');
        if (in_array($format, ['csv', 'xlsx', 'pdf'], true)) {
            $this->authorize('reports.export');
            $rows = $report['rows'];
            if (!empty($report['totals'])) {
                $rows[] = $report['totals'];
            }
            $suffix = $type === 'advances' ? date('Y-m-d') : $period->start()->format('F_Y');
            return App::get(ExportService::class)->download($format, $title, str_replace(' ', '_', $title) . '_' . $suffix, $report['headers'], $rows,
                $type === 'advances' ? 'As of ' . date('d M Y') : $period->label());
        }
        return $this->view('reports/show', [
            'title' => $title,
            'type' => $type,
            'meta' => self::TYPES[$type],
            'period' => $period,
            'filters' => $filters,
            'report' => $report,
            'departments' => $this->db()->fetchAll('SELECT id, name FROM departments WHERE deleted_at IS NULL ORDER BY name'),
            'employees' => $this->db()->fetchAll('SELECT id, full_name FROM employees WHERE deleted_at IS NULL ORDER BY full_name'),
        ]);
    }
}
