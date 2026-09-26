<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Fixed-window rate limiter stored in MySQL (works on any shared host).
 */
final class RateLimiter
{
    public static function hit(string $key, int $max, int $windowSeconds): bool
    {
        $db = App::db();
        $key = substr(hash('sha256', $key), 0, 64);
        $now = date('Y-m-d H:i:s');
        $windowStart = date('Y-m-d H:i:s', time() - $windowSeconds);
        $db->query(
            'INSERT INTO rate_limits (rate_key, hits, window_start) VALUES (:k, 1, :now)
             ON DUPLICATE KEY UPDATE
                hits = IF(window_start < :ws, 1, hits + 1),
                window_start = IF(window_start < :ws2, :now2, window_start)',
            ['k' => $key, 'now' => $now, 'ws' => $windowStart, 'ws2' => $windowStart, 'now2' => $now]
        );
        $hits = (int) $db->fetchValue('SELECT hits FROM rate_limits WHERE rate_key = :k', ['k' => $key]);
        if (random_int(1, 200) === 1) {
            $db->query('DELETE FROM rate_limits WHERE window_start < :old', ['old' => date('Y-m-d H:i:s', time() - 86400)]);
        }
        return $hits <= $max;
    }
}
