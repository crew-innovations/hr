<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Attendance\AttendanceEntry;
use App\Attendance\AttendanceImporter;
use App\Attendance\Providers\ManualAttendanceProvider;
use App\Controllers\Controller;
use App\Core\App;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\AttendanceStatus;
use App\Services\AttendanceService;
use App\Services\BiometricService;

/**
 * Machine API for biometric devices / sync agents. Authenticated by API key
 * (ApiKeyMiddleware). JSON in, JSON out. See docs/API.md.
 */
final class AttendanceApiController extends Controller
{
    /**
     * GET /api/health: for uptime monitors (e.g. UptimeRobot). 200 when the
     * database and storage work, 503 otherwise. Reveals no private details.
     */
    public function health(Request $request): Response
    {
        $checks = ['database' => false, 'storage' => false, 'scheduler' => null];
        try {
            $checks['database'] = (int) \App\Core\App::db()->fetchValue('SELECT 1') === 1;
            $last = \App\Core\App::db()->fetchValue('SELECT MAX(last_run_at) FROM scheduled_tasks');
            // the scheduler also runs on normal page visits; "stale" only means no cron and no visitors for 6 h
            $checks['scheduler'] = $last !== null && strtotime((string) $last) > time() - 6 * 3600 ? 'ok' : 'stale';
        } catch (\Throwable) {
            $checks['database'] = false;
        }
        $probe = storage_path('cache/.health');
        $checks['storage'] = @file_put_contents($probe, (string) time()) !== false;
        $free = @disk_free_space(storage_path());
        $checks['disk'] = $free === false ? null : ($free > 200 * 1024 * 1024 ? 'ok' : 'low');
        $ok = $checks['database'] && $checks['storage'];
        return $this->json(['ok' => $ok, 'checks' => $checks, 'version' => \App\Core\Config::get('app.version'), 'time' => date('c')], $ok ? 200 : 503)
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * POST /api/biometric/logs
     * {"device_id":"OFFICE-DOOR-1","logs":[{"user_id":"102","timestamp":"2026-09-26 08:57:00","type":"in"}]}
     */
    public function logs(Request $request): Response
    {
        $payload = $request->all();
        $logs = $payload['logs'] ?? null;
        if (!is_array($logs) || count($logs) === 0 || count($logs) > 5000) {
            throw new HttpException(422, 'Provide 1 to 5000 entries in "logs".');
        }
        $deviceId = $request->param('_api_device_id') ?: null;
        if (!$deviceId && !empty($payload['device_id'])) {
            $deviceId = $this->db()->fetchValue('SELECT id FROM biometric_devices WHERE device_identifier = :d', ['d' => (string) $payload['device_id']]);
            if (!$deviceId) {
                throw new HttpException(422, 'Unknown device_id. Register the device under Biometric first.');
            }
        }
        $punches = [];
        foreach ($logs as $log) {
            if (!is_array($log)) {
                continue;
            }
            $punches[] = [
                'biometric_user_id' => (string) ($log['user_id'] ?? $log['biometric_user_id'] ?? ''),
                'punch_time' => (string) ($log['timestamp'] ?? $log['punch_time'] ?? ''),
                'punch_type' => strtolower((string) ($log['type'] ?? 'unknown')),
                'raw' => $log,
            ];
        }
        $result = App::get(BiometricService::class)->storeLogs($deviceId ? (int) $deviceId : null, $punches);
        if ($deviceId) {
            $this->db()->update('biometric_devices', ['last_sync_at' => date('Y-m-d H:i:s'), 'last_sync_status' => "Push: {$result['stored']} new"], ['id' => $deviceId]);
        }
        return $this->json(['ok' => true] + $result, 202);
    }

    /**
     * POST /api/attendance/import
     * {"records":[{"employee_id":"CI-0001","date":"2026-09-26","status":"P","check_in":"08:57","check_out":"17:31"}]}
     */
    public function import(Request $request): Response
    {
        $records = $request->all()['records'] ?? null;
        if (!is_array($records) || count($records) === 0 || count($records) > 5000) {
            throw new HttpException(422, 'Provide 1 to 5000 entries in "records".');
        }
        $entries = [];
        $errors = [];
        foreach ($records as $i => $r) {
            $status = is_array($r) ? (AttendanceStatus::fromCode((string) ($r['status'] ?? '')) ?? (AttendanceStatus::isValid($r['status'] ?? null) ? $r['status'] : null)) : null;
            $date = is_array($r) ? (string) ($r['date'] ?? '') : '';
            if ($status === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $errors[] = "Record $i: valid status and date (YYYY-MM-DD) required.";
                continue;
            }
            $ref = (string) ($r['employee_id'] ?? $r['biometric_id'] ?? '');
            $entries[] = new AttendanceEntry($ref, $date, $status, isset($r['leave_type']) ? (string) $r['leave_type'] : null,
                $r['check_in'] ?? null, $r['check_out'] ?? null, isset($r['remarks']) ? mb_substr((string) $r['remarks'], 0, 255) : null,
                $i + 1, isset($r['employee_id']) ? 'employee_code' : 'biometric_id');
        }
        $result = (new AttendanceImporter(App::get(AttendanceService::class)))->import(new ManualAttendanceProvider($entries, 'api'), null, 'API import', false);
        return $this->json(['ok' => true, 'imported' => $result['imported'], 'errors' => array_merge($errors, $result['errors'])]);
    }

    /** POST /api/attendance/sync — process pending biometric punches into attendance. */
    public function sync(Request $request): Response
    {
        $result = App::get(BiometricService::class)->process(null, $request->input('from'), $request->input('to'));
        return $this->json(['ok' => true, 'processed_days' => $result['imported'], 'errors' => $result['errors']]);
    }
}
