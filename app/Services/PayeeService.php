<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\ValidationException;
use App\Support\Period;

/**
 * Off-payroll people we pay: the CEO (no payroll salary), a cleaner who takes his pay in small
 * amounts, an ex-employee still owed a final salary. Each payout is recorded as an outgoing
 * 'salary' payment linked to the payee, so money is counted once and the per-person total is easy.
 */
class PayeeService
{
    /** @return list<array<string,mixed>> payees with this-period paid totals and balance */
    public function listForPeriod(Period $period): array
    {
        $rows = App::db()->fetchAll('SELECT * FROM payees ORDER BY active DESC, name ASC');
        $start = $period->start()->format('Y-m-d');
        $end = $period->end()->format('Y-m-d');
        foreach ($rows as &$r) {
            $r['paid_period'] = (float) App::db()->fetchValue(
                "SELECT COALESCE(SUM(base_amount),0) FROM payments WHERE direction='out' AND payee_id = :id AND paid_on BETWEEN :s AND :e",
                ['id' => $r['id'], 's' => $start, 'e' => $end]
            );
            $r['paid_total'] = (float) App::db()->fetchValue(
                "SELECT COALESCE(SUM(base_amount),0) FROM payments WHERE direction='out' AND payee_id = :id",
                ['id' => $r['id']]
            );
            $expected = $r['monthly_amount'] !== null ? (float) $r['monthly_amount'] : null;
            $r['balance'] = $expected === null ? null : round($expected - $r['paid_period'], 2);
        }
        return $rows;
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return App::db()->fetch('SELECT * FROM payees WHERE id = :id', ['id' => $id]);
    }

    /** Recent payouts to a payee (newest first). @return list<array<string,mixed>> */
    public function payouts(int $payeeId, int $limit = 50): array
    {
        return App::db()->fetchAll(
            "SELECT * FROM payments WHERE direction='out' AND payee_id = :id ORDER BY paid_on DESC, id DESC LIMIT " . max(1, $limit),
            ['id' => $payeeId]
        );
    }

    public function save(array $data, ?int $id, ?int $userId): int
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessage('name', 'Enter a name.');
        }
        $monthly = trim((string) ($data['monthly_amount'] ?? '')) !== '' ? round((float) $data['monthly_amount'], 2) : null;
        $category = in_array($data['category'] ?? '', PaymentService::OUT_CATEGORIES, true) ? (string) $data['category'] : 'salary';
        $row = [
            'name' => mb_substr($name, 0, 190),
            'role' => trim((string) ($data['role'] ?? '')) ?: null,
            'category' => $category,
            'monthly_amount' => $monthly !== null ? number_format($monthly, 2, '.', '') : null,
            'currency' => App::get(CurrencyService::class)->base(),
            'active' => array_key_exists('active', $data) ? (!empty($data['active']) ? 1 : 0) : 1,
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
        ];
        if ($id) {
            App::db()->update('payees', $row + ['updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
            App::audit()->log('payee.updated', 'payee', $id, 'Payee ' . $name . ' updated', null, null, $userId);
            return $id;
        }
        $row['created_by'] = $userId;
        $id = (int) App::db()->insert('payees', $row);
        App::audit()->log('payee.created', 'payee', $id, 'Payee ' . $name . ' added', null, null, $userId);
        return $id;
    }

    public function setActive(int $id, bool $active, ?int $userId): void
    {
        App::db()->update('payees', ['active' => $active ? 1 : 0], ['id' => $id]);
        App::audit()->log('payee.' . ($active ? 'activated' : 'deactivated'), 'payee', $id, 'Payee #' . $id . ($active ? ' activated' : ' marked inactive'), null, null, $userId);
    }

    /** Records a payout to a payee as an outgoing salary payment. */
    public function pay(int $payeeId, array $data, ?int $userId): void
    {
        $payee = $this->find($payeeId) ?? throw new ValidationException(['payee_id' => 'Payee not found.']);
        App::get(PaymentService::class)->record([
            'direction' => 'out',
            'payee_id' => $payeeId,
            'category' => (string) ($payee['category'] ?? 'salary'),
            'currency' => $payee['currency'],
            'amount' => $data['amount'] ?? 0,
            'paid_on' => $data['paid_on'] ?? date('Y-m-d'),
            'method' => $data['method'] ?? null,
            'counter' => $payee['name'],
            'note' => $data['note'] ?? null,
        ], $userId);
    }
}
