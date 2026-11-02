<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;

final class AuditController extends Controller
{
    /** @return array{0:array<string,mixed>,1:string,2:array<string,mixed>} filters, SQL where, params */
    private function filterQuery(Request $request, bool $post = false): array
    {
        $get = fn (string $k, string $d = '') => (string) ($post ? $request->input($k, $d) : $request->query($k, $d));
        $filters = [
            'action' => mb_substr($get('action'), 0, 60),
            'user_id' => ctype_digit($get('user_id')) ? (int) $get('user_id') : null,
            'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $get('from')) ? $get('from') : null,
            'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $get('to')) ? $get('to') : null,
            'search' => mb_substr($get('search'), 0, 100),
            'entity_type' => mb_substr($get('entity_type'), 0, 60),
            'entity_id' => mb_substr($get('entity_id'), 0, 60),
        ];
        $where = ['1=1'];
        $params = [];
        if ($filters['action'] !== '') {
            $where[] = 'action LIKE :a';
            $params['a'] = $filters['action'] . '%';
        }
        if ($filters['user_id']) {
            $where[] = 'user_id = :u';
            $params['u'] = $filters['user_id'];
        }
        if ($filters['from']) {
            $where[] = 'created_at >= :f';
            $params['f'] = $filters['from'] . ' 00:00:00';
        }
        if ($filters['to']) {
            $where[] = 'created_at <= :t';
            $params['t'] = $filters['to'] . ' 23:59:59';
        }
        if ($filters['search'] !== '') {
            $where[] = 'description LIKE :q';
            $params['q'] = '%' . $filters['search'] . '%';
        }
        if ($filters['entity_type'] !== '') {
            $where[] = 'entity_type = :et';
            $params['et'] = $filters['entity_type'];
        }
        if ($filters['entity_id'] !== '') {
            $where[] = 'entity_id = :ei';
            $params['ei'] = $filters['entity_id'];
        }
        return [$filters, implode(' AND ', $where), $params];
    }

    public function index(Request $request): Response
    {
        [$filters, $sqlWhere, $params] = $this->filterQuery($request);
        $page = max(1, (int) $request->query('page', 1));
        $total = (int) $this->db()->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE $sqlWhere", $params);
        $offset = ($page - 1) * 40;
        $logs = $this->db()->fetchAll("SELECT * FROM audit_logs WHERE $sqlWhere ORDER BY id DESC LIMIT 40 OFFSET $offset", $params);
        return $this->view('audit/index', [
            'title' => 'Audit logs',
            'logs' => $logs,
            'filters' => $filters,
            'page' => $page,
            'total' => $total,
            'users' => $this->db()->fetchAll('SELECT id, name FROM users ORDER BY name'),
            'modules' => ['auth' => 'Sign-in', 'employee' => 'Employees', 'salary' => 'Salary', 'attendance' => 'Attendance', 'leave' => 'Leave',
                'payroll' => 'Payroll', 'advance' => 'Advances', 'payslip' => 'Payslips', 'email' => 'Email', 'settings' => 'Settings', 'user' => 'Users', 'role' => 'Roles'],
        ]);
    }

    public function show(Request $request, string $id): Response
    {
        $log = $this->findOrFail('SELECT * FROM audit_logs WHERE id = :id', ['id' => $this->intParam($id)]);
        return $this->view('audit/show', ['title' => 'Audit entry #' . $log['id'], 'log' => $log]);
    }

    /**
     * Delete audit logs. With "older_than_days" set, deletes entries older than that many days;
     * otherwise deletes the entries matching the current filters (or everything when no filter is set).
     */
    public function clear(Request $request): Response
    {
        $older = (int) $request->input('older_than_days', 0);
        if ($older > 0) {
            $cutoff = date('Y-m-d H:i:s', strtotime("-$older days"));
            $count = (int) $this->db()->fetchValue('SELECT COUNT(*) FROM audit_logs WHERE created_at < :c', ['c' => $cutoff]);
            $this->db()->query('DELETE FROM audit_logs WHERE created_at < :c', ['c' => $cutoff]);
            $scope = 'older than ' . $older . ' day(s)';
        } else {
            [, $sqlWhere, $params] = $this->filterQuery($request, true);
            $count = (int) $this->db()->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE $sqlWhere", $params);
            $this->db()->query("DELETE FROM audit_logs WHERE $sqlWhere", $params);
            $scope = $sqlWhere === '1=1' ? 'all entries' : 'the filtered entries';
        }
        // record who cleared the log and how much (this entry itself remains)
        App::audit()->log('audit_logs.cleared', 'audit', null, 'Deleted ' . $count . ' audit log entry(ies) — ' . $scope);
        return $this->redirect('/audit-logs', 'Deleted ' . number_format($count) . ' audit log entry(ies).');
    }
}
