<?php

declare(strict_types=1);

namespace App\Services;

use App\Attendance\AttendanceImporter;
use App\Attendance\Providers\BiometricApiProvider;
use App\Core\App;
use App\Core\Logger;
use App\Exceptions\BusinessRuleException;
use App\Models\AttendanceStatus;
use App\Support\Crypto;

/**
 * Manufacturer-agnostic biometric integration.
 *
 *  raw punches  ->  biometric_logs  ->  daily summary  ->  attendance_records
 *
 * Punches reach biometric_logs by push (POST /api/biometric/logs) or pull
 * (devices whose driver is "pull_http_json"). Processing turns each
 * employee-day's punches into check-in (first) / check-out (last), worked and
 * late minutes, and a status (present / half day absent / absent).
 */
class BiometricService
{
    /**
     * Stores raw punches. Duplicate punches are ignored (unique key).
     *
     * @param list<array{biometric_user_id:string,punch_time:string,punch_type?:string,raw?:mixed}> $punches
     * @return array{stored:int,duplicates:int,unmatched:int,errors:list<string>}
     */
    public function storeLogs(?int $deviceId, array $punches): array
    {
        $db = App::db();
        $stored = $duplicates = $unmatched = 0;
        $errors = [];
        foreach ($punches as $i => $punch) {
            $userId = trim((string) ($punch['biometric_user_id'] ?? ''));
            $time = strtotime((string) ($punch['punch_time'] ?? ''));
            if ($userId === '' || $time === false) {
                $errors[] = "Punch #$i: biometric_user_id and a valid punch_time are required.";
                continue;
            }
            $employeeId = $db->fetchValue(
                'SELECT id FROM employees WHERE biometric_id = :b AND deleted_at IS NULL AND (biometric_device_id IS NULL OR biometric_device_id = :d OR :d2 IS NULL) LIMIT 1',
                ['b' => $userId, 'd' => $deviceId, 'd2' => $deviceId]
            );
            if (!$employeeId) {
                $unmatched++;
            }
            $type = in_array($punch['punch_type'] ?? '', ['in', 'out'], true) ? $punch['punch_type'] : 'unknown';
            $affected = $db->query(
                'INSERT IGNORE INTO biometric_logs (device_id, device_key, biometric_user_id, employee_id, punch_time, punch_type, raw_payload)
                 VALUES (:d, :k, :u, :e, :t, :p, :r)',
                ['d' => $deviceId, 'k' => (int) $deviceId, 'u' => $userId, 'e' => $employeeId ?: null, 't' => date('Y-m-d H:i:s', $time), 'p' => $type,
                    'r' => json_encode($punch['raw'] ?? $punch, JSON_UNESCAPED_UNICODE)]
            )->rowCount();
            $affected ? $stored++ : $duplicates++;
        }
        return compact('stored', 'duplicates', 'unmatched', 'errors');
    }

    /**
     * Groups unprocessed, matched punches into employee-days.
     *
     * @return list<array{employee_id:int,date:string,check_in:string,check_out:?string,worked_minutes:int,late_minutes:int,status:string,punches:int}>
     */
    public function dailySummaries(?string $from = null, ?string $to = null): array
    {
        $db = App::db();
        // re-match punches whose employee mapping was added later
        $db->query('UPDATE biometric_logs l JOIN employees e ON e.biometric_id = l.biometric_user_id AND e.deleted_at IS NULL
                    SET l.employee_id = e.id WHERE l.employee_id IS NULL');
        $params = [];
        $where = 'l.employee_id IS NOT NULL AND l.processed_at IS NULL';
        if ($from) {
            $where .= ' AND l.punch_time >= :f';
            $params['f'] = $from . ' 00:00:00';
        }
        if ($to) {
            $where .= ' AND l.punch_time <= :t';
            $params['t'] = $to . ' 23:59:59';
        }
        // exclude today: the day is not over yet
        $where .= ' AND l.punch_time < :today';
        $params['today'] = date('Y-m-d') . ' 00:00:00';
        $groups = $db->fetchAll(
            "SELECT l.employee_id, DATE(l.punch_time) AS d, MIN(l.punch_time) AS first_punch, MAX(l.punch_time) AS last_punch, COUNT(*) AS punches
             FROM biometric_logs l WHERE $where GROUP BY l.employee_id, DATE(l.punch_time) ORDER BY d",
            $params
        );
        $settings = App::settings();
        $fullDayMinutes = max(1, $settings->int('half_day_min_minutes', 360));
        $out = [];
        foreach ($groups as $g) {
            $in = strtotime($g['first_punch']);
            $outTime = (int) $g['punches'] > 1 ? strtotime($g['last_punch']) : null;
            $worked = $outTime ? intdiv($outTime - $in, 60) : 0;
            $late = max(0, intdiv($in - WorkHours::at($g['d'], 'start')->getTimestamp(), 60));
            $dayMinutes = $fullDayMinutes;
            if (WorkHours::isShortDay($g['d'])) {
                // a shorter Saturday needs proportionally less time for a full day
                $normal = max(1, intdiv(strtotime('2000-01-01 ' . WorkHours::end('2000-01-03')) - strtotime('2000-01-01 ' . WorkHours::start('2000-01-03')), 60));
                $short = max(1, intdiv(WorkHours::at($g['d'], 'end')->getTimestamp() - WorkHours::at($g['d'], 'start')->getTimestamp(), 60));
                $dayMinutes = max(1, min($fullDayMinutes, intdiv($fullDayMinutes * $short, $normal)));
            }
            $status = match (true) {
                $outTime === null => AttendanceStatus::PRESENT, // single punch: present, flagged by remarks
                $worked >= $dayMinutes => AttendanceStatus::PRESENT,
                $worked >= intdiv($dayMinutes, 2) => AttendanceStatus::HALF_DAY_ABSENT,
                default => AttendanceStatus::ABSENT,
            };
            $out[] = [
                'employee_id' => (int) $g['employee_id'],
                'date' => $g['d'],
                'check_in' => date('H:i:s', $in),
                'check_out' => $outTime ? date('H:i:s', $outTime) : null,
                'worked_minutes' => $worked,
                'late_minutes' => $late,
                'status' => $status,
                'punches' => (int) $g['punches'],
            ];
        }
        return $out;
    }

    /**
     * Converts pending punches into attendance. Days in finalized payroll
     * months are reported as errors (never silently changed).
     *
     * @return array{total:int,imported:int,skipped:int,errors:list<string>,import_id:int|null}
     */
    public function process(?int $userId = null, ?string $from = null, ?string $to = null): array
    {
        $summaries = $this->dailySummaries($from, $to);
        if ($summaries === []) {
            return ['total' => 0, 'imported' => 0, 'skipped' => 0, 'errors' => [], 'import_id' => null];
        }
        $provider = new BiometricApiProvider($this, $from, $to);
        $importer = new AttendanceImporter(App::get(AttendanceService::class));
        $result = $importer->import($provider, $userId, 'Biometric sync ' . date('Y-m-d H:i'), !App::settings()->bool('biometric_overrides_manual'));
        // mark punches processed (link to the resulting records)
        $db = App::db();
        foreach ($summaries as $day) {
            $recordId = $db->fetchValue('SELECT id FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $day['employee_id'], 'd' => $day['date']]);
            $db->query(
                'UPDATE biometric_logs SET processed_at = NOW(), attendance_record_id = :a
                 WHERE employee_id = :e AND punch_time BETWEEN :s AND :t AND processed_at IS NULL',
                ['a' => $recordId ?: null, 'e' => $day['employee_id'], 's' => $day['date'] . ' 00:00:00', 't' => $day['date'] . ' 23:59:59']
            );
        }
        return $result;
    }

    /**
     * Pulls punches from a device exposing a generic HTTP JSON API:
     *   GET {api_url}?from=YYYY-MM-DD HH:MM:SS  (header X-API-Key)
     *   -> [{"user_id":"102","timestamp":"2026-09-26 08:57:00","type":"in"}, ...]
     * Vendor-specific drivers can be added by extending this method.
     */
    public function pullDevice(int $deviceId): array
    {
        $db = App::db();
        $device = $db->fetch('SELECT * FROM biometric_devices WHERE id = :id', ['id' => $deviceId]);
        if ($device === null || $device['status'] !== 'active') {
            throw new BusinessRuleException('Device not found or inactive.');
        }
        if ($device['driver'] !== 'pull_http_json' || !$device['api_url']) {
            throw new BusinessRuleException('This device pushes its data to the API; there is nothing to pull.');
        }
        $since = $device['last_sync_at'] ?: date('Y-m-d H:i:s', strtotime('-7 days'));
        $url = $device['api_url'] . (str_contains($device['api_url'], '?') ? '&' : '?') . http_build_query(['from' => $since]);
        $headers = ['Accept: application/json'];
        $key = Crypto::decrypt($device['api_key_encrypted']);
        if ($key) {
            $headers[] = 'X-API-Key: ' . $key;
        }
        try {
            $body = $this->httpGet($url, $headers);
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $list = $data['data'] ?? $data['logs'] ?? $data;
            if (!is_array($list)) {
                throw new \RuntimeException('Unexpected response format.');
            }
            $punches = [];
            foreach ($list as $row) {
                $punches[] = [
                    'biometric_user_id' => (string) ($row['user_id'] ?? $row['biometric_user_id'] ?? $row['employee_id'] ?? ''),
                    'punch_time' => (string) ($row['timestamp'] ?? $row['punch_time'] ?? $row['time'] ?? ''),
                    'punch_type' => strtolower((string) ($row['type'] ?? $row['punch_type'] ?? 'unknown')),
                    'raw' => $row,
                ];
            }
            $result = $this->storeLogs($deviceId, $punches);
            $db->update('biometric_devices', ['last_sync_at' => date('Y-m-d H:i:s'), 'last_sync_status' => "OK: {$result['stored']} new punch(es)"], ['id' => $deviceId]);
            return $result;
        } catch (\Throwable $e) {
            Logger::warning('Biometric pull failed', ['device' => $deviceId, 'error' => $e->getMessage()]);
            $db->update('biometric_devices', ['last_sync_status' => 'Failed: ' . mb_substr($e->getMessage(), 0, 200)], ['id' => $deviceId]);
            throw new BusinessRuleException('Sync failed: ' . $e->getMessage());
        }
    }

    /** @param list<string> $headers */
    private function httpGet(string $url, array $headers): string
    {
        if (!preg_match('#^https?://#i', $url)) {
            throw new \RuntimeException('Invalid device URL.');
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            if ($body === false || $status >= 400) {
                throw new \RuntimeException($error ?: "HTTP $status");
            }
            return (string) $body;
        }
        $context = stream_context_create(['http' => ['header' => implode("\r\n", $headers), 'timeout' => 20]]);
        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            throw new \RuntimeException('Request failed.');
        }
        return $body;
    }

    /** Devices due for a pull sync (cron). */
    public function syncDueDevices(): array
    {
        $results = [];
        $devices = App::db()->fetchAll(
            "SELECT id FROM biometric_devices WHERE status = 'active' AND driver = 'pull_http_json'
             AND (last_sync_at IS NULL OR last_sync_at <= DATE_SUB(NOW(), INTERVAL sync_frequency_minutes MINUTE))"
        );
        foreach ($devices as $device) {
            try {
                $results[$device['id']] = $this->pullDevice((int) $device['id']);
            } catch (\Throwable $e) {
                $results[$device['id']] = ['error' => $e->getMessage()];
            }
        }
        return $results;
    }
}
