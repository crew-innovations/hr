<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Database;
use App\Core\ValidationException;
use App\Exceptions\BusinessRuleException;

/**
 * Recurring invoice templates. Each template holds a client and line items and raises a fresh
 * DRAFT invoice on a schedule (monthly by default). The scheduler calls generateDue(); a human
 * then reviews the draft and sends it. Nothing is emailed to the customer automatically.
 */
class RecurringInvoiceService
{
    private function clients(): ClientService
    {
        return App::get(ClientService::class);
    }

    /** @return list<array<string,mixed>> templates with client_name hydrated */
    public function list(): array
    {
        $rows = App::db()->fetchAll(
            'SELECT r.*, c.name AS client_name FROM recurring_invoices r
             JOIN clients c ON c.id = r.client_id ORDER BY r.active DESC, r.next_run_on ASC'
        );
        return $this->clients()->hydrateAll($rows);
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        $row = App::db()->fetch('SELECT * FROM recurring_invoices WHERE id = :id', ['id' => $id]);
        if ($row === null) {
            return null;
        }
        $row = $this->clients()->hydrate($row);
        $row['items'] = App::db()->fetchAll('SELECT * FROM recurring_invoice_items WHERE recurring_id = :id ORDER BY sort_order, id', ['id' => $id]);
        return $row;
    }

    /** Clamp a day to 1..28 so every month has it (avoids 29-31 month-length surprises). */
    private function safeDay(int $day): int
    {
        return max(1, min(28, $day));
    }

    /** The next date on/after $from that falls on $day of the month. */
    public function firstRun(int $day, ?\DateTimeImmutable $from = null): string
    {
        $day = $this->safeDay($day);
        $from ??= new \DateTimeImmutable('today');
        $candidate = $from->setDate((int) $from->format('Y'), (int) $from->format('m'), $day);
        if ($candidate < $from) {
            $candidate = $candidate->modify('+1 month');
        }
        return $candidate->format('Y-m-d');
    }

    /** @param array<string,mixed> $data @param list<array<string,mixed>> $items */
    public function save(array $data, array $items, ?int $id, ?int $userId): array
    {
        $cur = App::get(CurrencyService::class);
        $currency = $cur->normalise((string) ($data['currency'] ?? ''));
        if ($currency === '') {
            throw ValidationException::withMessage('currency', 'Choose a 3-letter currency code.');
        }
        $clientId = (int) ($data['client_id'] ?? 0);
        if (!App::db()->fetchValue('SELECT id FROM clients WHERE id = :id AND deleted_at IS NULL', ['id' => $clientId])) {
            throw ValidationException::withMessage('client_id', 'Choose a client.');
        }
        $clean = $this->cleanItems($items);
        if ($clean === []) {
            throw ValidationException::withMessage('items', 'Add at least one line item with a description and amount.');
        }
        $day = $this->safeDay((int) ($data['day_of_month'] ?? 1));
        $interval = max(1, min(12, (int) ($data['interval_months'] ?? 1)));
        $dueDays = trim((string) ($data['due_days'] ?? '')) !== '' ? max(0, (int) $data['due_days']) : null;

        $row = [
            'client_id' => $clientId,
            'title' => trim((string) ($data['title'] ?? '')) ?: null,
            'currency' => $currency,
            'tax_percent' => number_format(max(0.0, min(100.0, (float) ($data['tax_percent'] ?? 0))), 3, '.', ''),
            'discount_amount' => number_format(max(0.0, round((float) ($data['discount_amount'] ?? 0), 2)), 2, '.', ''),
            'payment_terms' => trim((string) ($data['payment_terms'] ?? '')) ?: null,
            'bill_to' => trim((string) ($data['bill_to'] ?? '')) !== '' ? mb_substr(trim((string) $data['bill_to']), 0, 500) : null,
            'bank_details' => trim((string) ($data['bank_details'] ?? '')) ?: null,
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
            'day_of_month' => $day,
            'interval_months' => $interval,
            'due_days' => $dueDays,
            'auto_send' => !empty($data['auto_send']) ? 1 : 0,
            // the form always posts active (hidden 0 + checkbox 1); default to active only when the key is absent entirely
            'active' => array_key_exists('active', $data) ? (!empty($data['active']) ? 1 : 0) : 1,
        ];

        return App::db()->transaction(function (Database $db) use ($row, $clean, $id, $userId, $day) {
            if ($id) {
                $db->fetch('SELECT id FROM recurring_invoices WHERE id = :id', ['id' => $id])
                    ?? throw new BusinessRuleException('Recurring invoice not found.');
                $db->update('recurring_invoices', $row + ['updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
                $db->query('DELETE FROM recurring_invoice_items WHERE recurring_id = :id', ['id' => $id]);
                App::audit()->log('recurring_invoice.updated', 'recurring_invoice', $id, 'Recurring invoice #' . $id . ' updated', null, null, $userId);
            } else {
                $row['next_run_on'] = $this->firstRun($day);
                $row['created_by'] = $userId;
                $id = (int) $db->insert('recurring_invoices', $row);
                App::audit()->log('recurring_invoice.created', 'recurring_invoice', $id, 'Recurring invoice template #' . $id . ' created', null, null, $userId);
            }
            $sort = 0;
            foreach ($clean as $it) {
                $db->insert('recurring_invoice_items', [
                    'recurring_id' => $id, 'description' => $it['description'],
                    'quantity' => number_format($it['quantity'], 3, '.', ''), 'unit_price' => number_format($it['unit_price'], 2, '.', ''),
                    'sort_order' => $sort++,
                ]);
            }
            return $db->fetch('SELECT * FROM recurring_invoices WHERE id = :id', ['id' => $id]) ?? [];
        });
    }

    public function delete(int $id, ?int $userId): void
    {
        App::db()->query('DELETE FROM recurring_invoices WHERE id = :id', ['id' => $id]);
        App::audit()->log('recurring_invoice.deleted', 'recurring_invoice', $id, 'Recurring invoice template #' . $id . ' deleted', null, null, $userId);
    }

    public function setActive(int $id, bool $active, ?int $userId): void
    {
        App::db()->update('recurring_invoices', ['active' => $active ? 1 : 0], ['id' => $id]);
        App::audit()->log('recurring_invoice.' . ($active ? 'resumed' : 'paused'), 'recurring_invoice', $id, 'Recurring invoice #' . $id . ($active ? ' resumed' : ' paused'), null, null, $userId);
    }

    /**
     * Raise a draft invoice for every active template that is due on/before $onDate, advancing each
     * template's next run. Returns how many were created and brief lines about them.
     * @return array{created:int,lines:list<string>}
     */
    public function generateDue(?string $onDate = null): array
    {
        $today = $onDate ?: date('Y-m-d');
        $due = App::db()->fetchAll(
            'SELECT * FROM recurring_invoices WHERE active = 1 AND next_run_on <= :d ORDER BY next_run_on ASC, id ASC',
            ['d' => $today]
        );
        $created = 0;
        $lines = [];
        $invoices = App::get(InvoiceService::class);
        $notify = App::get(NotifyService::class);
        foreach ($due as $t) {
            $items = App::db()->fetchAll('SELECT description, quantity, unit_price FROM recurring_invoice_items WHERE recurring_id = :id ORDER BY sort_order, id', ['id' => $t['id']]);
            if ($items === []) {
                continue;
            }
            $runOn = $t['next_run_on'];
            $dueDate = $t['due_days'] !== null ? date('Y-m-d', strtotime($runOn . ' +' . (int) $t['due_days'] . ' days')) : null;
            try {
                $inv = $invoices->save([
                    'client_id' => (int) $t['client_id'], 'currency' => $t['currency'], 'issue_date' => $runOn, 'due_date' => $dueDate,
                    'payment_terms' => $t['payment_terms'], 'bill_to' => $t['bill_to'], 'bank_details' => $t['bank_details'],
                    'tax_percent' => $t['tax_percent'], 'discount_amount' => $t['discount_amount'] ?? 0, 'notes' => $t['notes'],
                ], $items, null, null);
                if ((int) $t['auto_send'] === 1) {
                    $invoices->markSent((int) $inv['id'], null);
                }
            } catch (\Throwable $e) {
                \App\Core\Logger::exception($e, ['recurring_id' => $t['id']]);
                continue;
            }
            // advance the schedule to the next occurrence strictly after this run
            $next = $this->firstRun((int) $t['day_of_month'], (new \DateTimeImmutable($runOn))->modify('+' . (int) $t['interval_months'] . ' month'));
            App::db()->update('recurring_invoices', [
                'next_run_on' => $next, 'last_run_on' => $runOn, 'last_invoice_id' => (int) $inv['id'],
            ], ['id' => $t['id']]);
            $created++;
            $lines[] = $inv['invoice_number'] . ' (' . $t['currency'] . ' ' . number_format((float) $inv['total'], 2) . ')';
        }
        if ($created > 0) {
            $notify->toPermission('finance.view', $created . ' recurring invoice' . ($created > 1 ? 's' : '') . ' created',
                'A new ' . ($created > 1 ? 'batch of draft invoices was' : 'draft invoice was') . ' created from your recurring templates: '
                . implode(', ', $lines) . '. Review and send ' . ($created > 1 ? 'them' : 'it') . '.',
                '/finance/invoices', true);
        }
        return ['created' => $created, 'lines' => $lines];
    }

    /** @param list<array<string,mixed>> $items @return list<array{description:string,quantity:float,unit_price:float,amount:float}> */
    private function cleanItems(array $items): array
    {
        $out = [];
        foreach ($items as $it) {
            $desc = trim((string) ($it['description'] ?? ''));
            if ($desc === '') {
                continue;
            }
            $qty = (float) ($it['quantity'] ?? 1);
            $price = (float) ($it['unit_price'] ?? 0);
            if ($qty <= 0) {
                $qty = 1.0;
            }
            $out[] = ['description' => mb_substr($desc, 0, 500), 'quantity' => $qty, 'unit_price' => $price, 'amount' => round($qty * $price, 2)];
        }
        return $out;
    }
}
