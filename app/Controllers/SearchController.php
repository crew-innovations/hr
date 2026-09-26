<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Services\EmployeeService;

final class SearchController extends Controller
{
    public function index(Request $request): Response
    {
        $q = mb_substr((string) $request->query('q', ''), 0, 100);
        $result = $q === '' ? ['rows' => [], 'total' => 0] : App::get(EmployeeService::class)->search(['search' => $q], 1, 50);
        if ($result['total'] === 1) {
            return $this->redirect('/employees/' . $result['rows'][0]['id']);
        }
        return $this->redirect('/employees?' . http_build_query(['search' => $q]));
    }
}
