<?php

declare(strict_types=1);

namespace App\Core;

use App\Exceptions\BusinessRuleException;
use App\Middleware;
use Throwable;

/**
 * HTTP kernel: routing, middleware pipeline, error handling and security headers.
 */
final class Kernel
{
    /** @var array<string,class-string<Middleware\Middleware>> */
    private const MIDDLEWARE = [
        'auth' => Middleware\AuthMiddleware::class,
        'guest' => Middleware\GuestMiddleware::class,
        'csrf' => Middleware\CsrfMiddleware::class,
        'can' => Middleware\PermissionMiddleware::class,
        'portal' => Middleware\PortalMiddleware::class,
        'throttle' => Middleware\ThrottleMiddleware::class,
        'api' => Middleware\ApiKeyMiddleware::class,
        'agent' => Middleware\AgentTokenMiddleware::class,
    ];

    public function __construct(private Router $router)
    {
    }

    public function handle(Request $request): Response
    {
        App::setRequest($request);
        try {
            $isApi = str_starts_with($request->path(), '/api/');
            $isInstaller = str_starts_with($request->path(), '/install');
            if (!App::isInstalled() && !$isInstaller) {
                return $this->secure(Response::redirect('/install'), $request);
            }
            if (!$isApi) {
                Session::start($request);
                View::share('csrfToken', Csrf::token());
                [$old, $errors] = Session::pullOldInput();
                View::share('old', $old);
                View::share('errors', $errors);
            }
            $route = $this->router->match($request->method(), $request->path());
            $request->params = $route['params'];
            $response = $this->pipeline($route['middleware'], $route['handler'], $request);
        } catch (Throwable $e) {
            $response = $this->renderException($e, $request);
        }
        return $this->secure($response, $request);
    }

    /**
     * @param list<string> $middleware
     * @param array{0:class-string,1:string}|callable $handler
     */
    private function pipeline(array $middleware, array|callable $handler, Request $request): Response
    {
        $core = function (Request $request) use ($handler): Response {
            if (is_array($handler)) {
                [$class, $method] = $handler;
                $controller = new $class();
                $result = $controller->$method($request, ...array_values($request->params));
            } else {
                $result = $handler($request);
            }
            return $result instanceof Response ? $result : Response::html((string) $result);
        };
        $next = $core;
        foreach (array_reverse($middleware) as $definition) {
            [$name, $argument] = array_pad(explode(':', $definition, 2), 2, null);
            $class = self::MIDDLEWARE[$name] ?? throw new \RuntimeException("Unknown middleware [$name].");
            $next = static fn (Request $r): Response => (new $class())->handle($r, $next, $argument);
        }
        return $next($request);
    }

    private function renderException(Throwable $e, Request $request): Response
    {
        if ($e instanceof ValidationException) {
            if ($request->wantsJson()) {
                return Response::json(['message' => $e->getMessage(), 'errors' => $e->errors], 422);
            }
            Session::flashInput($request->all(), $e->errors);
            Session::flash('error', $e->getMessage() === 'Please correct the highlighted fields.' || count($e->errors) > 1
                ? 'Please correct the highlighted fields.' : $e->getMessage());
            return Response::redirect($this->backUrl($request));
        }
        if ($e instanceof BusinessRuleException) {
            if ($request->wantsJson()) {
                return Response::json(['message' => $e->getMessage()], 409);
            }
            Session::flashInput($request->all());
            Session::flash('error', $e->getMessage());
            return Response::redirect($this->backUrl($request));
        }
        $status = $e instanceof HttpException ? $e->status : 500;
        if ($status === 500) {
            Logger::exception($e, ['url' => $request->path(), 'method' => $request->method()]);
            App::get(\App\Services\SlackService::class)->systemError(get_class($e) . ' at ' . $request->method() . ' ' . $request->path());
        }
        $message = $e instanceof HttpException ? $e->getMessage() : HttpException::defaultMessage(500);
        if ($request->wantsJson()) {
            $payload = ['message' => $message];
            if (App::debug() && $status === 500) {
                $payload['exception'] = get_class($e) . ': ' . $e->getMessage();
            }
            return Response::json($payload, $status);
        }
        if ($status === 419) {
            Session::flash('error', $message);
            return Response::redirect($this->backUrl($request));
        }
        try {
            $html = View::render('errors/error', [
                'status' => $status,
                'message' => $message,
                'debug' => App::debug() && $status === 500 ? $e : null,
                'title' => 'Error ' . $status,
            ], 'layouts/minimal');
        } catch (Throwable) {
            $html = '<!doctype html><title>Error</title><p>' . e($message) . '</p>';
        }
        return Response::html($html, $status);
    }

    private function backUrl(Request $request): string
    {
        $referer = $request->header('Referer');
        $host = $request->header('Host');
        if ($referer && $host && parse_url($referer, PHP_URL_HOST) === parse_url('//' . $host, PHP_URL_HOST)) {
            return $referer;
        }
        return '/';
    }

    private function secure(Response $response, Request $request): Response
    {
        $response
            ->withHeader('X-Frame-Options', 'SAMEORIGIN')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Permissions-Policy', 'camera=(self), microphone=(), geolocation=(self), display-capture=(self), idle-detection=(self)')
            ->withHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->withHeader(
                'Content-Security-Policy',
                "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
                . "img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'self'; "
                . "base-uri 'self'; form-action 'self'; object-src 'none'"
            );
        if ($request->isSecure()) {
            $response->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        if ($response->header('Cache-Control') === null && !str_starts_with($request->path(), '/assets')) {
            $response->withHeader('Cache-Control', 'no-store, private');
        }
        return $response;
    }
}
