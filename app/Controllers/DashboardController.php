<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Services\DashboardService;

final class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        if (!App::auth()->can('dashboard.view')) {
            return App::auth()->can('portal.access') ? $this->redirect('/portal') : $this->view('dashboard/none', ['title' => 'Welcome']);
        }
        return $this->view('dashboard/index', ['title' => 'Dashboard', 's' => App::get(DashboardService::class)->stats()]);
    }
}
