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
        $status = in_array($request->query('status'), ['pending', 'approved', 'rejected', 'cancelled', 'all'], true) ? $request->query('status') : 'pending';
        $claims = $this->service()->claims(['status' => $status]);
        $remaining = [];
        $defaults = [];
        foreach ($claims as $c) {
            if ($c['status'] === 'pending') {
                $defaults[$c['id']] = $this->service()->defaultPayPeriod($c['expense_date']);
                $remaining[$c['id']] = $this->service()->remainingLimit($c, $defaults[$c['id']]);
            }
        }
        $assigned = $this->db()->fetchAll(
            'SELECT a.*, t.name AS type_name, e.full_name, e.employee_code FROM employee_allowances a
             JOIN allowance_types t ON t.id = a.allowance_type_id JOIN employees e ON e.id = a.employee_id
             WHERE a.is_active = 1 AND e.deleted_at IS NULL ORDER BY t.name, e.full_name'
        );
        return $this->view('allowances/index', [
            'title' => 'Allowances',
            'status' => $status,
            'claims' => $claims,
            'receipts' => $this->service()->receiptsFor(array_column($claims, 'id')),
            'remaining' => $remaining,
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

    public function reject(Request $request, string $id): Response
    {
        $this->service()->reject($this->intParam($id), (string) $request->input('note'), $this->userId());
        return $this->back($request, 'Claim rejected. The employee has been notified.', '/allowances');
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

    public function assign(Request $request, string $id): Response
    {
        $employeeId = $this->intParam($id);
        $this->service()->assign($employeeId, $request->all(), $this->userId());
        return $this->redirect('/employees/' . $employeeId . '?tab=allowances', 'Allowance saved.');
    }
}
