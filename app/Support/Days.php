<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Day quantities (leave, unpaid days, working days) are always multiples of
 * 0.5. Internally they are integers counting half-days: 1.5 days == 3.
 */
final class Days
{
    public static function toHalves(string|int|float|null $days): int
    {
        if ($days === null || $days === '') {
            return 0;
        }
        if (is_int($days)) {
            return $days * 2;
        }
        $str = is_float($days) ? rtrim(rtrim(number_format($days, 4, '.', ''), '0'), '.') : trim($days);
        if (!preg_match('/^(-)?(\d+)(?:\.(\d+))?$/', $str, $m)) {
            throw new InvalidArgumentException("Invalid day quantity [$str].");
        }
        $fraction = rtrim($m[3] ?? '', '0');
        if ($fraction !== '' && $fraction !== '5') {
            throw new InvalidArgumentException("Day quantities must be in 0.5 steps, got [$str].");
        }
        $halves = ((int) $m[2]) * 2 + ($fraction === '5' ? 1 : 0);
        return $m[1] === '-' ? -$halves : $halves;
    }

    /** 3 -> "1.5", 4 -> "2.0" (DECIMAL(5,1) compatible). */
    public static function fromHalves(int $halves): string
    {
        $sign = $halves < 0 ? '-' : '';
        $abs = abs($halves);
        return $sign . intdiv($abs, 2) . ($abs % 2 ? '.5' : '.0');
    }

    /** Display: 4 -> "2", 3 -> "1.5". */
    public static function format(string|int|float|null $days): string
    {
        $halves = is_int($days) ? $days * 2 : self::toHalves($days);
        $sign = $halves < 0 ? '-' : '';
        $abs = abs($halves);
        return $sign . intdiv($abs, 2) . ($abs % 2 ? '.5' : '');
    }
}
