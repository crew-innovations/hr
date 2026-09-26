<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Exceptions\BusinessRuleException;
use App\Services\EmailQueueService;
use App\Services\PayrollLockService;
use App\Services\PayrollService;
use App\Support\Period;

final class EmailController extends Controller
{
    public function compose(Request $request): Response
    {
        $runs = $this->db()->fetchAll("SELECT * FROM payroll_runs WHERE status IN ('finalized','paid','emailed') ORDER BY period DESC");
        if (!$runs) {
            Session::flash('warning', 'Finalize a payroll before sending payslips.');
            return $this->redirect('/payroll');
        }
        $period = Period::isValid($request->query('period')) ? (string) $request->query('period') : $runs[0]['period'];
        $run = App::get(PayrollService::class)->run($period);
        if ($run === null || !in_array($run['status'], PayrollLockService::LOCKED_STATUSES, true)) {
            throw new BusinessRuleException('The ' . period_label($period) . ' payroll is not finalized yet.');
        }
        $items = App::get(PayrollService::class)->items((int) $run['id']);
        $mailReady = App::settings()->get('mail_driver') === 'log' || (App::settings()->get('smtp_host') && App::settings()->get('mail_from_address'));
        return $this->view('email/compose', [
            'title' => 'Send payslips',
            'runs' => $runs,
            'run' => $run,
            'items' => $items,
            'departments' => array_values(array_unique(array_filter(array_column($items, 'department_name')))),
            'preselect' => ctype_digit((string) $request->query('item', '')) ? (int) $request->query('item') : null,
            'subject' => App::settings()->get('payslip_email_subject'),
            'body' => App::settings()->get('payslip_email_body'),
            'mailReady' => $mailReady,
            'mailDriver' => App::settings()->get('mail_driver'),
        ]);
    }

    public function queue(Request $request): Response
    {
        $data = $this->validate($request, [
            'run_id' => 'required|int', 'scope' => 'required|in:employee,selected,department,all',
            'item_id' => 'nullable|int', 'department' => 'nullable|max:150',
            'subject' => 'required|max:255', 'body' => 'required|max:10000',
        ]);
        $runId = (int) $data['run_id'];
        $items = App::get(PayrollService::class)->items($runId);
        $ids = match ($data['scope']) {
            'employee' => $data['item_id'] ? [(int) $data['item_id']] : [],
            'selected' => array_values(array_filter(array_map('intval', $request->array('item_ids')))),
            'department' => array_map(fn ($i) => (int) $i['id'], array_filter($items, fn ($i) => $i['department_name'] === $data['department'])),
            default => array_map(fn ($i) => (int) $i['id'], $items),
        };
        $validIds = array_map(fn ($i) => (int) $i['id'], $items);
        $ids = array_values(array_intersect($ids, $validIds));
        $result = App::get(EmailQueueService::class)->queuePayslips($runId, $ids, $data['subject'], $data['body'], $this->userId());
        if ($result['skipped']) {
            Session::flash('warning', 'Skipped: ' . implode('; ', $result['skipped']));
        }
        return $this->redirect('/email/batches/' . $result['batch_id'] . '?start=1', $result['queued'] . ' email(s) queued.');
    }

    public function batch(Request $request, string $id): Response
    {
        $batch = $this->findOrFail('SELECT b.*, r.period FROM email_batches b LEFT JOIN payroll_runs r ON r.id = b.payroll_run_id WHERE b.id = :id', ['id' => $this->intParam($id)]);
        $logs = $this->db()->fetchAll('SELECT * FROM email_logs WHERE batch_id = :b ORDER BY id', ['b' => $batch['id']]);
        return $this->view('email/batch', [
            'title' => 'Sending payslips',
            'batch' => $batch,
            'logs' => $logs,
            'progress' => App::get(EmailQueueService::class)->progress((int) $batch['id']),
            'autostart' => (bool) $request->query('start') && can('payslips.email'),
        ]);
    }

    public function process(Request $request, string $id): Response
    {
        $service = App::get(EmailQueueService::class);
        $batchId = $this->intParam($id);
        $result = $service->process($batchId);
        return $this->json(['ok' => true, 'result' => $result, 'progress' => $service->progress($batchId)]);
    }

    public function retry(Request $request, string $id): Response
    {
        $service = App::get(EmailQueueService::class);
        $logId = $this->intParam($id);
        $batchId = $this->db()->fetchValue('SELECT batch_id FROM email_logs WHERE id = :id', ['id' => $logId]);
        $service->retry($logId, $this->userId());
        return $batchId ? $this->redirect('/email/batches/' . $batchId . '?start=1', 'Email re-queued.') : $this->back($request, 'Email re-queued.');
    }

    public function retryBatch(Request $request, string $id): Response
    {
        $count = App::get(EmailQueueService::class)->retryBatch($this->intParam($id), $this->userId());
        return $this->redirect('/email/batches/' . $id . '?start=1', "$count failed email(s) re-queued.");
    }

    public function logs(Request $request): Response
    {
        $status = in_array($request->query('status'), ['pending', 'sending', 'sent', 'failed'], true) ? $request->query('status') : null;
        $search = mb_substr((string) $request->query('search', ''), 0, 100);
        $page = max(1, (int) $request->query('page', 1));
        $where = ['1=1'];
        $params = [];
        if ($status) {
            $where[] = 'l.status = :s';
            $params['s'] = $status;
        }
        if ($search !== '') {
            $where[] = '(l.to_email LIKE :q OR l.to_name LIKE :q2 OR l.subject LIKE :q3)';
            $params += ['q' => "%$search%", 'q2' => "%$search%", 'q3' => "%$search%"];
        }
        $sqlWhere = implode(' AND ', $where);
        $total = (int) $this->db()->fetchValue("SELECT COUNT(*) FROM email_logs l WHERE $sqlWhere", $params);
        $offset = ($page - 1) * 30;
        $logs = $this->db()->fetchAll(
            "SELECT l.*, u.name AS sent_by, r.period FROM email_logs l LEFT JOIN users u ON u.id = l.created_by
             LEFT JOIN payroll_items i ON i.id = l.payroll_item_id LEFT JOIN payroll_runs r ON r.id = i.payroll_run_id
             WHERE $sqlWhere ORDER BY l.id DESC LIMIT 30 OFFSET $offset",
            $params
        );
        return $this->view('email/logs', ['title' => 'Email logs', 'logs' => $logs, 'status' => $status, 'search' => $search, 'page' => $page, 'total' => $total]);
    }
}
