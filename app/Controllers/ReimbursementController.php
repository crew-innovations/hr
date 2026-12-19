<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Services\ReimbursementService;

/** HR side of out-of-pocket reimbursements: the approval queue and the amounts the company owes. */
final class ReimbursementController extends Controller
{
    private function service(): ReimbursementService
    {
        return App::get(ReimbursementService::class);
    }

    public function index(Request $request): Response
    {
        $status = in_array($request->query('status'), ['pending', 'approved', 'paid', 'rejected', 'cancelled', 'all'], true)
            ? (string) $request->query('status') : 'pending';
        $svc = $this->service();
        return $this->view('reimbursements/index', [
            'title' => 'Reimbursements',
            'status' => $status,
            'rows' => $svc->queue($status),
            'counts' => $svc->counts(),
            'owedByEmployee' => $svc->owedByEmployee(),
            'owedTotal' => $svc->owedTotal(),
            'categories' => ReimbursementService::CATEGORIES,
        ]);
    }

    public function approve(Request $request, string $id): Response
    {
        $data = $this->validate($request, ['note' => 'nullable|max:500']);
        $this->service()->approve($this->intParam($id), $this->userId(), $data['note']);
        return $this->back($request, 'Reimbursement approved — it now shows as owed to the employee.', '/reimbursements');
    }

    public function reject(Request $request, string $id): Response
    {
        $data = $this->validate($request, ['note' => 'nullable|max:500']);
        $this->service()->reject($this->intParam($id), $this->userId(), $data['note']);
        return $this->back($request, 'Reimbursement rejected. The employee has been notified.', '/reimbursements');
    }

    public function markPaid(Request $request, string $id): Response
    {
        $this->service()->markPaid($this->intParam($id), $this->userId());
        return $this->back($request, 'Marked as paid — the amount owed is now cleared.', '/reimbursements');
    }

    public function receipt(Request $request, string $id): Response
    {
        $claim = $this->service()->claim($this->intParam($id));
        if ($claim === null) {
            throw new \App\Core\HttpException(404);
        }
        $path = $this->service()->receiptPath($claim);
        if ($path === null) {
            throw new \App\Core\HttpException(404);
        }
        return Response::storedFile($path, (int) $claim['receipt_gzip'] === 1, (string) ($claim['receipt_name'] ?? 'receipt'), (string) $claim['receipt_mime']);
    }
}
