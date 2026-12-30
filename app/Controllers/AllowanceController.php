<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\AllowanceService;

/** HR side of allowances: claims queue, receipts, allowance types and per-employee assignment. */
final class AllowanceController extends Controller
{
    private function service(): AllowanceService
    {
        return App::get(AllowanceService::class);
    }

    public function index(Request $request): Response
    {
        $auto = App::settings()->bool('allowance_claims_auto_approve');
        $status = in_array($request->query('status'), ['pending', 'conditional', 'approved', 'rejected', 'cancelled', 'all'], true) ? $request->query('status')
            : ($auto && $this->service()->pendingCount() === 0 ? 'approved' : 'pending');
        $claims = $this->service()->claims(['status' => $status]);
        $remaining = [];
        $defaults = [];
        $reversible = [];
        $locks = App::get(\App\Services\PayrollLockService::class);
        foreach ($claims as $c) {
            if ($c['status'] === 'approved' && $c['pay_period'] && !$locks->isLocked((string) $c['pay_period'])) {
                $reversible[$c['id']] = true;
            }
            if (in_array($c['status'], ['pending', 'conditional'], true)) {
                $defaults[$c['id']] = $this->service()->defaultPayPeriod($c['expense_date']);
                $remaining[$c['id']] = $this->service()->remainingLimit($c, $defaults[$c['id']]);
            }
        }
        // allowances in each employee's salary record that applies today
        $assigned = $this->db()->fetchAll(
            "SELECT l.*, l.amount AS monthly_amount, t.name AS type_name, e.id AS employee_id, e.full_name, e.employee_code
             FROM employees e
             JOIN salary_structures s ON s.id = (SELECT s2.id FROM salary_structures s2 WHERE s2.employee_id = e.id AND s2.effective_from <= CURDATE()
                                                 ORDER BY s2.effective_from DESC, s2.id DESC LIMIT 1)
             JOIN salary_structure_allowances l ON l.salary_structure_id = s.id
             JOIN allowance_types t ON t.id = l.allowance_type_id
             WHERE e.deleted_at IS NULL AND e.status = 'active' ORDER BY t.name, e.full_name"
        );
        return $this->view('allowances/index', [
            'title' => 'Allowances',
            'status' => $status,
            'claims' => $claims,
            'receipts' => $this->service()->receiptsFor(array_column($claims, 'id')),
            'remaining' => $remaining,
            'reversible' => $reversible,
            'auto' => $auto,
            'window' => $this->service()->receiptWindow(),
            'defaults' => $defaults,
            'counts' => array_column($this->db()->fetchAll('SELECT status, COUNT(*) c FROM allowance_claims GROUP BY status'), 'c', 'status'),
            'types' => $this->service()->types(),
            'assigned' => $assigned,
        ]);
    }

    public function approve(Request $request, string $id): Response
    {
        $this->service()->approve($this->intParam($id), $request->all(), $this->userId());
        return $this->back($request, 'Claim approved. It will be paid with the selected month\'s salary.', '/allowances');
    }

    public function condition(Request $request, string $id): Response
    {
        $this->service()->approveWithCondition($this->intParam($id), (string) $request->input('condition_note'), $this->userId());
        return $this->back($request, 'Approved on condition. The employee is asked to submit the original bills; it will not be paid until you approve it fully.', '/allowances');
    }

    public function reject(Request $request, string $id): Response
    {
        $wasApproved = $this->service()->claim($this->intParam($id))['status'] === 'approved';
        $this->service()->reject($this->intParam($id), (string) $request->input('note'), $this->userId());
        return $this->back($request, $wasApproved ? 'Claim reversed: it is removed from the salary. The employee has been notified.' : 'Claim rejected. The employee has been notified.', '/allowances');
    }

    public function receipt(Request $request, string $id, string $receipt): Response
    {
        $row = $this->findOrFail('SELECT * FROM allowance_claim_receipts WHERE id = :r AND claim_id = :c', ['r' => $this->intParam($receipt), 'c' => $this->intParam($id)]);
        $path = $this->service()->receiptPath($row);
        if ($path === null) {
            throw new HttpException(404);
        }
        return Response::storedFile($path, (int) $row['stored_gzip'] === 1, $row['original_name'], $row['mime_type']);
    }

    public function storeType(Request $request): Response
    {
        $this->service()->saveType($request->all(), null, $this->userId());
        return $this->redirect('/allowances?status=' . urlencode((string) $request->query('status', 'pending')) . '#types', 'Allowance type added.');
    }

    public function updateType(Request $request, string $id): Response
    {
        $this->service()->saveType($request->all(), $this->intParam($id), $this->userId());
        return $this->redirect('/allowances#types', 'Allowance type saved.');
    }
}
