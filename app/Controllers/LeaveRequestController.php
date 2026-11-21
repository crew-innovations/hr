<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Services\LeaveRequestService;
use App\Services\LeaveService;
use App\Support\Period;

final class LeaveRequestController extends Controller
{
    public function index(Request $request): Response
    {
        $status = in_array($request->query('status'), ['pending', 'approved', 'rejected', 'cancelled', 'all'], true) ? $request->query('status') : 'pending';
        $params = [];
        $where = '1=1';
        if ($status !== 'all') {
            $where = 'r.status = :s';
            $params['s'] = $status;
        }
        $rows = $this->db()->fetchAll(
            "SELECT r.*, e.full_name, e.employee_code, e.attendance_provider, d.name AS department, lt.name AS leave_type_name, lt.uses_balance, u.name AS reviewer,
                    ml.full_name AS manager_name, ar.status AS rec_status, ar.check_in AS rec_in, ar.check_out AS rec_out
             FROM leave_requests r JOIN employees e ON e.id = r.employee_id LEFT JOIN departments d ON d.id = e.department_id
             LEFT JOIN employees ml ON ml.id = r.manager_id
             LEFT JOIN attendance_records ar ON r.kind = 'correction' AND ar.employee_id = r.employee_id AND ar.attendance_date = r.start_date
             LEFT JOIN leave_types lt ON lt.id = r.leave_type_id LEFT JOIN users u ON u.id = r.reviewed_by
             WHERE $where ORDER BY " . ($status === 'pending' ? 'r.start_date ASC, r.id ASC' : 'r.id DESC') . ' LIMIT 200',
            $params
        );
        $balances = [];
        foreach ($rows as $r) {
            if ($r['status'] === 'pending' && $r['kind'] === 'leave' && !isset($balances[$r['employee_id']])) {
                $balances[$r['employee_id']] = App::get(LeaveService::class)->summary((int) $r['employee_id'], Period::fromDate($r['start_date']));
            }
        }
        $counts = array_column($this->db()->fetchAll('SELECT status, COUNT(*) c FROM leave_requests GROUP BY status'), 'c', 'status');
        return $this->view('leave_requests/index', ['title' => 'Leave requests', 'rows' => $rows, 'status' => $status, 'counts' => $counts, 'balances' => $balances,
            'teamOn' => App::settings()->bool('team_approval_enabled')]);
    }

    /** Serves the optional proof a worker attached to a fix request (HR only). */
    public function proof(Request $request, string $id): Response
    {
        $r = $this->findOrFail("SELECT proof_path FROM leave_requests WHERE id = :id AND kind = 'correction'", ['id' => $this->intParam($id)]);
        $rel = (string) ($r['proof_path'] ?? '');
        if ($rel === '' || str_contains($rel, '..')) {
            throw new \App\Core\HttpException(404);
        }
        $path = storage_path('uploads/proofs/' . $rel);
        if (!is_file($path)) {
            throw new \App\Core\HttpException(404);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
        return \App\Core\Response::download($path, 'proof-' . $this->intParam($id) . '.' . pathinfo($rel, PATHINFO_EXTENSION), $mime, true);
    }

    /** Permanently deletes a request that changed no attendance (not approved, or a work-from-home day). */
    public function delete(Request $request, string $id): Response
    {
        $r = $this->findOrFail('SELECT r.*, e.full_name FROM leave_requests r JOIN employees e ON e.id = r.employee_id WHERE r.id = :id', ['id' => $this->intParam($id)]);
        if ($r['status'] === 'approved' && $r['kind'] !== 'remote_day') {
            throw new \App\Exceptions\BusinessRuleException('An approved request already changed attendance. Edit the attendance instead of deleting the request.');
        }
        if (!empty($r['proof_path']) && !str_contains((string) $r['proof_path'], '..')) {
            @unlink(storage_path('uploads/proofs/' . $r['proof_path']));
        }
        $this->db()->query('DELETE FROM leave_requests WHERE id = :id', ['id' => $r['id']]);
        App::audit()->log('leave_request.deleted', 'leave_request', $r['id'], 'Deleted ' . $r['kind'] . ' request of ' . $r['full_name'] . ' for ' . format_date($r['start_date']), $r, null);
        return $this->back($request, 'Request deleted.', '/leave-requests?status=all');
    }

    public function approve(Request $request, string $id): Response
    {
        $data = $this->validate($request, ['note' => 'nullable|max:500', 'exception_reason' => 'nullable|max:200']);
        $exception = $request->input('as_exception') ? (string) $data['exception_reason'] : null;
        $correctionStatus = in_array($request->input('correction_status'), ['present', 'half_day_leave', 'half_day_absent', 'auto'], true)
            ? (string) $request->input('correction_status') : null;
        App::get(LeaveRequestService::class)->approve($this->intParam($id), $this->userId(), $data['note'], $exception, $correctionStatus);
        return $this->back($request, $exception !== null ? 'Approved as exception leave — paid, and the monthly balance is not used.' : 'Request approved. Attendance has been updated.', '/leave-requests');
    }

    public function reject(Request $request, string $id): Response
    {
        $data = $this->validate($request, ['note' => 'nullable|max:500']);
        App::get(LeaveRequestService::class)->reject($this->intParam($id), $this->userId(), $data['note']);
        return $this->back($request, 'Request rejected. The employee has been notified.', '/leave-requests');
    }
}
