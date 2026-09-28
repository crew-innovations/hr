<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use Closure;

final class AuthMiddleware implements Middleware
{
    public function handle(Request $request, Closure $next, ?string $argument = null): Response
    {
        if (!App::auth()->check()) {
            if ($request->wantsJson()) {
                throw new HttpException(401);
            }
            if ($request->method() === 'GET') {
                Session::put('_intended', $request->path());
            }
            return Response::redirect('/login');
        }
        $user = App::auth()->user();
        if (!empty($user['must_change_password']) && !in_array($request->path(), ['/password/change', '/logout'], true)) {
            if ($request->wantsJson()) {
                throw new HttpException(403, 'Choose a new password first.');
            }
            return Response::redirect('/password/change');
        }
        return $next($request);
    }
}
