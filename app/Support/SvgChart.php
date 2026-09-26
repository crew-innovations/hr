<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Tiny server-side SVG charts (no JS library, no CDN). Marks carry
 * data-tip attributes; app.js shows them as hover tooltips.
 * Colours come from CSS variables (--series-1..4), validated for CVD.
 */
final class SvgChart
{
    /**
     * Stacked vertical bars.
     *
     * @param list<string> $labels
     * @param list<array{name:string,var:string,values:list<int|float>}> $series
     */
    public static function stackedBars(array $labels, array $series, int $height = 240, string $unit = '', int $width = 720): string
    {
        $n = count($labels);
        if ($n === 0) {
            return '';
        }
        $padL = 34; $padR = 8; $padT = 10; $padB = 26;
        $plotW = $width - $padL - $padR;
        $plotH = $height - $padT - $padB;
        $totals = array_fill(0, $n, 0);
        foreach ($series as $s) {
            foreach ($s['values'] as $i => $v) {
                $totals[$i] += $v;
            }
        }
        $max = self::niceMax(max($totals ?: [0]));
        $slot = $plotW / $n;
        $barW = max(6, min(34, $slot * 0.62));
        $svg = self::open($width, $height);
        $svg .= self::gridY($max, $padL, $padT, $plotW, $plotH);
        foreach ($labels as $i => $label) {
            $x = $padL + $slot * $i + ($slot - $barW) / 2;
            $y = $padT + $plotH;
            $segments = [];
            foreach ($series as $s) {
                $v = $s['values'][$i] ?? 0;
                if ($v <= 0) {
                    continue;
                }
                $segments[] = [$s, $v, $plotH * $v / $max];
            }
            $tip = $label . ' — ' . implode(', ', array_map(fn ($s) => $s['name'] . ': ' . ($s['values'][$i] ?? 0) . $unit, $series));
            foreach ($segments as $k => [$s, $v, $h]) {
                $isTop = $k === count($segments) - 1;
                $gap = $k > 0 ? 2 : 0; // 2px surface gap between stacked fills
                $y -= $h;
                $svg .= self::bar($x, $y + $gap, $barW, max(0, $h - $gap), $s['var'], $isTop, $tip);
            }
            if (!$segments) {
                $svg .= sprintf('<rect x="%.1f" y="%.1f" width="%.1f" height="%.1f" fill="transparent" data-tip="%s"/>', $x, $padT, $barW, $plotH, e($tip));
            }
            if ($n <= 16 || $i % 2 === 0) {
                $svg .= sprintf('<text x="%.1f" y="%d" text-anchor="middle" class="ax">%s</text>', $x + $barW / 2, $height - 8, e($label));
            }
        }
        return $svg . '</svg>';
    }

    /**
     * Single-series vertical bars.
     *
     * @param list<string> $labels
     * @param list<float> $values
     * @param list<string> $tips
     */
    public static function bars(array $labels, array $values, array $tips, int $height = 220, int $width = 400): string
    {
        return self::replaceTips(self::stackedBars($labels, [['name' => '', 'var' => '--series-1', 'values' => $values]], $height, '', $width), $tips);
    }

    private static function replaceTips(string $svg, array $tips): string
    {
        $i = 0;
        return (string) preg_replace_callback('/data-tip="[^"]*"/', function () use (&$i, $tips) {
            return 'data-tip="' . e($tips[$i++] ?? '') . '"';
        }, $svg);
    }

    private static function open(int $w, int $h): string
    {
        return sprintf('<svg class="svg-chart" viewBox="0 0 %d %d" role="img" width="100%%">', $w, $h);
    }

    private static function gridY(float $max, float $padL, float $padT, float $plotW, float $plotH): string
    {
        $out = '';
        for ($t = 0; $t <= 4; $t++) {
            $value = $max * $t / 4;
            $y = $padT + $plotH - $plotH * $t / 4;
            $out .= sprintf('<line x1="%.1f" x2="%.1f" y1="%.1f" y2="%.1f" class="grid%s"/>', $padL, $padL + $plotW, $y, $y, $t === 0 ? ' base' : '');
            $out .= sprintf('<text x="%.1f" y="%.1f" text-anchor="end" class="ax">%s</text>', $padL - 6, $y + 4, e(self::short($value)));
        }
        return $out;
    }

    private static function bar(float $x, float $y, float $w, float $h, string $var, bool $roundTop, string $tip): string
    {
        if ($h <= 0) {
            return '';
        }
        $r = $roundTop ? min(4, $h, $w / 2) : 0;
        $path = sprintf(
            'M%.1f,%.1f v%.1f a%.1f,%.1f 0 0 1 %.1f,%.1f h%.1f a%.1f,%.1f 0 0 1 %.1f,%.1f v%.1f z',
            $x, $y + $h, -($h - $r), $r, $r, $r, -$r, $w - 2 * $r, $r, $r, $r, $r, $h - $r
        );
        return sprintf('<path d="%s" style="fill:var(%s)" class="mark" data-tip="%s"/>', $path, $var, e($tip));
    }

    /** Axis maximum = 4 "nice" steps (1, 2, 5 x 10^n) covering $max. */
    private static function niceMax(float $max): float
    {
        if ($max <= 0) {
            return 4;
        }
        $raw = $max / 4;
        $pow = 10 ** floor(log10($raw));
        foreach ([1, 2, 5, 10] as $m) {
            $step = max(1, $m * $pow);
            if ($step >= $raw) {
                return $step * 4;
            }
        }
        return $max;
    }

    public static function short(float $v): string
    {
        return match (true) {
            $v >= 1_000_000 => rtrim(rtrim(number_format($v / 1_000_000, 1), '0'), '.') . 'M',
            $v >= 1_000 => rtrim(rtrim(number_format($v / 1_000, 1), '0'), '.') . 'k',
            default => rtrim(rtrim(number_format($v, 1), '0'), '.'),
        };
    }
}
