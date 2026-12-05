<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\PayrollLockedException;
use App\Models\AttendanceStatus;
use App\Services\Payroll\PayrollCalculator;
use App\Services\Payroll\PayrollInput;
use App\Services\TaxService;
use App\Support\Days;
use App\Support\Money;
use App\Support\Period;

/**
 * Payroll orchestration: gathers inputs from the database, runs the pure
 * PayrollCalculator, stores self-contained snapshots, and drives the status
 * workflow  calculated -> reviewed -> approved -> finalized -> paid -> emailed.
 *
 * Every write happens in a single transaction; any failure rolls back the
 * whole run so no partial payroll is ever left behind.
 */
class PayrollService
{
    public const STATUSES = ['draft', 'calculated', 'reviewed', 'approved', 'finalized', 'paid', 'emailed'];

    private PayrollCalculator $calculator;
    private CalendarService $calendar;
    private LeaveService $leave;
    private AdvanceService $advances;
    private SalaryService $salaries;
    private PayrollLockService $locks;

    public function __construct()
    {
        $this->calculator = new PayrollCalculator();
        $this->calendar = App::get(CalendarService::class);
        $this->locks = App::get(PayrollLockService::class);
        $this->leave = new LeaveService($this->locks);
        $this->advances = App::get(AdvanceService::class);
        $this->salaries = App::get(SalaryService::class);
    }

    /** @return array<string,mixed>|null */
    public function run(Period|string $period): ?array
    {
        return App::db()->fetch('SELECT * FROM payroll_runs WHERE period = :p', ['p' => (string) $period]);
    }

    /** @return array<string,mixed>|null */
    public function runById(int $id): ?array
    {
        return App::db()->fetch('SELECT * FROM payroll_runs WHERE id = :id', ['id' => $id]);
    }

    /**
     * Employees on payroll for the month: employed at some point in the month.
     *
     * @return list<array<string,mixed>>
     */
    public function eligibleEmployees(Period $period, ?array $onlyIds = null, bool $includeTerminated = true): array
    {
        $params = ['start' => $period->start()->format('Y-m-d'), 'end' => $period->end()->format('Y-m-d')];
        $extra = '';
        if ($onlyIds !== null) {
            [$in, $inParams] = Database::in(array_map('intval', $onlyIds), 'only');
            $extra = " AND e.id IN $in";
            $params += $inParams;
        }
        // When HR chooses not to pay people who have left, keep only currently-active employees;
        // otherwise also include those who exited during the month (so their final salary is run).
        $statusClause = $includeTerminated
            ? "AND (e.status = 'active' OR e.exit_date IS NOT NULL)"
            : "AND e.status = 'active' AND e.exit_date IS NULL";
        return App::db()->fetchAll(
            "SELECT e.*, d.name AS department_name FROM employees e LEFT JOIN departments d ON d.id = e.department_id
             WHERE e.deleted_at IS NULL AND e.joining_date <= :end
               AND (e.exit_date IS NULL OR e.exit_date >= :start)
               $statusClause
               $extra
             ORDER BY e.full_name",
            $params
        );
    }

    /**
     * Calculates (or recalculates) the payroll for a month.
     *
     * @param list<int>|null $employeeIds recalculate only these employees
     * @return array{run:array<string,mixed>,skipped:list<string>}
     */
    public function calculate(Period $period, ?int $userId, ?array $employeeIds = null, bool $includeTerminated = true): array
    {
        $existing = $this->run($period);
        if ($existing !== null && in_array($existing['status'], PayrollLockService::LOCKED_STATUSES, true)) {
            throw new PayrollLockedException($period->key(), 'The ' . $period->label() . ' payroll is already finalized and cannot be recalculated. Reopen it first (requires authorisation).');
        }
        $workingDaysHalves = $this->calendar->payrollWorkingDaysHalves($period);
        $settings = $this->settingsSnapshot($period, $workingDaysHalves);
        $skipped = [];

        $run = App::db()->transaction(function (Database $db) use ($period, $userId, $employeeIds, $includeTerminated, $existing, $workingDaysHalves, $settings, &$skipped) {
            if ($existing === null) {
                $runId = $db->insert('payroll_runs', [
                    'period' => $period->key(),
                    'status' => 'draft',
                    'working_days' => Days::fromHalves($workingDaysHalves),
                ]);
            } else {
                $runId = (int) $existing['id'];
                // lock the run row against concurrent calculation
                $db->fetch('SELECT id FROM payroll_runs WHERE id = :id FOR UPDATE', ['id' => $runId]);
            }

            $employees = $this->eligibleEmployees($period, $employeeIds, $includeTerminated);
            if ($employeeIds === null) {
                // full recalculation: remove items of employees no longer eligible
                $db->query('DELETE FROM payroll_items WHERE payroll_run_id = :r', ['r' => $runId]);
            }
            foreach ($employees as $employee) {
                $db->query('DELETE FROM payroll_items WHERE payroll_run_id = :r AND employee_id = :e', ['r' => $runId, 'e' => $employee['id']]);
                $structure = $this->salaries->effective((int) $employee['id'], $period->end()->format('Y-m-d'));
                if ($structure === null) {
                    $skipped[] = "{$employee['full_name']} ({$employee['employee_code']}): no salary structure effective in " . $period->label();
                    continue;
                }
                $this->calculateEmployee($db, $runId, $period, $employee, $structure, $workingDaysHalves, $settings);
            }

            $this->refreshTotals($runId);
            $db->update('payroll_runs', [
                'status' => 'calculated',
                'needs_recalculation' => $employeeIds === null ? 0 : (int) $this->run($period)['needs_recalculation'],
                'working_days' => Days::fromHalves($workingDaysHalves),
                'settings_snapshot' => json_encode($settings),
                'calculated_at' => date('Y-m-d H:i:s'),
                'calculated_by' => $userId,
                'reviewed_at' => null, 'reviewed_by' => null,
                'approved_at' => null, 'approved_by' => null,
            ], ['id' => $runId]);
            return $this->runById($runId);
        });

        App::audit()->log('payroll.calculated', 'payroll_run', $run['id'], 'Payroll calculated for ' . $period->label()
            . ($employeeIds !== null ? ' (' . count($employeeIds) . ' employee(s))' : ''), null, [
                'employees' => $run['employee_count'], 'total_net' => $run['total_net'], 'skipped' => $skipped,
            ]);
        return ['run' => $run, 'skipped' => $skipped];
    }

    /**
     * @param array<string,mixed> $employee
     * @param array<string,mixed> $structure
     * @param array<string,mixed> $settings
     */
    private function calculateEmployee(Database $db, int $runId, Period $period, array $employee, array $structure, int $workingDaysHalves, array $settings): int
    {
        $employeeId = (int) $employee['id'];
        // make sure paid/unpaid leave split reflects the current allocation
        $this->leave->rebalanceMonth($employeeId, $period);
        $leaveSummary = $this->leave->summary($employeeId, $period);
        $attendance = $this->attendanceSummary($employee, $period, (bool) $settings['prorate_joining']);

        $lateHalves = 0;
        if ($settings['late_deduction_enabled'] && $settings['lates_per_half_day'] > 0) {
            $lateHalves = intdiv($attendance['late_count'], (int) $settings['lates_per_half_day']);
        }

        $adjustments = array_map(fn ($a) => [
            'id' => (int) $a['id'],
            'kind' => $a['kind'],
            'type' => $a['type'],
            'label' => $a['reason'] !== '' ? $a['reason'] : human_label($a['type']),
            'amount' => Money::toMinor($a['amount']),
        ], $db->fetchAll(
            'SELECT * FROM payroll_adjustments WHERE employee_id = :e AND period = :p AND deleted_at IS NULL ORDER BY id',
            ['e' => $employeeId, 'p' => $period->key()]
        ));
        $allowances = App::get(AllowanceService::class)->forPayroll($employeeId, $period, $structure);
        $adjustments = array_merge($adjustments, $allowances['adjustments']);

        $input = new PayrollInput(
            basic: Money::toMinor($structure['basic_salary']),
            allowances: Money::toMinor($structure['allowances']),
            bonus: Money::toMinor($structure['bonus']),
            commission: Money::toMinor($structure['commission']),
            otherEarnings: Money::toMinor($structure['other_earnings']),
            workingDaysHalves: $workingDaysHalves,
            presentHalves: $attendance['present'],
            paidLeaveHalves: $attendance['paid_leave'],
            unpaidLeaveHalves: $attendance['unpaid_leave'],
            absentHalves: $attendance['absent'],
            halfDayAbsentHalves: $attendance['half_day_absent'],
            notEmployedHalves: $attendance['not_employed'],
            lateHalves: $lateHalves,
            unmarkedHalves: $attendance['unmarked'],
            unmarkedIsAbsent: $settings['unmarked_attendance'] === 'absent',
            adjustments: $adjustments,
            advances: $this->advances->dueFor($employeeId, $period),
            deductionBase: (string) $settings['deduction_base'],
            roundNetToMinor: (int) $settings['round_net_to_minor'],
            fixedAllowances: $allowances['fixed'],
            taxEnabled: (bool) $settings['income_tax_enabled'],
            taxBase: (string) $settings['income_tax_base'],
            taxSlabs: $settings['income_tax_slabs'],
            medicalAllowance: (int) ($allowances['medical'] ?? 0),
            medicalExemptPercent: (int) $settings['income_tax_medical_percent'],
        );
        $result = $this->calculator->calculate($input);
        array_push($result->warnings, ...$allowances['warnings']);

        $itemId = $db->insert('payroll_items', $result->toColumns() + [
            'payroll_run_id' => $runId,
            'employee_id' => $employeeId,
            'salary_structure_id' => (int) $structure['id'],
            'employee_code' => $employee['employee_code'],
            'employee_name' => $employee['full_name'],
            'employee_email' => $employee['email'],
            'department_name' => $employee['department_name'],
            'designation' => $employee['designation'],
            'joining_date' => $employee['joining_date'],
            'payment_method' => $employee['payment_method'],
            'bank_name' => $employee['bank_name'],
            'account_title' => $employee['account_title'],
            'account_number' => $employee['account_number'],
            'iban' => $employee['iban'],
            'exception_leave_days' => Days::fromHalves($attendance['exception_leave']),
            'leave_balance_opening' => $leaveSummary['available'],
            'leave_balance_closing' => $leaveSummary['remaining'],
            'calculation_snapshot' => json_encode([
                'period' => $period->key(),
                'salary_structure' => array_intersect_key($structure, array_flip(['id', 'basic_salary', 'allowances', 'bonus', 'commission', 'other_earnings', 'effective_from', 'change_type'])),
                'settings' => $settings,
                'attendance' => $attendance,
                'leave' => $leaveSummary,
                'late_halves' => $lateHalves,
                'allowances' => $allowances['snapshot'],
                'deduction_base_amount' => Money::fromMinor($result->deductionBaseAmount),
                'advances_planned' => $result->advanceSettlements,
                'calculated_at' => date('c'),
            ], JSON_UNESCAPED_UNICODE),
            'warnings' => $result->warnings ? json_encode($result->warnings, JSON_UNESCAPED_UNICODE) : null,
        ]);

        foreach ($result->lines as $i => $line) {
            $db->insert('payroll_item_lines', [
                'payroll_item_id' => $itemId,
                'kind' => $line['kind'],
                'type' => $line['type'],
                'label' => mb_substr($line['label'], 0, 150),
                'amount' => Money::fromMinor($line['amount']),
                'source_type' => $line['source_type'],
                'source_id' => $line['source_id'],
                'sort_order' => $i,
            ]);
        }
        return $itemId;
    }

    /**
     * Converts the month's attendance records into half-day counts.
     *
     * @param array<string,mixed> $employee
     * @return array{present:int,paid_leave:int,unpaid_leave:int,absent:int,half_day_absent:int,not_employed:int,unmarked:int,holidays:int,weekly_off:int,late_count:int,by_status:array<string,int>}
     */
    public function attendanceSummary(array $employee, Period $period, bool $prorateJoining = true): array
    {
        $records = [];
        foreach (App::db()->fetchAll(
            'SELECT a.attendance_date, a.status, a.paid_leave_days, a.unpaid_days, a.late_minutes, a.remarks, a.source, COALESCE(lt.always_paid, 0) AS always_paid
             FROM attendance_records a LEFT JOIN leave_types lt ON lt.id = a.leave_type_id
             WHERE a.employee_id = :e AND a.attendance_date BETWEEN :s AND :t',
            ['e' => $employee['id'], 's' => $period->start()->format('Y-m-d'), 't' => $period->end()->format('Y-m-d')]
        ) as $row) {
            $records[$row['attendance_date']] = $row;
        }
        $s = ['present' => 0, 'paid_leave' => 0, 'exception_leave' => 0, 'exception_days' => [], 'unpaid_leave' => 0, 'absent' => 0, 'half_day_absent' => 0,
            'not_employed' => 0, 'unmarked' => 0, 'holidays' => 0, 'weekly_off' => 0, 'late_count' => 0, 'by_status' => [],
            'problem_days' => []];  // the exact absent / unpaid / unmarked days, so HR can find and fix wrong attendance
        $grace = App::settings()->int('grace_minutes', 15);
        // a custom shift decides this employee's own working days and weekly-off (e.g. a night shift
        // that is off on Saturday instead of Sunday), so Saturdays are not counted against them
        $shifts = App::get(ShiftService::class);
        $shift = $shifts->forEmployee($employee);

        foreach ($period->dates() as $date) {
            $employed = $date >= $employee['joining_date'] && (empty($employee['exit_date']) || $date <= $employee['exit_date']);
            $working = $shift ? $shifts->isWorkingDate($shift, $date) : $this->calendar->isWorkingDate($date);
            if (!$employed) {
                if ($working && $prorateJoining) {
                    $s['not_employed'] += 2;
                }
                continue;
            }
            $record = $records[$date] ?? null;
            if ($record === null) {
                if ($working) {
                    $s['unmarked'] += 2;
                    $s['problem_days'][] = ['date' => $date, 'what' => 'Not marked', 'source' => '', 'note' => ''];
                } elseif ($this->calendar->isHoliday($date)) {
                    $s['holidays'] += 2;
                } else {
                    $s['weekly_off'] += 2;
                }
                continue;
            }
            $status = $record['status'];
            $meta = AttendanceStatus::meta($status);
            $s['by_status'][$status] = ($s['by_status'][$status] ?? 0) + 1;
            $paid = Days::toHalves($record['paid_leave_days']);
            $unpaid = Days::toHalves($record['unpaid_days']);
            $s['present'] += $meta['workedHalves'];
            if ((int) $record['always_paid'] === 1 && $paid > 0) {
                // exception leave: paid, not from the balance - shown on its own line on the payslip
                $s['exception_leave'] += $paid;
                $s['exception_days'][] = ['date' => $date, 'days' => Days::fromHalves($paid), 'reason' => self::exceptionReason((string) $record['remarks'])];
            } else {
                $s['paid_leave'] += $paid;
            }
            match ($status) {
                AttendanceStatus::ABSENT => $s['absent'] += $unpaid,
                AttendanceStatus::HALF_DAY_ABSENT => $s['half_day_absent'] += $unpaid,
                AttendanceStatus::HALF_LEAVE_HALF_ABSENT => (static function () use (&$s, $unpaid, $meta): void {
                    // the absent half (always 1) is a half-day absent; any remainder is leave with no balance left
                    $absentHalf = min($unpaid, $meta['unpaidHalves']);
                    $s['half_day_absent'] += $absentHalf;
                    $s['unpaid_leave'] += max(0, $unpaid - $absentHalf);
                })(),
                AttendanceStatus::LEAVE, AttendanceStatus::HALF_DAY_LEAVE, AttendanceStatus::UNPAID_LEAVE => $s['unpaid_leave'] += $unpaid,
                AttendanceStatus::HOLIDAY => $s['holidays'] += 2,
                AttendanceStatus::WEEKLY_OFF => $s['weekly_off'] += 2,
                default => null,
            };
            if ($unpaid > 0 && in_array($status, [AttendanceStatus::ABSENT, AttendanceStatus::HALF_DAY_ABSENT, AttendanceStatus::HALF_LEAVE_HALF_ABSENT, AttendanceStatus::LEAVE, AttendanceStatus::HALF_DAY_LEAVE, AttendanceStatus::UNPAID_LEAVE], true)) {
                $src = $record['source'] ?? '';
                $s['problem_days'][] = ['date' => $date, 'what' => $meta['label'], 'source' => $src, 'note' => mb_substr((string) ($record['remarks'] ?? ''), 0, 80)];
            }
            if ($status === AttendanceStatus::PRESENT && (int) ($record['late_minutes'] ?? 0) > $grace) {
                $s['late_count']++;
                // make late days visible in the "which days caused deductions" list so HR can check/fix them
                $s['problem_days'][] = ['date' => $date, 'what' => 'Late arrival', 'source' => $record['source'] ?? '',
                    'note' => 'Late ' . (int) $record['late_minutes'] . ' min (grace ' . $grace . ' min)'];
            }
        }
        return $s;
    }

    /** The HR reason from an attendance remark (drops the "Leave request #12 approved as exception —" prefix). */
    private static function exceptionReason(string $remarks): string
    {
        $reason = preg_replace('/^Leave request #\d+ approved as exception\s*[—-]\s*/u', '', trim($remarks)) ?? '';
        return mb_substr($reason, 0, 80);
    }

    /** @return array<string,mixed> */
    private function settingsSnapshot(Period $period, int $workingDaysHalves): array
    {
        $settings = App::settings();
        return [
            'working_days' => Days::fromHalves($workingDaysHalves),
            'salary_calculation_method' => $settings->get('salary_calculation_method'),
            'deduction_base' => $settings->get('deduction_base', 'basic'),
            'net_rounding' => $settings->get('net_rounding', 'none'),
            'round_net_to_minor' => match ($settings->get('net_rounding', 'none')) {
                'rupee' => 100,
                'ten' => 1000,
                default => 1,
            },
            'unmarked_attendance' => $settings->get('unmarked_attendance', 'present'),
            'prorate_joining' => $settings->bool('prorate_joining'),
            'monthly_paid_leave' => $settings->get('monthly_paid_leave'),
            'leave_carry_forward' => $settings->bool('leave_carry_forward'),
            'late_deduction_enabled' => $settings->bool('late_deduction_enabled'),
            'lates_per_half_day' => $settings->int('lates_per_half_day', 3),
            'weekend_days' => $settings->weekendDays(),
            'holidays' => $this->calendar->holidays($period),
            'currency' => $settings->get('currency'),
            'income_tax_enabled' => $settings->bool('income_tax_enabled'),
            'income_tax_base' => $settings->get('income_tax_base', 'gross') === 'basic' ? 'basic' : 'gross',
            'income_tax_slabs' => App::get(TaxService::class)->slabs(),
            'income_tax_medical_percent' => $settings->int('income_tax_medical_percent', 10),
        ];
    }

    public function refreshTotals(int $runId): void
    {
        $db = App::db();
        $totals = $db->fetch(
            'SELECT COUNT(*) AS c, COALESCE(SUM(gross_earnings),0) AS g, COALESCE(SUM(total_deductions),0) AS d, COALESCE(SUM(net_salary),0) AS n
             FROM payroll_items WHERE payroll_run_id = :r',
            ['r' => $runId]
        );
        $db->update('payroll_runs', [
            'employee_count' => (int) $totals['c'],
            'total_gross' => $totals['g'],
            'total_deductions' => $totals['d'],
            'total_net' => $totals['n'],
        ], ['id' => $runId]);
    }

    // ------------------------------------------------------------------
    // Workflow
    // ------------------------------------------------------------------

    /** @var array<string,array{from:list<string>,permission:string,column:string}> */
    private const TRANSITIONS = [
        'reviewed' => ['from' => ['calculated'], 'permission' => 'payroll.review', 'column' => 'reviewed'],
        'approved' => ['from' => ['reviewed'], 'permission' => 'payroll.approve', 'column' => 'approved'],
        'finalized' => ['from' => ['approved'], 'permission' => 'payroll.finalize', 'column' => 'finalized'],
        'paid' => ['from' => ['finalized', 'emailed'], 'permission' => 'payroll.mark_paid', 'column' => 'paid'],
    ];

    public function transition(int $runId, string $to, ?int $userId, ?string $paidOn = null): array
    {
        $rule = self::TRANSITIONS[$to] ?? throw new BusinessRuleException('Unknown payroll status.');
        return App::db()->transaction(function (Database $db) use ($runId, $to, $rule, $userId, $paidOn) {
            $run = $db->fetch('SELECT * FROM payroll_runs WHERE id = :id FOR UPDATE', ['id' => $runId]);
            if ($run === null) {
                throw new BusinessRuleException('Payroll run not found.');
            }
            if (!in_array($run['status'], $rule['from'], true)) {
                throw new BusinessRuleException(sprintf(
                    'Payroll is "%s"; it must be %s before it can be marked %s.',
                    $run['status'],
                    implode(' or ', $rule['from']),
                    $to
                ));
            }
            if ((int) $run['employee_count'] === 0) {
                throw new BusinessRuleException('This payroll has no employees.');
            }
            if ((int) $run['needs_recalculation'] === 1 && in_array($to, ['reviewed', 'approved', 'finalized'], true)) {
                throw new BusinessRuleException('Attendance, leave, salary or deductions changed after this payroll was calculated. Recalculate it before continuing.');
            }
            if ($to === 'finalized') {
                $this->applyAdvanceSettlements($db, $run, $userId);
            }
            if ($to === 'paid') {
                // record each employee's salary as an outgoing expense, dated on the pay date
                $payDate = $paidOn && \DateTimeImmutable::createFromFormat('!Y-m-d', $paidOn) ? $paidOn : date('Y-m-d');
                $this->recordSalaryPayments($db, $run, $payDate, $userId);
            }
            $db->update('payroll_runs', [
                'status' => $to,
                $rule['column'] . '_at' => date('Y-m-d H:i:s'),
                $rule['column'] . '_by' => $userId,
            ], ['id' => $runId]);
            App::audit()->log('payroll.' . $to, 'payroll_run', $runId, 'Payroll ' . period_label($run['period']) . ' marked ' . $to, ['status' => $run['status']], ['status' => $to]);
            return $this->runById($runId);
        });
    }

    /**
     * Writes each employee's net salary as an outgoing "salary" expense dated on the pay date, so the
     * money shows in that month's expenses, per person. Idempotent: clears any previous ones first.
     * @param array<string,mixed> $run
     */
    private function recordSalaryPayments(Database $db, array $run, string $payDate, ?int $userId): void
    {
        $db->query('DELETE FROM payments WHERE payroll_run_id = :r', ['r' => $run['id']]);
        $items = $db->fetchAll(
            'SELECT i.employee_id, i.net_salary, e.full_name FROM payroll_items i
             JOIN employees e ON e.id = i.employee_id WHERE i.payroll_run_id = :r ORDER BY e.full_name',
            ['r' => $run['id']]
        );
        $home = App::get(CurrencyService::class)->base(); // salaries are paid in the home currency (PKR)
        $label = 'Salary ' . period_label($run['period']);
        foreach ($items as $it) {
            $net = round((float) $it['net_salary'], 2);
            if ($net <= 0) {
                continue;
            }
            $db->insert('payments', [
                'direction' => 'out', 'payroll_run_id' => (int) $run['id'], 'employee_id' => (int) $it['employee_id'],
                'paid_on' => $payDate, 'currency' => $home, 'amount' => number_format($net, 2, '.', ''),
                'rate_to_base' => '1.00000000', 'base_amount' => number_format($net, 2, '.', ''),
                'category' => 'salary', 'counter' => $it['full_name'], 'note' => $label, 'created_by' => $userId,
            ]);
        }
    }

    /** @param array<string,mixed> $run */
    private function applyAdvanceSettlements(Database $db, array $run, ?int $userId): void
    {
        $lines = $db->fetchAll(
            "SELECT l.source_id AS advance_id, l.amount, l.payroll_item_id FROM payroll_item_lines l
             JOIN payroll_items i ON i.id = l.payroll_item_id
             WHERE i.payroll_run_id = :r AND l.source_type = 'advance'",
            ['r' => $run['id']]
        );
        foreach ($lines as $line) {
            $this->advances->settle((int) $line['advance_id'], Money::toMinor($line['amount']), $run['period'], 'payroll', (int) $line['payroll_item_id'], $userId);
        }
    }

    /**
     * Unlocks a finalized payroll so attendance can be corrected and the
     * month recalculated. Reverses advance settlements made by this run and
     * invalidates generated payslips. Requires payroll.reopen; audited.
     */
    public function reopen(int $runId, string $reason, ?int $userId): array
    {
        if (trim($reason) === '') {
            throw new BusinessRuleException('A reason is required to reopen a finalized payroll.');
        }
        return App::db()->transaction(function (Database $db) use ($runId, $reason, $userId) {
            $run = $db->fetch('SELECT * FROM payroll_runs WHERE id = :id FOR UPDATE', ['id' => $runId]);
            if ($run === null || !in_array($run['status'], PayrollLockService::LOCKED_STATUSES, true)) {
                throw new BusinessRuleException('Only finalized payrolls can be reopened.');
            }
            $settlements = $db->fetchAll(
                'SELECT s.* FROM advance_settlements s JOIN payroll_items i ON i.id = s.payroll_item_id WHERE i.payroll_run_id = :r',
                ['r' => $runId]
            );
            foreach ($settlements as $settlement) {
                $db->delete('advance_settlements', ['id' => $settlement['id']]);
                $db->query("UPDATE salary_advances SET status = 'active' WHERE id = :id AND status = 'settled'", ['id' => $settlement['advance_id']]);
            }
            // remove the salary expense rows this run created when it was marked paid
            $db->query('DELETE FROM payments WHERE payroll_run_id = :r', ['r' => $runId]);
            $payslips = $db->fetchColumn('SELECT payslip_path FROM payroll_items WHERE payroll_run_id = :r AND payslip_path IS NOT NULL', ['r' => $runId]);
            $db->query('UPDATE payroll_items SET payslip_path = NULL, payslip_generated_at = NULL WHERE payroll_run_id = :r', ['r' => $runId]);
            $db->update('payroll_runs', [
                'status' => 'calculated',
                'finalized_at' => null, 'finalized_by' => null,
                'approved_at' => null, 'approved_by' => null,
                'reviewed_at' => null, 'reviewed_by' => null,
                'paid_at' => null, 'paid_by' => null,
                'reopened_at' => date('Y-m-d H:i:s'),
                'reopened_by' => $userId,
                'reopen_reason' => mb_substr($reason, 0, 255),
            ], ['id' => $runId]);
            App::audit()->log('payroll.reopened', 'payroll_run', $runId, 'Payroll ' . period_label($run['period']) . ' reopened: ' . $reason,
                ['status' => $run['status']], ['status' => 'calculated', 'reversed_settlements' => count($settlements)]);
            foreach ($payslips as $path) {
                App::get(PayslipService::class)->deleteFile((string) $path);
            }
            return $this->runById($runId);
        });
    }

    /**
     * "Undo calculation": removes a payroll that is not finalized yet, so the month shows as
     * not calculated again. Attendance, salaries and adjustments are untouched.
     */
    public function discard(int $runId, ?int $userId): string
    {
        return App::db()->transaction(function (Database $db) use ($runId, $userId) {
            $run = $db->fetch('SELECT * FROM payroll_runs WHERE id = :id FOR UPDATE', ['id' => $runId]);
            if ($run === null) {
                throw new BusinessRuleException('Payroll run not found.');
            }
            if (in_array($run['status'], PayrollLockService::LOCKED_STATUSES, true)) {
                throw new BusinessRuleException('This payroll is finalized. Reopen it first, then undo the calculation.');
            }
            $payslips = $db->fetchColumn('SELECT payslip_path FROM payroll_items WHERE payroll_run_id = :r AND payslip_path IS NOT NULL', ['r' => $runId]);
            $db->delete('payroll_runs', ['id' => $runId]); // items and lines go with it
            App::audit()->log('payroll.discarded', 'payroll_run', $runId, 'Payroll ' . period_label($run['period']) . ' calculation undone',
                ['status' => $run['status'], 'net' => $run['total_net'] ?? null], null, $userId);
            foreach ($payslips as $path) {
                App::get(PayslipService::class)->deleteFile((string) $path);
            }
            return (string) $run['period'];
        });
    }

    /** Marks a run as emailed once every item has been emailed. */
    public function markEmailedIfComplete(int $runId): void
    {
        $db = App::db();
        $run = $this->runById($runId);
        if ($run === null || !in_array($run['status'], ['finalized', 'paid'], true)) {
            return;
        }
        $pending = (int) $db->fetchValue('SELECT COUNT(*) FROM payroll_items WHERE payroll_run_id = :r AND emailed_at IS NULL', ['r' => $runId]);
        if ($pending === 0 && $run['status'] === 'finalized') {
            $db->update('payroll_runs', ['status' => 'emailed'], ['id' => $runId]);
            App::audit()->log('payroll.emailed', 'payroll_run', $runId, 'All payslips for ' . period_label($run['period']) . ' emailed');
        }
    }

    /** @return list<array<string,mixed>> */
    public function items(int $runId, array $filters = []): array
    {
        $where = ['i.payroll_run_id = :r'];
        $params = ['r' => $runId];
        if (!empty($filters['department'])) {
            $where[] = 'i.department_name = :d';
            $params['d'] = $filters['department'];
        }
        if (!empty($filters['search'])) {
            $where[] = '(i.employee_name LIKE :q OR i.employee_code LIKE :q2)';
            $params['q'] = '%' . $filters['search'] . '%';
            $params['q2'] = '%' . $filters['search'] . '%';
        }
        return App::db()->fetchAll(
            'SELECT i.* FROM payroll_items i WHERE ' . implode(' AND ', $where) . ' ORDER BY i.employee_name',
            $params
        );
    }

    /** @return list<array<string,mixed>> */
    public function lines(int $itemId): array
    {
        return App::db()->fetchAll('SELECT * FROM payroll_item_lines WHERE payroll_item_id = :i ORDER BY kind, sort_order, id', ['i' => $itemId]);
    }

    /** Adjustments can only be changed while the month is open. */
    public function addAdjustment(array $data, ?int $userId): int
    {
        $this->locks->assertUnlocked($data['period'], 'The ' . period_label($data['period']) . ' payroll is finalized; earnings and deductions are locked.');
        $earningTypes = ['allowance', 'bonus', 'commission', 'overtime', 'other_earning'];
        $kind = in_array($data['type'], $earningTypes, true) ? 'earning' : 'deduction';
        $id = App::db()->insert('payroll_adjustments', [
            'employee_id' => (int) $data['employee_id'],
            'period' => $data['period'],
            'kind' => $kind,
            'type' => $data['type'],
            'amount' => Money::fromMinor(Money::toMinor($data['amount'])),
            'reason' => $data['reason'],
            'notes' => $data['notes'] ?? null,
            'created_by' => $userId,
        ]);
        App::audit()->log('payroll.adjustment_added', 'payroll_adjustment', $id, human_label($data['type']) . ' of ' . money($data['amount']) . ' for ' . period_label($data['period']), null, $data);
        $this->locks->markDirty($data['period']);
        return $id;
    }

    /**
     * Issues a correction credit to an employee: adds the amount as an earning on a future (open)
     * payroll so it is paid in that run, and optionally notifies the employee on their portal and by
     * email with an apology. Used to refund a wrong deduction in the next salary.
     */
    public function issueCorrection(int $employeeId, float $amount, string $reason, string $period, bool $notify, ?int $userId): int
    {
        if ($amount <= 0) {
            throw new BusinessRuleException('Enter an amount greater than zero.');
        }
        $reason = trim($reason) !== '' ? trim($reason) : 'Payroll correction';
        $id = $this->addAdjustment([
            'employee_id' => $employeeId, 'period' => $period, 'type' => 'other_earning',
            'amount' => $amount, 'reason' => $reason, 'notes' => 'Correction credit',
        ], $userId);
        if ($notify) {
            $body = 'We found a mistake in your earlier salary and are putting it right. An amount of ' . money($amount)
                . ' will be added to your ' . period_label($period) . ' salary. We are sorry for the error.'
                . ($reason !== 'Payroll correction' ? ' (' . $reason . ')' : '');
            App::get(NotifyService::class)->toEmployee($employeeId, 'Payroll correction — our apology', $body, '/portal/payslips', true);
        }
        App::audit()->log('payroll.correction_issued', 'employee', $employeeId,
            'Correction credit of ' . money($amount) . ' for ' . period_label($period) . ($notify ? ' (employee notified)' : ''), null, ['amount' => $amount, 'reason' => $reason]);
        return $id;
    }

    public function deleteAdjustment(int $id, ?int $userId): void
    {
        $row = App::db()->fetch('SELECT * FROM payroll_adjustments WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
        if ($row === null) {
            throw new BusinessRuleException('Adjustment not found.');
        }
        $this->locks->assertUnlocked($row['period'], 'The ' . period_label($row['period']) . ' payroll is finalized; earnings and deductions are locked.');
        App::db()->update('payroll_adjustments', ['deleted_at' => date('Y-m-d H:i:s')], ['id' => $id]);
        App::audit()->log('payroll.adjustment_removed', 'payroll_adjustment', $id, 'Removed ' . human_label($row['type']) . ' of ' . money($row['amount']), $row, null);
        $this->locks->markDirty($row['period']);
    }

}
