<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\ValidationException;

/**
 * Owner "khata" — a personal running account for each CEO/owner who draws company money for
 * personal use. Drawings are not company expenses, so this is entirely separate from payments and
 * never touches the incoming/outgoing totals. Balance = total withdrawn − total returned.
 */
class OwnerKhataService
{
    /** @return list<array<string,mixed>> owner accounts with totals and balance */
    public function accounts(): array
    {
        $rows = App::db()->fetchAll('SELECT o.*, u.name AS user_name FROM owner_accounts o LEFT JOIN users u ON u.id = o.user_id ORDER BY o.active DESC, o.name ASC');
        foreach ($rows as &$r) {
            $r['withdrawn'] = (float) App::db()->fetchValue("SELECT COALESCE(SUM(amount),0) FROM owner_entries WHERE owner_id = :id AND kind = 'withdraw'", ['id' => $r['id']]);
            $r['returned'] = (float) App::db()->fetchValue("SELECT COALESCE(SUM(amount),0) FROM owner_entries WHERE owner_id = :id AND kind = 'deposit'", ['id' => $r['id']]);
            $r['balance'] = round($r['withdrawn'] - $r['returned'], 2);
        }
        return $rows;
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return App::db()->fetch('SELECT * FROM owner_accounts WHERE id = :id', ['id' => $id]);
    }

    /** The owner account linked to a user login (so a CEO lands on their own khata), or null. */
    public function forUser(int $userId): ?array
    {
        return App::db()->fetch('SELECT * FROM owner_accounts WHERE user_id = :u AND active = 1', ['u' => $userId]);
    }

    /** @return list<array<string,mixed>> entries newest first */
    public function entries(int $ownerId, int $limit = 100): array
    {
        return App::db()->fetchAll(
            'SELECT e.*, u.name AS by_name FROM owner_entries e LEFT JOIN users u ON u.id = e.created_by
             WHERE e.owner_id = :id ORDER BY e.entry_date DESC, e.id DESC LIMIT ' . max(1, $limit),
            ['id' => $ownerId]
        );
    }

    /** True when $userId may add to the account: HR/finance staff (view or manage), or the linked owner. */
    public function canAddFor(array $account, int $userId): bool
    {
        return App::auth()->can('finance.view') || App::auth()->can('finance.manage') || (int) ($account['user_id'] ?? 0) === $userId;
    }

    public function saveAccount(array $data, ?int $id, ?int $userId): int
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessage('name', 'Enter a name.');
        }
        $row = [
            'name' => mb_substr($name, 0, 190),
            'user_id' => !empty($data['user_id']) ? (int) $data['user_id'] : null,
            'active' => array_key_exists('active', $data) ? (!empty($data['active']) ? 1 : 0) : 1,
        ];
        if ($id) {
            App::db()->update('owner_accounts', $row + ['updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
            App::audit()->log('owner.updated', 'owner_account', $id, 'Owner khata ' . $name . ' updated', null, null, $userId);
            return $id;
        }
        $row['created_by'] = $userId;
        $id = (int) App::db()->insert('owner_accounts', $row);
        App::audit()->log('owner.created', 'owner_account', $id, 'Owner khata ' . $name . ' created', null, null, $userId);
        return $id;
    }

    public function addEntry(int $ownerId, array $data, ?int $userId): void
    {
        $kind = ($data['kind'] ?? 'withdraw') === 'deposit' ? 'deposit' : 'withdraw';
        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            throw ValidationException::withMessage('amount', 'Enter an amount greater than zero.');
        }
        $date = (string) ($data['entry_date'] ?? '');
        if (!\DateTimeImmutable::createFromFormat('!Y-m-d', $date)) {
            $date = date('Y-m-d');
        }
        App::db()->insert('owner_entries', [
            'owner_id' => $ownerId, 'kind' => $kind, 'amount' => number_format($amount, 2, '.', ''),
            'currency' => 'PKR', 'entry_date' => $date, // owner drawings are always tracked in PKR
            'note' => trim((string) ($data['note'] ?? '')) ?: null, 'created_by' => $userId,
        ]);
        App::audit()->log('owner.' . $kind, 'owner_account', $ownerId,
            ($kind === 'withdraw' ? 'Withdrew ' : 'Returned ') . number_format($amount, 2), null, null, $userId);
    }

    public function deleteEntry(int $entryId, ?int $userId): void
    {
        $e = App::db()->fetch('SELECT * FROM owner_entries WHERE id = :id', ['id' => $entryId]);
        if ($e === null) {
            return;
        }
        App::db()->query('DELETE FROM owner_entries WHERE id = :id', ['id' => $entryId]);
        App::audit()->log('owner.entry_deleted', 'owner_account', (int) $e['owner_id'], 'Khata entry removed (' . $e['kind'] . ' ' . $e['amount'] . ')', $e, null, $userId);
    }
}
