<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Exceptions\BusinessRuleException;
use App\Support\Money;

/**
 * Salary history. Changes always insert a new salary_structures row with an
 * effective date; previous rows are never modified, so past payrolls and
 * payslips keep the salary that applied at the time.
 *
 * Allowances are part of the salary record (salary_structure_allowances):
 *  - fixed: the amount is paid with every salary while the record applies;
 *  - receipts: the employee uploads receipts in the app and is paid up to the
 *    amount per month (0 = no limit).
 * A promotion is a salary change that also records the new designation
 * (and optionally department), applied to the employee on the effective date.
 */
class SalaryService
{
    public const COMPONENTS = ['basic_salary', 'allowances', 'bonus', 'commission', 'other_earnings'];
    public const CHANGE_TYPES = [
        'increment' => 'Increment',
        'promotion' => 'Promotion',
        'revision' => 'Salary revision',
        'correction' => 'Correction',
        'initial' => 'Starting salary',
    ];

    /** @return array<string,mixed>|null structure effective on $date */
    public function effective(int $employeeId, string $date): ?array
    {
        return App::db()->fetch(
            'SELECT * FROM salary_structures WHERE employee_id = :e AND effective_from <= :d
             ORDER BY effective_from DESC, id DESC LIMIT 1',
            ['e' => $employeeId, 'd' => $date]
        );
    }

    /** @return array<string,mixed>|null latest structure (may be future-dated) */
    public function current(int $employeeId): ?array
    {
        return $this->effective($employeeId, date('Y-m-d'))
            ?? App::db()->fetch('SELECT * FROM salary_structures WHERE employee_id = :e ORDER BY effective_from ASC, id ASC LIMIT 1', ['e' => $employeeId]);
    }

    /** @return array<string,mixed>|null the most recent record, including one that starts in the future */
    public function latest(int $employeeId): ?array
    {
        return App::db()->fetch('SELECT * FROM salary_structures WHERE employee_id = :e ORDER BY effective_from DESC, id DESC LIMIT 1', ['e' => $employeeId]);
    }

    /** @return list<array<string,mixed>> history, newest first, each with its allowances */
    public function history(int $employeeId): array
    {
        $rows = App::db()->fetchAll(
            'SELECT s.*, u.name AS created_by_name, d.name AS department_name FROM salary_structures s
             LEFT JOIN users u ON u.id = s.created_by LEFT JOIN departments d ON d.id = s.department_id
             WHERE s.employee_id = :e ORDER BY s.effective_from DESC, s.id DESC',
            ['e' => $employeeId]
        );
        foreach ($rows as &$row) {
            $row['allowance_lines'] = $this->allowances((int) $row['id']);
            $row['monthly_total'] = Money::fromMinor($this->fixedMonthly($row));
        }
        return $rows;
    }

    /** @return list<array<string,mixed>> allowances of one salary record */
    public function allowances(int $structureId): array
    {
        return App::db()->fetchAll(
            'SELECT a.*, t.name AS type_name, t.code AS type_code, t.tax_exempt_medical FROM salary_structure_allowances a
             JOIN allowance_types t ON t.id = a.allowance_type_id WHERE a.salary_structure_id = :s ORDER BY t.name',
            ['s' => $structureId]
        );
    }

    /** Fixed monthly pay of a record in paisa: basic + fixed allowances + bonus/commission/other. */
    public function fixedMonthly(array $structure): int
    {
        $total = 0;
        foreach (self::COMPONENTS as $c) {
            $total += Money::toMinor((string) ($structure[$c] ?? '0'));
        }
        foreach ($structure['allowance_lines'] ?? $this->allowances((int) $structure['id']) as $line) {
            if ((int) $line['requires_receipt'] === 0) {
                $total += Money::toMinor($line['amount']);
            }
        }
        return $total;
    }

    /**
     * Reads the allowance rows of the salary form: allowances[typeId][on|amount|mode].
     *
     * @return list<array{allowance_type_id:int,amount:string,requires_receipt:int}>
     */
    public static function allowancesFromInput(mixed $rows): array
    {
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $typeId => $row) {
            if (!is_array($row) || empty($row['on'])) {
                continue;
            }
            $receipts = ($row['mode'] ?? 'fixed') === 'receipts';
            $amount = trim((string) ($row['amount'] ?? ''));
            if ($amount === '' && $receipts) {
                $amount = '0';
            }
            try {
                $amount = Validator::validate(['amount' => $amount], ['amount' => 'required|money'])['amount'];
            } catch (ValidationException) {
                throw ValidationException::withMessage("allowances.$typeId", 'Enter a valid amount.');
            }
            if (!$receipts && Money::toMinor($amount) <= 0) {
                throw ValidationException::withMessage("allowances.$typeId", 'Enter the monthly amount, or choose "With receipts".');
            }
            $out[] = ['allowance_type_id' => (int) $typeId, 'amount' => Money::fromMinor(Money::toMinor($amount)), 'requires_receipt' => $receipts ? 1 : 0];
        }
        return $out;
    }

    /**
     * @param array<string,string|null> $components validated money strings
     * @param list<array{allowance_type_id:int,amount:string,requires_receipt:int}>|null $allowances null = keep the previous record's allowances
     * @param array{change_type?:string,designation?:?string,department_id?:?int} $meta
     */
    public function change(int $employeeId, array $components, string $effectiveFrom, ?string $reason, ?int $userId, ?array $allowances = null, array $meta = []): int
    {
        $data = [];
        foreach (self::COMPONENTS as $component) {
            $data[$component] = Money::fromMinor(Money::toMinor($components[$component] ?? '0'));
        }
        // allowances are listed one by one now; the old lump amount is never set again
        $legacyLump = Money::toMinor($data['allowances']);
        $data['allowances'] = '0.00';
        if (Money::toMinor($data['basic_salary']) <= 0) {
            throw new BusinessRuleException('Basic salary must be greater than zero.');
        }
        $employee = App::db()->fetch('SELECT id, full_name, designation, department_id FROM employees WHERE id = :id', ['id' => $employeeId])
            ?? throw new BusinessRuleException('Employee not found.');
        $previous = $this->effective($employeeId, $effectiveFrom) ?? $this->latest($employeeId);
        $locks = App::get(PayrollLockService::class);
        if ($locks->isLocked(substr($effectiveFrom, 0, 7))) {
            throw new BusinessRuleException('A salary change cannot take effect inside a finalized payroll month. Choose an effective date after ' . period_label(substr($effectiveFrom, 0, 7)) . '.');
        }

        $type = $meta['change_type'] ?? null;
        $isFirst = !App::db()->fetchValue('SELECT 1 FROM salary_structures WHERE employee_id = :e LIMIT 1', ['e' => $employeeId]);
        if ($type === null || !isset(self::CHANGE_TYPES[$type])) {
            $type = $isFirst ? 'initial' : 'revision';
        }
        $designation = trim((string) ($meta['designation'] ?? ''));
        $departmentId = !empty($meta['department_id']) ? (int) $meta['department_id'] : null;
        if ($type === 'promotion' && $designation === '') {
            throw ValidationException::withMessage('designation', 'Enter the new designation for the promotion.');
        }
        if ($departmentId !== null && !App::db()->fetchValue('SELECT 1 FROM departments WHERE id = :id', ['id' => $departmentId])) {
            throw ValidationException::withMessage('department_id', 'Choose a department.');
        }

        if ($allowances === null) {
            $allowances = $previous ? array_map(fn ($l) => [
                'allowance_type_id' => (int) $l['allowance_type_id'], 'amount' => $l['amount'], 'requires_receipt' => (int) $l['requires_receipt'],
            ], $this->allowances((int) $previous['id'])) : [];
            if ($legacyLump > 0) {
                $allowances[] = ['allowance_type_id' => $this->generalAllowanceType(), 'amount' => Money::fromMinor($legacyLump), 'requires_receipt' => 0];
            }
        }
        $seen = [];
        foreach ($allowances as $line) {
            $tid = (int) $line['allowance_type_id'];
            if (isset($seen[$tid])) {
                throw ValidationException::withMessage("allowances.$tid", 'This allowance is listed twice.');
            }
            $seen[$tid] = true;
            if (!App::db()->fetchValue('SELECT 1 FROM allowance_types WHERE id = :id', ['id' => $tid])) {
                throw ValidationException::withMessage("allowances.$tid", 'Unknown allowance.');
            }
        }

        $applyNow = $effectiveFrom <= date('Y-m-d');
        $id = App::db()->transaction(function ($db) use ($data, $employee, $employeeId, $effectiveFrom, $reason, $userId, $type, $designation, $departmentId, $allowances, $applyNow): int {
            $id = $db->insert('salary_structures', $data + [
                'employee_id' => $employeeId,
                'effective_from' => $effectiveFrom,
                'change_type' => $type,
                'designation' => $designation !== '' ? $designation : null,
                'previous_designation' => $designation !== '' ? $employee['designation'] : null,
                'department_id' => $departmentId,
                'applied_at' => ($designation !== '' || $departmentId !== null) && $applyNow ? date('Y-m-d H:i:s') : null,
                'reason' => $reason,
                'created_by' => $userId,
            ]);
            foreach ($allowances as $line) {
                $db->insert('salary_structure_allowances', [
                    'salary_structure_id' => $id,
                    'allowance_type_id' => (int) $line['allowance_type_id'],
                    'amount' => Money::fromMinor(Money::toMinor((string) $line['amount'])),
                    'requires_receipt' => (int) $line['requires_receipt'],
                ]);
            }
            if ($applyNow) {
                $this->applyToEmployee($employeeId, $designation, $departmentId);
            }
            return $id;
        });
        $locks->markDirty(null, substr($effectiveFrom, 0, 7));

        $label = self::CHANGE_TYPES[$type];
        App::audit()->log(
            'salary.changed',
            'employee',
            $employeeId,
            $label . ' effective ' . format_date($effectiveFrom) . ($designation !== '' ? ' — ' . $designation : '') . ($reason ? " ($reason)" : ''),
            $previous ? array_intersect_key($previous, array_flip(self::COMPONENTS)) + ['allowances_list' => $this->allowances((int) $previous['id'])] : null,
            $data + ['change_type' => $type, 'designation' => $designation ?: null, 'allowances_list' => $allowances],
            $userId
        );
        if ($type !== 'initial') {
            $when = $applyNow ? '' : ' from ' . format_date($effectiveFrom);
            [$title, $body] = match ($type) {
                'promotion' => ['Congratulations on your promotion!', 'You have been promoted to ' . $designation . $when . '. Your new salary applies from ' . format_date($effectiveFrom) . '.'],
                'increment' => ['Your salary has been increased', 'Your increment applies from ' . format_date($effectiveFrom) . '. You will see it on your payslip.'],
                default => ['Your salary details were updated', 'The change applies from ' . format_date($effectiveFrom) . '. You will see it on your payslip.'],
            };
            App::get(NotifyService::class)->toEmployee($employeeId, $title, $body, '/portal/payslips');
        }
        return $id;
    }

    /**
     * Removes a salary change that has not started yet (saved by mistake). Records that
     * already apply are history and stay; correct them with a new record instead.
     */
    public function cancelUpcoming(int $employeeId, int $structureId, ?int $userId): void
    {
        $row = App::db()->fetch('SELECT * FROM salary_structures WHERE id = :id AND employee_id = :e', ['id' => $structureId, 'e' => $employeeId])
            ?? throw new BusinessRuleException('Salary record not found.');
        if ($row['effective_from'] <= date('Y-m-d')) {
            throw new BusinessRuleException('This salary already applies, so it cannot be cancelled. Save a Correction instead.');
        }
        if ((int) App::db()->fetchValue('SELECT COUNT(*) FROM salary_structures WHERE employee_id = :e', ['e' => $employeeId]) < 2) {
            throw new BusinessRuleException('This is the only salary record. Change it instead of cancelling it.');
        }
        $month = substr((string) $row['effective_from'], 0, 7);
        App::get(PayrollLockService::class)->assertUnlocked($month, 'Payroll for ' . period_label($month) . ' is finalized, so this change can no longer be cancelled.');
        App::db()->delete('salary_structures', ['id' => $structureId]); // its allowances go with it
        App::get(PayrollLockService::class)->markDirty(null, $month);
        App::audit()->log('salary.cancelled', 'employee', $employeeId,
            'Upcoming ' . strtolower(self::CHANGE_TYPES[$row['change_type']] ?? 'salary change') . ' from ' . format_date($row['effective_from']) . ' cancelled',
            array_intersect_key($row, array_flip(array_merge(self::COMPONENTS, ['effective_from', 'change_type', 'designation']))), null, $userId);
    }

    /** Applies promotions / transfers whose effective date has arrived. @return int number applied */
    public function applyDue(): int
    {
        $rows = App::db()->fetchAll(
            "SELECT id, employee_id, designation, department_id FROM salary_structures
             WHERE applied_at IS NULL AND effective_from <= CURDATE() AND (designation IS NOT NULL OR department_id IS NOT NULL)
             ORDER BY effective_from, id"
        );
        foreach ($rows as $row) {
            $this->applyToEmployee((int) $row['employee_id'], (string) $row['designation'], $row['department_id'] !== null ? (int) $row['department_id'] : null);
            App::db()->update('salary_structures', ['applied_at' => date('Y-m-d H:i:s')], ['id' => $row['id']]);
        }
        return count($rows);
    }

    private function applyToEmployee(int $employeeId, string $designation, ?int $departmentId): void
    {
        $set = [];
        if ($designation !== '') {
            $set['designation'] = $designation;
        }
        if ($departmentId !== null) {
            $set['department_id'] = $departmentId;
        }
        if ($set) {
            App::db()->update('employees', $set, ['id' => $employeeId]);
        }
    }

    private function generalAllowanceType(): int
    {
        $id = App::db()->fetchValue("SELECT id FROM allowance_types WHERE code = 'GENERAL'");
        return $id ? (int) $id : App::db()->insert('allowance_types', ['name' => 'General Allowance', 'code' => 'GENERAL', 'description' => 'Fixed allowance', 'is_active' => 1]);
    }
}
