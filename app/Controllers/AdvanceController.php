<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Services\AdvanceService;
use App\Support\Money;
use App\Support\Period;

final class AdvanceController extends Controller
{
    private AdvanceService $advances;

    public function __construct()
    {
        $this->advances = App::get(AdvanceService::class);
    }

    public function index(Request $request): Response
    {
        $filters = [
            'status' => in_array($request->query('status'), ['active', 'settled', 'cancelled'], true) ? $request->query('status') : null,
            'employee_id' => ctype_digit((string) $request->query('employee_id', '')) ? (int) $request->query('employee_id') : null,
        ];
        $rows = $this->advances->list($filters);
        return $this->view('advances/index', [
            'title' => 'Salary advances',
            'rows' => $rows,
            'filters' => $filters,
            'totals' => $this->advances->outstandingTotals(),
            'employees' => $this->db()->fetchAll('SELECT id, full_name FROM employees WHERE deleted_at IS NULL ORDER BY full_name'),
            'any' => (bool) $this->db()->fetchValue('SELECT id FROM salary_advances LIMIT 1'),
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->view('advances/create', [
            'title' => 'New salary advance',
            'employees' => $this->db()->fetchAll("SELECT id, full_name, employee_code FROM employees WHERE deleted_at IS NULL AND status = 'active' AND joining_date IS NOT NULL ORDER BY full_name"),
            'preselect' => ctype_digit((string) $request->query('employee_id', '')) ? (int) $request->query('employee_id') : null,
            'nextPeriod' => $this->firstOpenPeriod(),
        ]);
    }

    private function firstOpenPeriod(): string
    {
        $period = Period::current();
        $locks = App::get(\App\Services\PayrollLockService::class);
        for ($i = 0; $i < 24 && $locks->isLocked($period); $i++) {
            $period = $period->next();
        }
        return $period->key();
    }

    public function edit(Request $request, string $id): Response
    {
        $advance = $this->advances->find($this->intParam($id)) ?? throw new \App\Core\HttpException(404);
        return $this->view('advances/create', [
            'title' => 'Edit salary advance', 'advance' => $advance,
            'employees' => [['id' => $advance['employee_id'], 'full_name' => $advance['full_name'], 'employee_code' => $advance['employee_code']]],
            'preselect' => (int) $advance['employee_id'], 'nextPeriod' => $advance['settlement_start'],
        ]);
    }

    public function update(Request $request, string $id): Response
    {
        $data = $this->validate($request, [
            'amount' => 'required|money|min_value:1', 'advance_date' => 'required|date',
            'reason' => 'nullable|max:255', 'payment_method' => 'required|in:bank_transfer,cash,other', 'reference' => 'nullable|max:100',
            'settlement_start' => 'required|month', 'installment_amount' => 'nullable|money', 'notes' => 'nullable|max:2000',
            'settlement_mode' => 'required|in:full,installments',
        ]);
        if ($data['settlement_mode'] === 'full') {
            $data['installment_amount'] = null;
        }
        $this->advances->update($this->intParam($id), $data, $this->userId());
        return $this->redirect('/advances/' . $this->intParam($id), 'Advance updated. Recalculate any open payroll so the deduction matches.');
    }

    public function updateSettlement(Request $request, string $id): Response
    {
        $data = $this->validate($request, ['amount' => 'required|money|min_value:0.01', 'notes' => 'required|max:255']);
        $advanceId = $this->advances->updateSettlement($this->intParam($id), Money::toMinor($data['amount']), $data['notes'], $this->userId());
        return $this->redirect('/advances/' . $advanceId, 'Repayment corrected.');
    }

    public function deleteSettlement(Request $request, string $id): Response
    {
        $advanceId = $this->advances->deleteSettlement($this->intParam($id), $this->userId());
        return $this->redirect('/advances/' . $advanceId, 'Repayment deleted.');
    }

    public function store(Request $request): Response
    {
        $data = $this->validate($request, [
            'employee_id' => 'required|int', 'amount' => 'required|money|min_value:1', 'advance_date' => 'required|date',
            'reason' => 'nullable|max:255', 'payment_method' => 'required|in:bank_transfer,cash,other', 'reference' => 'nullable|max:100',
            'settlement_start' => 'required|month', 'installment_amount' => 'nullable|money', 'notes' => 'nullable|max:2000',
            'settlement_mode' => 'required|in:full,installments',
        ]);
        if ($data['settlement_mode'] === 'full') {
            $data['installment_amount'] = null;
        }
        $id = $this->advances->create($data, $this->userId());
        return $this->redirect('/advances/' . $id, 'Salary advance recorded. It will be deducted from payroll starting ' . period_label($data['settlement_start']) . '.');
    }

    public function show(Request $request, string $id): Response
    {
        $advance = $this->advances->find($this->intParam($id));
        if ($advance === null) {
            throw new \App\Core\HttpException(404);
        }
        // planned (not yet finalized) deductions in open payroll runs
        $planned = $this->db()->fetchAll(
            "SELECT r.period, r.status, l.amount FROM payroll_item_lines l JOIN payroll_items i ON i.id = l.payroll_item_id
             JOIN payroll_runs r ON r.id = i.payroll_run_id
             WHERE l.source_type = 'advance' AND l.source_id = :a AND r.status NOT IN ('finalized','paid','emailed')",
            ['a' => $advance['id']]
        );
        return $this->view('advances/show', [
            'title' => 'Advance #' . $advance['id'],
            'advance' => $advance,
            'settlements' => $this->advances->settlements((int) $advance['id']),
            'planned' => $planned,
        ]);
    }

    public function cancel(Request $request, string $id): Response
    {
        $this->advances->cancel($this->intParam($id), $this->userId());
        return $this->redirect('/advances/' . $id, 'Advance cancelled.');
    }

    public function settle(Request $request, string $id): Response
    {
        $data = $this->validate($request, ['amount' => 'required|money|min_value:0.01', 'notes' => 'required|max:255']);
        $this->advances->settle($this->intParam($id), Money::toMinor($data['amount']), Period::current()->key(), 'manual', null, $this->userId(), $data['notes']);
        App::get(\App\Services\PayrollLockService::class)->markDirty(null, Period::current()->key());
        return $this->redirect('/advances/' . $id, 'Manual repayment recorded.');
    }
}
