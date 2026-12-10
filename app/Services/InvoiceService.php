<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Database;
use App\Core\ValidationException;
use App\Exceptions\BusinessRuleException;

/**
 * Invoices and their line items. An invoice is raised in one currency (usually the client's);
 * incoming payments are recorded against it (see PaymentService) and its status follows how much
 * has been paid: draft -> sent -> partial -> paid (or void).
 */
class InvoiceService
{
    public function nextNumber(?string $prefix = null): string
    {
        $prefix = $prefix ?: ('INV-' . date('Y') . '-');
        $max = 0;
        foreach (App::db()->fetchColumn('SELECT invoice_number FROM invoices WHERE invoice_number LIKE :p', ['p' => $prefix . '%']) as $n) {
            $max = max($max, (int) substr((string) $n, strlen($prefix)));
        }
        return $prefix . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * @param array<string,mixed> $data invoice_number?, client_id, currency, issue_date, due_date?, tax_percent?, notes?
     * @param list<array{description:string,quantity:mixed,unit_price:mixed}> $items
     * @return array<string,mixed> the saved invoice
     */
    public function save(array $data, array $items, ?int $invoiceId, ?int $userId): array
    {
        $currency = App::get(CurrencyService::class)->normalise((string) ($data['currency'] ?? ''));
        if ($currency === '') {
            throw ValidationException::withMessage('currency', 'Choose a 3-letter currency code.');
        }
        $clientId = (int) ($data['client_id'] ?? 0);
        if (!App::db()->fetchValue('SELECT id FROM clients WHERE id = :id AND deleted_at IS NULL', ['id' => $clientId])) {
            throw ValidationException::withMessage('client_id', 'Choose a client.');
        }
        $issue = $this->date((string) ($data['issue_date'] ?? ''), 'issue_date', 'Issue date');
        $due = trim((string) ($data['due_date'] ?? '')) !== '' ? $this->date((string) $data['due_date'], 'due_date', 'Due date') : null;
        $clean = $this->cleanItems($items);
        if ($clean === []) {
            throw ValidationException::withMessage('items', 'Add at least one line item with a description and amount.');
        }
        $subtotal = 0.0;
        foreach ($clean as $it) {
            $subtotal += $it['amount'];
        }
        $discount = max(0.0, min($subtotal, round((float) ($data['discount_amount'] ?? 0), 2)));
        $taxable = round($subtotal - $discount, 2);
        $taxPercent = max(0.0, min(100.0, (float) ($data['tax_percent'] ?? 0)));
        $taxAmount = round($taxable * $taxPercent / 100, 2);
        $total = round($taxable + $taxAmount, 2);

        return App::db()->transaction(function (Database $db) use ($data, $clean, $invoiceId, $userId, $currency, $clientId, $issue, $due, $subtotal, $discount, $taxPercent, $taxAmount, $total) {
            $row = [
                'client_id' => $clientId, 'currency' => $currency, 'issue_date' => $issue, 'due_date' => $due,
                'payment_terms' => trim((string) ($data['payment_terms'] ?? '')) ?: null,
                'bill_to' => trim((string) ($data['bill_to'] ?? '')) !== '' ? mb_substr(trim((string) $data['bill_to']), 0, 500) : null,
                'bank_details' => trim((string) ($data['bank_details'] ?? '')) ?: null,
                'subtotal' => number_format($subtotal, 2, '.', ''), 'discount_amount' => number_format($discount, 2, '.', ''),
                'tax_percent' => number_format($taxPercent, 3, '.', ''),
                'tax_amount' => number_format($taxAmount, 2, '.', ''), 'total' => number_format($total, 2, '.', ''),
                'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
            ];
            if ($invoiceId) {
                $existing = $db->fetch('SELECT * FROM invoices WHERE id = :id AND deleted_at IS NULL', ['id' => $invoiceId])
                    ?? throw new BusinessRuleException('Invoice not found.');
                if (in_array($existing['status'], ['paid', 'void'], true)) {
                    throw new BusinessRuleException('A paid or void invoice cannot be edited.');
                }
                $db->update('invoices', $row + ['updated_at' => date('Y-m-d H:i:s')], ['id' => $invoiceId]);
                $db->query('DELETE FROM invoice_items WHERE invoice_id = :id', ['id' => $invoiceId]);
                $id = $invoiceId;
                App::audit()->log('invoice.updated', 'invoice', $id, 'Invoice ' . $existing['invoice_number'] . ' updated', null, $row, $userId);
            } else {
                $number = trim((string) ($data['invoice_number'] ?? '')) ?: $this->nextNumber();
                if ($db->fetchValue('SELECT id FROM invoices WHERE invoice_number = :n', ['n' => $number])) {
                    throw ValidationException::withMessage('invoice_number', 'That invoice number is already used.');
                }
                $id = (int) $db->insert('invoices', $row + ['invoice_number' => $number, 'status' => 'draft', 'amount_paid' => '0.00', 'created_by' => $userId]);
                App::audit()->log('invoice.created', 'invoice', $id, 'Invoice ' . $number . ' created (' . $currency . ' ' . number_format($total, 2) . ')', null, $row, $userId);
            }
            $sort = 0;
            foreach ($clean as $it) {
                $db->insert('invoice_items', [
                    'invoice_id' => $id, 'description' => $it['description'], 'quantity' => number_format($it['quantity'], 3, '.', ''),
                    'unit_price' => number_format($it['unit_price'], 2, '.', ''), 'amount' => number_format($it['amount'], 2, '.', ''), 'sort_order' => $sort++,
                ]);
            }
            $this->recalcStatus($id);
            return $db->fetch('SELECT * FROM invoices WHERE id = :id', ['id' => $id]) ?? [];
        });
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
            $qty = max(0.0, (float) ($it['quantity'] ?? 1));
            $price = (float) ($it['unit_price'] ?? 0);
            $out[] = ['description' => mb_substr($desc, 0, 500), 'quantity' => $qty, 'unit_price' => $price, 'amount' => round($qty * $price, 2)];
        }
        return $out;
    }

    private function date(string $value, string $field, string $label): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$d || $d->format('Y-m-d') !== $value) {
            throw ValidationException::withMessage($field, $label . ' must be a valid date.');
        }
        return $value;
    }

    /** Recomputes amount_paid (from payments) and the status. */
    public function recalcStatus(int $invoiceId): void
    {
        $db = App::db();
        $inv = $db->fetch('SELECT * FROM invoices WHERE id = :id', ['id' => $invoiceId]);
        if ($inv === null) {
            return;
        }
        $paid = (float) $db->fetchValue("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE direction = 'in' AND invoice_id = :id", ['id' => $invoiceId]);
        $total = (float) $inv['total'];
        $status = $inv['status'];
        if ($status !== 'void') {
            if ($paid <= 0) {
                $status = $inv['status'] === 'sent' ? 'sent' : 'draft';
            } elseif ($paid + 0.01 < $total) {
                $status = 'partial';
            } else {
                $status = 'paid';
            }
        }
        $db->update('invoices', ['amount_paid' => number_format($paid, 2, '.', ''), 'status' => $status], ['id' => $invoiceId]);
    }

    public function markSent(int $invoiceId, ?int $userId): void
    {
        $db = App::db();
        $inv = $db->fetch('SELECT * FROM invoices WHERE id = :id AND deleted_at IS NULL', ['id' => $invoiceId]) ?? throw new BusinessRuleException('Invoice not found.');
        if ($inv['status'] === 'draft') {
            $db->update('invoices', ['status' => 'sent'], ['id' => $invoiceId]);
            App::audit()->log('invoice.sent', 'invoice', $invoiceId, 'Invoice ' . $inv['invoice_number'] . ' marked sent', null, null, $userId);
        }
    }

    public function void(int $invoiceId, ?int $userId): void
    {
        $db = App::db();
        $inv = $db->fetch('SELECT * FROM invoices WHERE id = :id AND deleted_at IS NULL', ['id' => $invoiceId]) ?? throw new BusinessRuleException('Invoice not found.');
        if ((float) $inv['amount_paid'] > 0) {
            throw new BusinessRuleException('This invoice has payments recorded; delete them first if you really want to void it.');
        }
        $db->update('invoices', ['status' => 'void'], ['id' => $invoiceId]);
        App::audit()->log('invoice.void', 'invoice', $invoiceId, 'Invoice ' . $inv['invoice_number'] . ' voided', null, null, $userId);
    }

    public function find(int $id): ?array
    {
        $inv = App::db()->fetch(
            'SELECT i.*, c.name AS client_name, c.company AS client_company, c.email AS client_email, c.address AS client_address, c.country AS client_country, c.tax_number AS client_tax
             FROM invoices i JOIN clients c ON c.id = i.client_id WHERE i.id = :id AND i.deleted_at IS NULL',
            ['id' => $id]
        );
        if ($inv === null) {
            return null;
        }
        $inv = App::get(ClientService::class)->hydrate($inv);
        $inv['items'] = App::db()->fetchAll('SELECT * FROM invoice_items WHERE invoice_id = :id ORDER BY sort_order, id', ['id' => $id]);
        $inv['payments'] = App::db()->fetchAll("SELECT * FROM payments WHERE invoice_id = :id AND direction = 'in' ORDER BY paid_on, id", ['id' => $id]);
        return $inv;
    }

    /** @param array{status?:?string,client_id?:?int} $filters @return list<array<string,mixed>> */
    public function list(array $filters = []): array
    {
        $where = ['i.deleted_at IS NULL'];
        $params = [];
        if (!empty($filters['status']) && $filters['status'] !== 'all') {
            if ($filters['status'] === 'open') {
                // still owed money: sent OR partially paid (so a partial invoice can still take a payment)
                $where[] = "i.status IN ('sent', 'partial')";
            } else {
                $where[] = 'i.status = :s';
                $params['s'] = $filters['status'];
            }
        }
        if (!empty($filters['client_id'])) {
            $where[] = 'i.client_id = :c';
            $params['c'] = (int) $filters['client_id'];
        }
        if (isset($filters['client_ids']) && is_array($filters['client_ids'])) {
            if ($filters['client_ids'] === []) {
                return []; // restricted user with no assigned clients
            }
            [$in, $inParams] = \App\Core\Database::in(array_map('intval', $filters['client_ids']), 'ac');
            $where[] = 'i.client_id IN ' . $in;
            $params += $inParams;
        }
        return App::get(ClientService::class)->hydrateAll(App::db()->fetchAll(
            'SELECT i.*, c.name AS client_name FROM invoices i JOIN clients c ON c.id = i.client_id WHERE ' . implode(' AND ', $where) . ' ORDER BY i.issue_date DESC, i.id DESC LIMIT 300',
            $params
        ));
    }
}
