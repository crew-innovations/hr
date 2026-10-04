<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Services\ShiftService;

/** HR: named work shifts (custom hours, overnight, weekly off, tracked hours). */
final class ShiftController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->view('shifts/index', [
            'title' => 'Shifts',
            'items' => App::get(ShiftService::class)->all(),
            'edit' => $request->query('edit') ? App::get(ShiftService::class)->find((int) $request->query('edit')) : null,
        ]);
    }

    public function store(Request $request): Response
    {
        App::get(ShiftService::class)->save($request->all(), null, $this->userId());
        return $this->redirect('/shifts', 'Shift saved.');
    }

    public function update(Request $request, string $id): Response
    {
        App::get(ShiftService::class)->save($request->all(), $this->intParam($id), $this->userId());
        return $this->redirect('/shifts', 'Shift updated.');
    }

    public function delete(Request $request, string $id): Response
    {
        App::get(ShiftService::class)->delete($this->intParam($id), $this->userId());
        return $this->redirect('/shifts', 'Shift deleted. Employees on it are back on the company default hours.');
    }
}
