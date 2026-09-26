<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use Closure;

final class GuestMiddleware implements Middleware
{
    public function handle(Request $request, Closure $next, ?string $argument = null): Response
    {
        if (App::auth()->check()) {
            return Response::redirect(App::auth()->can('dashboard.view') ? '/' : '/portal');
        }
        return $next($request);
    }
}
