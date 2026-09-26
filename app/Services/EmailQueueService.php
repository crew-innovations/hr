<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Database;
use App\Core\Logger;
use App\Exceptions\BusinessRuleException;

/**
 * Database-backed email queue, safe for shared hosting:
 *  - payslip emails are queued as email_logs rows (status "pending"),
 *  - they are delivered in small batches, either by the browser polling
 *    /email/batches/{id}/process or by the cron job,
 *  - rows are claimed atomically (claim_token) so two workers never send the
 *    same message twice,
 *  - a row becomes "sent" only after the SMTP server accepted it.
 */
class EmailQueueService
{
    private const STALE_CLAIM_MINUTES = 10;

    /**
     * @param list<int> $itemIds payroll_items to email
     * @return array{batch_id:int,queued:int,skipped:list<string>}
     */
    public function queuePayslips(int $runId, array $itemIds, string $subjectTemplate, string $bodyTemplate, ?int $userId): array
    {
        $payroll = App::get(PayrollService::class);
        $run = $payroll->runById($runId);
        if ($run === null || !in_array($run['status'], PayrollLockService::LOCKED_STATUSES, true)) {
            throw new BusinessRuleException('Payslips can only be emailed for a finalized payroll.');
        }
        if ($itemIds === []) {
            throw new BusinessRuleException('Select at least one employee.');
        }
        $payslips = App::get(PayslipService::class);
        $db = App::db();
        [$in, $params] = Database::in($itemIds, 'item');
        $items = $db->fetchAll("SELECT * FROM payroll_items WHERE payroll_run_id = :r AND id IN $in ORDER BY employee_name", $params + ['r' => $runId]);
        $skipped = [];
        $queue = [];
        foreach ($items as $item) {
            if (empty($item['employee_email']) || !filter_var($item['employee_email'], FILTER_VALIDATE_EMAIL)) {
                $skipped[] = $item['employee_name'] . ': no valid email address';
                continue;
            }
            try {
                $path = $payslips->ensure((int) $item['id'], $userId);
            } catch (\Throwable $e) {
                Logger::exception($e, ['payroll_item' => $item['id']]);
                $skipped[] = $item['employee_name'] . ': payslip could not be generated';
                continue;
            }
            $full = $payslips->item((int) $item['id']);
            $vars = [
                'employee_name' => $item['employee_name'],
                'employee_id' => $item['employee_code'],
                'payroll_month' => period_label($run['period']),
                'net_salary' => money($item['net_salary']),
                'company_name' => (string) App::settings()->get('company_name'),
            ];
            $queue[] = [
                'employee_id' => (int) $item['employee_id'],
                'payroll_item_id' => (int) $item['id'],
                'to_email' => $item['employee_email'],
                'to_name' => $item['employee_name'],
                'subject' => mb_substr(MailService::interpolate($subjectTemplate, $vars), 0, 255),
                'body' => MailService::interpolate($bodyTemplate, $vars),
                'attachment_path' => $full['payslip_path'],
                'attachment_name' => $payslips->fileName($full),
            ];
            unset($path);
        }
        if ($queue === []) {
            throw new BusinessRuleException('No emails could be queued. ' . implode('; ', $skipped));
        }
        $batchId = $db->transaction(function (Database $db) use ($queue, $runId, $run, $userId) {
            $batchId = $db->insert('email_batches', [
                'payroll_run_id' => $runId,
                'description' => 'Payslips — ' . period_label($run['period']),
                'total' => count($queue),
                'status' => 'queued',
                'created_by' => $userId,
            ]);
            foreach ($queue as $row) {
                $db->insert('email_logs', $row + ['batch_id' => $batchId, 'status' => 'pending', 'created_by' => $userId]);
            }
            return $batchId;
        });
        App::audit()->log('email.queued', 'email_batch', $batchId, count($queue) . ' payslip email(s) queued for ' . period_label($run['period']), null, ['skipped' => $skipped]);
        return ['batch_id' => $batchId, 'queued' => count($queue), 'skipped' => $skipped];
    }

    /**
     * Sends up to $limit pending emails (optionally of one batch).
     *
     * @return array{sent:int,failed:int}
     */
    public function process(?int $batchId = null, ?int $limit = null): array
    {
        $db = App::db();
        $limit ??= max(1, min(50, App::settings()->int('email_batch_size', 5)));
        $this->releaseStaleClaims();

        $token = bin2hex(random_bytes(16));
        $params = ['t' => $token, 'now' => date('Y-m-d H:i:s')];
        $batchFilter = '';
        if ($batchId !== null) {
            $batchFilter = ' AND batch_id = :b';
            $params['b'] = $batchId;
        }
        $db->query(
            "UPDATE email_logs SET status = 'sending', claim_token = :t, claimed_at = :now
             WHERE status = 'pending' $batchFilter ORDER BY id LIMIT " . (int) $limit,
            $params
        );
        $rows = $db->fetchAll("SELECT * FROM email_logs WHERE claim_token = :t AND status = 'sending'", ['t' => $token]);

        $mailer = App::get(MailService::class);
        $sent = 0;
        $failed = 0;
        foreach ($rows as $row) {
            $attachments = [];
            if ($row['attachment_path']) {
                $attachments[] = ['path' => storage_path('payslips/' . $row['attachment_path']), 'name' => $row['attachment_name']];
            }
            try {
                $mailer->send($row['to_email'], $row['to_name'], $row['subject'], $row['body'], $attachments);
                $db->query(
                    "UPDATE email_logs SET status = 'sent', sent_at = :now, attempts = attempts + 1, error_message = NULL, claim_token = NULL WHERE id = :id",
                    ['now' => date('Y-m-d H:i:s'), 'id' => $row['id']]
                );
                if ($row['payroll_item_id']) {
                    $db->update('payroll_items', ['emailed_at' => date('Y-m-d H:i:s')], ['id' => $row['payroll_item_id']]);
                }
                App::audit()->log('email.sent', 'email_log', $row['id'], 'Payslip emailed to ' . $row['to_email'], null, null, $row['created_by'] ? (int) $row['created_by'] : null);
                $sent++;
            } catch (\Throwable $e) {
                $db->query(
                    "UPDATE email_logs SET status = 'failed', attempts = attempts + 1, error_message = :err, claim_token = NULL WHERE id = :id",
                    ['err' => mb_substr($e->getMessage(), 0, 1000), 'id' => $row['id']]
                );
                Logger::warning('Email failed', ['email_log' => $row['id'], 'error' => $e->getMessage()]);
                $failed++;
            }
        }
        $this->refreshBatches();
        return ['sent' => $sent, 'failed' => $failed];
    }

    /** Messages stuck in "sending" (worker died) are marked failed, never resent blindly. */
    private function releaseStaleClaims(): void
    {
        App::db()->query(
            "UPDATE email_logs SET status = 'failed', claim_token = NULL,
                error_message = 'Sending was interrupted; delivery status unknown. Retry if the employee did not receive it.'
             WHERE status = 'sending' AND claimed_at < :cutoff",
            ['cutoff' => date('Y-m-d H:i:s', time() - self::STALE_CLAIM_MINUTES * 60)]
        );
    }

    private function refreshBatches(): void
    {
        $db = App::db();
        $open = $db->fetchAll("SELECT id, payroll_run_id FROM email_batches WHERE status <> 'completed'");
        foreach ($open as $batch) {
            $pending = (int) $db->fetchValue("SELECT COUNT(*) FROM email_logs WHERE batch_id = :b AND status IN ('pending','sending')", ['b' => $batch['id']]);
            if ($pending === 0) {
                $db->update('email_batches', ['status' => 'completed', 'completed_at' => date('Y-m-d H:i:s')], ['id' => $batch['id']]);
                if ($batch['payroll_run_id']) {
                    App::get(PayrollService::class)->markEmailedIfComplete((int) $batch['payroll_run_id']);
                }
            } else {
                $db->update('email_batches', ['status' => 'processing'], ['id' => $batch['id']]);
            }
        }
    }

    /** @return array{total:int,pending:int,sending:int,sent:int,failed:int,status:string} */
    public function progress(int $batchId): array
    {
        $db = App::db();
        $batch = $db->fetch('SELECT * FROM email_batches WHERE id = :id', ['id' => $batchId]);
        if ($batch === null) {
            throw new BusinessRuleException('Email batch not found.');
        }
        $counts = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0];
        foreach ($db->fetchAll('SELECT status, COUNT(*) c FROM email_logs WHERE batch_id = :b GROUP BY status', ['b' => $batchId]) as $row) {
            $counts[$row['status']] = (int) $row['c'];
        }
        return ['total' => array_sum($counts), 'status' => $batch['status']] + $counts;
    }

    public function retry(int $logId, ?int $userId): void
    {
        $db = App::db();
        $row = $db->fetch('SELECT * FROM email_logs WHERE id = :id', ['id' => $logId]);
        if ($row === null || $row['status'] !== 'failed') {
            throw new BusinessRuleException('Only failed emails can be retried.');
        }
        $db->update('email_logs', ['status' => 'pending', 'error_message' => null], ['id' => $logId]);
        if ($row['batch_id']) {
            $db->update('email_batches', ['status' => 'processing', 'completed_at' => null], ['id' => $row['batch_id']]);
        }
        App::audit()->log('email.retry', 'email_log', $logId, 'Retry queued for ' . $row['to_email'], null, null, $userId);
    }

    public function retryBatch(int $batchId, ?int $userId): int
    {
        $db = App::db();
        $count = $db->query("UPDATE email_logs SET status = 'pending', error_message = NULL WHERE batch_id = :b AND status = 'failed'", ['b' => $batchId])->rowCount();
        if ($count > 0) {
            $db->update('email_batches', ['status' => 'processing', 'completed_at' => null], ['id' => $batchId]);
            App::audit()->log('email.retry', 'email_batch', $batchId, "$count failed email(s) re-queued", null, null, $userId);
        }
        return $count;
    }
}
