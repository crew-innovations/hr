<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\ApiKeyService;
use Closure;

/**
 * Authenticates machine clients (biometric devices, sync agents) with an API
 * key sent as "Authorization: Bearer <key>" or "X-API-Key: <key>".
 * "api:attendance:write" requires that scope.
 */
final class ApiKeyMiddleware implements Middleware
{
    public function handle(Request $request, Closure $next, ?string $argument = null): Response
    {
        $key = $request->header('X-API-Key');
        $authorization = $request->header('Authorization') ?? '';
        if (($key === null || $key === '') && str_starts_with($authorization, 'Bearer ')) {
            $key = trim(substr($authorization, 7));
        }
        if (!$key) {
            throw new HttpException(401, 'API key required.');
        }
        $apiKey = App::get(ApiKeyService::class)->verify($key, $request->ip());
        if ($apiKey === null) {
            throw new HttpException(401, 'Invalid or revoked API key.');
        }
        if ($argument !== null && $argument !== '' && !in_array($argument, $apiKey['scopes_list'], true) && !in_array('*', $apiKey['scopes_list'], true)) {
            throw new HttpException(403, 'API key does not have the required scope.');
        }
        $request->params['_api_key_id'] = (string) $apiKey['id'];
        $request->params['_api_device_id'] = (string) ($apiKey['device_id'] ?? '');
        return $next($request);
    }
}
