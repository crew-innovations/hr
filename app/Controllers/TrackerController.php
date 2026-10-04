<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\TimeTrackerService;

/** HR: remote workers' tracked time and screenshots; the day's screenshots as a ZIP. */
final class TrackerController extends Controller
{
    private function date(Request $request): string
    {
        $d = $request->query('date');
        return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && $d <= date('Y-m-d') ? $d : date('Y-m-d');
    }

    public function index(Request $request): Response
    {
        $date = $this->date($request);
        $tracker = App::get(TimeTrackerService::class);
        $employeeId = (int) $request->query('employee_id', 0);
        $employee = $employeeId ? $this->db()->fetch("SELECT id, full_name, employee_code, designation FROM employees WHERE id = :id AND attendance_provider = 'remote'", ['id' => $employeeId]) : null;
        return $this->view('tracker/index', [
            'title' => 'Remote workers',
            'date' => $date,
            'rows' => $tracker->overview($date),
            'employee' => $employee,
            'shots' => $employee ? $tracker->screenshots((int) $employee['id'], $date) : [],
            'sessions' => $employee ? $tracker->sessions((int) $employee['id'], $date) : [],
            'fullDay' => $tracker->fullDayMinutes($date),
            'keepHours' => $tracker->keepHours(),
            'enabled' => $tracker->enabled(),
        ]);
    }

    public function image(Request $request, string $id): Response
    {
        $shot = $this->findOrFail('SELECT * FROM time_screenshots WHERE id = :id', ['id' => $this->intParam($id)]);
        $path = App::get(TimeTrackerService::class)->screenshotPath($shot) ?? throw new HttpException(404);
        return Response::download($path, 'screenshot-' . $shot['id'] . '.jpg', 'image/jpeg', true)->withHeader('Cache-Control', 'private, max-age=600');
    }

    public function zip(Request $request): Response
    {
        $date = $this->date($request);
        $employeeId = (int) $request->query('employee_id', 0) ?: null;
        $path = App::get(TimeTrackerService::class)->zip($date, $employeeId);
        if ($path === null) {
            \App\Core\Session::flash('error', 'No screenshots to download for that day (they are deleted after ' . App::get(TimeTrackerService::class)->keepHours() . ' hours).');
            return $this->redirect('/tracker?date=' . $date . ($employeeId ? '&employee_id=' . $employeeId : ''));
        }
        register_shutdown_function(static fn () => @unlink($path));
        App::audit()->log('tracker.zip', 'time_screenshots', null, 'Downloaded remote screenshots of ' . $date, null, ['employee_id' => $employeeId]);
        return Response::download($path, 'screenshots-' . $date . ($employeeId ? '-' . $employeeId : '') . '.zip', 'application/zip');
    }
}
