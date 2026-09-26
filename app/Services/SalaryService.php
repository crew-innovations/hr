<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Exceptions\BusinessRuleException;
use App\Support\Money;

/**
 * Salary history. Changes always insert a new salary_structures row with an
 * effective date; previous rows are never modified, so past payrolls and
 * payslips keep the salary that applied at the time.
 */
class SalaryService
{
    public const COMPONENTS = ['basic_salary', 'allowances', 'bonus', 'commission', 'other_earnings'];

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

    /** @return list<array<string,mixed>> */
    public function history(int $employeeId): array
    {
        return App::db()->fetchAll(
            'SELECT s.*, u.name AS created_by_name FROM salary_structures s LEFT JOIN users u ON u.id = s.created_by
             WHERE s.employee_id = :e ORDER BY s.effective_from DESC, s.id DESC',
            ['e' => $employeeId]
        );
    }

    /**
     * @param array<string,string|null> $components validated money strings
     */
    public function change(int $employeeId, array $components, string $effectiveFrom, ?string $reason, ?int $userId): int
    {
        $data = [];
        foreach (self::COMPONENTS as $component) {
            $data[$component] = Money::fromMinor(Money::toMinor($components[$component] ?? '0'));
        }
        if (Money::toMinor($data['basic_salary']) <= 0) {
            throw new BusinessRuleException('Basic salary must be greater than zero.');
        }
        $previous = $this->effective($employeeId, $effectiveFrom);
        $locks = App::get(PayrollLockService::class);
        if ($locks->isLocked(substr($effectiveFrom, 0, 7))) {
            throw new BusinessRuleException('A salary change cannot take effect inside a finalized payroll month. Choose an effective date after ' . period_label(substr($effectiveFrom, 0, 7)) . '.');
        }
        $id = App::db()->insert('salary_structures', $data + [
            'employee_id' => $employeeId,
            'effective_from' => $effectiveFrom,
            'reason' => $reason,
            'created_by' => $userId,
        ]);
        $locks->markDirty(null, substr($effectiveFrom, 0, 7));
        App::audit()->log(
            'salary.changed',
            'employee',
            $employeeId,
            'Salary structure effective ' . format_date($effectiveFrom) . ($reason ? " ($reason)" : ''),
            $previous ? array_intersect_key($previous, array_flip(self::COMPONENTS)) : null,
            $data
        );
        return $id;
    }
}
