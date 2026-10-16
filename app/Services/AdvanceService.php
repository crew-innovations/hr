<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Exceptions\BusinessRuleException;
use App\Support\Money;
use App\Support\Period;

/**
 * Salary advances and their settlement.
 *
 * Remaining balance = amount - SUM(advance_settlements). Payroll calculation
 * only *plans* deductions; settlements are written when the payroll is
 * finalized (and removed again if it is reopened).
 */
class AdvanceService
{
    /** @param array<string,mixed> $data validated input */
    public function create(array $data, ?int $userId): int
    {
        $amount = Money::toMinor($data['amount']);
        if ($amount <= 0) {
            throw new BusinessRuleException('Advance amount must be greater than zero.');
        }
        $installment = !empty($data['installment_amount']) ? Money::toMinor($data['installment_amount']) : null;
        if ($installment !== null && ($installment <= 0 || $installment > $amount)) {
            throw new BusinessRuleException('Monthly installment must be between 1 and the advance amount.');
        }
        App::get(PayrollLockService::class)->assertUnlocked($data['settlement_start'], 'Settlement cannot start in a finalized payroll month.');
        if (!App::db()->fetchValue('SELECT joining_date FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => (int) $data['employee_id']])) {
            throw new BusinessRuleException('This employee is still onboarding. Add their employment details (joining date, salary) before recording an advance.');
        }
        $id = App::db()->insert('salary_advances', [
            'employee_id' => (int) $data['employee_id'],
            'amount' => Money::fromMinor($amount),
            'advance_date' => $data['advance_date'],
            'reason' => $data['reason'] ?? null,
            'payment_method' => $data['payment_method'] ?? 'cash',
            'reference' => $data['reference'] ?? null,
            'settlement_start' => $data['settlement_start'],
            'installment_amount' => $installment === null ? null : Money::fromMinor($installment),
            'notes' => $data['notes'] ?? null,
            'status' => 'active',
            'created_by' => $userId,
        ]);
        App::get(PayrollLockService::class)->markDirty(null, $data['settlement_start']);
        App::audit()->log('advance.created', 'salary_advance', $id, 'Salary advance of ' . money(Money::fromMinor($amount)), null, $data);
        return $id;
    }

    /** @return array<string,mixed>|null advance with computed settled/remaining */
    public function find(int $id): ?array
    {
        $row = App::db()->fetch(
            'SELECT a.*, e.full_name, e.employee_code, d.name AS department,
                    COALESCE((SELECT SUM(s.amount) FROM advance_settlements s WHERE s.advance_id = a.id), 0) AS settled
             FROM salary_advances a JOIN employees e ON e.id = a.employee_id LEFT JOIN departments d ON d.id = e.department_id
             WHERE a.id = :id',
            ['id' => $id]
        );
        return $row === null ? null : $this->decorate($row);
    }

    /** @param array<string,mixed> $row */
    private function decorate(array $row): array
    {
        $remaining = Money::toMinor($row['amount']) - Money::toMinor((string) $row['settled']);
        $row['remaining'] = Money::fromMinor(max(0, $remaining));
        $next = 0;
        if ($row['status'] === 'active' && $remaining > 0) {
            $next = $row['installment_amount'] !== null ? min(Money::toMinor($row['installment_amount']), $remaining) : $remaining;
        }
        $row['next_settlement'] = Money::fromMinor($next);
        return $row;
    }

    /**
     * @param array{employee_id?:?int,status?:?string,department_id?:?int} $filters
     * @return list<array<string,mixed>>
     */
    public function list(array $filters = []): array
    {
        $where = ['1=1'];
        $params = [];
        if (!empty($filters['employee_id'])) {
            $where[] = 'a.employee_id = :e';
            $params['e'] = (int) $filters['employee_id'];
        }
        if (!empty($filters['status'])) {
            $where[] = 'a.status = :s';
            $params['s'] = $filters['status'];
        }
        if (!empty($filters['department_id'])) {
            $where[] = 'e.department_id = :d';
            $params['d'] = (int) $filters['department_id'];
        }
        $rows = App::db()->fetchAll(
            'SELECT a.*, e.full_name, e.employee_code, d.name AS department,
                    COALESCE((SELECT SUM(s.amount) FROM advance_settlements s WHERE s.advance_id = a.id), 0) AS settled
             FROM salary_advances a JOIN employees e ON e.id = a.employee_id LEFT JOIN departments d ON d.id = e.department_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY a.advance_date DESC, a.id DESC',
            $params
        );
        return array_map(fn ($r) => $this->decorate($r), $rows);
    }

    /** @return list<array<string,mixed>> */
    public function settlements(int $advanceId): array
    {
        return App::db()->fetchAll(
            'SELECT s.*, u.name AS created_by_name FROM advance_settlements s LEFT JOIN users u ON u.id = s.created_by
             WHERE s.advance_id = :a ORDER BY s.period, s.id',
            ['a' => $advanceId]
        );
    }

    /**
     * Advances to deduct in a payroll month, oldest first.
     *
     * @return list<array{id:int,remaining:int,installment:int|null,label:string}>
     */
    public function dueFor(int $employeeId, Period $period): array
    {
        $rows = App::db()->fetchAll(
            "SELECT a.*, COALESCE((SELECT SUM(s.amount) FROM advance_settlements s WHERE s.advance_id = a.id), 0) AS settled
             FROM salary_advances a WHERE a.employee_id = :e AND a.status = 'active' AND a.settlement_start <= :p
             ORDER BY a.advance_date, a.id",
            ['e' => $employeeId, 'p' => $period->key()]
        );
        $due = [];
        foreach ($rows as $row) {
            $remaining = Money::toMinor($row['amount']) - Money::toMinor((string) $row['settled']);
            if ($remaining <= 0) {
                continue;
            }
            $due[] = [
                'id' => (int) $row['id'],
                'remaining' => $remaining,
                'installment' => $row['installment_amount'] !== null ? Money::toMinor($row['installment_amount']) : null,
                'label' => 'Advance Settlement (' . format_date($row['advance_date'], 'd M Y') . ')',
            ];
        }
        return $due;
    }

    /** Records a settlement and closes the advance when fully repaid. */
    public function settle(int $advanceId, int $amountMinor, string $period, string $method, ?int $payrollItemId, ?int $userId, ?string $notes = null): void
    {
        App::db()->transaction(function ($db) use ($advanceId, $amountMinor, $period, $method, $payrollItemId, $userId, $notes): void {
            $advance = $db->fetch('SELECT * FROM salary_advances WHERE id = :id FOR UPDATE', ['id' => $advanceId]);
            if ($advance === null || $advance['status'] !== 'active') {
                throw new BusinessRuleException('Only active advances can be settled.');
            }
            $settled = Money::toMinor((string) $db->fetchValue('SELECT COALESCE(SUM(amount),0) FROM advance_settlements WHERE advance_id = :a', ['a' => $advanceId]));
            $remaining = Money::toMinor($advance['amount']) - $settled;
            if ($amountMinor <= 0 || $amountMinor > $remaining) {
                throw new BusinessRuleException('Settlement amount must be between 0 and the remaining balance (' . money(Money::fromMinor($remaining)) . ').');
            }
            $db->insert('advance_settlements', [
                'advance_id' => $advanceId,
                'payroll_item_id' => $payrollItemId,
                'period' => $period,
                'amount' => Money::fromMinor($amountMinor),
                'method' => $method,
                'notes' => $notes,
                'created_by' => $userId,
            ]);
            if ($amountMinor === $remaining) {
                $db->update('salary_advances', ['status' => 'settled'], ['id' => $advanceId]);
            }
            App::audit()->log('advance.settled', 'salary_advance', $advanceId, 'Settlement of ' . money(Money::fromMinor($amountMinor)) . ' (' . period_label($period) . ", $method)");
        });
    }

    /** Edits an advance (a mistake when recording it). The amount can't go below what is already repaid. */
    public function update(int $advanceId, array $data, ?int $userId): void
    {
        $advance = App::db()->fetch('SELECT * FROM salary_advances WHERE id = :id', ['id' => $advanceId])
            ?? throw new BusinessRuleException('Advance not found.');
        if ($advance['status'] === 'cancelled') {
            throw new BusinessRuleException('A cancelled advance cannot be edited.');
        }
        $amount = Money::toMinor($data['amount']);
        $settled = Money::toMinor((string) App::db()->fetchValue('SELECT COALESCE(SUM(amount),0) FROM advance_settlements WHERE advance_id = :a', ['a' => $advanceId]));
        if ($amount <= 0 || $amount < $settled) {
            throw new BusinessRuleException('The amount must be at least what is already repaid (' . money(Money::fromMinor($settled)) . ').');
        }
        $installment = !empty($data['installment_amount']) ? Money::toMinor($data['installment_amount']) : null;
        if ($installment !== null && ($installment <= 0 || $installment > $amount)) {
            throw new BusinessRuleException('Monthly installment must be between 1 and the advance amount.');
        }
        $locks = App::get(PayrollLockService::class);
        if ($data['settlement_start'] !== $advance['settlement_start']) {
            $locks->assertUnlocked($data['settlement_start'], 'Settlement cannot start in a finalized payroll month.');
        }
        $fields = [
            'amount' => Money::fromMinor($amount),
            'advance_date' => $data['advance_date'],
            'reason' => $data['reason'] ?? null,
            'payment_method' => $data['payment_method'] ?? 'cash',
            'reference' => $data['reference'] ?? null,
            'settlement_start' => $data['settlement_start'],
            'installment_amount' => $installment === null ? null : Money::fromMinor($installment),
            'notes' => $data['notes'] ?? null,
            'status' => $amount === $settled ? 'settled' : 'active',
        ];
        App::db()->update('salary_advances', $fields, ['id' => $advanceId]);
        $locks->markDirty(null, min($advance['settlement_start'], $data['settlement_start']));
        App::audit()->log('advance.updated', 'salary_advance', $advanceId, 'Salary advance edited', $advance, $fields, $userId);
    }

    /** Corrects a manual repayment that was typed wrongly (payroll deductions change only through payroll). */
    public function updateSettlement(int $settlementId, int $amountMinor, string $notes, ?int $userId): int
    {
        return App::db()->transaction(function ($db) use ($settlementId, $amountMinor, $notes, $userId): int {
            $s = $this->manualSettlement($settlementId);
            $advance = $db->fetch('SELECT * FROM salary_advances WHERE id = :id FOR UPDATE', ['id' => $s['advance_id']]);
            $others = Money::toMinor((string) $db->fetchValue('SELECT COALESCE(SUM(amount),0) FROM advance_settlements WHERE advance_id = :a AND id <> :id', ['a' => $s['advance_id'], 'id' => $settlementId]));
            $max = Money::toMinor($advance['amount']) - $others;
            if ($amountMinor <= 0 || $amountMinor > $max) {
                throw new BusinessRuleException('The amount must be between 0 and ' . money(Money::fromMinor($max)) . '.');
            }
            $db->update('advance_settlements', ['amount' => Money::fromMinor($amountMinor), 'notes' => $notes], ['id' => $settlementId]);
            $this->refreshStatus($db, $advance, $others + $amountMinor);
            App::get(PayrollLockService::class)->markDirty(null, $s['period']);
            App::audit()->log('advance.settlement_updated', 'salary_advance', (int) $advance['id'], 'Manual repayment corrected from ' . money($s['amount']) . ' to ' . money(Money::fromMinor($amountMinor)), $s, ['amount' => Money::fromMinor($amountMinor), 'notes' => $notes], $userId);
            return (int) $advance['id'];
        });
    }

    public function deleteSettlement(int $settlementId, ?int $userId): int
    {
        return App::db()->transaction(function ($db) use ($settlementId, $userId): int {
            $s = $this->manualSettlement($settlementId);
            $advance = $db->fetch('SELECT * FROM salary_advances WHERE id = :id FOR UPDATE', ['id' => $s['advance_id']]);
            $db->delete('advance_settlements', ['id' => $settlementId]);
            $left = Money::toMinor((string) $db->fetchValue('SELECT COALESCE(SUM(amount),0) FROM advance_settlements WHERE advance_id = :a', ['a' => $s['advance_id']]));
            $this->refreshStatus($db, $advance, $left);
            App::get(PayrollLockService::class)->markDirty(null, $s['period']);
            App::audit()->log('advance.settlement_deleted', 'salary_advance', (int) $advance['id'], 'Manual repayment of ' . money($s['amount']) . ' deleted', $s, null, $userId);
            return (int) $advance['id'];
        });
    }

    private function manualSettlement(int $id): array
    {
        $s = App::db()->fetch('SELECT * FROM advance_settlements WHERE id = :id', ['id' => $id]) ?? throw new BusinessRuleException('Repayment not found.');
        if ($s['method'] !== 'manual') {
            throw new BusinessRuleException('Payroll deductions can only be changed by reopening that payroll.');
        }
        return $s;
    }

    private function refreshStatus($db, array $advance, int $settledMinor): void
    {
        if ($advance['status'] !== 'cancelled') {
            $db->update('salary_advances', ['status' => $settledMinor >= Money::toMinor($advance['amount']) ? 'settled' : 'active'], ['id' => $advance['id']]);
        }
    }

    public function cancel(int $advanceId, ?int $userId): void
    {
        $advance = App::db()->fetch('SELECT * FROM salary_advances WHERE id = :id', ['id' => $advanceId]);
        if ($advance === null) {
            throw new BusinessRuleException('Advance not found.');
        }
        if ((int) App::db()->fetchValue('SELECT COUNT(*) FROM advance_settlements WHERE advance_id = :a', ['a' => $advanceId]) > 0) {
            throw new BusinessRuleException('This advance already has settlements and cannot be cancelled.');
        }
        App::db()->update('salary_advances', ['status' => 'cancelled'], ['id' => $advanceId]);
        App::get(PayrollLockService::class)->markDirty(null, $advance['settlement_start']);
        App::audit()->log('advance.cancelled', 'salary_advance', $advanceId, 'Advance cancelled', ['status' => $advance['status']], ['status' => 'cancelled']);
    }

    /** @return array{outstanding:string,count:int} */
    public function outstandingTotals(): array
    {
        $row = App::db()->fetch(
            "SELECT COUNT(*) AS c, COALESCE(SUM(a.amount - COALESCE((SELECT SUM(s.amount) FROM advance_settlements s WHERE s.advance_id = a.id),0)),0) AS outstanding
             FROM salary_advances a WHERE a.status = 'active'"
        );
        return ['outstanding' => (string) ($row['outstanding'] ?? '0'), 'count' => (int) ($row['c'] ?? 0)];
    }
}
