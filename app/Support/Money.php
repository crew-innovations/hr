<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Exact money arithmetic in minor units (paisa / cents) using PHP integers.
 *
 * DECIMAL(12,2) values arrive from MySQL as strings ("40000.00") and are
 * converted with toMinor() — floats are never used for salary maths.
 * Division is only done through divRound(), which rounds half away from zero
 * exactly once, at the point the value becomes money.
 */
final class Money
{
    public static function toMinor(string|int|float|null $amount): int
    {
        if ($amount === null || $amount === '') {
            return 0;
        }
        if (is_int($amount)) {
            return $amount * 100;
        }
        if (is_float($amount)) {
            // Only for values that already are 2dp decimals (e.g. user input parsed elsewhere)
            $amount = number_format($amount, 2, '.', '');
        }
        $amount = str_replace([',', ' '], '', trim($amount));
        if (!preg_match('/^(-)?(\d+)(?:\.(\d+))?$/', $amount, $m)) {
            throw new InvalidArgumentException("Invalid money amount [$amount].");
        }
        $negative = $m[1] === '-';
        $whole = (int) $m[2];
        $fraction = $m[3] ?? '';
        $cents = (int) str_pad(substr($fraction, 0, 2), 2, '0');
        // round half-up on the third decimal if present
        if (strlen($fraction) > 2 && (int) $fraction[2] >= 5) {
            $cents++;
        }
        $minor = $whole * 100 + $cents;
        return $negative ? -$minor : $minor;
    }

    /** Minor units -> DECIMAL string, e.g. 3692308 -> "36923.08". */
    public static function fromMinor(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);
        return $sign . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Integer division rounded half away from zero. */
    public static function divRound(int $numerator, int $denominator): int
    {
        if ($denominator === 0) {
            throw new InvalidArgumentException('Division by zero.');
        }
        if ($denominator < 0) {
            $numerator = -$numerator;
            $denominator = -$denominator;
        }
        $negative = $numerator < 0;
        $abs = abs($numerator);
        $q = intdiv($abs, $denominator);
        $r = $abs % $denominator;
        if ($r * 2 >= $denominator) {
            $q++;
        }
        return $negative ? -$q : $q;
    }

    /** (amount * multiplier / divisor) with a single rounding step. */
    public static function mulDiv(int $amount, int $multiplier, int $divisor): int
    {
        return self::divRound($amount * $multiplier, $divisor);
    }

    public static function roundTo(int $minor, int $unitMinor): int
    {
        if ($unitMinor <= 1) {
            return $minor;
        }
        return self::divRound($minor, $unitMinor) * $unitMinor;
    }

    /** Human formatting, e.g. "Rs. 36,923.08". */
    public static function format(int $minor, ?string $symbol = null, bool $decimals = true): string
    {
        $symbol ??= currency_symbol();
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);
        $number = number_format(intdiv($abs, 100));
        if ($decimals) {
            $number .= '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
        }
        return trim($sign . $symbol . ' ' . $number);
    }

    /** Formats a DECIMAL string from the database. */
    public static function formatDecimal(string|int|float|null $amount, ?string $symbol = null): string
    {
        return self::format(self::toMinor($amount), $symbol);
    }
}
