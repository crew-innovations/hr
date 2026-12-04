<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Database;
use App\Core\ValidationException;
use App\Exceptions\BusinessRuleException;

/**
 * Incoming (money received) and outgoing (money paid) payments, in any currency. Each one is
 * stored in its own currency with a rate to the base currency, so the finance dashboard can total
 * everything in the base currency. An incoming payment can be tied to an invoice.
 */
class PaymentService
{
    public const OUT_CATEGORIES = ['rent', 'electricity', 'internet', 'utilities', 'renovation', 'cleaning', 'food', 'salary', 'supplies', 'software', 'vendor', 'travel', 'marketing', 'tax', 'bank_charges', 'refund', 'other'];

    private function currency(): CurrencyService
    {
        return App::get(CurrencyService::class);
    }

    /**
     * @param array<string,mixed> $data direction, paid_on, currency, amount, rate?, invoice_id?, client_id?,
     *                                   method?, counter?, category?, reference?, note?
     * @return array<string,mixed> the saved payment
     */
    public function record(array $data, ?int $userId): array
    {
        $direction = ($data['direction'] ?? '') === 'out' ? 'out' : 'in';
        $currency = $this->currency()->normalise((string) ($data['currency'] ?? ''));
        if ($currency === '') {
            throw ValidationException::withMessage('currency', 'Choose a 3-letter currency code.');
        }
        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            throw ValidationException::withMessage('amount', 'Enter an amount greater than zero.');
        }
        $paidOn = (string) ($data['paid_on'] ?? '');
        if (!\DateTimeImmutable::createFromFormat('!Y-m-d', $paidOn)) {
            throw ValidationException::withMessage('paid_on', 'Choose a valid date.');
        }

        // Incoming money is measured in the incoming currency (e.g. AED); outgoing in the home currency (PKR).
        $target = $this->currency()->targetFor($direction);
        // rate: a hand-typed rate always wins; otherwise fetch/cache; otherwise refuse (ask for it)
        $rate = isset($data['rate']) && trim((string) $data['rate']) !== '' ? (float) $data['rate'] : null;
        if ($rate !== null && $rate <= 0) {
            throw ValidationException::withMessage('rate', 'The exchange rate must be greater than zero.');
        }
        if ($rate === null) {
            $rate = $this->currency()->rateTo($currency, $target, $paidOn);
        }
        if ($rate === null) {
            throw ValidationException::withMessage('rate', 'Could not get an exchange rate for ' . $currency . ' automatically. Please type the rate (1 ' . $currency . ' = ? ' . $target . ').');
        }
        $baseAmount = round($amount * $rate, 2);

        $invoiceId = !empty($data['invoice_id']) ? (int) $data['invoice_id'] : null;
        $clientId = !empty($data['client_id']) ? (int) $data['client_id'] : null;
        $payeeId = !empty($data['payee_id']) ? (int) $data['payee_id'] : null;
        $invoice = null;
        if ($invoiceId !== null) {
            $invoice = App::db()->fetch('SELECT * FROM invoices WHERE id = :id AND deleted_at IS NULL', ['id' => $invoiceId])
                ?? throw new ValidationException(['invoice_id' => 'Invoice not found.']);
            if ($direction === 'in') {
                $clientId = (int) $invoice['client_id'];
                if ($currency !== $invoice['currency']) {
                    throw ValidationException::withMessage('currency', 'Payment currency (' . $currency . ') must match the invoice currency (' . $invoice['currency'] . ').');
                }
            }
        }
        $category = in_array($data['category'] ?? '', self::OUT_CATEGORIES, true) ? $data['category'] : ($direction === 'out' ? 'other' : null);

        return App::db()->transaction(function (Database $db) use ($direction, $invoiceId, $clientId, $payeeId, $paidOn, $currency, $amount, $rate, $baseAmount, $data, $category, $userId, $invoice) {
            $id = (int) $db->insert('payments', [
                'direction' => $direction, 'invoice_id' => $invoiceId, 'client_id' => $clientId, 'payee_id' => $payeeId, 'paid_on' => $paidOn,
                'currency' => $currency, 'amount' => number_format($amount, 2, '.', ''), 'rate_to_base' => number_format($rate, 8, '.', ''),
                'base_amount' => number_format($baseAmount, 2, '.', ''), 'method' => trim((string) ($data['method'] ?? '')) ?: null,
                'counter' => trim((string) ($data['counter'] ?? '')) ?: null, 'category' => $category,
                'reference' => trim((string) ($data['reference'] ?? '')) ?: null, 'note' => trim((string) ($data['note'] ?? '')) ?: null,
                'created_by' => $userId,
            ]);
            if ($invoiceId !== null && $direction === 'in') {
                App::get(InvoiceService::class)->recalcStatus($invoiceId);
            }
            App::audit()->log('payment.' . $direction, 'payment', $id,
                ($direction === 'in' ? 'Received ' : 'Paid ') . $currency . ' ' . number_format($amount, 2)
                . ($invoice ? ' for invoice ' . $invoice['invoice_number'] : '') . ' (= ' . $this->currency()->base() . ' ' . number_format($baseAmount, 2) . ')',
                null, null, $userId);
            return $db->fetch('SELECT * FROM payments WHERE id = :id', ['id' => $id]) ?? [];
        });
    }

    public function delete(int $paymentId, ?int $userId): void
    {
        $db = App::db();
        $p = $db->fetch('SELECT * FROM payments WHERE id = :id', ['id' => $paymentId]) ?? throw new BusinessRuleException('Payment not found.');
        $db->query('DELETE FROM payments WHERE id = :id', ['id' => $paymentId]);
        if (!empty($p['invoice_id']) && $p['direction'] === 'in') {
            App::get(InvoiceService::class)->recalcStatus((int) $p['invoice_id']);
        }
        App::audit()->log('payment.deleted', 'payment', $paymentId, 'Payment of ' . $p['currency'] . ' ' . $p['amount'] . ' deleted', $p, null, $userId);
    }

    /** @param array{direction?:?string,from?:?string,to?:?string} $filters @return list<array<string,mixed>> */
    public function list(array $filters = []): array
    {
        $where = ['1=1'];
        $params = [];
        if (!empty($filters['direction']) && in_array($filters['direction'], ['in', 'out'], true)) {
            $where[] = 'p.direction = :d';
            $params['d'] = $filters['direction'];
        }
        if (!empty($filters['from'])) {
            $where[] = 'p.paid_on >= :f';
            $params['f'] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[] = 'p.paid_on <= :t';
            $params['t'] = $filters['to'];
        }
        return App::get(ClientService::class)->hydrateAll(App::db()->fetchAll(
            'SELECT p.*, i.invoice_number, c.name AS client_name, c.company AS client_company, pe.name AS payee_name FROM payments p
             LEFT JOIN invoices i ON i.id = p.invoice_id
             LEFT JOIN clients c ON c.id = COALESCE(p.client_id, i.client_id)
             LEFT JOIN payees pe ON pe.id = p.payee_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY p.paid_on DESC, p.id DESC LIMIT 300',
            $params
        ));
    }
}
