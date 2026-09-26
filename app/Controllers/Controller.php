<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;

abstract class Controller
{
    protected function db(): Database
    {
        return App::db();
    }

    /** @param array<string,mixed> $data */
    protected function view(string $template, array $data = [], ?string $layout = 'layouts/app'): Response
    {
        return Response::html(View::render($template, $data, $layout));
    }

    protected function redirect(string $url, ?string $success = null): Response
    {
        if ($success !== null) {
            Session::flash('success', $success);
        }
        return Response::redirect($url);
    }

    protected function back(Request $request, ?string $success = null, string $fallback = '/'): Response
    {
        $referer = $request->header('Referer');
        $host = $request->header('Host');
        $url = ($referer && $host && parse_url($referer, PHP_URL_HOST) === parse_url('//' . $host, PHP_URL_HOST)) ? $referer : $fallback;
        return $this->redirect($url, $success);
    }

    protected function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status);
    }

    protected function authorize(string $permission): void
    {
        if (!App::auth()->can($permission)) {
            throw new HttpException(403);
        }
    }

    /**
     * @param array<string,string> $rules
     * @param array<string,string> $labels
     * @return array<string,mixed>
     */
    protected function validate(Request $request, array $rules, array $labels = []): array
    {
        return Validator::validate($request->all(), $rules, $labels);
    }

    protected function userId(): ?int
    {
        return App::auth()->id();
    }

    protected function findOrFail(string $sql, array $params): array
    {
        $row = $this->db()->fetch($sql, $params);
        if ($row === null) {
            throw new HttpException(404);
        }
        return $row;
    }

    protected function intParam(string $value): int
    {
        if (!ctype_digit($value)) {
            throw new HttpException(404);
        }
        return (int) $value;
    }
}
