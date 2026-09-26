<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;

final class AuditController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = [
            'action' => mb_substr((string) $request->query('action', ''), 0, 60),
            'user_id' => ctype_digit((string) $request->query('user_id', '')) ? (int) $request->query('user_id') : null,
            'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('from', '')) ? $request->query('from') : null,
            'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('to', '')) ? $request->query('to') : null,
            'search' => mb_substr((string) $request->query('search', ''), 0, 100),
            'entity_type' => mb_substr((string) $request->query('entity_type', ''), 0, 60),
            'entity_id' => mb_substr((string) $request->query('entity_id', ''), 0, 60),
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
        $page = max(1, (int) $request->query('page', 1));
        $sqlWhere = implode(' AND ', $where);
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
}
