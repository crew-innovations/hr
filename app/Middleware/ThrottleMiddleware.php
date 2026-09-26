<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\RateLimiter;
use Closure;

/** "throttle:60,1" => 60 requests per 1 minute per IP + route. */
final class ThrottleMiddleware implements Middleware
{
    public function handle(Request $request, Closure $next, ?string $argument = null): Response
    {
        [$max, $minutes] = array_map('intval', array_pad(explode(',', (string) $argument), 2, 1)) + [60, 1];
        $key = 'throttle:' . $request->ip() . ':' . $request->method() . ':' . $request->path();
        if (!RateLimiter::hit($key, max(1, $max), max(1, $minutes) * 60)) {
            throw new HttpException(429);
        }
        return $next($request);
    }
}
