<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\AdvanceService;
use App\Services\AttendanceService;
use App\Services\LeaveService;
use App\Services\PayrollLockService;
use App\Services\PayslipService;
use App\Support\Period;

/**
 * Employee self-service. Every query is scoped to the signed-in user's own
 * employee_id — IDs from the URL are always checked against it.
 */
final class PortalController extends Controller
{
    private function employeeId(): int
    {
        $id = App::auth()->employeeId();
        if ($id === null) {
            throw new HttpException(403);
        }
        return $id;
    }

    private function employee(): array
    {
        return $this->findOrFail(
            'SELECT e.*, d.name AS department FROM employees e LEFT JOIN departments d ON d.id = e.department_id WHERE e.id = :id AND e.deleted_at IS NULL',
            ['id' => $this->employeeId()]
        );
    }

    private function finalizedItems(int $employeeId): array
    {
        [$in, $params] = \App\Core\Database::in(PayrollLockService::LOCKED_STATUSES, 's');
        return $this->db()->fetchAll(
            "SELECT i.id, i.net_salary, i.gross_earnings, i.total_deductions, i.paid_leave_days, i.total_unpaid_days, i.days_paid, r.period
             FROM payroll_items i JOIN payroll_runs r ON r.id = i.payroll_run_id
             WHERE i.employee_id = :e AND r.status IN $in ORDER BY r.period DESC",
            $params + ['e' => $employeeId]
        );
    }

    public function dashboard(Request $request): Response
    {
        $employee = $this->employee();
        $period = Period::current();
        return $this->view('portal/dashboard', [
            'title' => 'My dashboard',
            'employee' => $employee,
            'leave' => App::get(LeaveService::class)->summary((int) $employee['id'], $period),
            'payslips' => array_slice($this->finalizedItems((int) $employee['id']), 0, 3),
            'advances' => array_filter(App::get(AdvanceService::class)->list(['employee_id' => $employee['id']]), fn ($a) => $a['status'] === 'active'),
            'today' => $this->db()->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = CURDATE()', ['e' => $employee['id']]),
        ]);
    }

    public function attendance(Request $request): Response
    {
        $employee = $this->employee();
        $period = Period::isValid($request->query('period')) ? Period::fromString($request->query('period')) : Period::current();
        $grid = App::get(AttendanceService::class)->grid($period, ['employee_id' => $employee['id']]);
        return $this->view('portal/attendance', [
            'title' => 'My attendance',
            'employee' => $employee,
            'period' => $period,
            'records' => $grid['records'][(int) $employee['id']] ?? [],
            'leave' => App::get(LeaveService::class)->summary((int) $employee['id'], $period),
        ]);
    }

    public function leave(Request $request): Response
    {
        $employee = $this->employee();
        return $this->view('portal/leave', [
            'title' => 'My leave',
            'leave' => App::get(LeaveService::class)->summary((int) $employee['id'], Period::current()),
            'history' => App::get(LeaveService::class)->history((int) $employee['id']),
        ]);
    }

    public function payslips(Request $request): Response
    {
        return $this->view('portal/payslips', ['title' => 'My payslips', 'items' => $this->finalizedItems($this->employeeId())]);
    }

    public function download(Request $request, string $id): Response
    {
        $service = App::get(PayslipService::class);
        $item = $service->item($this->intParam($id));
        // Never let an employee access another employee's payslip.
        if ((int) $item['employee_id'] !== $this->employeeId() || !$service->isFinal($item)) {
            throw new HttpException(404);
        }
        $path = $service->ensure((int) $item['id']);
        App::audit()->log('payslip.downloaded', 'payroll_item', $item['id'], 'Employee downloaded own payslip for ' . period_label($item['period']));
        return Response::download($path, $service->fileName($item), 'application/pdf');
    }

    public function advances(Request $request): Response
    {
        return $this->view('portal/advances', ['title' => 'My advances', 'advances' => App::get(AdvanceService::class)->list(['employee_id' => $this->employeeId()])]);
    }

    public function profile(Request $request): Response
    {
        return $this->view('portal/profile', ['title' => 'My profile', 'employee' => $this->employee()]);
    }
}
