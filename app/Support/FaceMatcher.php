<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Face descriptors are 128-dimensional vectors produced in the browser by
 * face-api (FaceNet-style embedding). Two photos of the same person are
 * typically closer than ~0.5 (Euclidean distance); the comparison and the
 * threshold are applied on the server.
 */
final class FaceMatcher
{
    public const DIMENSIONS = 128;

    /** @return list<float> */
    public static function parse(mixed $input): array
    {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (!is_array($input) || count($input) !== self::DIMENSIONS) {
            throw new InvalidArgumentException('Invalid face data.');
        }
        $out = [];
        foreach (array_values($input) as $v) {
            if (!is_numeric($v) || !is_finite((float) $v) || abs((float) $v) > 2) {
                throw new InvalidArgumentException('Invalid face data.');
            }
            $out[] = (float) $v;
        }
        // an all-zero / constant vector is not a real face embedding
        if (max($out) - min($out) < 0.01) {
            throw new InvalidArgumentException('Invalid face data.');
        }
        return $out;
    }

    /** @param list<float> $a @param list<float> $b */
    public static function distance(array $a, array $b): float
    {
        $sum = 0.0;
        for ($i = 0; $i < self::DIMENSIONS; $i++) {
            $d = $a[$i] - $b[$i];
            $sum += $d * $d;
        }
        return sqrt($sum);
    }

    /** @param list<float> $descriptor */
    public static function encode(array $descriptor): string
    {
        return (string) json_encode(array_map(fn ($v) => round($v, 6), $descriptor));
    }
}
