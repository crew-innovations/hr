<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;

/**
 * Serves private uploads after authorisation (files live outside the web root).
 */
final class FileController extends Controller
{
    public function logo(Request $request): Response
    {
        $custom = App::isInstalled() ? (string) App::settings()->get('company_logo', '') : '';
        $path = $custom !== '' ? storage_path('uploads/company/' . basename($custom)) : '';
        if ($path === '' || !is_file($path)) {
            $path = base_path('public/assets/img/logo.png');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'image/png';
        return Response::download($path, 'logo', $mime, true)->withHeader('Cache-Control', 'public, max-age=3600');
    }

    public function photo(Request $request, string $id): Response
    {
        $name = $this->db()->fetchValue('SELECT photo_path FROM employees WHERE id = :id', ['id' => $this->intParam($id)]);
        $path = $name ? storage_path('uploads/photos/' . basename((string) $name)) : '';
        if ($path === '' || !is_file($path)) {
            throw new HttpException(404);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'image/jpeg';
        return Response::download($path, 'photo', $mime, true)->withHeader('Cache-Control', 'private, max-age=600');
    }
}
