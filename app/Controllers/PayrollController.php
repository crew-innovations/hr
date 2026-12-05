<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\PayrollLockService;
use App\Services\PayrollService;
use App\Support\Period;

final class PayrollController extends Controller
{
    private PayrollService $payroll;

    public function __construct()
    {
        $this->payroll = App::get(PayrollService::class);
    }

    private function period(Request $request): Period
    {
        $p = $request->input('period');
        if (Period::isValid($p)) {
            return Period::fromString($p);
        }
        // default: the most recent month that is not finalized, else current month
        return Period::current();
    }

    public function index(Request $request): Response
    {
        $period = $this->period($request);
        $run = $this->payroll->run($period);
        $filters = ['department' => (string) $request->query('department', ''), 'search' => mb_substr((string) $request->query('search', ''), 0, 100)];
        $items = $run ? $this->payroll->items((int) $run['id'], $filters) : [];
        $warnings = 0;
        foreach ($items as $i) {
            if ($i['warnings']) {
                $warnings++;
            }
        }
        $eligible = count($this->payroll->eligibleEmployees($period));
        $withoutSalary = (int) $this->db()->fetchValue(
            "SELECT COUNT(*) FROM employees e WHERE e.deleted_at IS NULL AND e.status = 'active' AND e.joining_date <= :end
             AND NOT EXISTS (SELECT 1 FROM salary_structures s WHERE s.employee_id = e.id AND s.effective_from <= :end2)",
            ['end' => $period->end()->format('Y-m-d'), 'end2' => $period->end()->format('Y-m-d')]
        );
        return $this->view('payroll/index', [
            'title' => 'Payroll',
            'period' => $period,
            'run' => $run,
            'items' => $items,
            'filters' => $filters,
            'warnings' => $warnings,
            'eligible' => $eligible,
            'withoutSalary' => $withoutSalary,
            'departments' => $run ? $this->db()->fetchColumn('SELECT DISTINCT department_name FROM payroll_items WHERE payroll_run_id = :r AND department_name IS NOT NULL ORDER BY department_name', ['r' => $run['id']]) : [],
            'users' => $run ? $this->users($run) : [],
            'adjustmentCount' => (int) $this->db()->fetchValue('SELECT COUNT(*) FROM payroll_adjustments WHERE period = :p AND deleted_at IS NULL', ['p' => $period->key()]),
        ]);
    }

    private function users(array $run): array
    {
        $ids = array_filter([$run['calculated_by'], $run['reviewed_by'], $run['approved_by'], $run['finalized_by'], $run['paid_by'], $run['reopened_by']]);
        if (!$ids) {
            return [];
        }
        [$in, $params] = \App\Core\Database::in(array_values(array_unique(array_map('intval', $ids))), 'u');
        return array_column($this->db()->fetchAll("SELECT id, name FROM users WHERE id IN $in", $params), 'name', 'id');
    }

    public function history(Request $request): Response
    {
        $runs = $this->db()->fetchAll('SELECT * FROM payroll_runs ORDER BY period DESC');
        return $this->view('payroll/history', ['title' => 'Payroll history', 'runs' => $runs]);
    }

    public function calculate(Request $request): Response
    {
        $data = $this->validate($request, ['period' => 'required|month']);
        $includeTerminated = (string) $request->input('include_terminated', '1') === '1';
        $result = $this->payroll->calculate(Period::fromString($data['period']), $this->userId(), null, $includeTerminated);
        $message = "Payroll calculated for {$result['run']['employee_count']} employee(s)."
            . ($includeTerminated ? '' : ' Employees who have left were excluded.');
        if ($result['skipped']) {
            Session::flash('warning', 'Skipped: ' . implode('; ', $result['skipped']));
        }
        return $this->redirect('/payroll?period=' . $data['period'], $message);
    }

    public function transition(Request $request, string $id): Response
    {
        $data = $this->validate($request, ['to' => 'required|in:reviewed,approved,finalized,paid']);
        $permission = ['reviewed' => 'payroll.review', 'approved' => 'payroll.approve', 'finalized' => 'payroll.finalize', 'paid' => 'payroll.mark_paid'][$data['to']];
        $this->authorize($permission);
        // the pay date decides which month the salary expense falls in (e.g. Nov payroll paid in Dec)
        $paidOn = $data['to'] === 'paid' ? (string) $request->input('pay_date', date('Y-m-d')) : null;
        $run = $this->payroll->transition($this->intParam($id), $data['to'], $this->userId(), $paidOn);
        $messages = [
            'reviewed' => 'Payroll marked as reviewed.',
            'approved' => 'Payroll approved.',
            'finalized' => 'Payroll finalized and locked. Advance settlements were recorded. You can now generate and email payslips.',
            'paid' => 'Payroll marked as paid. Each salary is now recorded as an expense on the pay date.',
        ];
        return $this->redirect('/payroll?period=' . $run['period'], $messages[$data['to']]);
    }

    public function reopen(Request $request, string $id): Response
    {
        $data = $this->validate($request, ['reason' => 'required|max:255']);
        $run = $this->payroll->reopen($this->intParam($id), $data['reason'], $this->userId());
        return $this->redirect('/payroll?period=' . $run['period'], 'Payroll reopened. Attendance can be corrected; recalculate and finalize again when done.');
    }

    public function discard(Request $request, string $id): Response
    {
        $period = $this->payroll->discard($this->intParam($id), $this->userId());
        return $this->redirect('/payroll?period=' . $period, 'Calculation undone — ' . period_label($period) . ' is now not calculated. Calculate again whenever you are ready.');
    }

    public function item(Request $request, string $id): Response
    {
        $item = $this->findOrFail(
            'SELECT i.*, r.period, r.status AS run_status, r.id AS run_id FROM payroll_items i JOIN payroll_runs r ON r.id = i.payroll_run_id WHERE i.id = :id',
            ['id' => $this->intParam($id)]
        );
        $lines = $this->payroll->lines((int) $item['id']);
        $adjustments = $this->db()->fetchAll(
            'SELECT a.*, u.name AS created_by_name FROM payroll_adjustments a LEFT JOIN users u ON u.id = a.created_by
             WHERE a.employee_id = :e AND a.period = :p AND a.deleted_at IS NULL ORDER BY a.id',
            ['e' => $item['employee_id'], 'p' => $item['period']]
        );
        return $this->view('payroll/item', [
            'title' => $item['employee_name'] . ' — ' . period_label($item['period']),
            'item' => $item,
            'lines' => $lines,
            'adjustments' => $adjustments,
            'snapshot' => json_decode((string) $item['calculation_snapshot'], true) ?: [],
            'warnings' => json_decode((string) $item['warnings'], true) ?: [],
            'locked' => in_array($item['run_status'], PayrollLockService::LOCKED_STATUSES, true),
            'nextPeriod' => Period::fromString($item['period'])->next()->key(),
        ]);
    }

    public function issueCorrection(Request $request, string $id): Response
    {
        $item = $this->findOrFail('SELECT i.employee_id, i.employee_name, r.period FROM payroll_items i JOIN payroll_runs r ON r.id = i.payroll_run_id WHERE i.id = :id', ['id' => $this->intParam($id)]);
        $data = $this->validate($request, ['amount' => 'required|numeric', 'reason' => 'nullable|max:255', 'period' => 'required|month']);
        $notify = (string) $request->input('notify', '0') === '1';
        $this->payroll->issueCorrection((int) $item['employee_id'], (float) $data['amount'], (string) ($data['reason'] ?? ''), $data['period'], $notify, $this->userId());
        return $this->redirect('/payroll/items/' . $this->intParam($id),
            'Correction credit added to the ' . period_label($data['period']) . ' payroll' . ($notify ? ' and the employee was notified with an apology.' : '.'));
    }

    public function recalculateItem(Request $request, string $id): Response
    {
        $item = $this->findOrFail('SELECT i.employee_id, r.period FROM payroll_items i JOIN payroll_runs r ON r.id = i.payroll_run_id WHERE i.id = :id', ['id' => $this->intParam($id)]);
        $this->payroll->calculate(Period::fromString($item['period']), $this->userId(), [(int) $item['employee_id']]);
        $newId = $this->db()->fetchValue(
            'SELECT i.id FROM payroll_items i JOIN payroll_runs r ON r.id = i.payroll_run_id WHERE r.period = :p AND i.employee_id = :e',
            ['p' => $item['period'], 'e' => $item['employee_id']]
        );
        return $this->redirect($newId ? '/payroll/items/' . $newId : '/payroll?period=' . $item['period'], 'Employee payroll recalculated.');
    }

    public function remarks(Request $request, string $id): Response
    {
        $item = $this->findOrFail('SELECT i.*, r.status AS run_status FROM payroll_items i JOIN payroll_runs r ON r.id = i.payroll_run_id WHERE i.id = :id', ['id' => $this->intParam($id)]);
        if (in_array($item['run_status'], PayrollLockService::LOCKED_STATUSES, true)) {
            throw new HttpException(409, 'This payroll is finalized.');
        }
        $data = $this->validate($request, ['remarks' => 'nullable|max:500']);
        $this->db()->update('payroll_items', ['remarks' => $data['remarks']], ['id' => $item['id']]);
        App::audit()->log('payroll.remarks', 'payroll_item', $item['id'], 'Remarks updated for ' . $item['employee_name'], ['remarks' => $item['remarks']], ['remarks' => $data['remarks']]);
        return $this->redirect('/payroll/items/' . $item['id'], 'Remarks saved.');
    }

    public function adjustments(Request $request): Response
    {
        $period = $this->period($request);
        $rows = $this->db()->fetchAll(
            'SELECT a.*, e.full_name, e.employee_code, u.name AS created_by_name FROM payroll_adjustments a
             JOIN employees e ON e.id = a.employee_id LEFT JOIN users u ON u.id = a.created_by
             WHERE a.period = :p AND a.deleted_at IS NULL ORDER BY e.full_name, a.id',
            ['p' => $period->key()]
        );
        return $this->view('payroll/adjustments', [
            'title' => 'Earnings & deductions',
            'period' => $period,
            'rows' => $rows,
            'employees' => $this->db()->fetchAll("SELECT id, full_name, employee_code FROM employees WHERE deleted_at IS NULL AND status = 'active' AND joining_date IS NOT NULL ORDER BY full_name"),
            'locked' => App::get(PayrollLockService::class)->isLocked($period),
            'preselect' => ctype_digit((string) $request->query('employee_id', '')) ? (int) $request->query('employee_id') : null,
        ]);
    }

    public function storeAdjustment(Request $request): Response
    {
        $data = $this->validate($request, [
            'employee_id' => 'required|int', 'period' => 'required|month',
            'type' => 'required|in:allowance,bonus,commission,overtime,other_earning,income_tax,loan,penalty,other_deduction',
            'amount' => 'required|money|min_value:0.01', 'reason' => 'required|max:255', 'notes' => 'nullable|max:2000',
        ]);
        $this->payroll->addAdjustment($data, $this->userId());
        return $this->redirect('/payroll/adjustments?period=' . $data['period'], 'Saved. Recalculate the payroll to apply it.');
    }

    public function deleteAdjustment(Request $request, string $id): Response
    {
        $period = $this->db()->fetchValue('SELECT period FROM payroll_adjustments WHERE id = :id', ['id' => $this->intParam($id)]);
        $this->payroll->deleteAdjustment($this->intParam($id), $this->userId());
        return $this->redirect('/payroll/adjustments?period=' . $period, 'Removed. Recalculate the payroll to apply it.');
    }
}
