<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Support\Period;

/**
 * Header bell: actionable items for the signed-in user (computed, not stored).
 */
class NotificationService
{
    /** @return list<array{title:string,detail:string,url:string}> */
    public function forCurrentUser(): array
    {
        $auth = App::auth();
        $db = App::db();
        $items = [];
        try {
            if ($auth->can('payslips.email')) {
                $failed = (int) $db->fetchValue("SELECT COUNT(*) FROM email_logs WHERE status = 'failed'");
                if ($failed > 0) {
                    $items[] = ['title' => "$failed payslip email(s) failed", 'detail' => 'Review and retry from Email Logs', 'url' => '/email-logs?status=failed'];
                }
            }
            if ($auth->can('payroll.view')) {
                foreach ($db->fetchAll("SELECT period, status FROM payroll_runs WHERE status IN ('calculated','reviewed','approved') ORDER BY period") as $run) {
                    $next = ['calculated' => 'review', 'reviewed' => 'approval', 'approved' => 'finalization'][$run['status']];
                    $items[] = ['title' => 'Payroll ' . period_label($run['period']) . " awaiting $next", 'detail' => 'Status: ' . ucfirst($run['status']), 'url' => '/payroll?period=' . $run['period']];
                }
                $previous = Period::current()->previous();
                if (date('j') >= 1 && !$db->fetchValue('SELECT id FROM payroll_runs WHERE period = :p', ['p' => $previous->key()])
                    && $db->fetchValue("SELECT id FROM employees WHERE deleted_at IS NULL AND status = 'active' AND joining_date <= :d LIMIT 1", ['d' => $previous->end()->format('Y-m-d')])) {
                    $items[] = ['title' => 'Payroll for ' . $previous->label() . ' not calculated', 'detail' => 'Calculate it from the Payroll page', 'url' => '/payroll?period=' . $previous->key()];
                }
            }
            if ($auth->can('attendance.edit')) {
                $yesterday = date('Y-m-d', strtotime('-1 day'));
                if (App::get(CalendarService::class)->isWorkingDate($yesterday)) {
                    $active = (int) $db->fetchValue("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL AND status = 'active' AND joining_date <= :d", ['d' => $yesterday]);
                    $marked = (int) $db->fetchValue('SELECT COUNT(*) FROM attendance_records WHERE attendance_date = :d', ['d' => $yesterday]);
                    if ($active > $marked) {
                        $items[] = ['title' => ($active - $marked) . ' employee(s) unmarked for ' . format_date($yesterday), 'detail' => 'Complete yesterday\'s attendance', 'url' => '/attendance/day?date=' . $yesterday];
                    }
                }
            }
        } catch (\Throwable) {
            return [];
        }
        return $items;
    }
}
