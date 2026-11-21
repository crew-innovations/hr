<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Models\AttendanceStatus;
use App\Support\Period;

/**
 * Writes attendance. Every change:
 *  1. is refused if the month's payroll is finalized (PayrollLockedException),
 *  2. re-resolves the month's paid/unpaid leave split,
 *  3. is written to the audit log with before/after values,
 * all inside one transaction.
 */
class AttendanceService
{
    public function __construct(
        private ?LeaveService $leave = null,
        private ?PayrollLockService $locks = null,
    ) {
        $this->locks ??= new PayrollLockService();
        $this->leave ??= new LeaveService($this->locks);
    }

    /**
     * @param array{check_in?:?string,check_out?:?string,remarks?:?string,worked_minutes?:?int,late_minutes?:?int} $extra
     * @return array<string,mixed> the saved record
     */
    public function mark(int $employeeId, string $date, string $status, ?int $leaveTypeId = null, array $extra = [], string $source = 'manual', ?int $userId = null): array
    {
        return App::db()->transaction(function (Database $db) use ($employeeId, $date, $status, $leaveTypeId, $extra, $source, $userId) {
            [$record, $changed] = $this->write($employeeId, $date, $status, $leaveTypeId, $extra, $source, $userId);
            if ($changed) {
                $this->leave->rebalanceMonth($employeeId, Period::fromDate($date));
            }
            return $db->fetch('SELECT * FROM attendance_records WHERE id = :id', ['id' => $record['id']]) ?? $record;
        });
    }

    /**
     * Writes one record without rebalancing (callers rebalance once per employee-month).
     *
     * @return array{0:array<string,mixed>,1:bool} [record, changed]
     */
    private function write(int $employeeId, string $date, string $status, ?int $leaveTypeId, array $extra, string $source, ?int $userId): array
    {
        $db = App::db();
        if (!AttendanceStatus::isValid($status)) {
            throw new BusinessRuleException('Invalid attendance status.');
        }
        $this->locks->assertDateUnlocked($date);
        $employee = $db->fetch('SELECT id, full_name, joining_date, exit_date FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $employeeId]);
        if ($employee === null) {
            throw new BusinessRuleException('Employee not found.');
        }
        if ($date < $employee['joining_date']) {
            throw new BusinessRuleException("{$employee['full_name']} joined on " . format_date($employee['joining_date']) . '; attendance cannot be recorded before the joining date.');
        }
        if ($employee['exit_date'] && $date > $employee['exit_date']) {
            throw new BusinessRuleException("{$employee['full_name']} left on " . format_date($employee['exit_date']) . '; attendance cannot be recorded after the exit date.');
        }

        if (AttendanceStatus::requiresLeaveType($status)) {
            $leaveTypeId ??= $this->defaultLeaveTypeId();
            if (!$db->fetchValue('SELECT id FROM leave_types WHERE id = :id', ['id' => $leaveTypeId])) {
                throw new BusinessRuleException('Please choose a valid leave type.');
            }
        } elseif ($status === AttendanceStatus::UNPAID_LEAVE) {
            $leaveTypeId ??= $this->unpaidLeaveTypeId();
        } else {
            $leaveTypeId = null;
        }

        $existing = $db->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $employeeId, 'd' => $date]);
        if ($leaveTypeId !== null && (int) $db->fetchValue('SELECT always_paid FROM leave_types WHERE id = :id', ['id' => $leaveTypeId]) === 1) {
            $reason = trim((string) (array_key_exists('remarks', $extra) ? $extra['remarks'] : ($existing['remarks'] ?? '')));
            if ($reason === '') {
                throw new BusinessRuleException("Exception leave for {$employee['full_name']} on " . format_date($date) . ' needs a reason in the remarks (e.g. bad weather, personal matter).');
            }
        }
        $data = [
            'status' => $status,
            'leave_type_id' => $leaveTypeId,
            'check_in' => $extra['check_in'] ?? ($existing['check_in'] ?? null),
            'check_out' => $extra['check_out'] ?? ($existing['check_out'] ?? null),
            'worked_minutes' => $extra['worked_minutes'] ?? ($existing['worked_minutes'] ?? null),
            'late_minutes' => $extra['late_minutes'] ?? ($existing['late_minutes'] ?? null),
            'remarks' => array_key_exists('remarks', $extra) ? $extra['remarks'] : ($existing['remarks'] ?? null),
            'source' => $source,
        ];
        if ($existing === null) {
            $id = $db->insert('attendance_records', $data + [
                'employee_id' => $employeeId,
                'attendance_date' => $date,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
            $this->locks->markDirty(Period::fromDate($date)->key());
            App::audit()->log('attendance.created', 'attendance', $id, "{$employee['full_name']} — " . format_date($date) . ': ' . AttendanceStatus::meta($status)['label'], null, $data + ['date' => $date], $userId);
            if ($status === AttendanceStatus::ABSENT) {
                $this->absenceAlert((int) $id, $employeeId, $employee['full_name'], $date, $source, null);
            }
            return [['id' => $id] + $data, true];
        }
        $comparable = array_intersect_key($existing, $data);
        $changed = false;
        foreach ($data as $k => $v) {
            if ((string) ($comparable[$k] ?? '') !== (string) ($v ?? '')) {
                $changed = true;
                break;
            }
        }
        if (!$changed) {
            return [$existing, false];
        }
        $db->update('attendance_records', $data + ['updated_by' => $userId], ['id' => $existing['id']]);
        $this->locks->markDirty(Period::fromDate($date)->key());
        App::audit()->log('attendance.updated', 'attendance', $existing['id'], "{$employee['full_name']} — " . format_date($date) . ': '
            . AttendanceStatus::meta($existing['status'])['label'] . ' → ' . AttendanceStatus::meta($status)['label'], $comparable, $data, $userId);
        if ($status === AttendanceStatus::ABSENT && $existing['status'] !== AttendanceStatus::ABSENT) {
            $this->absenceAlert((int) $existing['id'], $employeeId, $employee['full_name'], $date, $source, $existing['absence_alert_at'] ?? null);
        }
        return [$existing + $data, true];
    }

    /**
     * Tells the employee and HR (in the app, on the phone and by email) that a day was marked
     * Absent. Only recent days (last 7) and only once per employee and day.
     */
    private function absenceAlert(int $recordId, int $employeeId, string $name, string $date, string $source, ?string $alreadySent): void
    {
        $settings = App::settings();
        $today = date('Y-m-d');
        if ($alreadySent !== null || $date > $today || $date < date('Y-m-d', strtotime('-7 days'))) {
            return;
        }
        $toEmployee = $settings->bool('absence_alert_employee');
        $toHr = $settings->bool('absence_alert_hr');
        $extra = trim((string) $settings->get('absence_alert_email', ''));
        if (!$toEmployee && !$toHr && $extra === '') {
            return;
        }
        App::db()->update('attendance_records', ['absence_alert_at' => date('Y-m-d H:i:s')], ['id' => $recordId]);
        $day = format_date($date, 'D, d M Y');
        $why = match ($source) {
            'web', 'auto' => 'there was no sign-in',
            'biometric', 'api', 'csv' => 'the attendance machine has no record of you',
            default => 'it was recorded by HR',
        };
        $notify = App::get(NotifyService::class);
        if ($toEmployee) {
            $notify->toEmployee($employeeId, 'You were marked absent on ' . $day,
                "Your attendance for $day is Absent because $why. An absent day is unpaid. If you were at work, on leave, or could not sign in, tell HR today so it can be corrected.",
                '/portal/attendance', true);
        }
        $hrTitle = $name . ' absent on ' . $day;
        $hrBody = "$name is marked Absent for $day ($why).";
        if ($toHr) {
            $notify->toPermission('attendance.edit', $hrTitle, $hrBody, '/attendance/day?date=' . $date, true);
        }
        if ($extra !== '') {
            $notify->queueEmail($extra, null, $hrTitle, $hrBody . "\n\nOpen: " . rtrim((string) \App\Core\Config::get('app.url'), '/') . url('/attendance/day?date=' . $date));
        }
    }

    public function clear(int $employeeId, string $date, ?int $userId = null): void
    {
        App::db()->transaction(function (Database $db) use ($employeeId, $date): void {
            $this->locks->assertDateUnlocked($date);
            $existing = $db->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $employeeId, 'd' => $date]);
            if ($existing === null) {
                return;
            }
            $db->delete('attendance_records', ['id' => $existing['id']]);
            $this->locks->markDirty(Period::fromDate($date)->key());
            $this->leave->rebalanceMonth($employeeId, Period::fromDate($date));
            App::audit()->log('attendance.deleted', 'attendance', $existing['id'], 'Attendance cleared for ' . format_date($date), $existing, null);
        });
    }

    /**
     * Bulk marking. Non-working days (weekends/holidays) are skipped unless the
     * status itself is holiday/weekly_off. Existing records are kept unless
     * $overwrite is true.
     *
     * @param list<int> $employeeIds
     * @param list<string> $dates
     * @return array{saved:int,skipped:int,errors:list<string>}
     */
    public function bulkMark(array $employeeIds, array $dates, string $status, ?int $leaveTypeId, bool $overwrite, ?int $userId, string $remarks = ''): array
    {
        if (!AttendanceStatus::isValid($status)) {
            throw new BusinessRuleException('Invalid attendance status.');
        }
        $calendar = App::get(CalendarService::class);
        foreach (array_unique(array_map(fn ($d) => Period::fromDate($d)->key(), $dates)) as $period) {
            $this->locks->assertUnlocked($period);
        }
        $saved = 0;
        $skipped = 0;
        $errors = [];
        App::db()->transaction(function (Database $db) use ($employeeIds, $dates, $status, $leaveTypeId, $overwrite, $userId, $remarks, $calendar, &$saved, &$skipped, &$errors): void {
            $touched = [];
            foreach ($employeeIds as $employeeId) {
                $employee = $db->fetch('SELECT id, full_name, joining_date, exit_date FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $employeeId]);
                if ($employee === null) {
                    continue;
                }
                foreach ($dates as $date) {
                    $nonWorkingStatus = in_array($status, [AttendanceStatus::HOLIDAY, AttendanceStatus::WEEKLY_OFF], true);
                    if (!$nonWorkingStatus && !$calendar->isWorkingDate($date)) {
                        $skipped++;
                        continue;
                    }
                    if ($date < $employee['joining_date'] || ($employee['exit_date'] && $date > $employee['exit_date'])) {
                        $skipped++;
                        continue;
                    }
                    if (!$overwrite && $db->fetchValue('SELECT id FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $employeeId, 'd' => $date])) {
                        $skipped++;
                        continue;
                    }
                    [, $changed] = $this->write((int) $employeeId, $date, $status, $leaveTypeId, $remarks !== '' ? ['remarks' => $remarks] : [], 'manual', $userId);
                    $saved++;
                    if ($changed) {
                        $touched[$employeeId . '|' . Period::fromDate($date)->key()] = [(int) $employeeId, Period::fromDate($date)];
                    }
                }
            }
            foreach ($touched as [$employeeId, $period]) {
                $this->leave->rebalanceMonth($employeeId, $period);
            }
        });
        App::audit()->log('attendance.bulk', 'attendance', null, sprintf('Bulk marked %d record(s) as %s', $saved, AttendanceStatus::meta($status)['label']), null, [
            'employees' => count($employeeIds), 'dates' => $dates, 'status' => $status, 'overwrite' => $overwrite,
        ]);
        return ['saved' => $saved, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * Upserts many records from an import/provider in one transaction and
     * rebalances each touched employee-month once.
     *
     * @param list<array{employee_id:int,date:string,status:string,leave_type_id?:?int,check_in?:?string,check_out?:?string,worked_minutes?:?int,late_minutes?:?int,remarks?:?string}> $rows
     * @return array{saved:int,errors:list<string>}
     */
    public function importRows(array $rows, string $source, ?int $userId, bool $respectManual = false): array
    {
        $saved = 0;
        $errors = [];
        App::db()->transaction(function (Database $db) use ($rows, $source, $userId, $respectManual, &$saved, &$errors): void {
            $touched = [];
            foreach ($rows as $i => $row) {
                try {
                    if ($respectManual) {
                        $existingSource = $db->fetchValue('SELECT source FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $row['employee_id'], 'd' => $row['date']]);
                        if ($existingSource === 'manual' || $existingSource === 'csv') {
                            continue;
                        }
                    }
                    [, $changed] = $this->write($row['employee_id'], $row['date'], $row['status'], $row['leave_type_id'] ?? null, array_intersect_key($row, array_flip(['check_in', 'check_out', 'worked_minutes', 'late_minutes', 'remarks'])), $source, $userId);
                    $saved++;
                    if ($changed) {
                        $touched[$row['employee_id'] . '|' . substr($row['date'], 0, 7)] = [$row['employee_id'], Period::fromDate($row['date'])];
                    }
                } catch (BusinessRuleException $e) {
                    $errors[] = 'Row ' . ($row['_line'] ?? $i + 1) . ': ' . $e->getMessage();
                }
            }
            foreach ($touched as [$employeeId, $period]) {
                $this->leave->rebalanceMonth($employeeId, $period);
            }
        });
        return ['saved' => $saved, 'errors' => $errors];
    }

    public function defaultLeaveTypeId(): int
    {
        $id = App::db()->fetchValue('SELECT id FROM leave_types WHERE is_active = 1 AND uses_balance = 1 ORDER BY sort_order, id LIMIT 1');
        if (!$id) {
            throw new BusinessRuleException('No active paid leave type is configured. Add one under Leaves > Leave Types.');
        }
        return (int) $id;
    }

    public function unpaidLeaveTypeId(): ?int
    {
        $id = App::db()->fetchValue('SELECT id FROM leave_types WHERE is_active = 1 AND uses_balance = 0 AND always_paid = 0 ORDER BY sort_order, id LIMIT 1');
        return $id ? (int) $id : null;
    }

    /**
     * Monthly grid data.
     *
     * @param array{department_id?:?int,employee_id?:?int,search?:?string,status?:?string} $filters
     * @return array{employees:list<array<string,mixed>>,records:array<int,array<string,array<string,mixed>>>}
     */
    public function grid(Period $period, array $filters = []): array
    {
        $db = App::db();
        $where = ["e.deleted_at IS NULL", 'e.joining_date <= :end', '(e.exit_date IS NULL OR e.exit_date >= :start)'];
        $params = ['start' => $period->start()->format('Y-m-d'), 'end' => $period->end()->format('Y-m-d')];
        if (!empty($filters['department_id'])) {
            $where[] = 'e.department_id = :dept';
            $params['dept'] = (int) $filters['department_id'];
        }
        if (!empty($filters['employee_id'])) {
            $where[] = 'e.id = :emp';
            $params['emp'] = (int) $filters['employee_id'];
        }
        if (!empty($filters['search'])) {
            $where[] = '(e.full_name LIKE :q OR e.employee_code LIKE :q2)';
            $params['q'] = '%' . $filters['search'] . '%';
            $params['q2'] = '%' . $filters['search'] . '%';
        }
        // show active employees, plus inactive ones who have records in the month
        $where[] = "(e.status = 'active' OR EXISTS (SELECT 1 FROM attendance_records x WHERE x.employee_id = e.id AND x.attendance_date BETWEEN :start2 AND :end2))";
        $params['start2'] = $params['start'];
        $params['end2'] = $params['end'];
        $employees = $db->fetchAll(
            'SELECT e.id, e.employee_code, e.full_name, e.designation, e.joining_date, e.exit_date, e.status, e.shift_id, d.name AS department
             FROM employees e LEFT JOIN departments d ON d.id = e.department_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY e.full_name',
            $params
        );
        $records = [];
        if ($employees) {
            [$in, $inParams] = Database::in(array_map(fn ($e) => (int) $e['id'], $employees), 'emp');
            $sql = "SELECT a.*, lt.name AS leave_type_name FROM attendance_records a LEFT JOIN leave_types lt ON lt.id = a.leave_type_id
                    WHERE a.attendance_date BETWEEN :s AND :t AND a.employee_id IN $in";
            $recordParams = $inParams + ['s' => $params['start'], 't' => $params['end']];
            foreach ($db->fetchAll($sql, $recordParams) as $row) {
                $records[(int) $row['employee_id']][$row['attendance_date']] = $row;
            }
            if (!empty($filters['status'])) {
                $employees = array_values(array_filter($employees, function ($e) use ($records, $filters) {
                    foreach ($records[(int) $e['id']] ?? [] as $r) {
                        if ($r['status'] === $filters['status']) {
                            return true;
                        }
                    }
                    return false;
                }));
            }
        }
        return ['employees' => $employees, 'records' => $records];
    }

    /**
     * Counts per status for a date (dashboard).
     *
     * @return array<string,int>
     */
    public function countsForDate(string $date): array
    {
        $rows = App::db()->fetchAll(
            "SELECT a.status, COUNT(*) AS c FROM attendance_records a JOIN employees e ON e.id = a.employee_id
             WHERE a.attendance_date = :d AND e.deleted_at IS NULL GROUP BY a.status",
            ['d' => $date]
        );
        $counts = array_fill_keys(array_keys(AttendanceStatus::ALL), 0);
        foreach ($rows as $row) {
            $counts[$row['status']] = (int) $row['c'];
        }
        return $counts;
    }
}
