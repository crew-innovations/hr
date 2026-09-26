<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\CalendarService;
use App\Services\PayrollLockService;

final class HolidayController extends Controller
{
    public function index(Request $request): Response
    {
        $year = (int) ($request->query('year') ?: date('Y'));
        $year = max(2000, min(2100, $year));
        $holidays = $this->db()->fetchAll('SELECT * FROM holidays WHERE YEAR(holiday_date) = :y ORDER BY holiday_date', ['y' => $year]);
        return $this->view('holidays/index', ['title' => 'Public holidays', 'holidays' => $holidays, 'year' => $year]);
    }

    public function store(Request $request): Response
    {
        $data = $this->validate($request, ['holiday_date' => 'required|date', 'name' => 'required|max:150']);
        App::get(PayrollLockService::class)->assertDateUnlocked($data['holiday_date']);
        if ($this->db()->fetchValue('SELECT id FROM holidays WHERE holiday_date = :d', ['d' => $data['holiday_date']])) {
            throw new ValidationException(['holiday_date' => 'A holiday already exists on this date.']);
        }
        $id = $this->db()->insert('holidays', $data);
        App::get(CalendarService::class)->flush();
        App::get(PayrollLockService::class)->markDirty(substr($data['holiday_date'], 0, 7));
        App::audit()->log('holiday.created', 'holiday', $id, "Holiday {$data['name']} on " . format_date($data['holiday_date']), null, $data);
        return $this->redirect('/holidays?year=' . substr($data['holiday_date'], 0, 4), 'Holiday added.');
    }

    public function destroy(Request $request, string $id): Response
    {
        $holiday = $this->findOrFail('SELECT * FROM holidays WHERE id = :id', ['id' => $this->intParam($id)]);
        App::get(PayrollLockService::class)->assertDateUnlocked($holiday['holiday_date']);
        $this->db()->delete('holidays', ['id' => $holiday['id']]);
        App::get(PayrollLockService::class)->markDirty(substr($holiday['holiday_date'], 0, 7));
        App::audit()->log('holiday.deleted', 'holiday', $holiday['id'], "Holiday {$holiday['name']} removed", $holiday, null);
        return $this->redirect('/holidays?year=' . substr($holiday['holiday_date'], 0, 4), 'Holiday removed.');
    }
}
