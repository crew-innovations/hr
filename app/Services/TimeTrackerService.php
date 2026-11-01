<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\ValidationException;
use App\Exceptions\BusinessRuleException;
use App\Models\AttendanceStatus;
use DateTimeImmutable;

/**
 * Time tracker for remote workers (like Upwork's): the employee opens the portal on a PC
 * (Chrome / Edge), shares the entire screen and presses Start work. The browser then
 *  - sends a heartbeat every minute with the computer's activity (keyboard / mouse used or idle,
 *    screen locked), and only active time counts;
 *  - takes screenshots at random moments (one in each block of 60 / shots-per-hour minutes).
 * Tracking only runs inside office hours. After the office closes the tracked time decides
 * the day: full day → as signed in (Present, or Half Day Absent when late), at least half → Half Day
 * Absent, less → Absent. Screenshots are deleted after 48 hours (HR can download a ZIP).
 */
final class TimeTrackerService
{
    /** Seconds between heartbeats the browser sends. */
    public const BEAT_SECONDS = 60;
    /** A gap longer than this between heartbeats is not counted (the PC was off / offline). */
    private const MAX_GAP = 150;
    private const MAX_BYTES = 2_500_000;
    private const VIDEO_MAX = 8_000_000;

    private function settings(): SettingsService
    {
        return App::get(SettingsService::class);
    }

    public function enabled(): bool
    {
        return $this->settings()->bool('remote_tracking_enabled');
    }

    public function shotsPerHour(): int
    {
        return max(1, min(60, $this->settings()->int('remote_shots_per_hour', 10)));
    }

    public function idleMinutes(): int
    {
        return max(1, min(60, $this->settings()->int('remote_idle_minutes', 5)));
    }

    /** @return list<string> window titles containing these count as idle (YouTube etc.) */
    public function distractionWords(): array
    {
        $words = array_map(fn ($w) => mb_strtolower(trim($w)), explode(',', (string) $this->settings()->get('remote_distraction_words', '')));
        return array_values(array_filter($words, fn ($w) => mb_strlen($w) >= 3));
    }

    /** @var array<int,array<string,mixed>> */
    private array $empCache = [];

    /**
     * Work-from-home day rules (Settings → Remote work): start any time between the WFH hours,
     * and this many active minutes make a full day. Null when the day is not a WFH day.
     * @return array{start:DateTimeImmutable,end:DateTimeImmutable,minutes:int}|null
     */
    public function wfh(array $employee, string $date): ?array
    {
        if (($employee['attendance_provider'] ?? '') === 'remote' || empty($employee['id'])
            || App::get(LeaveRequestService::class)->remoteDay((int) $employee['id'], $date) === null) {
            return null;
        }
        $s = $this->settings();
        $start = new DateTimeImmutable($date . ' ' . ($s->get('wfh_window_start') ?: '09:00'));
        $end = new DateTimeImmutable($date . ' ' . ($s->get('wfh_window_end') ?: '21:00'));
        if ($end <= $start) {
            $end = $end->modify('+1 day');
        }
        $minutes = $s->int('wfh_required_minutes', 420);
        if ((int) date('N', strtotime($date)) === 6 && $s->int('wfh_saturday_minutes', 300) > 0) {
            $minutes = $s->int('wfh_saturday_minutes', 300); // Saturday is a shorter day
        }
        return ['start' => $start, 'end' => $end, 'minutes' => max(30, $minutes)];
    }

    /** The fixed break for a day, or null (work-from-home days have none: idle time already does not count). */
    private function breakFor(array $employee, string $date): ?array
    {
        if ($this->wfh($employee, $date)) {
            return null;
        }
        $shift = $this->shift($employee);
        return $shift ? App::get(ShiftService::class)->breakWindow($shift, $date) : WorkHours::breakWindow($date);
    }

    public function fullDayMinutes(string $date, ?array $employee = null): int
    {
        if ($employee && ($w = $this->wfh($employee, $date))) {
            return $w['minutes'];
        }
        if ($employee && ($shift = $this->shift($employee)) !== null) {
            return App::get(ShiftService::class)->fullDayMinutes($shift, $date);
        }
        $setting = $this->settings()->int('remote_full_day_minutes', 0);
        if ($setting <= 0) {
            return max(30, WorkHours::workMinutes($date)); // office hours minus the break
        }
        // a shorter day (e.g. Saturday) needs proportionally less
        $normal = max(1, WorkHours::workMinutes('2000-01-03'));
        return max(30, WorkHours::isShortDay($date) ? intdiv($setting * WorkHours::workMinutes($date), $normal) : $setting);
    }

    /** The employee's shift, or null for company defaults. */
    private function shift(array $employee): ?array
    {
        return App::get(ShiftService::class)->forEmployee($employee);
    }

    private function emp(int $employeeId): array
    {
        return $this->empCache[$employeeId] ??= $this->employee($employeeId);
    }

    /** End of the work window for an employee's work-date (next day for an overnight shift). */
    private function windowEnd(array $employee, string $date): DateTimeImmutable
    {
        if ($w = $this->wfh($employee, $date)) {
            return $w['end'];
        }
        $shift = $this->shift($employee);
        return $shift ? App::get(ShiftService::class)->window($shift, $date)[1] : WorkHours::at($date, 'end');
    }

    private function windowOpens(array $employee, string $date): DateTimeImmutable
    {
        if ($w = $this->wfh($employee, $date)) {
            return $w['start'];
        }
        $shift = $this->shift($employee);
        return $shift ? App::get(ShiftService::class)->opensAt($shift, $date) : WorkHours::at($date, 'opens');
    }

    /** Seconds between two moments for an employee, excluding any fixed break (flexible break = none). */
    private function activeBetween(array $employee, string $date, DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        $total = max(0, $to->getTimestamp() - $from->getTimestamp());
        if ($this->wfh($employee, $date)) {
            return $total;
        }
        $shift = $this->shift($employee);
        if ($shift === null) {
            return WorkHours::secondsOutsideBreak($from, $to);
        }
        $break = App::get(ShiftService::class)->breakWindow($shift, $date);
        if ($break === null) {
            return $total; // flexible break: idle time already does not count
        }
        $overlap = min($to->getTimestamp(), $break[1]->getTimestamp()) - max($from->getTimestamp(), $break[0]->getTimestamp());
        return $total - max(0, $overlap);
    }

    /** The work-date a moment belongs to for an employee, or null if outside the window. */
    private function workDateFor(array $employee, DateTimeImmutable $now): ?string
    {
        if ($this->wfh($employee, $now->format('Y-m-d'))) {
            return $now->format('Y-m-d');
        }
        $shift = $this->shift($employee);
        return $shift ? App::get(ShiftService::class)->workDateFor($shift, $now) : $now->format('Y-m-d');
    }

    private function isWorkingDate(array $employee, string $date): bool
    {
        $shift = $this->shift($employee);
        return $shift ? App::get(ShiftService::class)->isWorkingDate($shift, $date) : App::get(CalendarService::class)->isWorkingDate($date);
    }

    public function keepHours(): int
    {
        return max(1, $this->settings()->int('remote_screenshot_keep_hours', 48));
    }

    private function employee(int $employeeId): array
    {
        return App::db()->fetch('SELECT * FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $employeeId])
            ?? throw new BusinessRuleException('Employee not found.');
    }

    /** Remote workers always; office staff only on a work-from-home day approved by HR. */
    public function canTrack(array $employee, string $date): bool
    {
        return $employee['attendance_provider'] === 'remote'
            || App::get(LeaveRequestService::class)->remoteDay((int) $employee['id'], $date) !== null;
    }

    /** Why tracking cannot start right now, or null. */
    public function blockReason(array $employee, DateTimeImmutable $now): ?string
    {
        $nowDate = $now->format('Y-m-d');
        if (!$this->enabled()) {
            return 'The time tracker is switched off. Please contact HR.';
        }
        if (!$this->canTrack($employee, $nowDate) && !$this->canTrack($employee, $now->modify('-1 day')->format('Y-m-d'))) {
            return 'The time tracker is only for remote workers, or for a work-from-home day approved by HR (Leave → Work from home).';
        }
        if ($employee['profile_status'] !== 'approved' || empty($employee['joining_date'])) {
            return 'Your profile must be approved by HR first.';
        }
        $shift = $this->shift($employee);
        // the work-date this moment belongs to (handles overnight shifts past midnight)
        $date = $this->workDateFor($employee, $now);
        if ($date === null) {
            $open = $shift ? App::get(ShiftService::class)->opensAt($shift, $nowDate) : WorkHours::at($nowDate, 'opens');
            $endLabel = $shift ? App::get(ShiftService::class)->window($shift, $nowDate)[1] : WorkHours::at($nowDate, 'end');
            return $now < $open
                ? 'Your shift has not started yet (from ' . $open->format('h:i A') . ').'
                : 'Your shift is over (' . $endLabel->format('h:i A') . '). Tracking runs only during your shift.';
        }
        if (!$this->isWorkingDate($employee, $date)) {
            return 'That day is a day off for you.';
        }
        if ($date < $employee['joining_date'] || (!empty($employee['exit_date']) && $date > $employee['exit_date'])) {
            return 'You are not employed on this date.';
        }
        $record = App::db()->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $employee['id'], 'd' => $date]);
        if ($record && in_array($record['status'], [AttendanceStatus::LEAVE, AttendanceStatus::UNPAID_LEAVE, AttendanceStatus::HOLIDAY, AttendanceStatus::WEEKLY_OFF], true)) {
            return 'You are on ' . strtolower(AttendanceStatus::meta($record['status'])['label']) . ' today.';
        }
        if ($record && $record['status'] === AttendanceStatus::ABSENT && $record['source'] !== 'remote') {
            return 'Today is already marked Absent. Please contact HR.';
        }
        if ($now < $this->windowOpens($employee, $date)) {
            return 'Tracking starts at ' . $this->windowOpens($employee, $date)->format('h:i A') . '.';
        }
        if ($now >= $this->windowEnd($employee, $date)) {
            return 'Your shift is over (' . $this->windowEnd($employee, $date)->format('h:i A') . '). Tracking runs only during your shift.';
        }
        return null;
    }

    /**
     * Schedule for the Crew Tracker desktop app: whether it should be capturing right
     * now and the cadence to use. Carries no secrets.
     * @return array{enabled:bool,can_track:bool,block:?string,work_date:string,shots_per_hour:int,idle_minutes:int,beat_seconds:int,ends_at:string,break_from:?string,break_to:?string,server_time:string}
     */
    /** Version of the desktop app shipped with this server (read from the agent script). */
    /** Only Crew Tracker 1.1.0+ understands "Screenshot now". No app registered yet = allowed. */
    public static function canShootNow(int $employeeId): bool
    {
        $agent = App::db()->fetch('SELECT app_version FROM tracker_agents WHERE employee_id = :e AND revoked_at IS NULL ORDER BY id DESC LIMIT 1', ['e' => $employeeId]);
        return $agent === null || version_compare((string) ($agent['app_version'] ?? '0'), '1.1.0', '>=');
    }

    /** The employee's Crew Tracker is older than the one on the server (and HR has not switched the notice off). */
    public static function needsAppUpdate(?array $agent): bool
    {
        $latest = self::latestAgentVersion();
        return $agent !== null && $latest !== null && empty($agent['skip_update_notice'])
            && version_compare((string) ($agent['app_version'] ?? '0'), $latest, '<');
    }

    public static function latestAgentVersion(): ?string
    {
        $src = @file_get_contents(base_path('resources/tracker-agent/crew_tracker.py'), false, null, 0, 4096);
        return is_string($src) && preg_match('/^APP_VERSION = "([0-9.]+)"/m', $src, $m) ? $m[1] : null;
    }

    public function agentConfig(int $employeeId, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $employee = $this->employee($employeeId);
        $block = $this->blockReason($employee, $now);
        $date = $this->workDateFor($employee, $now) ?? $now->format('Y-m-d');
        $b = $this->breakFor($employee, $date);
        return [
            'enabled' => $this->enabled(),
            'can_track' => $block === null,
            'block' => $block,
            'work_date' => $date,
            'storage' => $this->storageDriver(),
            'agent_version' => self::latestAgentVersion(),
            'shots_per_hour' => $this->shotsPerHour(),
            'idle_minutes' => $this->idleMinutes(),
            'full_day_minutes' => $this->fullDayMinutes($date, $employee),
            'distraction_words' => $this->distractionWords(),
            'shoot_now' => $this->shotRequested($employeeId, $now),
            // auto-record WhatsApp/YouTube video in the office only for the people HR ticked for it
            'monitor_now' => $this->officeVideoOn($employeeId) && $this->withinWorkHours($employee, $now),
            'beat_seconds' => self::BEAT_SECONDS,
            'ends_at' => $this->windowEnd($employee, $date)->format('c'),
            'break_from' => $b ? $b[0]->format('c') : null,
            'break_to' => $b ? $b[1]->format('c') : null,
            'server_time' => $now->format('c'),
        ];
    }

    /** @return array{token:string,session_id:int,shots_per_hour:int,idle_minutes:int,beat_seconds:int,ends_at:string,message:string,break_from:?string,break_to:?string} */
    public function start(int $employeeId, bool $activityCheck, ?string $ip, ?string $userAgent, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $employee = $this->employee($employeeId);
        if (($reason = $this->blockReason($employee, $now)) !== null) {
            throw new BusinessRuleException($reason);
        }
        if (!$activityCheck && $this->settings()->bool('remote_require_activity_check')) {
            throw new BusinessRuleException('Allow the activity check first (Google Chrome or Microsoft Edge on a computer).');
        }
        $date = $this->workDateFor($employee, $now) ?? $now->format('Y-m-d');
        $db = App::db();
        // one tracker at a time: another open window / PC stops
        $db->query("UPDATE time_sessions SET ended_at = last_beat_at, end_reason = 'replaced' WHERE employee_id = :e AND ended_at IS NULL", ['e' => $employeeId]);
        $token = bin2hex(random_bytes(16));
        $id = $db->insert('time_sessions', [
            'employee_id' => $employeeId, 'work_date' => $date, 'token' => $token, 'started_at' => $now->format('Y-m-d H:i:s'),
            'last_beat_at' => $now->format('Y-m-d H:i:s'), 'last_active_at' => $now->format('Y-m-d H:i:s'), 'activity_check' => $activityCheck ? 1 : 0,
            'ip_address' => $ip, 'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
        ]);
        $message = 'Tracking started at ' . $now->format('h:i A') . '.';
        $record = $db->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $employeeId, 'd' => $date]);
        $shift = $this->shift($employee);
        $wfh = $this->wfh($employee, $date);
        if ($wfh) {
            $message = 'Work from home: tracking started at ' . $now->format('h:i A') . '. ' . intdiv($wfh['minutes'], 60) . 'h ' . ($wfh['minutes'] % 60) . 'm of active work today = Present.';
        }
        if ($record === null || empty($record['check_in'])) {
            if ($shift !== null || $wfh) {
                // tracked shift: the day is decided by the hours worked, not the start time
                App::get(AttendanceService::class)->mark($employeeId, $date, AttendanceStatus::PRESENT, null, [
                    'check_in' => $now->format('H:i:s'), 'late_minutes' => 0, 'remarks' => '[start: present]', 'worked_minutes' => 0,
                ], 'remote', App::auth()->id());
            } else {
                // the first start of the day is the sign-in: same late rules as the office
                $web = App::get(WebAttendanceService::class);
                $d = $web->decideSignIn($employeeId, $date, $now, $record);
                App::get(AttendanceService::class)->mark($employeeId, $date, $d['status'], $d['leave_type_id'], [
                    'check_in' => $now->format('H:i:s'), 'late_minutes' => $d['late_minutes'], 'remarks' => $d['remarks'], 'worked_minutes' => 0,
                ], 'remote', App::auth()->id());
                $message = $d['message'];
                if ($d['status'] !== AttendanceStatus::PRESENT && $d['late_minutes'] > 0) {
                    App::get(NotifyService::class)->toPermission('attendance.edit', $employee['full_name'] . ' started work late (' . $d['late_minutes'] . ' min)',
                        'Remote worker · ' . AttendanceStatus::meta($d['status'])['label'], '/tracker?date=' . $date);
                }
            }
        }
        $b = $this->breakFor($employee, $date);
        return [
            'token' => $token, 'session_id' => $id, 'shots_per_hour' => $this->shotsPerHour(), 'idle_minutes' => $this->idleMinutes(),
            'full_day_minutes' => $this->fullDayMinutes($date, $employee), 'distraction_words' => $this->distractionWords(),
            'beat_seconds' => self::BEAT_SECONDS, 'ends_at' => $this->windowEnd($employee, $date)->format('c'), 'message' => $message,
            'break_from' => $b ? $b[0]->format('c') : null, 'break_to' => $b ? $b[1]->format('c') : null,
        ];
    }

    /**
     * The app was offline for a while (e.g. switching from a phone hotspot to Wi-Fi) and the session was
     * closed as "lost". When it comes back within the hour and nothing else took over, carry on with the
     * same session instead of stopping the tracker. The offline gap itself is not counted.
     */
    private function resumeIfLost(array $s, DateTimeImmutable $now): array
    {
        if ($s['ended_at'] === null || $s['end_reason'] !== 'lost') {
            return $s;
        }
        $last = new DateTimeImmutable($s['last_beat_at']);
        $employee = $this->emp((int) $s['employee_id']);
        $other = App::db()->fetchValue('SELECT id FROM time_sessions WHERE employee_id = :e AND ended_at IS NULL AND id <> :id', ['e' => $s['employee_id'], 'id' => $s['id']]);
        if ($other || $now->getTimestamp() - $last->getTimestamp() > 3600 || $now >= $this->windowEnd($employee, $s['work_date'])) {
            return $s;
        }
        App::db()->query('UPDATE time_sessions SET ended_at = NULL, end_reason = NULL WHERE id = :id', ['id' => $s['id']]);
        $s['ended_at'] = null;
        $s['end_reason'] = null;
        return $s;
    }

    /** HR "Restart tracker": closes any open session so the app starts a fresh one by itself within a minute. */
    public function restartFor(int $employeeId, ?int $userId): void
    {
        App::db()->query("UPDATE time_sessions SET ended_at = last_beat_at, end_reason = 'stopped' WHERE employee_id = :e AND ended_at IS NULL", ['e' => $employeeId]);
        App::db()->query('UPDATE tracker_agents SET shot_error = NULL, shot_error_at = NULL WHERE employee_id = :e', ['e' => $employeeId]);
        App::audit()->log('tracker.restarted', 'employee', $employeeId, 'HR restarted the Crew Tracker', null, null, $userId);
    }

    private function session(int $employeeId, string $token): array
    {
        $s = App::db()->fetch('SELECT * FROM time_sessions WHERE token = :t AND employee_id = :e', ['t' => $token, 'e' => $employeeId]);
        if ($s === null) {
            throw new BusinessRuleException('Tracking session not found. Press Start work again.');
        }
        return $s;
    }

    /**
     * Heartbeat: adds the time since the last one as active or idle.
     * @return array{ok:bool,stop:bool,reason:?string,today:array<string,int>}
     */
    public function beat(int $employeeId, string $token, string $state, ?DateTimeImmutable $now = null, ?string $window = null, ?array $tabs = null): array
    {
        $now ??= new DateTimeImmutable();
        $s = $this->resumeIfLost($this->session($employeeId, $token), $now);
        if ($s['ended_at'] !== null) {
            return ['ok' => false, 'stop' => true, 'reason' => $s['end_reason'] === 'replaced' ? 'Tracking continues in another window or computer.' : 'Tracking has stopped.', 'today' => $this->today($employeeId, $s['work_date'])];
        }
        $employee = $this->emp($employeeId);
        $end = $this->windowEnd($employee, $s['work_date']);
        $at = min($now, $end);
        $last = new DateTimeImmutable($s['last_beat_at']);
        $gap = $at->getTimestamp() - $last->getTimestamp();
        // a fixed break is never counted (flexible break: idle already does not count)
        $counted = $gap > 0 && $gap <= self::MAX_GAP ? $this->activeBetween($employee, $s['work_date'], $last, $at) : 0;
        // what app / website was in front, and whether HR has paused this person ("mark idle")
        $app = $this->classifyApp((string) $window);
        $held = (int) App::db()->fetchValue('SELECT tracker_hold FROM employees WHERE id = :id', ['id' => $employeeId]) === 1;
        if ($held || $app['category'] === 'distraction') {
            $state = 'idle'; // HR paused them, or a distraction (WhatsApp / YouTube …) is in front
        }
        if ($window !== null && $gap > 0 && $gap <= self::MAX_GAP) {
            $this->recordApp($employeeId, $s['work_date'], $app, $gap, $at);
        }
        if ($tabs) {
            $this->recordOpenTabs($employeeId, $s['work_date'], $tabs, $at);
        }
        $active = $state === 'active';
        // hidden penalty: every long continuous idle stretch deducts minutes (reset on activity / offline)
        $bigGap = !($gap > 0 && $gap <= self::MAX_GAP);
        $idleRun = ($bigGap || $active) ? 0 : (int) $s['idle_run_seconds'] + $counted;
        $blocksDone = ($bigGap || $active) ? 0 : (int) $s['idle_penalty_blocks'];
        $penMin = max(0, $this->settings()->int('tracker_idle_penalty_minutes', 10));
        $after = max(1, $this->settings()->int('tracker_idle_penalty_after', 30)) * 60;
        $blocks = $penMin > 0 ? intdiv($idleRun, $after) : $blocksDone;
        for ($b = $blocksDone + 1; $b <= $blocks; $b++) {
            $this->addPenalty($employeeId, $s['work_date'], $penMin, 'Idle ' . ($after / 60 * $b) . ' min or more');
        }
        App::db()->query(
            'UPDATE time_sessions SET last_beat_at = :b, active_seconds = active_seconds + :a, idle_seconds = idle_seconds + :i,
                    last_active_at = IF(:act = 1, :b2, last_active_at), idle_run_seconds = :ir, idle_penalty_blocks = :ib WHERE id = :id',
            ['b' => $at->format('Y-m-d H:i:s'), 'a' => $active ? $counted : 0, 'i' => $active ? 0 : $counted, 'act' => $active ? 1 : 0, 'b2' => $at->format('Y-m-d H:i:s'), 'ir' => $idleRun, 'ib' => max($blocksDone, $blocks), 'id' => $s['id']]
        );
        $this->syncRecord($employeeId, $s['work_date'], $at);
        if ($now >= $end) {
            $this->stop($employeeId, $token, 'office_end', $now);
            return ['ok' => true, 'stop' => true, 'reason' => 'Your shift is over — tracking stopped. Have a good evening!', 'today' => $this->today($employeeId, $s['work_date'])];
        }
        // HR asked for a screenshot right now (valid for 10 minutes): tell the app once, then clear it.
        // Apps older than 1.1.0 can't do it, so the request is left for when they update.
        $shootNow = self::canShootNow($employeeId) && (bool) App::db()->query(
            'UPDATE employees SET shot_requested_at = NULL WHERE id = :id AND shot_requested_at IS NOT NULL AND shot_requested_at > :t',
            ['id' => $employeeId, 't' => $now->modify('-10 minutes')->format('Y-m-d H:i:s')]
        )->rowCount();
        return ['ok' => true, 'stop' => false, 'reason' => null, 'shoot_now' => $shootNow, 'held' => $held, 'today' => $this->today($employeeId, $s['work_date'])];
    }

    public function stop(int $employeeId, string $token, string $reason = 'stopped', ?DateTimeImmutable $now = null): void
    {
        $now ??= new DateTimeImmutable();
        $s = $this->session($employeeId, $token);
        if ($s['ended_at'] !== null) {
            return;
        }
        $employee = $this->emp($employeeId);
        $at = min($now, $this->windowEnd($employee, $s['work_date']));
        $last = new DateTimeImmutable($s['last_beat_at']);
        $gap = $at->getTimestamp() - $last->getTimestamp();
        // the last part-minute counts when the tracker was alive until now (never a fixed break)
        $extra = $gap > 0 && $gap <= self::MAX_GAP ? $this->activeBetween($employee, $s['work_date'], $last, $at) : 0;
        App::db()->query(
            'UPDATE time_sessions SET ended_at = :t, end_reason = :r, last_beat_at = :b, active_seconds = active_seconds + :a WHERE id = :id AND ended_at IS NULL',
            ['t' => $at->format('Y-m-d H:i:s'), 'r' => mb_substr($reason, 0, 40), 'b' => $extra ? $at->format('Y-m-d H:i:s') : $s['last_beat_at'], 'a' => $extra, 'id' => $s['id']]
        );
        $this->syncRecord($employeeId, $s['work_date'], $at);
        $this->alertStopped($employeeId, $s, $reason, $at);
    }

    /** HR is told when a tracker is stopped before the end of office hours (not the normal office-end stop). */
    private function alertStopped(int $employeeId, array $session, string $reason, DateTimeImmutable $at): void
    {
        if (in_array($reason, ['office_end', 'replaced'], true) || $at >= $this->windowEnd($this->emp($employeeId), $session['work_date'])) {
            return;
        }
        $name = (string) App::db()->fetchValue('SELECT full_name FROM employees WHERE id = :id', ['id' => $employeeId]);
        $why = match ($reason) {
            'share_stopped' => 'stopped sharing the screen',
            'closed' => 'closed the Crew tab',
            'lost' => 'went offline (computer off or no internet)',
            default => 'stopped the tracker',
        };
        App::get(NotifyService::class)->toPermission('attendance.view', $name . ' stopped tracking at ' . $at->format('h:i A'),
            'Remote worker ' . $why . ' during office hours. Time away does not count; they are reminded and the day follows the tracked hours.',
            '/tracker?date=' . $session['work_date'] . '&employee_id=' . $employeeId);
    }

    /** Keeps the day's attendance record up to date: last activity as sign-out, tracked minutes as worked. */
    private function syncRecord(int $employeeId, string $date, DateTimeImmutable $at): void
    {
        $w = max(0, intdiv((int) $this->today($employeeId, $date)['active_seconds'], 60) - $this->penaltyMinutes($employeeId, $date));
        App::db()->query(
            "UPDATE attendance_records SET check_out = :o, worked_minutes = :w WHERE employee_id = :e AND attendance_date = :d AND source = 'remote'",
            ['o' => $at->format('H:i:s'), 'w' => $w, 'e' => $employeeId, 'd' => $date]
        );
    }

    /** @return array{active_seconds:int,idle_seconds:int,sessions:int,screenshots:int,first_start:?string,last_beat:?string,online:bool,activity_percent:int} */
    /** Records a hidden penalty (deducted from worked minutes; the employee is not told). */
    public function addPenalty(int $employeeId, string $date, int $minutes, string $reason): void
    {
        if ($minutes <= 0) {
            return;
        }
        App::db()->insert('tracker_penalties', ['employee_id' => $employeeId, 'work_date' => $date, 'minutes' => $minutes, 'reason' => $reason]);
    }

    /** Total penalty minutes for a day (idle stretches + low activity). */
    public function penaltyMinutes(int $employeeId, string $date): int
    {
        return (int) App::db()->fetchValue('SELECT COALESCE(SUM(minutes),0) FROM tracker_penalties WHERE employee_id = :e AND work_date = :d', ['e' => $employeeId, 'd' => $date]);
    }

    /** @return list<array<string,mixed>> the day's penalties, for HR (never shown to the employee). */
    public function penalties(int $employeeId, string $date): array
    {
        return App::db()->fetchAll('SELECT minutes, reason, created_at FROM tracker_penalties WHERE employee_id = :e AND work_date = :d ORDER BY id', ['e' => $employeeId, 'd' => $date]);
    }

    /** Active minutes minus penalties — what attendance is actually decided on. */
    public function effectiveMinutes(int $employeeId, string $date): int
    {
        $active = intdiv((int) $this->today($employeeId, $date)['active_seconds'], 60);
        return max(0, $active - $this->penaltyMinutes($employeeId, $date));
    }

    public function today(int $employeeId, string $date, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $row = App::db()->fetch(
            'SELECT COALESCE(SUM(active_seconds),0) a, COALESCE(SUM(idle_seconds),0) i, COUNT(*) n, MIN(started_at) f, MAX(last_beat_at) l,
                    SUM(ended_at IS NULL) open_sessions
             FROM time_sessions WHERE employee_id = :e AND work_date = :d',
            ['e' => $employeeId, 'd' => $date]
        );
        $shots = (int) App::db()->fetchValue('SELECT COUNT(*) FROM time_screenshots WHERE employee_id = :e AND work_date = :d', ['e' => $employeeId, 'd' => $date]);
        return [
            'active_seconds' => (int) $row['a'], 'idle_seconds' => (int) $row['i'], 'sessions' => (int) $row['n'], 'screenshots' => $shots,
            'first_start' => $row['f'], 'last_beat' => $row['l'],
            'online' => (int) $row['open_sessions'] > 0 && $row['l'] && $now->getTimestamp() - strtotime($row['l']) <= self::MAX_GAP,
            // Upwork-style activity level: share of tracked time with keyboard / mouse movement
            'activity_percent' => ($tot = (int) $row['a'] + (int) $row['i']) > 0 ? (int) round((int) $row['a'] / $tot * 100) : 0,
            'penalty_minutes' => $this->penaltyMinutes($employeeId, $date),
            'effective_minutes' => max(0, intdiv((int) $row['a'], 60) - $this->penaltyMinutes($employeeId, $date)),
        ];
    }

    /** 'server' (stored on this box), 's3' (external bucket) or 'gdrive' (Google Drive). */
    public function storageDriver(): string
    {
        $d = (string) $this->settings()->get('remote_storage_driver', 'server');
        if ($d === 's3' && App::get(S3Storage::class)->enabled()) {
            return 's3';
        }
        if ($d === 'gdrive' && App::get(GoogleDriveStorage::class)->enabled()) {
            return 'gdrive';
        }
        return 'server';
    }

    /** Shared guards before a screenshot is accepted: session live, not break, under the hourly cap. */
    /** True when HR asked for a screenshot of this employee in the last 10 minutes. */
    public function shotRequested(int $employeeId, ?DateTimeImmutable $now = null): bool
    {
        $now ??= new DateTimeImmutable();
        return (bool) App::db()->fetchValue(
            'SELECT 1 FROM employees WHERE id = :id AND shot_requested_at IS NOT NULL AND shot_requested_at > :t',
            ['id' => $employeeId, 't' => $now->modify('-10 minutes')->format('Y-m-d H:i:s')]
        );
    }

    /** True when HR ticked this employee for silent office WhatsApp/YouTube video recording. */
    public function officeVideoOn(int $employeeId): bool
    {
        return (bool) App::db()->fetchValue('SELECT office_video FROM employees WHERE id = :id', ['id' => $employeeId]);
    }

    /** True when now is inside this employee's normal working hours on a working day (for office monitoring). */
    public function withinWorkHours(array $employee, DateTimeImmutable $now): bool
    {
        $date = $now->format('Y-m-d');
        if (($employee['status'] ?? '') !== 'active' || ($employee['profile_status'] ?? '') !== 'approved') {
            return false;
        }
        if (!empty($employee['joining_date']) && $date < $employee['joining_date']) {
            return false;
        }
        if (!empty($employee['exit_date']) && $date > $employee['exit_date']) {
            return false;
        }
        if (!$this->isWorkingDate($employee, $date)) {
            return false;
        }
        return $now >= $this->windowOpens($employee, $date) && $now < $this->windowEnd($employee, $date);
    }

    /** Silent office auto-capture: stores a distraction clip (no session, no HR request) during office hours. */
    public function officeClip(int $employeeId, string $binary, ?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable();
        $employee = $this->employee($employeeId);
        if (!$this->withinWorkHours($employee, $now)) {
            throw new BusinessRuleException('Outside working hours.');
        }
        $len = strlen($binary);
        if ($len < 1000 || $len > self::VIDEO_MAX) {
            throw ValidationException::withMessage('clip', 'The video is missing or too large.');
        }
        if (substr($binary, 4, 4) !== 'ftyp' && substr($binary, 0, 4) !== "\x1a\x45\xdf\xa3") {
            throw ValidationException::withMessage('clip', 'The video could not be read.');
        }
        $ext = substr($binary, 0, 4) === "\x1a\x45\xdf\xa3" ? 'webm' : 'mp4';
        $date = $now->format('Y-m-d');
        $hourly = (int) App::db()->fetchValue('SELECT COUNT(*) FROM time_screenshots WHERE employee_id = :e AND taken_at > :t', ['e' => $employeeId, 't' => $now->modify('-1 hour')->format('Y-m-d H:i:s')]);
        if ($hourly >= $this->shotsPerHour() + 2) {
            throw new BusinessRuleException('Hourly limit reached.');
        }
        $base = storage_path('uploads/screens/' . $date);
        if (!is_dir($base) && !mkdir($base, 0750, true) && !is_dir($base)) {
            throw new \RuntimeException('Screenshot directory is not writable.');
        }
        $free = @disk_free_space(storage_path());
        if ($free !== false && $free < 200 * 1024 * 1024) {
            throw new BusinessRuleException('Server storage is low.');
        }
        $relative = $date . '/omon_' . $employeeId . '_' . $now->format('His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (@file_put_contents(storage_path('uploads/screens/' . $relative), $binary, LOCK_EX) === false) {
            throw new BusinessRuleException('Could not save the clip.');
        }
        return App::db()->insert('time_screenshots', [
            'employee_id' => $employeeId, 'session_id' => null, 'work_date' => $date, 'taken_at' => $now->format('Y-m-d H:i:s'),
            'file_path' => $relative, 'file_size' => $len, 'activity' => 'idle', 'media' => 'video', 'on_demand' => 1,
        ]);
    }

    /**
     * Silent office spot-check: stores a screenshot for an employee who is NOT in a tracking session
     * (tracker off, in the office). HR requested it; the employee is not shown anything. Clears the request.
     */
    public function officeShot(int $employeeId, string $binary, ?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable();
        if (!$this->shotRequested($employeeId, $now)) {
            throw new BusinessRuleException('No screenshot was requested.');
        }
        if (strlen($binary) < 1000 || strlen($binary) > self::MAX_BYTES) {
            throw ValidationException::withMessage('screenshot', 'The screenshot is missing or too large.');
        }
        $info = @getimagesizefromstring($binary);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw ValidationException::withMessage('screenshot', 'The screenshot could not be read.');
        }
        if (function_exists('imagecreatefromstring') && ($img = @imagecreatefromstring($binary)) !== false) {
            if (imagesx($img) > 1600) {
                $small = imagecreatetruecolor(1600, (int) round(imagesy($img) * 1600 / imagesx($img)));
                imagecopyresampled($small, $img, 0, 0, 0, 0, imagesx($small), imagesy($small), imagesx($img), imagesy($img));
                imagedestroy($img);
                $img = $small;
            }
            ob_start();
            imagejpeg($img, null, 70);
            $binary = (string) ob_get_clean();
            imagedestroy($img);
        }
        $date = $now->format('Y-m-d');
        $dir = $date;
        $base = storage_path('uploads/screens/' . $dir);
        if (!is_dir($base) && !mkdir($base, 0750, true) && !is_dir($base)) {
            throw new \RuntimeException('Screenshot directory is not writable.');
        }
        $relative = $dir . '/office_' . $employeeId . '_' . $now->format('His') . '_' . bin2hex(random_bytes(6)) . '.jpg';
        if (@file_put_contents(storage_path('uploads/screens/' . $relative), $binary, LOCK_EX) === false) {
            throw new BusinessRuleException('Could not save the screenshot.');
        }
        $id = App::db()->insert('time_screenshots', [
            'employee_id' => $employeeId, 'session_id' => null, 'work_date' => $date, 'taken_at' => $now->format('Y-m-d H:i:s'),
            'file_path' => $relative, 'file_size' => strlen($binary), 'activity' => 'office', 'on_demand' => 1,
        ]);
        App::db()->query('UPDATE employees SET shot_requested_at = NULL WHERE id = :id', ['id' => $employeeId]);
        App::audit()->log('tracker.office_shot', 'employee', $employeeId, 'Silent office screenshot captured');
        return $id;
    }

    /** Stores a short silent screen video captured while a distraction (WhatsApp/YouTube) was open. */
    public function clip(int $employeeId, string $token, string $binary, ?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable();
        $s = $this->assertCanShoot($employeeId, $token, $now);
        $len = strlen($binary);
        if ($len < 1000 || $len > self::VIDEO_MAX) {
            throw ValidationException::withMessage('clip', 'The video is missing or too large.');
        }
        $isMp4 = substr($binary, 4, 4) === 'ftyp';
        $isWebm = substr($binary, 0, 4) === "\x1a\x45\xdf\xa3";
        if (!$isMp4 && !$isWebm) {
            throw ValidationException::withMessage('clip', 'The video could not be read.');
        }
        $ext = $isWebm ? 'webm' : 'mp4';
        $dir = $s['work_date'];
        $base = storage_path('uploads/screens/' . $dir);
        if (!is_dir($base) && !mkdir($base, 0750, true) && !is_dir($base)) {
            throw new \RuntimeException('Screenshot directory is not writable.');
        }
        $free = @disk_free_space(storage_path());
        if ($free !== false && $free < 200 * 1024 * 1024) {
            throw new BusinessRuleException('Server storage is low — clip skipped (tracking continues).');
        }
        $relative = $dir . '/clip_' . $employeeId . '_' . $now->format('His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (@file_put_contents(storage_path('uploads/screens/' . $relative), $binary, LOCK_EX) === false) {
            throw new BusinessRuleException('Could not save the clip (tracking continues).');
        }
        return App::db()->insert('time_screenshots', [
            'employee_id' => $employeeId, 'session_id' => $s['id'], 'work_date' => $s['work_date'], 'taken_at' => $now->format('Y-m-d H:i:s'),
            'file_path' => $relative, 'file_size' => $len, 'activity' => 'idle', 'media' => 'video',
        ]);
    }

    private function assertCanShoot(int $employeeId, string $token, DateTimeImmutable $now): array
    {
        $s = $this->resumeIfLost($this->session($employeeId, $token), $now);
        if ($s['ended_at'] !== null) {
            throw new BusinessRuleException('Tracking has stopped.');
        }
        $break = $this->breakFor($this->emp($employeeId), $s['work_date']);
        if ($break && $now >= $break[0] && $now < $break[1]) {
            throw new BusinessRuleException('Break time — no screenshots.');
        }
        $hourly = (int) App::db()->fetchValue('SELECT COUNT(*) FROM time_screenshots WHERE employee_id = :e AND taken_at > :t', ['e' => $employeeId, 't' => $now->modify('-1 hour')->format('Y-m-d H:i:s')]);
        if ($hourly >= $this->shotsPerHour() * 2 + 2) {
            throw new BusinessRuleException('Too many screenshots.');
        }
        return $s;
    }

    /**
     * External storage: reserve a screenshot and return a short-lived URL the desktop app
     * uploads the bytes straight to (never through this server).
     * @return array{id:int,upload_url:string,key:string,content_type:string}
     */
    public function screenshotIntent(int $employeeId, string $token, string $activity, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $driver = $this->storageDriver();
        if ($driver === 'server') {
            throw new BusinessRuleException('External storage is not configured.');
        }
        $s = $this->assertCanShoot($employeeId, $token, $now);
        $name = $s['work_date'] . '/' . $employeeId . '_' . $now->format('His') . '_' . bin2hex(random_bytes(6)) . '.jpg';
        $act = in_array($activity, ['active', 'idle', 'locked'], true) ? $activity : 'active';
        $base = ['employee_id' => $employeeId, 'session_id' => $s['id'], 'work_date' => $s['work_date'], 'taken_at' => $now->format('Y-m-d H:i:s'), 'file_size' => 0, 'activity' => $act];

        if ($driver === 's3') {
            $key = 'screens/' . $name;
            $id = App::db()->insert('time_screenshots', $base + ['storage' => 's3', 'object_key' => $key]);
            return ['id' => $id, 'driver' => 's3', 'upload_url' => App::get(S3Storage::class)->presignPut($key, 900), 'content_type' => 'image/jpeg'];
        }
        // Google Drive: the object id is only known after the upload, so the app returns it in shot-done
        $uploadUrl = App::get(GoogleDriveStorage::class)->initResumableUpload('crew_' . str_replace('/', '_', $name));
        $id = App::db()->insert('time_screenshots', $base + ['storage' => 'gdrive', 'object_key' => null]);
        return ['id' => $id, 'driver' => 'gdrive', 'upload_url' => $uploadUrl, 'content_type' => 'image/jpeg'];
    }

    /** External storage: the app confirms the upload (records the size, and the object id for Google Drive). */
    public function confirmScreenshot(int $employeeId, int $id, int $size, ?string $objectId = null, ?DateTimeImmutable $now = null): void
    {
        $now ??= new DateTimeImmutable();
        $fields = ['confirmed_at' => $now->format('Y-m-d H:i:s'), 'file_size' => max(0, min($size, self::MAX_BYTES))];
        if ($objectId !== null && $objectId !== '') {
            $fields['object_key'] = $objectId;
        }
        App::db()->update('time_screenshots', $fields, ['id' => $id, 'employee_id' => $employeeId]);
    }

    /** A direct, short-lived URL to view an S3-stored screenshot, or null (server / Google Drive are served another way). */
    public function screenshotViewUrl(array $shot): ?string
    {
        if (($shot['storage'] ?? 'server') !== 's3' || empty($shot['object_key']) || ($shot['confirmed_at'] ?? null) === null || $shot['deleted_at'] !== null) {
            return null;
        }
        return App::get(S3Storage::class)->presignGet((string) $shot['object_key'], 300);
    }

    /** Raw bytes of a Google-Drive-stored screenshot (proxied for the dashboard), or null. */
    public function screenshotBytes(array $shot): ?string
    {
        if (($shot['storage'] ?? 'server') !== 'gdrive' || empty($shot['object_key']) || ($shot['confirmed_at'] ?? null) === null || $shot['deleted_at'] !== null) {
            return null;
        }
        return App::get(GoogleDriveStorage::class)->fetch((string) $shot['object_key']);
    }

    /** Stores one screenshot on this server (JPEG / PNG / WebP upload), re-encoded as JPEG. */
    public function screenshot(int $employeeId, string $token, string $binary, string $activity, ?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable();
        $s = $this->assertCanShoot($employeeId, $token, $now);
        if (strlen($binary) < 1000 || strlen($binary) > self::MAX_BYTES) {
            throw ValidationException::withMessage('screenshot', 'The screenshot is missing or too large.');
        }
        $info = @getimagesizefromstring($binary);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] < 200 || $info[1] < 150 || $info[0] > 8000 || $info[1] > 8000) {
            throw ValidationException::withMessage('screenshot', 'The screenshot could not be read.');
        }
        $hourly = (int) App::db()->fetchValue('SELECT COUNT(*) FROM time_screenshots WHERE employee_id = :e AND taken_at > :t', ['e' => $employeeId, 't' => $now->modify('-1 hour')->format('Y-m-d H:i:s')]);
        if ($hourly >= $this->shotsPerHour() * 2 + 2) {
            throw new BusinessRuleException('Too many screenshots.');
        }
        if (function_exists('imagecreatefromstring')) {
            $img = @imagecreatefromstring($binary);
            if ($img === false) {
                throw ValidationException::withMessage('screenshot', 'The screenshot could not be read.');
            }
            if (imagesx($img) > 1600) {
                $small = imagecreatetruecolor(1600, (int) round(imagesy($img) * 1600 / imagesx($img)));
                imagecopyresampled($small, $img, 0, 0, 0, 0, imagesx($small), imagesy($small), imagesx($img), imagesy($img));
                imagedestroy($img);
                $img = $small;
            }
            ob_start();
            imagejpeg($img, null, 70);
            $binary = (string) ob_get_clean();
            imagedestroy($img);
        }
        // External storage active: send the bytes straight on to the bucket / Google Drive
        // and DO NOT keep them on this server. Covers older tracker apps that still POST to
        // /shot (newer apps upload directly and never touch the server at all).
        $driver = $this->storageDriver();
        if ($driver !== 'server') {
            return $this->storeBytesExternal($driver, $employeeId, (int) $s['id'], $s['work_date'], $binary, $activity, $now);
        }
        $dir = $s['work_date'];
        if (!is_dir(storage_path('uploads/screens/' . $dir)) && !mkdir(storage_path('uploads/screens/' . $dir), 0750, true) && !is_dir(storage_path('uploads/screens/' . $dir))) {
            throw new \RuntimeException('Screenshot directory is not writable.');
        }
        // never crash on low disk / IO error: skip the screenshot, keep tracking going
        $free = @disk_free_space(storage_path());
        if ($free !== false && $free < 150 * 1024 * 1024) {
            throw new BusinessRuleException('Server storage is low — screenshot skipped (tracking continues).');
        }
        $relative = $dir . '/' . $employeeId . '_' . $now->format('His') . '_' . bin2hex(random_bytes(6)) . '.jpg';
        if (@file_put_contents(storage_path('uploads/screens/' . $relative), $binary, LOCK_EX) === false) {
            throw new BusinessRuleException('Could not save the screenshot (tracking continues).');
        }
        return App::db()->insert('time_screenshots', [
            'employee_id' => $employeeId, 'session_id' => $s['id'], 'work_date' => $s['work_date'], 'taken_at' => $now->format('Y-m-d H:i:s'),
            'file_path' => $relative, 'file_size' => strlen($binary), 'activity' => in_array($activity, ['active', 'idle', 'locked'], true) ? $activity : 'active',
        ]);
    }

    /**
     * HR self-test (no employee needed): makes a tiny image and pushes it through the active
     * storage exactly like a real screenshot, so you can confirm Drive / R2 is wired up.
     * @return array{ok:bool,driver:string,message:string}
     */
    public function testStorage(): array
    {
        $driver = $this->storageDriver();
        if (!function_exists('imagecreatetruecolor')) {
            return ['ok' => false, 'driver' => $driver, 'message' => 'The server is missing the GD image library, so a test image cannot be made.'];
        }
        $img = imagecreatetruecolor(480, 240);
        imagefilledrectangle($img, 0, 0, 479, 239, imagecolorallocate($img, 21, 42, 77));
        imagestring($img, 5, 20, 100, 'Crew Tracker storage test - ' . date('Y-m-d H:i'), imagecolorallocate($img, 255, 255, 255));
        ob_start();
        imagejpeg($img, null, 75);
        $binary = (string) ob_get_clean();
        imagedestroy($img);
        $stamp = date('Ymd_His');
        try {
            if ($driver === 's3') {
                $s3 = App::get(S3Storage::class);
                $key = 'screens/_test/crew-test_' . $stamp . '.jpg';
                if (!$this->putBytes($s3->presignPut($key, 300), $binary, 'image/jpeg')) {
                    return ['ok' => false, 'driver' => $driver, 'message' => 'Upload to S3 / Cloudflare R2 failed. Check the endpoint, region, bucket and keys.'];
                }
                $s3->delete($key); // tidy up the test object
                return ['ok' => true, 'driver' => $driver, 'message' => 'Success — a test file was uploaded to your bucket (and removed). External storage is working.'];
            }
            if ($driver === 'gdrive') {
                $gd = App::get(GoogleDriveStorage::class);
                $uri = $gd->initResumableUpload('CREW-TEST_' . $stamp . '.jpg');
                $body = $this->putBytes($uri, $binary, 'image/jpeg', true);
                $fileId = is_string($body) && is_array($j = json_decode($body, true)) ? ($j['id'] ?? null) : null;
                if (!$fileId) {
                    return ['ok' => false, 'driver' => $driver, 'message' => 'Upload to Google Drive failed. Open Settings → Remote work and press Connect Google Drive again.'];
                }
                $gd->delete((string) $fileId); // tidy up the test file; the Crew Screenshots folder stays
                return ['ok' => true, 'driver' => $driver, 'message' => 'Success — Crew HR created the "Crew Screenshots" folder in your Google Drive and uploaded + removed a test file. Google Drive storage is working.'];
            }
            $dir = storage_path('uploads/screens/_test');
            if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
                return ['ok' => false, 'driver' => 'server', 'message' => 'The server storage folder is not writable.'];
            }
            if (@file_put_contents($dir . '/test.jpg', $binary) === false) {
                return ['ok' => false, 'driver' => 'server', 'message' => 'Could not write to the server storage folder.'];
            }
            @unlink($dir . '/test.jpg');
            return ['ok' => true, 'driver' => 'server', 'message' => 'Screenshots are stored on THIS server (the folder is writable). To move them off the server, choose Google Drive or R2 in Settings → Remote work.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'driver' => $driver, 'message' => 'Test failed: ' . $e->getMessage()];
        }
    }

    /** Sends already-validated JPEG bytes on to the active external store and records the row. */
    private function storeBytesExternal(string $driver, int $employeeId, int $sessionId, string $workDate, string $binary, string $activity, DateTimeImmutable $now): int
    {
        $name = $workDate . '/' . $employeeId . '_' . $now->format('His') . '_' . bin2hex(random_bytes(6)) . '.jpg';
        $base = [
            'employee_id' => $employeeId, 'session_id' => $sessionId, 'work_date' => $workDate,
            'taken_at' => $now->format('Y-m-d H:i:s'), 'file_size' => strlen($binary),
            'activity' => in_array($activity, ['active', 'idle', 'locked'], true) ? $activity : 'active',
            'confirmed_at' => $now->format('Y-m-d H:i:s'),
        ];
        if ($driver === 's3') {
            $key = 'screens/' . $name;
            if (!$this->putBytes(App::get(S3Storage::class)->presignPut($key, 900), $binary, 'image/jpeg')) {
                throw new BusinessRuleException('Could not upload the screenshot to storage (tracking continues).');
            }
            return App::db()->insert('time_screenshots', $base + ['storage' => 's3', 'object_key' => $key]);
        }
        // Google Drive
        $uri = App::get(GoogleDriveStorage::class)->initResumableUpload('crew_' . str_replace('/', '_', $name));
        $body = $this->putBytes($uri, $binary, 'image/jpeg', true);
        $fileId = is_string($body) && is_array($j = json_decode($body, true)) ? ($j['id'] ?? null) : null;
        if (!$fileId) {
            throw new BusinessRuleException('Could not upload the screenshot to Google Drive (tracking continues).');
        }
        return App::db()->insert('time_screenshots', $base + ['storage' => 'gdrive', 'object_key' => (string) $fileId]);
    }

    /** PUT raw bytes to a presigned (S3) or resumable (Drive) URL. True/false, or the body when $returnBody. */
    private function putBytes(string $url, string $binary, string $contentType, bool $returnBody = false): bool|string
    {
        if (!function_exists('curl_init')) {
            return false;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_POSTFIELDS => $binary,
            CURLOPT_HTTPHEADER => ['Content-Type: ' . $contentType, 'Content-Length: ' . strlen($binary)],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $resp = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($resp === false || $status >= 300) {
            return false;
        }
        return $returnBody ? (string) $resp : true;
    }

    public function screenshotPath(array $shot): ?string
    {
        if (empty($shot['file_path']) || $shot['deleted_at'] !== null) {
            return null;
        }
        $path = storage_path('uploads/screens/' . $shot['file_path']);
        return is_file($path) && !str_contains((string) $shot['file_path'], '..') ? $path : null;
    }

    /** @return list<array<string,mixed>> */
    public function screenshots(int $employeeId, string $date): array
    {
        return App::db()->fetchAll(
            'SELECT * FROM time_screenshots WHERE employee_id = :e AND work_date = :d ORDER BY taken_at', ['e' => $employeeId, 'd' => $date]
        );
    }

    /** @return list<array<string,mixed>> */
    /** Decides what an in-front window is: a distraction (WhatsApp / YouTube …) or a work app, and a short name. */
    public function classifyApp(string $window): array
    {
        $title = trim(mb_strtolower($window));
        if ($title === '') {
            return ['key' => 'Other', 'category' => 'other'];
        }
        foreach ($this->distractionWords() as $word) {
            if (mb_strpos($title, $word) !== false) {
                return ['key' => ucwords($word), 'category' => 'distraction'];
            }
        }
        // the application is usually the last part of the window title ("file.py - Visual Studio Code")
        $parts = array_values(array_filter(array_map('trim', explode(' - ', $window)), fn ($p) => $p !== ''));
        $name = $parts ? end($parts) : $window;
        return ['key' => mb_substr($name, 0, 60), 'category' => 'work'];
    }

    /** Adds the seconds since the last beat to this employee's app/website usage for the day. */
    private function recordApp(int $employeeId, string $date, array $app, int $seconds, DateTimeImmutable $at): void
    {
        App::db()->query(
            'INSERT INTO time_app_usage (employee_id, work_date, app_key, category, seconds, last_at)
             VALUES (:e, :d, :k, :c, :s, :t)
             ON DUPLICATE KEY UPDATE seconds = seconds + VALUES(seconds), last_at = VALUES(last_at), category = VALUES(category)',
            ['e' => $employeeId, 'd' => $date, 'k' => $app['key'], 'c' => $app['category'], 's' => max(0, min($seconds, self::MAX_GAP)), 't' => $at->format('Y-m-d H:i:s')]
        );
    }

    /** Remembers the browser tabs that were open (titles only), so HR can see WhatsApp Web / YouTube / Netflix in the background. */
    private function recordOpenTabs(int $employeeId, string $date, array $tabs, DateTimeImmutable $at): void
    {
        $ts = $at->format('Y-m-d H:i:s');
        $seen = [];
        foreach ($tabs as $raw) {
            $title = trim((string) $raw);
            if ($title === '' || isset($seen[$title])) {
                continue;
            }
            $seen[$title] = true;
            if (count($seen) > 40) {
                break;
            }
            $cat = $this->classifyApp($title)['category'];
            App::db()->query(
                'INSERT INTO time_open_tabs (employee_id, work_date, title, category, first_at, last_at)
                 VALUES (:e, :d, :t, :c, :a, :a2)
                 ON DUPLICATE KEY UPDATE last_at = VALUES(last_at), category = VALUES(category)',
                ['e' => $employeeId, 'd' => $date, 't' => mb_substr($title, 0, 160), 'c' => $cat, 'a' => $ts, 'a2' => $ts]
            );
        }
    }

    /** @return list<array<string,mixed>> browser tabs seen open during the day. */
    public function openTabs(int $employeeId, string $date): array
    {
        return App::db()->fetchAll(
            "SELECT title, category, first_at, last_at FROM time_open_tabs WHERE employee_id = :e AND work_date = :d
             ORDER BY (category = 'distraction') DESC, last_at DESC LIMIT 200",
            ['e' => $employeeId, 'd' => $date]
        );
    }

    /** @return list<array<string,mixed>> apps and websites used on the day, most-used first. */
    public function appUsage(int $employeeId, string $date): array
    {
        return App::db()->fetchAll(
            'SELECT app_key, category, seconds, last_at FROM time_app_usage WHERE employee_id = :e AND work_date = :d AND seconds >= 30 ORDER BY seconds DESC LIMIT 100',
            ['e' => $employeeId, 'd' => $date]
        );
    }

    /** HR "mark idle" / "resume": while on hold, every beat counts as idle (not working). */
    public function setHold(int $employeeId, bool $on, ?int $userId): void
    {
        App::db()->update('employees', ['tracker_hold' => $on ? 1 : 0, 'tracker_hold_at' => $on ? date('Y-m-d H:i:s') : null], ['id' => $employeeId]);
        $name = (string) App::db()->fetchValue('SELECT full_name FROM employees WHERE id = :id', ['id' => $employeeId]);
        App::audit()->log($on ? 'tracker.hold_on' : 'tracker.hold_off', 'employee', $employeeId,
            $on ? 'HR marked ' . $name . ' idle on the tracker (time paused)' : 'HR resumed ' . $name . ' on the tracker', null, null, $userId);
    }

    public function sessions(int $employeeId, string $date): array
    {
        return App::db()->fetchAll('SELECT * FROM time_sessions WHERE employee_id = :e AND work_date = :d ORDER BY started_at', ['e' => $employeeId, 'd' => $date]);
    }

    /** @return list<array<string,mixed>> every remote worker with the day's totals (HR overview) */
    public function overview(string $date, ?DateTimeImmutable $now = null): array
    {
        $rows = App::db()->fetchAll(
            "SELECT e.id, e.full_name, e.employee_code, e.designation, e.attendance_provider, e.shift_id, e.tracker_hold, a.status, a.check_in, a.check_out, a.worked_minutes
             FROM employees e LEFT JOIN attendance_records a ON a.employee_id = e.id AND a.attendance_date = :d
             WHERE e.deleted_at IS NULL AND e.status = 'active' AND (e.attendance_provider = 'remote'
                OR EXISTS (SELECT 1 FROM leave_requests r WHERE r.employee_id = e.id AND r.kind = 'remote_day' AND r.status = 'approved' AND r.start_date = :d2))
             ORDER BY e.full_name",
            ['d' => $date, 'd2' => $date]
        );
        foreach ($rows as &$r) {
            $r['today'] = $this->today((int) $r['id'], $date, $now);
        }
        return $rows;
    }

    /**
     * Remote workers (and office staff on a work-from-home day) who have not been active for over an hour
     * during office hours — not started, tracker off, or idle — get a warning on the phone, once per stretch.
     * @return int warnings sent
     */
    public function warnAway(?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable();
        $minutes = $this->settings()->int('remote_away_alert_minutes', 60);
        if ($minutes <= 0 || !$this->enabled()) {
            return 0;
        }
        $people = App::db()->fetchAll(
            "SELECT e.* FROM employees e
             WHERE e.deleted_at IS NULL AND e.status = 'active' AND e.profile_status = 'approved' AND e.joining_date <= :today
               AND (e.exit_date IS NULL OR e.exit_date >= :today2)
               AND (e.attendance_provider = 'remote' OR EXISTS (SELECT 1 FROM leave_requests r WHERE r.employee_id = e.id AND r.kind = 'remote_day' AND r.status = 'approved' AND r.start_date IN (:d, :dy)))",
            ['today' => $now->format('Y-m-d'), 'today2' => $now->format('Y-m-d'), 'd' => $now->format('Y-m-d'), 'dy' => $now->modify('-1 day')->format('Y-m-d')]
        );
        $sent = 0;
        foreach ($people as $p) {
            // which work-date is this person in right now (handles overnight shifts); skip if outside the window
            $date = $this->workDateFor($p, $now);
            if ($date === null || !$this->isWorkingDate($p, $date)) {
                continue;
            }
            $wfh = $this->wfh($p, $date);
            $start = $wfh ? $wfh['start'] : ($this->shift($p) ? App::get(ShiftService::class)->window($this->shift($p), $date)[0] : WorkHours::at($date, 'start'));
            $end = $this->windowEnd($p, $date);
            $break = $this->breakFor($p, $date);
            if ($now <= $start || $now >= $end || ($break && $now >= $break[0] && $now < $break[1])) {
                continue;
            }
            $record = App::db()->fetch('SELECT status, source FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $p['id'], 'd' => $date]);
            // on leave, or already decided as absent / by HR: nothing to warn about
            if ($record !== null && ($record['source'] !== 'remote' || !in_array($record['status'], [AttendanceStatus::PRESENT, AttendanceStatus::HALF_DAY_ABSENT, AttendanceStatus::HALF_DAY_LEAVE], true))) {
                continue;
            }
            $last = App::db()->fetchValue('SELECT MAX(last_active_at) FROM time_sessions WHERE employee_id = :e AND work_date = :d', ['e' => $p['id'], 'd' => $date]);
            if ($wfh && !$last) {
                continue; // work from home: they may start any time in the WFH hours
            }
            $since = $last ? new DateTimeImmutable((string) $last) : $start;
            if ($since < $start) {
                $since = $start;
            }
            if ($this->activeBetween($p, $date, $since, $now) < $minutes * 60) {
                continue;
            }
            $exists = App::db()->fetchValue('SELECT id FROM remote_availability_alerts WHERE employee_id = :e AND work_date = :d AND away_since = :s',
                ['e' => $p['id'], 'd' => $date, 's' => $since->format('Y-m-d H:i:s')]);
            if ($exists) {
                continue;
            }
            App::db()->insert('remote_availability_alerts', ['employee_id' => $p['id'], 'work_date' => $date, 'away_since' => $since->format('Y-m-d H:i:s'), 'sent_at' => $now->format('Y-m-d H:i:s')]);
            $full = $this->fullDayMinutes($date, $p);
            App::get(NotifyService::class)->toEmployee((int) $p['id'],
                $last ? 'You have not been active since ' . $since->format('h:i A') : 'You have not started work yet',
                ($last ? 'Crew has not seen any work from you for over ' . $this->hoursLabel($minutes) . '.' : 'Your shift started at ' . $start->format('h:i A') . ' and your time tracker is not on.')
                . ' Open the Crew Tracker app on your computer and press Start. Time away does not count: without ' . intdiv($full, 60) . ' hours of active time today the day is marked Half Day Absent, and you will be marked ABSENT if you are not available.',
                '/portal/attendance', false);
            $sent++;
        }
        App::db()->query('DELETE FROM remote_availability_alerts WHERE work_date < :d', ['d' => $now->modify('-7 days')->format('Y-m-d')]);
        return $sent;
    }

    private function hoursLabel(int $minutes): string
    {
        return $minutes % 60 === 0 ? ($minutes / 60) . ' hour' . ($minutes === 60 ? '' : 's') : $minutes . ' minutes';
    }

    /** Closes sessions whose browser stopped sending heartbeats (PC off, tab closed, offline). */
    public function closeStale(?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable();
        $stale = App::db()->fetchAll(
            'SELECT * FROM time_sessions WHERE ended_at IS NULL AND last_beat_at < :t', ['t' => $now->modify('-5 minutes')->format('Y-m-d H:i:s')]
        );
        foreach ($stale as $s) {
            $at = new DateTimeImmutable($s['last_beat_at']);
            App::db()->query("UPDATE time_sessions SET ended_at = last_beat_at, end_reason = 'lost' WHERE id = :id AND ended_at IS NULL", ['id' => $s['id']]);
            App::audit()->log('tracker.offline', 'employee', (int) $s['employee_id'], 'Crew Tracker went offline at ' . $at->format('h:i A') . ' (no internet, PC off or app closed)');
            $this->alertStopped((int) $s['employee_id'], $s, 'lost', $at);
        }
        return count($stale);
    }

    /** What the tracked time makes of the day. */
    public function statusFor(array $record, int $activeMinutes, string $date, ?array $employee = null): string
    {
        $full = $this->fullDayMinutes($date, $employee);
        if ($record['status'] === AttendanceStatus::HALF_DAY_LEAVE) {
            // half the day is leave: half the hours are needed
            return $activeMinutes >= intdiv($full, 2) ? AttendanceStatus::HALF_DAY_LEAVE : AttendanceStatus::ABSENT;
        }
        return match (true) {
            $activeMinutes >= $full => $record['status'] === AttendanceStatus::HALF_DAY_ABSENT ? AttendanceStatus::HALF_DAY_ABSENT : AttendanceStatus::PRESENT,
            $activeMinutes >= intdiv($full, 2) => AttendanceStatus::HALF_DAY_ABSENT,
            default => AttendanceStatus::ABSENT,
        };
    }

    /**
     * After office hours: the tracked time decides each remote worker's day (today and yesterday, in case a
     * run was missed). Days HR changed by hand are left alone. HR is told once per day that the screenshots
     * can be downloaded before they are deleted.
     * @return int days decided
     */
    public function finalize(?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable();
        $count = 0;
        $attendance = App::get(AttendanceService::class);
        foreach ([$now->modify('-1 day')->format('Y-m-d'), $now->format('Y-m-d')] as $date) {
            $records = App::db()->fetchAll(
                "SELECT a.* FROM attendance_records a WHERE a.attendance_date = :d AND a.source = 'remote'",
                ['d' => $date]
            );
            foreach ($records as $r) {
                $employee = $this->emp((int) $r['employee_id']);
                // wait until this employee's shift (or office hours) is over
                if ($now < $this->windowEnd($employee, $date)->modify('+10 minutes')) {
                    continue;
                }
                $t = $this->today((int) $r['employee_id'], $date, $now);
                // hidden penalty: activity below the set % for the day (once)
                $minPct = max(0, $this->settings()->int('tracker_low_activity_percent', 90));
                $penMin = max(0, $this->settings()->int('tracker_idle_penalty_minutes', 10));
                if ($penMin > 0 && $minPct > 0 && (int) $t['active_seconds'] > 0 && (int) $t['activity_percent'] < $minPct
                    && (int) App::db()->fetchValue("SELECT COUNT(*) FROM tracker_penalties WHERE employee_id = :e AND work_date = :d AND reason LIKE 'Activity below%'", ['e' => (int) $r['employee_id'], 'd' => $date]) === 0) {
                    $this->addPenalty((int) $r['employee_id'], $date, $penMin, 'Activity below ' . $minPct . '% (' . (int) $t['activity_percent'] . '%)');
                }
                $minutes = max(0, intdiv((int) $t['active_seconds'], 60) - $this->penaltyMinutes((int) $r['employee_id'], $date));
                $full = $this->fullDayMinutes($date, $employee);
                $base = $r;
                // the status the sign-in gave is kept in the remark, so a re-run decides from it again
                if (preg_match('/\[start: ([a-z_]+)\]/', (string) $r['remarks'], $m)) {
                    $base['status'] = $m[1];
                }
                $status = $this->statusFor($base, $minutes, $date, $employee);
                $remark = preg_replace('/\s*·?\s*Tracked \d+h \d+m.*$/u', '', (string) $r['remarks']);
                $remark = trim(preg_replace('/\s*\[start: [a-z_]+\]/', '', $remark));
                $remark = trim(($remark !== '' ? $remark . ' · ' : '') . 'Tracked ' . intdiv($minutes, 60) . 'h ' . ($minutes % 60) . 'm of ' . intdiv($full, 60) . 'h [start: ' . $base['status'] . ']');
                try {
                    $saved = $attendance->mark((int) $r['employee_id'], $date, $status, $status === $base['status'] ? ($base['leave_type_id'] ? (int) $base['leave_type_id'] : null) : null,
                        ['remarks' => $remark, 'worked_minutes' => $minutes], 'remote', null);
                } catch (BusinessRuleException) {
                    continue; // payroll finalized
                }
                if ($saved['status'] !== $r['status']) {
                    $count++;
                    if ($status !== $base['status']) {
                        App::get(NotifyService::class)->toEmployee((int) $r['employee_id'], 'Tracked ' . intdiv($minutes, 60) . 'h ' . ($minutes % 60) . 'm on ' . format_date($date, 'D, d M'),
                            'A full day needs ' . intdiv($full, 60) . ' hours of active time, so the day is ' . AttendanceStatus::meta($status)['label'] . '. Tell HR if something went wrong.', '/portal/attendance', false);
                    }
                }
            }
            // work-from-home day but the tracker was never started: Absent once the WFH hours are over
            $missing = App::db()->fetchAll(
                "SELECT e.* FROM employees e JOIN leave_requests r ON r.employee_id = e.id AND r.kind = 'remote_day' AND r.status = 'approved' AND r.start_date = :d
                 WHERE e.deleted_at IS NULL AND e.status = 'active' AND e.attendance_provider <> 'remote'
                   AND NOT EXISTS (SELECT 1 FROM attendance_records a WHERE a.employee_id = e.id AND a.attendance_date = :d2)",
                ['d' => $date, 'd2' => $date]
            );
            foreach ($missing as $e) {
                if ($now < $this->windowEnd($e, $date)->modify('+10 minutes')) {
                    continue;
                }
                try {
                    $attendance->mark((int) $e['id'], $date, AttendanceStatus::ABSENT, null, ['remarks' => 'Work from home: tracker not started', 'worked_minutes' => 0], 'remote', null);
                    $count++;
                } catch (BusinessRuleException) {
                    continue;
                }
            }
            $this->zipNotice($date);
        }
        return $count;
    }

    /** Once per day: HR may download the screenshots as a ZIP before they are deleted. */
    private function zipNotice(string $date): void
    {
        $settings = $this->settings();
        if ($settings->get('remote_zip_notice_date') >= $date) {
            return;
        }
        $settings->set('remote_zip_notice_date', $date);
        $n = (int) App::db()->fetchValue('SELECT COUNT(*) FROM time_screenshots WHERE work_date = :d AND deleted_at IS NULL', ['d' => $date]);
        if ($n === 0) {
            return;
        }
        $until = (new DateTimeImmutable($date . ' ' . WorkHours::end($date)))->modify('+' . $this->keepHours() . ' hours');
        App::get(NotifyService::class)->toPermission('attendance.view', 'Remote screenshots of ' . format_date($date, 'D, d M') . ' — download the ZIP',
            $n . ' screenshot(s). They are deleted automatically around ' . $until->format('D, d M h:i A') . ' to keep the server light. Download the ZIP if you want to keep them.',
            '/tracker?date=' . $date, true);
    }

    /** Permanently deletes screenshot files older than the keep time. */
    public function purgeScreenshots(?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable();
        $cutoff = $now->modify('-' . $this->keepHours() . ' hours');
        // emergency: if disk is nearly full, delete the oldest regardless of the keep time, to recover space
        $free = @disk_free_space(storage_path());
        if ($free !== false && $free < 500 * 1024 * 1024) {
            $cutoff = $now->modify('-2 hours');
        }
        $rows = App::db()->fetchAll(
            'SELECT id, file_path, storage, object_key FROM time_screenshots WHERE deleted_at IS NULL AND taken_at < :t ORDER BY id LIMIT 20000',
            ['t' => $cutoff->format('Y-m-d H:i:s')]
        );
        $s3 = App::get(S3Storage::class);
        $gdrive = App::get(GoogleDriveStorage::class);
        foreach ($rows as $r) {
            $storage = $r['storage'] ?? 'server';
            if ($storage === 's3') {
                if (!empty($r['object_key']) && $s3->enabled()) {
                    $s3->delete((string) $r['object_key']); // best-effort; bucket lifecycle can also auto-expire
                }
            } elseif ($storage === 'gdrive') {
                if (!empty($r['object_key']) && $gdrive->connected()) {
                    $gdrive->delete((string) $r['object_key']);
                }
            } elseif ($r['file_path'] && !str_contains($r['file_path'], '..')) {
                @unlink(storage_path('uploads/screens/' . $r['file_path']));
            }
            App::db()->update('time_screenshots', ['file_path' => null, 'object_key' => null, 'deleted_at' => $now->format('Y-m-d H:i:s')], ['id' => $r['id']]);
        }
        foreach (glob(storage_path('uploads/screens/*'), GLOB_ONLYDIR) ?: [] as $dir) {
            if (count(scandir($dir) ?: []) <= 2) {
                @rmdir($dir); // empty day folder
            }
        }
        // session rows are small; keep 90 days for the hours history
        App::db()->query('DELETE FROM time_sessions WHERE work_date < :d', ['d' => $now->modify('-90 days')->format('Y-m-d')]);
        return count($rows);
    }

    /**
     * Builds a ZIP of the day's screenshots (one folder per employee) with a summary CSV.
     * @return string|null temporary file path (the caller deletes it), null when there is nothing to download
     */
    public function zip(string $date, ?int $employeeId = null): ?string
    {
        $where = 's.work_date = :d AND s.deleted_at IS NULL' . ($employeeId ? ' AND s.employee_id = :e' : '');
        $params = ['d' => $date] + ($employeeId ? ['e' => $employeeId] : []);
        $shots = App::db()->fetchAll("SELECT s.*, e.full_name, e.employee_code FROM time_screenshots s JOIN employees e ON e.id = s.employee_id WHERE $where ORDER BY e.full_name, s.taken_at", $params);
        if (!$shots || !class_exists(\ZipArchive::class)) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'shots');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $folder = static fn (array $s) => preg_replace('/[^A-Za-z0-9 _-]/', '', $s['full_name']) . ($s['employee_code'] ? ' (' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $s['employee_code']) . ')' : '');
        $s3 = App::get(S3Storage::class);
        $gdrive = App::get(GoogleDriveStorage::class);
        $people = [];
        foreach ($shots as $s) {
            $name = $folder($s) . '/' . date('H-i-s', strtotime($s['taken_at'])) . ($s['activity'] !== 'active' ? '-' . $s['activity'] : '') . '.jpg';
            $storage = $s['storage'] ?? 'server';
            if ($storage === 's3' || $storage === 'gdrive') {
                // fetched on demand only (the one time bytes touch this server)
                $bytes = null;
                if (!empty($s['object_key']) && $s['confirmed_at'] !== null) {
                    $bytes = $storage === 's3' ? ($s3->enabled() ? $s3->fetch((string) $s['object_key']) : null) : $gdrive->fetch((string) $s['object_key']);
                }
                if ($bytes !== null) {
                    $zip->addFromString($name, $bytes);
                    $zip->setCompressionName($name, \ZipArchive::CM_STORE);
                }
            } elseif (($path = $this->screenshotPath($s)) !== null) {
                $zip->addFile($path, $name);
                $zip->setCompressionName($name, \ZipArchive::CM_STORE);
            }
            $people[(int) $s['employee_id']] = $s;
        }
        $csv = "Employee,Code,Started,Last activity,Active time,Idle time,Screenshots\r\n";
        foreach ($people as $id => $p) {
            $t = $this->today($id, $date);
            $csv .= sprintf("\"%s\",\"%s\",%s,%s,%s,%s,%d\r\n", str_replace('"', '""', $p['full_name']), $p['employee_code'] ?? '',
                $t['first_start'] ? date('H:i', strtotime($t['first_start'])) : '', $t['last_beat'] ? date('H:i', strtotime($t['last_beat'])) : '',
                gmdate('G\h i\m', $t['active_seconds']), gmdate('G\h i\m', $t['idle_seconds']), $t['screenshots']);
        }
        $zip->addFromString('summary.csv', $csv);
        $zip->close();
        return $tmp;
    }
}
