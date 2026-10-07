<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\AgentTokenService;
use Closure;

/**
 * Authenticates the Crew Tracker desktop app with a per-employee agent token sent
 * as "Authorization: Bearer <token>" or "X-Agent-Token: <token>". On success the
 * resolved employee id is put on the request as "_agent_employee_id".
 */
final class AgentTokenMiddleware implements Middleware
{
    public function handle(Request $request, Closure $next, ?string $argument = null): Response
    {
        $token = $request->header('X-Agent-Token');
        $authorization = $request->header('Authorization') ?? '';
        if (($token === null || $token === '') && str_starts_with($authorization, 'Bearer ')) {
            $token = trim(substr($authorization, 7));
        }
        if (!$token) {
            throw new HttpException(401, 'Tracker token required.');
        }
        $agent = App::get(AgentTokenService::class)->verify(
            $token,
            $request->ip(),
            is_string($request->header('X-Agent-Platform')) ? $request->header('X-Agent-Platform') : null,
            is_string($request->header('X-Agent-Version')) ? $request->header('X-Agent-Version') : null,
        );
        if ($agent === null) {
            throw new HttpException(401, 'Invalid or revoked tracker token.');
        }
        $request->params['_agent_employee_id'] = (string) $agent['employee_id'];
        $request->params['_agent_id'] = (string) $agent['id'];
        return $next($request);
    }
}
