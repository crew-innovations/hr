<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Exceptions\BusinessRuleException;
use App\Services\Leave\LeaveBalanceResolver;
use App\Support\Days;
use App\Support\Period;

/**
 * Monthly paid-leave allocations and balances.
 *
 * Granted leave lives in leave_allocations (one row per employee-month).
 * Used leave is never stored as a counter: it is always derived from
 * attendance_records, whose paid/unpaid split is recomputed chronologically
 * by rebalanceMonth() every time attendance in that month changes.
 */
class LeaveService
{
    public function __construct(private ?PayrollLockService $locks = null)
    {
        $this->locks ??= new PayrollLockService();
    }

    /** @return array<string,mixed> the allocation row */
    public function ensureAllocation(int $employeeId, Period $period): array
    {
        $db = App::db();
        $row = $db->fetch('SELECT * FROM leave_allocations WHERE employee_id = :e AND period = :p', ['e' => $employeeId, 'p' => $period->key()]);
        if ($row !== null) {
            return $row;
        }
        $opening = LeaveBalanceResolver::opening(
            $this->monthlyAllowanceHalves($employeeId),
            $this->carryForwardEnabled() ? $this->remainingIfAllocated($employeeId, $period->previous()) : null,
            $this->carryForwardEnabled(),
            Days::toHalves((string) App::settings()->get('max_carry_forward', '0'))
        );
        $db->query(
            'INSERT IGNORE INTO leave_allocations (employee_id, period, allocated, carried_forward) VALUES (:e, :p, :a, :c)',
            ['e' => $employeeId, 'p' => $period->key(), 'a' => Days::fromHalves($opening['allocated']), 'c' => Days::fromHalves($opening['carried'])]
        );
        return $db->fetch('SELECT * FROM leave_allocations WHERE employee_id = :e AND period = :p', ['e' => $employeeId, 'p' => $period->key()]) ?? [];
    }

    private function carryForwardEnabled(): bool
    {
        return App::settings()->bool('leave_carry_forward');
    }

    /**
     * Paid-leave days an employee is allocated each month, as halves: their own
     * employees.monthly_paid_leave when set, otherwise the company default.
     */
    public function monthlyAllowanceHalves(int $employeeId): int
    {
        $own = App::db()->fetchValue('SELECT monthly_paid_leave FROM employees WHERE id = :id', ['id' => $employeeId]);
        $days = ($own === null || $own === '') ? (string) App::settings()->get('monthly_paid_leave', '2') : (string) $own;
        return Days::toHalves($days);
    }

    private function remainingIfAllocated(int $employeeId, Period $period): ?int
    {
        $row = App::db()->fetch('SELECT * FROM leave_allocations WHERE employee_id = :e AND period = :p', ['e' => $employeeId, 'p' => $period->key()]);
        if ($row === null) {
            return null;
        }
        return $this->availableFromRow($row) - $this->usedHalves($employeeId, $period);
    }

    /** @param array<string,mixed> $row */
    private function availableFromRow(array $row): int
    {
        return max(0, Days::toHalves($row['allocated']) + Days::toHalves($row['carried_forward']) + Days::toHalves($row['adjustment']));
    }

    public function availableHalves(int $employeeId, Period $period): int
    {
        return $this->availableFromRow($this->ensureAllocation($employeeId, $period));
    }

    public function usedHalves(int $employeeId, Period $period): int
    {
        $sum = App::db()->fetchValue(
            // exception leave (always_paid) is paid but never counts against the balance
            'SELECT COALESCE(SUM(CASE WHEN COALESCE(lt.always_paid, 0) = 1 THEN 0 ELSE a.paid_leave_days END), 0)
             FROM attendance_records a LEFT JOIN leave_types lt ON lt.id = a.leave_type_id
             WHERE a.employee_id = :e AND a.attendance_date BETWEEN :s AND :t',
            ['e' => $employeeId, 's' => $period->start()->format('Y-m-d'), 't' => $period->end()->format('Y-m-d')]
        );
        return Days::toHalves((string) $sum);
    }

    /**
     * Re-resolves the paid/unpaid split of every attendance record in the month.
     */
    public function rebalanceMonth(int $employeeId, Period $period, int $depth = 0): void
    {
        $db = App::db();
        $available = $this->availableHalves($employeeId, $period);
        $records = $db->fetchAll(
            'SELECT a.id, a.attendance_date AS date, a.status, a.paid_leave_days, a.unpaid_days, lt.uses_balance, lt.always_paid
             FROM attendance_records a LEFT JOIN leave_types lt ON lt.id = a.leave_type_id
             WHERE a.employee_id = :e AND a.attendance_date BETWEEN :s AND :t',
            ['e' => $employeeId, 's' => $period->start()->format('Y-m-d'), 't' => $period->end()->format('Y-m-d')]
        );
        $resolved = LeaveBalanceResolver::resolve($available, $records);
        foreach ($records as $record) {
            $split = $resolved['records'][$record['id']];
            if (Days::toHalves($record['paid_leave_days']) !== $split['paid'] || Days::toHalves($record['unpaid_days']) !== $split['unpaid']) {
                $db->update('attendance_records', [
                    'paid_leave_days' => Days::fromHalves($split['paid']),
                    'unpaid_days' => Days::fromHalves($split['unpaid']),
                ], ['id' => $record['id']]);
            }
        }

        // Carry-forward chain: refresh the following month's carried balance if it was already opened.
        if ($this->carryForwardEnabled() && $depth < 24) {
            $next = $period->next();
            $nextRow = $db->fetch('SELECT * FROM leave_allocations WHERE employee_id = :e AND period = :p', ['e' => $employeeId, 'p' => $next->key()]);
            if ($nextRow !== null && !$this->locks->isLocked($next)) {
                $opening = LeaveBalanceResolver::opening(
                    Days::toHalves($nextRow['allocated']),
                    $resolved['remaining'],
                    true,
                    Days::toHalves((string) App::settings()->get('max_carry_forward', '0'))
                );
                if ($opening['carried'] !== Days::toHalves($nextRow['carried_forward'])) {
                    $db->update('leave_allocations', ['carried_forward' => Days::fromHalves($opening['carried'])], ['id' => $nextRow['id']]);
                    $this->rebalanceMonth($employeeId, $next, $depth + 1);
                }
            }
        }
    }

    /**
     * @return array{allocated:string,carried:string,adjustment:string,available:string,used:string,remaining:string,unpaid:string,available_halves:int,used_halves:int,remaining_halves:int}
     */
    public function summary(int $employeeId, Period $period): array
    {
        $row = $this->ensureAllocation($employeeId, $period);
        $available = $this->availableFromRow($row);
        $used = $this->usedHalves($employeeId, $period);
        $unpaid = Days::toHalves((string) App::db()->fetchValue(
            "SELECT COALESCE(SUM(unpaid_days), 0) FROM attendance_records
             WHERE employee_id = :e AND attendance_date BETWEEN :s AND :t AND status IN ('leave','half_day_leave','unpaid_leave')",
            ['e' => $employeeId, 's' => $period->start()->format('Y-m-d'), 't' => $period->end()->format('Y-m-d')]
        ));
        return [
            'allocated' => $row['allocated'],
            'carried' => $row['carried_forward'],
            'adjustment' => $row['adjustment'],
            'available' => Days::fromHalves($available),
            'used' => Days::fromHalves($used),
            'remaining' => Days::fromHalves(max(0, $available - $used)),
            'unpaid' => Days::fromHalves($unpaid),
            'available_halves' => $available,
            'used_halves' => $used,
            'remaining_halves' => max(0, $available - $used),
        ];
    }

    /**
     * Balances for many employees at once (leave page / reports).
     *
     * @param list<array<string,mixed>> $employees
     * @return array<int,array<string,mixed>> employee_id => summary
     */
    public function summaries(array $employees, Period $period): array
    {
        $db = App::db();
        foreach ($employees as $employee) {
            if (substr((string) $employee['joining_date'], 0, 7) <= $period->key()) {
                $this->ensureAllocation((int) $employee['id'], $period);
            }
        }
        $ids = array_map(fn ($e) => (int) $e['id'], $employees);
        if ($ids === []) {
            return [];
        }
        [$in, $params] = \App\Core\Database::in($ids, 'emp');
        $allocations = [];
        foreach ($db->fetchAll("SELECT * FROM leave_allocations WHERE period = :p AND employee_id IN $in", $params + ['p' => $period->key()]) as $row) {
            $allocations[(int) $row['employee_id']] = $row;
        }
        $usage = [];
        foreach ($db->fetchAll(
            "SELECT a.employee_id, SUM(CASE WHEN COALESCE(lt.always_paid, 0) = 1 THEN 0 ELSE a.paid_leave_days END) AS paid,
                    SUM(CASE WHEN a.status IN ('leave','half_day_leave','unpaid_leave') THEN a.unpaid_days ELSE 0 END) AS unpaid
             FROM attendance_records a LEFT JOIN leave_types lt ON lt.id = a.leave_type_id
             WHERE a.attendance_date BETWEEN :s AND :t AND a.employee_id IN $in GROUP BY a.employee_id",
            $params + ['s' => $period->start()->format('Y-m-d'), 't' => $period->end()->format('Y-m-d')]
        ) as $row) {
            $usage[(int) $row['employee_id']] = $row;
        }
        $out = [];
        foreach ($ids as $id) {
            $row = $allocations[$id] ?? ['allocated' => '0.0', 'carried_forward' => '0.0', 'adjustment' => '0.0'];
            $available = $this->availableFromRow($row);
            $used = Days::toHalves((string) ($usage[$id]['paid'] ?? '0'));
            $out[$id] = [
                'allocated' => $row['allocated'],
                'carried' => $row['carried_forward'],
                'adjustment' => $row['adjustment'],
                'available' => Days::fromHalves($available),
                'used' => Days::fromHalves($used),
                'remaining' => Days::fromHalves(max(0, $available - $used)),
                'unpaid' => Days::fromHalves(Days::toHalves((string) ($usage[$id]['unpaid'] ?? '0'))),
            ];
        }
        return $out;
    }

    /**
     * Manual correction of an employee's allocation for a month (+/- in 0.5 steps).
     */
    public function adjust(int $employeeId, Period $period, string $adjustmentDays, string $note): void
    {
        $this->locks->assertUnlocked($period, 'The ' . $period->label() . ' payroll is finalized; leave balances for that month are locked.');
        $halves = Days::toHalves($adjustmentDays);
        App::db()->transaction(function ($db) use ($employeeId, $period, $halves, $note): void {
            $row = $this->ensureAllocation($employeeId, $period);
            $available = Days::toHalves($row['allocated']) + Days::toHalves($row['carried_forward']) + $halves;
            if ($available < 0) {
                throw new BusinessRuleException('The adjustment would make the leave allocation negative.');
            }
            $db->update('leave_allocations', ['adjustment' => Days::fromHalves($halves), 'adjustment_note' => $note], ['id' => $row['id']]);
            $this->rebalanceMonth($employeeId, $period);
            $this->locks->markDirty(null, $period->key());
            App::audit()->log('leave.adjusted', 'employee', $employeeId, "Leave allocation adjustment for {$period->label()}",
                ['adjustment' => $row['adjustment']], ['adjustment' => Days::fromHalves($halves), 'note' => $note]);
        });
    }

    /**
     * Opens allocations for all active employees for a month (cron task).
     */
    public function allocateMonth(Period $period): int
    {
        $count = 0;
        $employees = App::db()->fetchAll(
            "SELECT id FROM employees WHERE deleted_at IS NULL AND status = 'active' AND joining_date <= :end",
            ['end' => $period->end()->format('Y-m-d')]
        );
        foreach ($employees as $employee) {
            $this->ensureAllocation((int) $employee['id'], $period);
            $count++;
        }
        return $count;
    }

    /**
     * @return list<array<string,mixed>> leave history rows for an employee (optionally one month)
     */
    public function history(int $employeeId, ?Period $period = null): array
    {
        $params = ['e' => $employeeId];
        $where = '';
        if ($period !== null) {
            $where = ' AND a.attendance_date BETWEEN :s AND :t';
            $params += ['s' => $period->start()->format('Y-m-d'), 't' => $period->end()->format('Y-m-d')];
        }
        return App::db()->fetchAll(
            "SELECT a.attendance_date, a.status, a.paid_leave_days, a.unpaid_days, a.remarks, lt.name AS leave_type
             FROM attendance_records a LEFT JOIN leave_types lt ON lt.id = a.leave_type_id
             WHERE a.employee_id = :e AND a.status IN ('leave','half_day_leave','unpaid_leave') $where
             ORDER BY a.attendance_date DESC",
            $params
        );
    }
}
