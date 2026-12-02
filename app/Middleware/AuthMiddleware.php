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
        // Finance holds secret money/client data, so its 2FA unlock lasts only while you stay in the
        // finance area. Visiting any other page (e.g. Attendance) re-locks it, so returning to finance
        // asks for the authenticator code again.
        $path = $request->path();
        if ($path !== '/finance' && !str_starts_with($path, '/finance/')) {
            Session::forget(\App\Controllers\FinanceController::SESSION_2FA);
            Session::forget(\App\Controllers\FinanceController::SESSION_2FA_AT);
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
