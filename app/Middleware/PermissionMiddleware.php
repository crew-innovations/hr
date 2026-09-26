<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use Closure;

/** "can:payroll.view" or "can:payroll.view|payroll.calculate" (any of). */
final class PermissionMiddleware implements Middleware
{
    public function handle(Request $request, Closure $next, ?string $argument = null): Response
    {
        foreach (explode('|', (string) $argument) as $permission) {
            if (App::auth()->can($permission)) {
                return $next($request);
            }
        }
        throw new HttpException(403);
    }
}
