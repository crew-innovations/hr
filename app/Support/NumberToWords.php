<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Converts an amount in minor units to words for payslips, e.g.
 * 3692308 -> "Thirty-Six Thousand Nine Hundred Twenty-Three Rupees and Eight Paisa Only".
 * Supports the international (million) and South Asian (lakh/crore) systems.
 */
final class NumberToWords
{
    private const ONES = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
        'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    private const TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    public static function amount(int $minor, string $major = 'Rupees', string $minorName = 'Paisa', string $system = 'south_asian'): string
    {
        $negative = $minor < 0;
        $minor = abs($minor);
        $whole = intdiv($minor, 100);
        $fraction = $minor % 100;
        $words = self::convert($whole, $system) . ' ' . $major;
        if ($fraction > 0) {
            $words .= ' and ' . self::convert($fraction, $system) . ' ' . $minorName;
        }
        return ($negative ? 'Minus ' : '') . $words . ' Only';
    }

    public static function convert(int $number, string $system = 'south_asian'): string
    {
        if ($number === 0) {
            return 'Zero';
        }
        return trim($system === 'international' ? self::international($number) : self::southAsian($number));
    }

    private static function belowThousand(int $n): string
    {
        $parts = [];
        if ($n >= 100) {
            $parts[] = self::ONES[intdiv($n, 100)] . ' Hundred';
            $n %= 100;
        }
        if ($n >= 20) {
            $parts[] = self::TENS[intdiv($n, 10)] . ($n % 10 ? '-' . self::ONES[$n % 10] : '');
        } elseif ($n > 0) {
            $parts[] = self::ONES[$n];
        }
        return implode(' ', $parts);
    }

    private static function international(int $n): string
    {
        $scales = [1_000_000_000_000 => 'Trillion', 1_000_000_000 => 'Billion', 1_000_000 => 'Million', 1_000 => 'Thousand'];
        $parts = [];
        foreach ($scales as $value => $name) {
            if ($n >= $value) {
                $parts[] = self::international(intdiv($n, $value)) . ' ' . $name;
                $n %= $value;
            }
        }
        if ($n > 0) {
            $parts[] = self::belowThousand($n);
        }
        return implode(' ', $parts);
    }

    private static function southAsian(int $n): string
    {
        $scales = [10_000_000 => 'Crore', 100_000 => 'Lakh', 1_000 => 'Thousand'];
        $parts = [];
        foreach ($scales as $value => $name) {
            if ($n >= $value) {
                $parts[] = self::southAsian(intdiv($n, $value)) . ' ' . $name;
                $n %= $value;
            }
        }
        if ($n > 0) {
            $parts[] = self::belowThousand($n);
        }
        return implode(' ', $parts);
    }
}
