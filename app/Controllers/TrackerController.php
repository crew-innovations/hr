<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\AgentTokenService;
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
        $agents = App::get(AgentTokenService::class);
        $employeeId = (int) $request->query('employee_id', 0);
        $employee = $employeeId ? $this->db()->fetch("SELECT id, full_name, employee_code, designation FROM employees WHERE id = :id AND deleted_at IS NULL", ['id' => $employeeId]) : null;
        $rows = $tracker->overview($date);
        foreach ($rows as &$row) {
            $row['agent'] = $agents->activeFor((int) $row['id']);
            $row['last_shot'] = $this->db()->fetchValue(
                "SELECT id FROM time_screenshots WHERE employee_id = :e AND work_date = :d AND deleted_at IS NULL
                   AND (file_path IS NOT NULL OR (object_key IS NOT NULL AND confirmed_at IS NOT NULL)) ORDER BY taken_at DESC LIMIT 1",
                ['e' => (int) $row['id'], 'd' => $date]
            );
        }
        unset($row);
        return $this->view('tracker/index', [
            'title' => 'Remote workers',
            'date' => $date,
            'rows' => $rows,
            'employee' => $employee,
            'shots' => $employee ? $tracker->screenshots((int) $employee['id'], $date) : [],
            'sessions' => $employee ? $tracker->sessions((int) $employee['id'], $date) : [],
            'fullDay' => $tracker->fullDayMinutes($date),
            'keepHours' => $tracker->keepHours(),
            'enabled' => $tracker->enabled(),
            'storageMode' => $tracker->storageDriver(),
            'newToken' => $this->pullNewToken(),
        ]);
    }

    /** The just-issued plaintext token (shown once), then cleared. */
    private function pullNewToken(): ?array
    {
        $token = Session::get('tracker_new_token');
        Session::forget('tracker_new_token');
        return is_array($token) ? $token : null;
    }

    /** HR self-test: push a test image through the active storage (Drive / R2 / server). */
    public function storageTest(Request $request): Response
    {
        $r = App::get(TimeTrackerService::class)->testStorage();
        \App\Core\Session::flash($r['ok'] ? 'success' : 'error', $r['message']);
        return $this->redirect('/tracker');
    }

    /** HR: ask a worker's tracker to take a screenshot right now (picked up on its next heartbeat, ~1 minute). */
    public function shotNow(Request $request, string $id): Response
    {
        $e = $this->findOrFail('SELECT id, full_name FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $this->intParam($id)]);
        if (!TimeTrackerService::canShootNow((int) $e['id'])) {
            \App\Core\Session::flash('error', $e['full_name'] . ' is using the OLD Crew Tracker app, which cannot take a screenshot on request. Ask them to download the new app once from their portal (Attendance page) — their token is kept, and after that "Screenshot now" works.');
            return $this->redirect('/tracker?employee_id=' . $e['id']);
        }
        $this->db()->update('employees', ['shot_requested_at' => date('Y-m-d H:i:s')], ['id' => $e['id']]);
        App::audit()->log('tracker.shot_requested', 'employee', $e['id'], 'Requested an on-demand screenshot of ' . $e['full_name']);
        $online = App::get(TimeTrackerService::class)->today((int) $e['id'], date('Y-m-d'))['online'];
        return $this->redirect('/tracker?employee_id=' . $e['id'], $online
            ? 'Screenshot requested from ' . $e['full_name'] . ' — it appears here within about a minute. Refresh to see it.'
            : $e['full_name'] . '\'s tracker is offline right now. The screenshot will be taken if they start tracking in the next 10 minutes.');
    }

    /** Work from home: HR picks employees and dates (e.g. during an office renovation). */
    public function wfh(Request $request): Response
    {
        return $this->view('tracker/wfh', [
            'title' => 'Work from home',
            'employees' => $this->db()->fetchAll(
                "SELECT e.id, e.full_name, e.employee_code, e.designation, d.name AS department FROM employees e LEFT JOIN departments d ON d.id = e.department_id
                 WHERE e.deleted_at IS NULL AND e.status = 'active' AND e.attendance_provider <> 'remote' ORDER BY e.full_name"
            ),
            'days' => App::get(\App\Services\LeaveRequestService::class)->upcomingRemoteDays(date('Y-m-d')),
            'settings' => App::settings(),
        ]);
    }

    public function wfhStore(Request $request): Response
    {
        $r = App::get(\App\Services\LeaveRequestService::class)->grantRemoteDays(
            $request->array('employee_ids'), (string) $request->input('from'), (string) $request->input('to'), (string) $request->input('note', ''), $this->userId()
        );
        return $this->redirect('/tracker/wfh', $r['days']
            ? $r['days'] . ' work-from-home day(s) set for ' . $r['employees'] . ' employee(s). They were told by app notification.'
            : 'Nothing new to add — those days are already set, are not working days, or are in the past.');
    }

    public function wfhCancel(Request $request, string $id): Response
    {
        App::get(\App\Services\LeaveRequestService::class)->cancelRemoteDay($this->intParam($id), $this->userId());
        return $this->redirect('/tracker/wfh', 'Work-from-home day removed.');
    }

    /** Issues (or rotates) the desktop-app token for one remote worker. Shown once. */
    public function issueToken(Request $request): Response
    {
        $employeeId = (int) $request->input('employee_id');
        $employee = $this->findOrFail("SELECT id, full_name FROM employees WHERE id = :id AND deleted_at IS NULL AND status = 'active'", ['id' => $employeeId]);
        $result = App::get(AgentTokenService::class)->issue((int) $employee['id'], (string) $request->input('label', ''), $this->userId());
        Session::put('tracker_new_token', ['employee' => $employee['full_name'], 'employee_id' => (int) $employee['id'], 'token' => $result['token']]);
        return $this->redirect('/tracker?employee_id=' . $employee['id'], 'Tracker token created for ' . $employee['full_name'] . '. Copy it now — it is shown only once.');
    }

    public function revokeToken(Request $request, string $id): Response
    {
        $agent = $this->findOrFail('SELECT id, employee_id FROM tracker_agents WHERE id = :id', ['id' => $this->intParam($id)]);
        App::get(AgentTokenService::class)->revoke((int) $agent['id']);
        return $this->redirect('/tracker?employee_id=' . $agent['employee_id'], 'Tracker token revoked. That computer can no longer track time until a new token is set up.');
    }

    /** Serves the Crew Tracker desktop-app download (agent script, launcher and setup guide). */
    public function agentApp(Request $request): Response
    {
        $path = base_path('resources/tracker-agent.zip');
        if (!is_file($path)) {
            throw new HttpException(404, 'The tracker app package is not available on this server.');
        }
        return Response::download($path, 'CrewTracker-setup.zip', 'application/zip');
    }

    public function image(Request $request, string $id): Response
    {
        $shot = $this->findOrFail('SELECT * FROM time_screenshots WHERE id = :id', ['id' => $this->intParam($id)]);
        $tracker = App::get(TimeTrackerService::class);
        // S3/R2: send the viewer straight to a short-lived private URL (bytes never touch this server)
        if (($shot['storage'] ?? 'server') === 's3') {
            $url = $tracker->screenshotViewUrl($shot) ?? throw new HttpException(404);
            return Response::redirect($url);
        }
        // Google Drive: files are private, so proxy the bytes (only when HR actually looks)
        if (($shot['storage'] ?? 'server') === 'gdrive') {
            $bytes = $tracker->screenshotBytes($shot) ?? throw new HttpException(404);
            return new Response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=600']);
        }
        $path = $tracker->screenshotPath($shot) ?? throw new HttpException(404);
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
