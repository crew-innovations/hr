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
        // Until onboarding is complete, only the profile steps are available.
        $employee = App::db()->fetch('SELECT id, profile_status, joining_date FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => App::auth()->employeeId()]);
        if ($employee !== null && \App\Services\OnboardingService::stage($employee) !== 'active' && !$this->allowedWhileLocked($request->path())) {
            if ($request->method() === 'GET' && !$request->wantsJson()) {
                return Response::redirect('/portal/profile');
            }
            throw new HttpException(403, 'Complete your profile first. The rest of the app unlocks after HR approves it.');
        }
        return $next($request);
    }

    private function allowedWhileLocked(string $path): bool
    {
        return $path === '/portal/profile' || $path === '/portal/photo'
            || str_starts_with($path, '/portal/profile/') || str_starts_with($path, '/portal/documents');
    }
}
