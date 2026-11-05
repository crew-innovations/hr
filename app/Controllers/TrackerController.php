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
                "SELECT id FROM time_screenshots WHERE employee_id = :e AND work_date = :d AND deleted_at IS NULL AND media = 'image'
                   AND (file_path IS NOT NULL OR (object_key IS NOT NULL AND confirmed_at IS NOT NULL)) ORDER BY taken_at DESC LIMIT 1",
                ['e' => (int) $row['id'], 'd' => $date]
            );
        }
        unset($row);
        // problems HR can see and fix in one place
        $issues = [];
        foreach ($rows as $row) {
            $ag = $row['agent'] ?? null;
            if ($ag && !empty($ag['shot_error'])) {
                $issues[] = ['employee' => $row, 'problem' => $ag['shot_error'], 'at' => $ag['shot_error_at'], 'fix' => self::fixFor((string) $ag['shot_error'])];
            } elseif ($date === date('Y-m-d') && !$row['today']['online']) {
                $lost = $this->db()->fetch("SELECT ended_at FROM time_sessions WHERE employee_id = :e AND work_date = :d ORDER BY id DESC LIMIT 1", ['e' => (int) $row['id'], 'd' => $date]);
                $reason = $lost ? $this->db()->fetchValue('SELECT end_reason FROM time_sessions WHERE employee_id = :e AND work_date = :d ORDER BY id DESC LIMIT 1', ['e' => (int) $row['id'], 'd' => $date]) : null;
                if ($reason === 'lost') {
                    $issues[] = ['employee' => $row, 'problem' => 'Went offline at ' . date('h:i A', strtotime((string) $lost['ended_at'])) . ' and has not come back.', 'at' => $lost['ended_at'],
                        'fix' => 'Their internet dropped, the PC was turned off or the app was closed. Ask them to check the internet and press Start in Crew Tracker.'];
                }
            }
        }
        return $this->view('tracker/index', [
            'issues' => $issues,
            'title' => 'Remote workers',
            'date' => $date,
            'rows' => $rows,
            'employee' => $employee,
            'shots' => $employee ? $tracker->screenshots((int) $employee['id'], $date) : [],
            'sessions' => $employee ? $tracker->sessions((int) $employee['id'], $date) : [],
            'apps' => $employee ? $tracker->appUsage((int) $employee['id'], $date) : [],
            'openTabs' => $employee ? $tracker->openTabs((int) $employee['id'], $date) : [],
            'penalties' => $employee ? $tracker->penalties((int) $employee['id'], $date) : [],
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
            'autoPresent' => $this->db()->fetchAll(
                "SELECT e.id, e.full_name, e.employee_code, e.designation, d.name AS department FROM employees e LEFT JOIN departments d ON d.id = e.department_id
                 WHERE e.deleted_at IS NULL AND e.status = 'active' AND e.auto_present = 1 ORDER BY e.full_name"
            ),
            'allActive' => $this->db()->fetchAll(
                "SELECT e.id, e.full_name FROM employees e
                 WHERE e.deleted_at IS NULL AND e.status = 'active' AND e.auto_present = 0 ORDER BY e.full_name"
            ),
            'settings' => App::settings(),
        ]);
    }

    /** Add a work-from-home worker who does not use the tracker and is always marked Present. */
    public function wfhAutoPresentAdd(Request $request): Response
    {
        $e = $this->findOrFail('SELECT id, full_name FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => (int) $request->input('employee_id')]);
        $this->db()->update('employees', ['auto_present' => 1], ['id' => $e['id']]);
        App::audit()->log('attendance.auto_present_on', 'employee', (int) $e['id'], $e['full_name'] . ' set to always present (work from home, no tracker)');
        App::get(\App\Services\WebAttendanceService::class)->markAutoPresent();
        return $this->redirect('/tracker/wfh', $e['full_name'] . ' will be marked Present automatically on every working day — no tracker or sign-in needed.');
    }

    /** Remove a worker from the always-present (no tracker) list. */
    public function wfhAutoPresentRemove(Request $request, string $id): Response
    {
        $e = $this->findOrFail('SELECT id, full_name FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $this->intParam($id)]);
        $this->db()->update('employees', ['auto_present' => 0], ['id' => $e['id']]);
        App::audit()->log('attendance.auto_present_off', 'employee', (int) $e['id'], $e['full_name'] . ' removed from always-present (no tracker)');
        return $this->redirect('/tracker/wfh', $e['full_name'] . ' removed from the always-present list.');
    }

    public function wfhStore(Request $request): Response
    {
        $r = App::get(\App\Services\LeaveRequestService::class)->grantRemoteDays(
            $request->array('employee_ids'), (string) $request->input('from'), (string) $request->input('to'), (string) $request->input('note', ''), $this->userId()
        );
        return $this->redirect('/tracker/wfh', $r['days']
            ? $r['days'] . ' work-from-home day(s) set for ' . $r['employees'] . ' employee(s). They were told by app notification.'
            : 'Nothing new to add — those days are already set, are not working days, are in the past, or are too close to the start (must be set in advance — see Settings → Remote work).');
    }

    public function wfhCancel(Request $request, string $id): Response
    {
        App::get(\App\Services\LeaveRequestService::class)->cancelRemoteDay($this->intParam($id), $this->userId());
        return $this->redirect('/tracker/wfh', 'Work-from-home day removed.');
    }

    /** HR presses "Update all trackers": every running app updates itself within ~2 minutes (no reinstall). */
    public function updateAllTrackers(Request $request): Response
    {
        $latest = TimeTrackerService::latestAgentVersion();
        $agents = $this->db()->fetchAll(
            "SELECT a.app_version, a.last_seen_at FROM tracker_agents a JOIN employees e ON e.id = a.employee_id
             WHERE a.revoked_at IS NULL AND e.deleted_at IS NULL AND e.status = 'active'"
        );
        $ok = 0; $willUpdate = 0; $offline = 0;
        foreach ($agents as $a) {
            $old = $latest && version_compare((string) ($a['app_version'] ?? '0'), $latest, '<');
            if (!$old) {
                $ok++;
            } elseif ($a['last_seen_at'] && strtotime((string) $a['last_seen_at']) >= strtotime('-15 minutes')) {
                $willUpdate++;
            } else {
                $offline++;
            }
        }
        App::settings()->set('tracker_update_pushed_at', date('Y-m-d H:i:s'), $this->userId());
        App::audit()->log('tracker.update_all', null, null, 'HR pushed the Crew Tracker update (' . $latest . ') to all employees');
        $msg = 'Update sent to version ' . $latest . '. ' . $ok . ' already up to date; ' . $willUpdate . ' online now will update themselves within about 2 minutes';
        $msg .= $offline
            ? '; ' . $offline . ' are offline right now and will update themselves automatically the next time the computer is on and connected to the internet — nobody needs to open the app.'
            : '.';
        return $this->redirect('/tracker', $msg);
    }

    /** HR "Mark idle" / "Resume": pause or resume a person's tracked time (meeting, not replying, …). */
    public function hold(Request $request, string $id): Response
    {
        $e = $this->findOrFail('SELECT id, full_name, tracker_hold FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $this->intParam($id)]);
        $on = (int) $e['tracker_hold'] === 0;
        App::get(TimeTrackerService::class)->setHold((int) $e['id'], $on, $this->userId());
        return $this->redirect('/tracker?' . http_build_query(['date' => $this->date($request), 'employee_id' => $request->input('employee_id') ?: null]),
            $on ? $e['full_name'] . ' is marked idle — their time is paused until you press Resume.' : $e['full_name'] . ' resumed — their time counts again.');
    }

    /** Plain-language fix for a problem the Crew Tracker app reported. */
    private static function fixFor(string $problem): string
    {
        $p = strtolower($problem);
        return match (true) {
            str_contains($p, 'could not connect') && str_contains($p, 'antivirus') => 'Their PC could not make a secure connection to the HR site. Ask them to allow Crew Tracker (python / pythonw) in their antivirus or turn off its "HTTPS scanning", and to switch off any VPN.',
            str_contains($p, 'could not connect') && str_contains($p, 'date / time') => 'The date / time on their PC is wrong. Ask them to set it to automatic in Windows settings.',
            str_contains($p, 'could not connect') => 'Their PC could not reach the HR site for a while (internet, firewall or VPN). It is working again now.',
            str_contains($p, 'only for remote workers') => 'Today is not set as their work-from-home day. Add it on the Work from Home page — the app then starts by itself.',
            str_contains($p, 'already marked absent'), str_contains($p, 'you are on') => 'Their attendance for today says Absent / Leave. Change today\'s attendance for them, then the app starts by itself.',
            str_contains($p, 'not started yet'), str_contains($p, 'starts at'), str_contains($p, 'shift is over') => 'They tried outside the allowed hours. Nothing to fix.',
            str_contains($p, 'profile must be approved') => 'Approve their profile on the Employees page.',
            str_contains($p, 'capture the screen') => 'Their PC blocked the screen capture. Ask them to close Crew Tracker and open it again; if it repeats, restart the PC.',
            str_contains($p, 'storage'), str_contains($p, 'upload') => 'Screenshot storage problem on our side. Press "Test storage now" above; for Google Drive reconnect it in Settings → Remote work.',
            str_contains($p, 'too many') => 'Too many screenshots in one hour — it fixes itself.',
            str_contains($p, 'network'), str_contains($p, 'internet') => 'Their internet is weak or dropped. It retries by itself.',
            default => 'Press "Restart tracker". If it continues, ask them to close and reopen Crew Tracker, or give them a new token.',
        };
    }

    /** Switch the "download the new Crew Tracker" portal notice off / on for one employee. */
    public function toggleUpdateNotice(Request $request, string $id): Response
    {
        $ag = $this->findOrFail('SELECT a.id, a.employee_id, a.skip_update_notice, e.full_name FROM tracker_agents a JOIN employees e ON e.id = a.employee_id WHERE a.id = :id', ['id' => $this->intParam($id)]);
        $off = (int) $ag['skip_update_notice'] === 1 ? 0 : 1;
        $this->db()->update('tracker_agents', ['skip_update_notice' => $off], ['id' => $ag['id']]);
        App::audit()->log('tracker.update_notice', 'employee', $ag['employee_id'], 'Crew Tracker update notice ' . ($off ? 'switched off' : 'switched on') . ' for ' . $ag['full_name']);
        return $this->redirect('/tracker', $off ? $ag['full_name'] . ' will not be asked to update the tracker.' : $ag['full_name'] . ' will see the update notice again.');
    }

    public function restartTracker(Request $request, string $id): Response
    {
        $e = $this->findOrFail('SELECT id, full_name FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $this->intParam($id)]);
        App::get(TimeTrackerService::class)->restartFor((int) $e['id'], $this->userId());
        return $this->redirect('/tracker', 'Tracker restarted for ' . $e['full_name'] . '. If their app is open it starts again by itself within a minute.');
    }

    public function resolveIssue(Request $request, string $id): Response
    {
        $e = $this->findOrFail('SELECT id, full_name FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $this->intParam($id)]);
        $this->db()->query('UPDATE tracker_agents SET shot_error = NULL, shot_error_at = NULL WHERE employee_id = :e', ['e' => $e['id']]);
        App::audit()->log('tracker.problem_resolved', 'employee', $e['id'], 'Crew Tracker problem marked resolved for ' . $e['full_name']);
        return $this->redirect('/tracker', 'Marked as resolved.');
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
            if (($shot['media'] ?? 'image') === 'video') {
                return $this->videoResponse($request, $bytes, 'video/mp4');
            }
            return new Response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=600']);
        }
        $path = $tracker->screenshotPath($shot) ?? throw new HttpException(404);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (($shot['media'] ?? 'image') === 'video' || in_array($ext, ['mp4', 'webm'], true)) {
            return $this->videoResponse($request, (string) file_get_contents($path), $ext === 'webm' ? 'video/webm' : 'video/mp4');
        }
        return Response::download($path, 'screenshot-' . $shot['id'] . '.jpg', 'image/jpeg', true)->withHeader('Cache-Control', 'private, max-age=600');
    }

    /**
     * Serves a video with HTTP range support (206 Partial Content). Phones (mobile Safari/Chrome)
     * will not play a video unless the server answers byte-range requests, so this is what makes
     * the clips load and play on mobile instead of appearing to hang.
     */
    private function videoResponse(Request $request, string $bytes, string $contentType): Response
    {
        $size = strlen($bytes);
        $common = [
            'Content-Type' => $contentType,
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, max-age=600',
        ];
        $range = (string) ($request->header('Range') ?? '');
        if ($size > 0 && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m) && ($m[1] !== '' || $m[2] !== '')) {
            $start = $m[1] === '' ? max(0, $size - (int) $m[2]) : (int) $m[1];
            $end = ($m[1] === '' || $m[2] === '') ? $size - 1 : (int) $m[2];
            $end = min($end, $size - 1);
            if ($start > $end || $start >= $size) {
                return new Response('', 416, $common + ['Content-Range' => 'bytes */' . $size]);
            }
            $chunk = substr($bytes, $start, $end - $start + 1);
            return new Response($chunk, 206, $common + [
                'Content-Range' => 'bytes ' . $start . '-' . $end . '/' . $size,
                'Content-Length' => (string) strlen($chunk),
            ]);
        }
        return new Response($bytes, 200, $common + ['Content-Length' => (string) $size]);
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
