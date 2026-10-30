<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Controllers\Controller;
use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Services\TimeTrackerService;

/**
 * API for the Crew Tracker desktop app (the replacement for the old in-browser
 * screen-share tracker). Each remote worker's computer authenticates with its own
 * agent token (AgentTokenMiddleware) and drives the exact same TimeTrackerService
 * used before, so attendance, activity and screenshots flow straight into the HR
 * system. JSON in, JSON out. See docs/API.md.
 *
 *   GET  /api/tracker/config   → should I capture now, and at what cadence
 *   POST /api/tracker/start    → begin a session (first start of the day = sign-in)
 *   POST /api/tracker/beat     → heartbeat every ~60 s with the activity state
 *   POST /api/tracker/shot     → upload one screenshot (multipart field "screenshot")
 *   POST /api/tracker/stop     → end the session
 */
final class TrackerApiController extends Controller
{
    private function employeeId(Request $request): int
    {
        return (int) $request->param('_agent_employee_id');
    }

    /** Records (or clears) a screenshot failure so HR sees it; break time / stopped are normal, not problems. */
    private function shotProblem(Request $request, ?string $message): void
    {
        if ($message !== null && (str_starts_with($message, 'Break time') || str_starts_with($message, 'Tracking has stopped'))) {
            return;
        }
        App::get(\App\Services\AgentTokenService::class)->shotProblem((int) $request->param('_agent_id'), $message);
    }

    /** The app tells us a screenshot failed on the computer (capture or upload). */
    public function shotFailed(Request $request): Response
    {
        $this->shotProblem($request, trim((string) $request->input('message', 'Unknown problem')) ?: 'Unknown problem');
        return $this->json(['ok' => true]);
    }

    private function tracker(): TimeTrackerService
    {
        return App::get(TimeTrackerService::class);
    }

    public function config(Request $request): Response
    {
        $config = $this->tracker()->agentConfig($this->employeeId($request));
        $pushed = App::settings()->get('tracker_update_pushed_at');
        $config['update_now'] = $pushed !== null && $pushed !== '' && strtotime((string) $pushed) >= strtotime('-20 minutes');
        return $this->json(['ok' => true, 'config' => $config])->withHeader('Cache-Control', 'no-store');
    }

    public function start(Request $request): Response
    {
        try {
            // the native agent always monitors keyboard/mouse, so the activity check is implicit
            $r = $this->tracker()->start($this->employeeId($request), true, $request->ip(), $request->userAgent());
        } catch (\App\Exceptions\BusinessRuleException $e) {
            $this->shotProblem($request, 'Could not start: ' . $e->getMessage()); // shown to HR on Remote Workers
            return $this->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        $this->shotProblem($request, null); // started fine: clear any old problem note
        // old desktop apps can't update themselves: tell the worker to get the new one
        $latest = TimeTrackerService::latestAgentVersion();
        $mine = (string) ($request->header('X-Agent-Version') ?? '0');
        if ($latest !== null && version_compare($mine, $latest, '<') && version_compare($mine, '1.1.0', '<')) {
            $r['message'] = ($r['message'] ?? '') . ' NEW VERSION of Crew Tracker available - download it from your HR portal (Attendance page) and open it once; it updates itself after that.';
        }
        return $this->json(['ok' => true] + $r);
    }

    /** Office auto-capture: the background standby app uploads a silent distraction clip during office hours. */
    public function officeClip(Request $request): Response
    {
        $file = $request->file('clip');
        $binary = $file && ($file['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name'])
            ? (string) file_get_contents($file['tmp_name']) : '';
        try {
            $id = $this->tracker()->officeClip($this->employeeId($request), $binary);
        } catch (\App\Exceptions\BusinessRuleException | \App\Core\ValidationException $e) {
            return $this->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        return $this->json(['ok' => true, 'id' => $id]);
    }

    /** Distraction clip: the app uploads a short silent screen video (WhatsApp/YouTube caught). */
    public function clip(Request $request): Response
    {
        $file = $request->file('clip');
        $binary = $file && ($file['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name'])
            ? (string) file_get_contents($file['tmp_name']) : '';
        try {
            $id = $this->tracker()->clip($this->employeeId($request), (string) $request->input('token'), $binary);
        } catch (\App\Exceptions\BusinessRuleException | \App\Core\ValidationException $e) {
            return $this->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        return $this->json(['ok' => true, 'id' => $id]);
    }

    /** Silent office spot-check: the standby app uploads a screenshot even when it is not tracking. */
    public function officeShot(Request $request): Response
    {
        $file = $request->file('screenshot');
        $binary = $file && ($file['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name'])
            ? (string) file_get_contents($file['tmp_name']) : '';
        try {
            $id = $this->tracker()->officeShot($this->employeeId($request), $binary);
        } catch (\App\Exceptions\BusinessRuleException | \App\Core\ValidationException $e) {
            return $this->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        return $this->json(['ok' => true, 'id' => $id]);
    }

    /** The latest agent script; the desktop app downloads it to update itself (token stays saved). */
    public function appScript(Request $request): Response
    {
        $path = base_path('resources/tracker-agent/crew_tracker.py');
        if (!is_file($path)) {
            return $this->json(['ok' => false], 404);
        }
        return new Response((string) file_get_contents($path), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Agent-Latest' => (string) TimeTrackerService::latestAgentVersion(),
        ]);
    }

    public function beat(Request $request): Response
    {
        try {
            $tabs = null;
            if (is_string($request->input('tabs')) && $request->input('tabs') !== '') {
                $decoded = json_decode((string) $request->input('tabs'), true);
                if (is_array($decoded)) {
                    $tabs = array_slice(array_values(array_filter($decoded, 'is_string')), 0, 60);
                }
            }
            $r = $this->tracker()->beat($this->employeeId($request), (string) $request->input('token'), (string) $request->input('state', 'active'), null, is_string($request->input('window')) ? (string) $request->input('window') : null, $tabs);
        } catch (\App\Exceptions\BusinessRuleException $e) {
            return $this->json(['ok' => false, 'stop' => true, 'reason' => $e->getMessage()], 422);
        }
        return $this->json($r);
    }

    /** External storage: hand the app a short-lived URL to upload the screenshot straight to the bucket. */
    public function shotUrl(Request $request): Response
    {
        try {
            $r = $this->tracker()->screenshotIntent($this->employeeId($request), (string) $request->input('token'), (string) $request->input('activity', 'active'));
        } catch (\App\Exceptions\BusinessRuleException $e) {
            $this->shotProblem($request, $e->getMessage());
            return $this->json(['ok' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            // e.g. Google Drive / bucket not reachable: tell HR instead of failing silently
            $this->shotProblem($request, 'Storage error: ' . $e->getMessage());
            return $this->json(['ok' => false, 'message' => 'Storage error: ' . $e->getMessage()], 422);
        }
        return $this->json(['ok' => true] + $r);
    }

    /** External storage: the app confirms it finished uploading the bytes. */
    public function shotDone(Request $request): Response
    {
        // file_id is the Google Drive object id (ignored for S3, whose key is already known)
        $fileId = is_string($request->input('file_id')) ? (string) $request->input('file_id') : null;
        $this->tracker()->confirmScreenshot($this->employeeId($request), (int) $request->input('id'), (int) $request->input('size', 0), $fileId);
        $this->shotProblem($request, null);
        return $this->json(['ok' => true]);
    }

    public function shot(Request $request): Response
    {
        $file = $request->file('screenshot');
        $binary = $file && ($file['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name'])
            ? (string) file_get_contents($file['tmp_name'])
            : '';
        // allow a base64 body as a fallback for agents that cannot send multipart
        if ($binary === '' && is_string($request->input('image'))) {
            $raw = (string) $request->input('image');
            $raw = preg_replace('#^data:image/[a-z]+;base64,#i', '', $raw) ?? $raw;
            $binary = (string) base64_decode($raw, true);
        }
        try {
            $id = $this->tracker()->screenshot($this->employeeId($request), (string) $request->input('token'), $binary, (string) $request->input('activity', 'active'));
        } catch (\App\Exceptions\BusinessRuleException | \App\Core\ValidationException $e) {
            $this->shotProblem($request, $e->getMessage());
            return $this->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        $this->shotProblem($request, null);
        return $this->json(['ok' => true, 'id' => $id, 'time' => date('c')]);
    }

    public function stop(Request $request): Response
    {
        $reason = in_array($request->input('reason'), ['stopped', 'closed', 'share_stopped'], true) ? (string) $request->input('reason') : 'stopped';
        try {
            $this->tracker()->stop($this->employeeId($request), (string) $request->input('token'), $reason);
        } catch (\App\Exceptions\BusinessRuleException $e) {
            return $this->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        return $this->json(['ok' => true, 'today' => $this->tracker()->today($this->employeeId($request), date('Y-m-d'))]);
    }
}
