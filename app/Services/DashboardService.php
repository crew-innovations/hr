<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Support\Money;
use App\Support\Period;

class DashboardService
{
    /** @return array<string,mixed> */
    public function stats(): array
    {
        $db = App::db();
        $today = date('Y-m-d');
        $period = Period::current();

        $employees = ['total' => 0, 'active' => 0, 'inactive' => 0];
        foreach ($db->fetchAll('SELECT status, COUNT(*) c FROM employees WHERE deleted_at IS NULL GROUP BY status') as $row) {
            $employees['total'] += (int) $row['c'];
            $employees[$row['status'] === 'active' ? 'active' : 'inactive'] += (int) $row['c'];
        }

        $counts = App::get(AttendanceService::class)->countsForDate($today);
        $marked = array_sum($counts);
        $calendar = App::get(CalendarService::class);
        $attendance = [
            'present' => $counts['present'],
            'absent' => $counts['absent'],
            'leave' => $counts['leave'] + $counts['unpaid_leave'],
            'half_day' => $counts['half_day_absent'] + $counts['half_day_leave'] + $counts['half_leave_half_absent'],
            'unmarked' => max(0, $employees['active'] - $marked),
            'is_working_day' => $calendar->isWorkingDate($today),
        ];

        $run = App::get(PayrollService::class)->run($period);
        $lastRun = $db->fetch('SELECT * FROM payroll_runs ORDER BY period DESC LIMIT 1');

        $advances = App::get(AdvanceService::class)->outstandingTotals();
        $monthSettlements = (string) $db->fetchValue('SELECT COALESCE(SUM(amount),0) FROM advance_settlements WHERE period = :p', ['p' => $period->key()]);
        $plannedAdvance = $run ? (string) $db->fetchValue('SELECT COALESCE(SUM(advance_deduction),0) FROM payroll_items WHERE payroll_run_id = :r', ['r' => $run['id']]) : '0';

        // attendance trend: last 14 days
        $trend = [];
        $rows = $db->fetchAll(
            "SELECT attendance_date d,
                SUM(status = 'present') p, SUM(status IN ('absent')) a,
                SUM(status IN ('leave','unpaid_leave','half_day_leave')) l, SUM(status IN ('half_day_absent','half_leave_half_absent')) h
             FROM attendance_records WHERE attendance_date BETWEEN :s AND :t GROUP BY attendance_date",
            ['s' => date('Y-m-d', strtotime('-13 days')), 't' => $today]
        );
        $byDate = array_column($rows, null, 'd');
        for ($i = 13; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i days"));
            $trend[] = ['date' => date('d M', strtotime($d)), 'present' => (int) ($byDate[$d]['p'] ?? 0), 'absent' => (int) ($byDate[$d]['a'] ?? 0),
                'leave' => (int) ($byDate[$d]['l'] ?? 0), 'half_day' => (int) ($byDate[$d]['h'] ?? 0)];
        }

        $payrollTrend = array_reverse($db->fetchAll('SELECT period, total_gross, total_deductions, total_net, status FROM payroll_runs ORDER BY period DESC LIMIT 6'));
        $departments = $db->fetchAll(
            "SELECT COALESCE(d.name, 'Unassigned') name, COUNT(e.id) c FROM employees e LEFT JOIN departments d ON d.id = e.department_id
             WHERE e.deleted_at IS NULL AND e.status = 'active' GROUP BY d.name ORDER BY c DESC"
        );
        $pendingRuns = (int) $db->fetchValue("SELECT COUNT(*) FROM payroll_runs WHERE status IN ('draft','calculated','reviewed','approved')");
        $finalizedRuns = (int) $db->fetchValue("SELECT COUNT(*) FROM payroll_runs WHERE status IN ('finalized','paid','emailed')");

        return [
            'period' => $period,
            'employees' => $employees,
            'attendance' => $attendance,
            'run' => $run,
            'lastRun' => $lastRun,
            'payroll' => [
                'gross' => $run['total_gross'] ?? '0',
                'deductions' => $run['total_deductions'] ?? '0',
                'net' => $run['total_net'] ?? '0',
                'pending' => $pendingRuns,
                'finalized' => $finalizedRuns,
            ],
            'advances' => [
                'outstanding' => $advances['outstanding'],
                'count' => $advances['count'],
                'month_settlements' => Money::fromMinor(max(Money::toMinor($monthSettlements), Money::toMinor($plannedAdvance))),
            ],
            'trend' => $trend,
            'payrollTrend' => $payrollTrend,
            'departments' => $departments,
            'recentActivity' => $db->fetchAll('SELECT action, description, user_name, created_at FROM audit_logs ORDER BY id DESC LIMIT 6'),
        ];
    }
}
