<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Logger;

/**
 * Base (reporting) currency and exchange rates. A payment stores its own currency and a
 * "rate to base" (1 unit of the payment currency = N units of the base currency), so every
 * total can be shown in the base currency while the original is kept on record.
 *
 * Rates are fetched from a free, no-key provider (Frankfurter / ECB) and cached per day in
 * currency_rates. A rate typed by hand always wins; if the provider cannot be reached the
 * caller is told to enter the rate.
 */
class CurrencyService
{
    /** @var array<string,float> in-request cache of base->quote lookups */
    private array $memo = [];

    public function base(): string
    {
        $c = strtoupper(trim((string) App::settings()->get('base_currency', 'PKR')));
        return preg_match('/^[A-Z]{3}$/', $c) ? $c : 'PKR';
    }

    /** The currency incoming money is kept in (e.g. AED — the UAE account). Incoming converts to this. */
    public function incomingCurrency(): string
    {
        $c = strtoupper(trim((string) App::settings()->get('incoming_currency', 'AED')));
        return preg_match('/^[A-Z]{3}$/', $c) ? $c : 'AED';
    }

    /** The currency a payment converts to, by direction: incoming -> incoming currency, outgoing -> home. */
    public function targetFor(string $direction): string
    {
        return $direction === 'in' ? $this->incomingCurrency() : $this->base();
    }

    public function autoFetch(): bool
    {
        return App::settings()->bool('fx_auto');
    }

    /** Normalise a user-supplied code, or '' if it is not a 3-letter code. */
    public function normalise(string $code): string
    {
        $code = strtoupper(trim($code));
        return preg_match('/^[A-Z]{3}$/', $code) ? $code : '';
    }

    /**
     * How many base-currency units 1 unit of $currency is worth.
     *  - the base currency is always 1.0
     *  - a cached rate for today is used when present
     *  - otherwise, when auto-fetch is on, the provider is queried and the result cached
     * Returns null when no rate is known and none could be fetched (the caller must ask for one).
     */
    public function rateToBase(string $currency, ?string $onDate = null): ?float
    {
        return $this->rateTo($currency, $this->base(), $onDate);
    }

    /** How many incoming-currency units 1 unit of $currency is worth (for incoming payments). */
    public function rateToIncoming(string $currency, ?string $onDate = null): ?float
    {
        return $this->rateTo($currency, $this->incomingCurrency(), $onDate);
    }

    /** Generic: how many $target units 1 unit of $currency is worth. */
    public function rateTo(string $currency, string $target, ?string $onDate = null): ?float
    {
        $currency = $this->normalise($currency);
        $base = $this->normalise($target) ?: $this->base();
        if ($currency === '' || $currency === $base) {
            return 1.0;
        }
        $date = $onDate ?: date('Y-m-d');
        $key = $base . ':' . $currency . ':' . $date;
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $cached = App::db()->fetchValue(
            'SELECT rate FROM currency_rates WHERE base = :b AND quote = :q AND as_of = :d',
            ['b' => $base, 'q' => $currency, 'd' => $date]
        );
        if ($cached !== null) {
            return $this->memo[$key] = (float) $cached;
        }
        // fall back to the most recent cached rate we have, even if it is from an earlier day
        $recent = App::db()->fetchValue(
            'SELECT rate FROM currency_rates WHERE base = :b AND quote = :q ORDER BY as_of DESC LIMIT 1',
            ['b' => $base, 'q' => $currency]
        );
        if ($this->autoFetch()) {
            $fetched = $this->fetchAndCache($currency, $base, $date);
            if ($fetched !== null) {
                return $this->memo[$key] = $fetched;
            }
        }
        return $recent !== null ? $this->memo[$key] = (float) $recent : null;
    }

    /** Converts an amount in $currency to the base currency using $rate (or the known rate). */
    public function toBase(float $amount, string $currency, ?float $rate = null): ?float
    {
        $rate ??= $this->rateToBase($currency);
        return $rate === null ? null : round($amount * $rate, 2);
    }

    /** Converts an amount in $currency to the incoming currency (e.g. AED) for incoming money. */
    public function toIncoming(float $amount, string $currency, ?float $rate = null): ?float
    {
        $rate ??= $this->rateToIncoming($currency);
        return $rate === null ? null : round($amount * $rate, 2);
    }

    /**
     * Fetches "1 $currency = X $base" from the provider and caches it. Returns null on any failure
     * (no network, provider down, unknown currency) so the module keeps working with manual rates.
     */
    public function fetchAndCache(string $currency, ?string $base = null, ?string $date = null): ?float
    {
        $base ??= $this->base();
        $currency = $this->normalise($currency);
        if ($currency === '' || $currency === $base) {
            return $currency === $base ? 1.0 : null;
        }
        $urlBase = rtrim((string) App::settings()->get('fx_provider_url', 'https://api.frankfurter.app'), '/');
        $url = $urlBase . '/latest?from=' . $currency . '&to=' . $base;
        try {
            $rate = $this->fetchJsonRate($url, $base);
        } catch (\Throwable $e) {
            Logger::warning('Exchange rate fetch failed', ['currency' => $currency, 'base' => $base, 'error' => $e->getMessage()]);
            return null;
        }
        if ($rate === null || $rate <= 0) {
            return null;
        }
        App::db()->query(
            'INSERT INTO currency_rates (base, quote, rate, as_of, fetched_at) VALUES (:b, :q, :r, :d, NOW())
             ON DUPLICATE KEY UPDATE rate = VALUES(rate), fetched_at = NOW()',
            ['b' => $base, 'q' => $currency, 'r' => number_format($rate, 8, '.', ''), 'd' => $date ?: date('Y-m-d')]
        );
        return $rate;
    }

    /** @return float|null the "to base" rate from the provider's JSON, or null */
    protected function fetchJsonRate(string $url, string $base): ?float
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($body) || $status >= 400) {
            return null;
        }
        $data = json_decode($body, true);
        $rate = $data['rates'][$base] ?? null;
        return is_numeric($rate) ? (float) $rate : null;
    }

    /** A short, fixed list of common codes for dropdowns (plus whatever base is set). */
    public function common(): array
    {
        $list = ['PKR', 'USD', 'EUR', 'GBP', 'AED', 'SAR', 'CAD', 'AUD', 'NZD', 'INR', 'CNY'];
        array_unshift($list, $this->base(), $this->incomingCurrency());
        return array_values(array_unique($list));
    }

    public function format(float $amount, string $currency): string
    {
        return $this->normalise($currency) . ' ' . number_format($amount, 2);
    }
}
