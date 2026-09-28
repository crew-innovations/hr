<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\LeaveService;
use App\Support\Period;

final class LeaveController extends Controller
{
    public function index(Request $request): Response
    {
        $period = Period::isValid($request->query('period')) ? Period::fromString($request->query('period')) : Period::current();
        $departmentId = ctype_digit((string) $request->query('department_id', '')) ? (int) $request->query('department_id') : null;
        $params = ['end' => $period->end()->format('Y-m-d'), 'start' => $period->start()->format('Y-m-d')];
        $sql = "SELECT e.id, e.employee_code, e.full_name, e.joining_date, d.name AS department FROM employees e LEFT JOIN departments d ON d.id = e.department_id
                WHERE e.deleted_at IS NULL AND e.joining_date <= :end AND (e.exit_date IS NULL OR e.exit_date >= :start) AND e.status = 'active'";
        if ($departmentId) {
            $sql .= ' AND e.department_id = :d';
            $params['d'] = $departmentId;
        }
        $employees = $this->db()->fetchAll($sql . ' ORDER BY e.full_name', $params);
        $summaries = App::get(LeaveService::class)->summaries($employees, $period);
        $recent = $this->db()->fetchAll(
            "SELECT a.attendance_date, a.status, a.paid_leave_days, a.unpaid_days, e.id AS employee_id, e.full_name, lt.name AS leave_type
             FROM attendance_records a JOIN employees e ON e.id = a.employee_id LEFT JOIN leave_types lt ON lt.id = a.leave_type_id
             WHERE a.status IN ('leave','half_day_leave','unpaid_leave') AND a.attendance_date BETWEEN :s AND :t
             ORDER BY a.attendance_date DESC LIMIT 50",
            ['s' => $params['start'], 't' => $params['end']]
        );
        return $this->view('leaves/index', [
            'title' => 'Leaves',
            'period' => $period,
            'employees' => $employees,
            'summaries' => $summaries,
            'recent' => $recent,
            'departmentId' => $departmentId,
            'departments' => $this->db()->fetchAll('SELECT id, name FROM departments WHERE deleted_at IS NULL ORDER BY name'),
            'locked' => App::get(\App\Services\PayrollLockService::class)->isLocked($period),
        ]);
    }

    public function employee(Request $request, string $id): Response
    {
        return $this->redirect('/employees/' . $this->intParam($id) . '?tab=leave');
    }

    public function adjust(Request $request): Response
    {
        $data = $this->validate($request, ['employee_id' => 'required|int', 'period' => 'required|month', 'adjustment' => 'required|half_step|min_value:-31|max_value:31', 'note' => 'required|max:255']);
        App::get(LeaveService::class)->adjust((int) $data['employee_id'], Period::fromString($data['period']), (string) $data['adjustment'], $data['note']);
        return $this->redirect('/leaves?period=' . $data['period'], 'Leave allocation adjusted.');
    }

    public function types(Request $request): Response
    {
        $types = $this->db()->fetchAll(
            "SELECT lt.*, (SELECT COUNT(*) FROM attendance_records a WHERE a.leave_type_id = lt.id) AS used_count FROM leave_types lt ORDER BY lt.sort_order, lt.name"
        );
        return $this->view('leaves/types', ['title' => 'Leave types', 'types' => $types]);
    }

    private function typeData(Request $request, ?int $ignoreId = null): array
    {
        $data = $this->validate($request, ['name' => 'required|max:100', 'code' => 'required|max:20|alpha_dash', 'uses_balance' => 'boolean', 'is_active' => 'boolean', 'sort_order' => 'nullable|int',
            'requestable' => 'boolean', 'min_notice_hours' => 'nullable|int|min_value:0|max_value:720', 'backdate_days' => 'nullable|int|min_value:0|max_value:60']);
        $data['backdate_days'] = (int) ($data['backdate_days'] ?? 0);
        // pay: balance (paid from the monthly balance) | exception (always paid, balance untouched) | unpaid
        $pay = in_array($request->input('pay'), ['balance', 'exception', 'unpaid'], true) ? $request->input('pay') : ($data['uses_balance'] ? 'balance' : 'unpaid');
        $data['uses_balance'] = $pay === 'balance' ? 1 : 0;
        $data['always_paid'] = $pay === 'exception' ? 1 : 0;
        $data['code'] = strtoupper($data['code']);
        $data['sort_order'] = (int) ($data['sort_order'] ?? 0);
        if ($this->db()->fetchValue('SELECT id FROM leave_types WHERE code = :c' . ($ignoreId ? ' AND id <> :id' : ''), ['c' => $data['code']] + ($ignoreId ? ['id' => $ignoreId] : []))) {
            throw new ValidationException(['code' => 'This code is already used.']);
        }
        return $data;
    }

    public function storeType(Request $request): Response
    {
        $data = $this->typeData($request);
        $id = $this->db()->insert('leave_types', $data);
        App::audit()->log('leave_type.created', 'leave_type', $id, "Leave type {$data['name']} created", null, $data);
        return $this->redirect('/leaves/types', 'Leave type added.');
    }

    public function updateType(Request $request, string $id): Response
    {
        $type = $this->findOrFail('SELECT * FROM leave_types WHERE id = :id', ['id' => $this->intParam($id)]);
        $data = $this->typeData($request, (int) $type['id']);
        if (((int) $type['uses_balance'] !== (int) $data['uses_balance'] || (int) $type['always_paid'] !== (int) $data['always_paid']) && (int) $this->db()->fetchValue('SELECT COUNT(*) FROM attendance_records WHERE leave_type_id = :id', ['id' => $type['id']]) > 0) {
            throw new ValidationException(['uses_balance' => 'This leave type is already used in attendance; create a new type instead of changing whether it is paid.']);
        }
        $this->db()->update('leave_types', $data, ['id' => $type['id']]);
        App::audit()->log('leave_type.updated', 'leave_type', $type['id'], "Leave type {$data['name']} updated", $type, $data);
        return $this->redirect('/leaves/types', 'Leave type updated.');
    }
}
