<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Database;
use App\Support\Days;
use App\Support\Money;
use App\Support\Period;

/**
 * Report queries. Each method returns ['headers' => [...], 'rows' => [...],
 * 'totals' => [...]] with plain values, used by both the HTML page and the
 * CSV / XLSX / PDF exports.
 */
class ReportService
{
    /** @param array{department_id?:?int,employee_id?:?int,status?:?string} $filters */
    public function attendance(Period $period, array $filters): array
    {
        $grid = App::get(AttendanceService::class)->grid($period, $filters);
        // Absence and Unpaid Leave are combined into one column (both are full unpaid days off).
        $headers = ['Employee ID', 'Employee', 'Department', 'Present', 'Absence & Unpaid Leave', 'Paid Leave', 'Exception Leave', 'Half Day Absent', 'Half Day Leave', 'Holidays', 'Weekly Off', 'Unmarked Working Days'];
        $rows = [];
        $calendar = App::get(CalendarService::class);
        $working = $calendar->workingDates($period);
        $shifts = App::get(ShiftService::class);
        $exceptionTypes = array_map('intval', App::db()->fetchColumn('SELECT id FROM leave_types WHERE always_paid = 1'));
        foreach ($grid['employees'] as $e) {
            // a custom shift (e.g. night shift off on Saturday) decides this employee's own working days
            $shift = $shifts->forEmployee($e);
            $empWorking = $shift ? array_values(array_filter($period->dates(), fn ($d) => $shifts->isWorkingDate($shift, $d))) : $working;
            $records = $grid['records'][(int) $e['id']] ?? [];
            $c = ['present' => 0, 'absent' => 0, 'paid' => 0, 'exception' => 0, 'unpaid' => 0, 'hda' => 0, 'hdl' => 0, 'holiday' => 0, 'weekly_off' => 0];
            foreach ($records as $r) {
                match ($r['status']) {
                    'present' => $c['present'] += 2,
                    'absent' => $c['absent'] += 2,
                    'half_day_absent' => $c['hda'] += 1,
                    'half_day_leave' => $c['hdl'] += 1,
                    'half_leave_half_absent' => (static function () use (&$c, $r, $exceptionTypes): void {
                        $c['hda'] += 1;  // the absent half
                        $c['hdl'] += 1;  // the leave half
                        $paid = Days::toHalves($r['paid_leave_days']);
                        if (in_array((int) ($r['leave_type_id'] ?? 0), $exceptionTypes, true)) {
                            $c['exception'] += $paid;
                        } else {
                            $c['paid'] += $paid;
                        }
                    })(),
                    'holiday' => $c['holiday'] += 2,
                    'weekly_off' => $c['weekly_off'] += 2,
                    default => null,
                };
                if (in_array($r['status'], ['leave', 'half_day_leave', 'unpaid_leave'], true)) {
                    if (in_array((int) ($r['leave_type_id'] ?? 0), $exceptionTypes, true)) {
                        $c['exception'] += Days::toHalves($r['paid_leave_days']);
                    } else {
                        $c['paid'] += Days::toHalves($r['paid_leave_days']);
                    }
                    $c['unpaid'] += Days::toHalves($r['unpaid_days']);
                }
            }
            $unmarked = 0;
            foreach ($empWorking as $d) {
                if (!isset($records[$d]) && $d >= $e['joining_date'] && (!$e['exit_date'] || $d <= $e['exit_date']) && $d <= date('Y-m-d')) {
                    $unmarked++;
                }
            }
            $rows[] = [
                $e['employee_code'], $e['full_name'], $e['department'] ?? '',
                Days::format(Days::fromHalves($c['present'])), Days::format(Days::fromHalves($c['absent'] + $c['unpaid'])),
                Days::format(Days::fromHalves($c['paid'])), Days::format(Days::fromHalves($c['exception'])),
                Days::format(Days::fromHalves($c['hda'])), Days::format(Days::fromHalves($c['hdl'])),
                Days::format(Days::fromHalves($c['holiday'])), Days::format(Days::fromHalves($c['weekly_off'])),
                (string) $unmarked,
            ];
        }
        return ['headers' => $headers, 'rows' => $rows, 'totals' => null];
    }

    /** @param array{department_id?:?int,employee_id?:?int} $filters */
    public function payroll(Period $period, array $filters): array
    {
        $headers = ['Employee ID', 'Employee', 'Department', 'Basic Salary', 'Gross Earnings', 'Paid Leave', 'Exception Leave', 'Unpaid Days', 'Attendance Deduction', 'Tax', 'Advance', 'Other Deductions', 'Total Deductions', 'Net Salary'];
        $run = App::get(PayrollService::class)->run($period);
        if ($run === null) {
            return ['headers' => $headers, 'rows' => [], 'totals' => null, 'run' => null];
        }
        $where = ['i.payroll_run_id = :r'];
        $params = ['r' => $run['id']];
        if (!empty($filters['employee_id'])) {
            $where[] = 'i.employee_id = :e';
            $params['e'] = (int) $filters['employee_id'];
        }
        if (!empty($filters['department_id'])) {
            $where[] = 'e.department_id = :d';
            $params['d'] = (int) $filters['department_id'];
        }
        $items = App::db()->fetchAll(
            'SELECT i.* FROM payroll_items i JOIN employees e ON e.id = i.employee_id WHERE ' . implode(' AND ', $where) . ' ORDER BY i.employee_name',
            $params
        );
        $rows = [];
        $t = array_fill(0, 9, 0);
        foreach ($items as $i) {
            $values = [$i['basic_salary'], $i['gross_earnings'], null, null, $i['attendance_deduction'], $i['income_tax'], $i['advance_deduction'], $i['other_deductions'], $i['total_deductions'], $i['net_salary']];
            $rows[] = [
                $i['employee_code'], $i['employee_name'], $i['department_name'] ?? '',
                $i['basic_salary'], $i['gross_earnings'], Days::format($i['paid_leave_days']), Days::format($i['exception_leave_days'] ?? '0'), Days::format($i['total_unpaid_days']),
                $i['attendance_deduction'], $i['income_tax'], $i['advance_deduction'], $i['other_deductions'], $i['total_deductions'], $i['net_salary'],
            ];
            foreach ([0 => 'basic_salary', 1 => 'gross_earnings', 2 => 'attendance_deduction', 3 => 'income_tax', 4 => 'advance_deduction', 5 => 'other_deductions', 6 => 'total_deductions', 7 => 'net_salary'] as $k => $col) {
                $t[$k] += Money::toMinor($i[$col]);
            }
            unset($values);
        }
        $totals = ['', 'TOTAL (' . count($items) . ')', '', Money::fromMinor($t[0]), Money::fromMinor($t[1]), '', '', '', Money::fromMinor($t[2]), Money::fromMinor($t[3]), Money::fromMinor($t[4]), Money::fromMinor($t[5]), Money::fromMinor($t[6]), Money::fromMinor($t[7])];
        return ['headers' => $headers, 'rows' => $rows, 'totals' => $totals, 'run' => $run];
    }

    /** @param array{department_id?:?int,employee_id?:?int} $filters */
    public function leave(Period $period, array $filters): array
    {
        $params = ['end' => $period->end()->format('Y-m-d'), 'start' => $period->start()->format('Y-m-d')];
        $where = ['e.deleted_at IS NULL', 'e.joining_date <= :end', '(e.exit_date IS NULL OR e.exit_date >= :start)'];
        if (!empty($filters['department_id'])) {
            $where[] = 'e.department_id = :d';
            $params['d'] = (int) $filters['department_id'];
        }
        if (!empty($filters['employee_id'])) {
            $where[] = 'e.id = :e';
            $params['e'] = (int) $filters['employee_id'];
        }
        $employees = App::db()->fetchAll(
            'SELECT e.id, e.employee_code, e.full_name, e.joining_date, d.name AS department FROM employees e LEFT JOIN departments d ON d.id = e.department_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY e.full_name',
            $params
        );
        $summaries = App::get(LeaveService::class)->summaries($employees, $period);
        $byType = [];
        if ($employees) {
            [$in, $inParams] = Database::in(array_map(fn ($e) => (int) $e['id'], $employees), 'emp');
            foreach (App::db()->fetchAll(
                "SELECT a.employee_id, lt.name, SUM(CASE a.status WHEN 'half_day_leave' THEN 0.5 ELSE 1 END) AS days
                 FROM attendance_records a JOIN leave_types lt ON lt.id = a.leave_type_id
                 WHERE a.status IN ('leave','half_day_leave','unpaid_leave') AND a.attendance_date BETWEEN :s AND :t AND a.employee_id IN $in
                 GROUP BY a.employee_id, lt.name",
                $inParams + ['s' => $params['start'], 't' => $params['end']]
            ) as $row) {
                $byType[(int) $row['employee_id']][] = $row['name'] . ': ' . Days::format((string) $row['days']);
            }
        }
        $headers = ['Employee ID', 'Employee', 'Department', 'Allocated', 'Carried Forward', 'Adjustment', 'Used (Paid)', 'Unpaid Leave', 'Remaining', 'By Leave Type'];
        $rows = [];
        foreach ($employees as $e) {
            $s = $summaries[(int) $e['id']];
            $rows[] = [$e['employee_code'], $e['full_name'], $e['department'] ?? '', Days::format($s['allocated']), Days::format($s['carried']),
                Days::format($s['adjustment']), Days::format($s['used']), Days::format($s['unpaid']), Days::format($s['remaining']),
                implode(', ', $byType[(int) $e['id']] ?? [])];
        }
        return ['headers' => $headers, 'rows' => $rows, 'totals' => null];
    }

    /** @param array{department_id?:?int,employee_id?:?int,status?:?string} $filters */
    public function advances(array $filters): array
    {
        $advances = App::get(AdvanceService::class)->list($filters);
        $headers = ['Employee ID', 'Employee', 'Department', 'Date', 'Advance', 'Settled', 'Outstanding', 'Installment', 'Starts', 'Status'];
        $rows = [];
        $t = [0, 0, 0];
        foreach ($advances as $a) {
            $rows[] = [$a['employee_code'], $a['full_name'], $a['department'] ?? '', $a['advance_date'], $a['amount'], Money::fromMinor(Money::toMinor((string) $a['settled'])),
                $a['remaining'], $a['installment_amount'] ?? 'Full', period_label($a['settlement_start']), ucfirst($a['status'])];
            $t[0] += Money::toMinor($a['amount']);
            $t[1] += Money::toMinor((string) $a['settled']);
            $t[2] += Money::toMinor($a['remaining']);
        }
        $totals = ['', 'TOTAL (' . count($advances) . ')', '', '', Money::fromMinor($t[0]), Money::fromMinor($t[1]), Money::fromMinor($t[2]), '', '', ''];
        return ['headers' => $headers, 'rows' => $rows, 'totals' => $totals];
    }
}
