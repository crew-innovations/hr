<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use Closure;

/** Employee self-service: portal enabled + user linked to an employee record. */
final class PortalMiddleware implements Middleware
{
    public function handle(Request $request, Closure $next, ?string $argument = null): Response
    {
        if (!App::settings()->bool('employee_portal_enabled')) {
            throw new HttpException(404);
        }
        if (App::auth()->employeeId() === null || !App::auth()->can('portal.access')) {
            throw new HttpException(403, 'Your account is not linked to an employee profile.');
        }
        return $next($request);
    }
}
