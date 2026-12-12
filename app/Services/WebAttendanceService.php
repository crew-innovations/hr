<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Database;
use App\Core\Logger;
use App\Exceptions\BusinessRuleException;
use App\Models\AttendanceStatus;
use App\Support\FaceMatcher;
use App\Support\IpMatcher;
use App\Support\Period;
use DateTimeImmutable;

/**
 * Portal sign-in / sign-out.
 *
 * A sign-in is accepted only when:
 *  1. the request comes from an office network IP (Settings → Sign-in),
 *  2. the live selfie's face matches the employee's enrolled face
 *     (descriptor computed in the browser, distance checked here),
 *  3. it is a working day within office hours and the profile is approved.
 *
 * Attendance is then marked automatically:
 *  - on time (≤ start + grace)            → Present
 *  - late, with a late-arrival notice     → Half Day Leave (paid from balance)
 *  - late, without notice                 → Half Day Absent (0.5 deducted)
 * Every attempt (accepted or rejected) is logged with its selfie.
 */
class WebAttendanceService
{
    public const MAX_FAILED_ATTEMPTS_ALERT = 3;

    private function settings(): SettingsService
    {
        return App::settings();
    }

    /** @return list<string> office addresses and ranges; dynamic-DNS names are replaced by their current address */
    public function officeIps(): array
    {
        $out = [];
        foreach (IpMatcher::parseList((string) $this->settings()->get('office_ips', '')) as $entry) {
            if (IpMatcher::isHostname($entry)) {
                array_push($out, ...$this->resolveHost($entry));
            } else {
                $out[] = $entry;
            }
        }
        return array_values(array_unique($out));
    }

    /** @var array<string,list<string>> */
    private array $resolved = [];

    /**
     * Current address(es) of a dynamic-DNS name, cached for 5 minutes. If the lookup fails,
     * the last known address is used so a DNS hiccup never locks everyone out.
     *
     * @return list<string>
     */
    public function resolveHost(string $host): array
    {
        $host = strtolower($host);
        if (isset($this->resolved[$host])) {
            return $this->resolved[$host];
        }
        $cache = json_decode((string) $this->settings()->get('office_dns_cache', ''), true);
        $cache = is_array($cache) ? $cache : [];
        $entry = $cache[$host] ?? null;
        if (is_array($entry) && time() - (int) ($entry['at'] ?? 0) < 300) {
            return $this->resolved[$host] = array_values((array) $entry['ips']);
        }
        $ips = [];
        foreach ((array) @dns_get_record($host, DNS_A | DNS_AAAA) as $r) {
            $ip = $r['ip'] ?? $r['ipv6'] ?? null;
            if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP)) {
                $ips[] = $ip;
            }
        }
        if ($ips === []) {
            $ips = array_values((array) (@gethostbynamel($host) ?: []));
        }
        if ($ips === []) {
            $ips = is_array($entry) ? array_values((array) $entry['ips']) : [];
            Logger::warning('Office network name could not be resolved', ['host' => $host]);
        } elseif (!is_array($entry) || array_values((array) $entry['ips']) !== $ips) {
            App::audit()->log('settings.office_network_resolved', 'setting', null, "Office network $host now points to " . implode(', ', $ips), is_array($entry) ? ['ips' => $entry['ips']] : null, ['ips' => $ips]);
        }
        $cache[$host] = ['ips' => $ips, 'at' => time()];
        $this->settings()->set('office_dns_cache', json_encode($cache));
        return $this->resolved[$host] = $ips;
    }

    // ------------------------------------------------------------------ office network changed?
    /**
     * Records an employee who could have signed in except that their network is not an office
     * network. The first time a network shows up on a day, HR is notified: when the office
     * router restarts, the office usually gets a new internet address.
     */
    public function recordOtherNetwork(int $employeeId, string $ip, ?DateTimeImmutable $now = null): void
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return;
        }
        $now ??= new DateTimeImmutable();
        $at = $now->format('Y-m-d H:i:s');
        $day = $now->format('Y-m-d');
        $newToday = !App::db()->fetchValue('SELECT 1 FROM network_sightings WHERE ip_address = :ip AND seen_on = :d LIMIT 1', ['ip' => $ip, 'd' => $day]);
        App::db()->query(
            'INSERT INTO network_sightings (ip_address, employee_id, seen_on, first_at, last_at) VALUES (:ip, :e, :d, :a, :a2)
             ON DUPLICATE KEY UPDATE last_at = VALUES(last_at), attempts = attempts + 1',
            ['ip' => $ip, 'e' => $employeeId, 'd' => $day, 'a' => $at, 'a2' => $at]
        );
        if ($newToday) {
            $name = (string) App::db()->fetchValue('SELECT full_name FROM employees WHERE id = :id', ['id' => $employeeId]);
            App::get(NotifyService::class)->toPermission('settings.manage', 'Sign-in blocked: new network ' . $ip,
                $name . ' could not sign in because ' . $ip . ' is not an office network. If the office internet was restarted, this is probably its new address: open the link and choose "Use as office network".',
                '/settings/sign_in#other-networks', true);
        }
    }

    /** @return list<array{ip:string,employees:string,people:int,attempts:int,last_at:string}> other networks of the last 3 days, newest first */
    public function otherNetworks(int $days = 3, ?int $since = null): array
    {
        $rows = App::db()->fetchAll(
            "SELECT s.ip_address AS ip, GROUP_CONCAT(DISTINCT e.full_name ORDER BY e.full_name SEPARATOR ', ') AS employees,
                    COUNT(DISTINCT s.employee_id) AS people, SUM(s.attempts) AS attempts, MAX(s.last_at) AS last_at
             FROM network_sightings s JOIN employees e ON e.id = s.employee_id
             WHERE s.seen_on >= :d GROUP BY s.ip_address ORDER BY last_at DESC LIMIT 20",
            ['d' => date('Y-m-d', strtotime('-' . max(0, $days - 1) . ' days', $since ?? time()))]
        );
        return array_values(array_filter($rows, fn ($r) => !$this->ipAllowed((string) $r['ip'])));
    }

    /** How many employees could not sign in from this network today (0 = none). */
    public function blockedToday(string $ip, ?string $day = null): int
    {
        if ($this->ipAllowed($ip)) {
            return 0;
        }
        return (int) App::db()->fetchValue('SELECT COUNT(DISTINCT employee_id) FROM network_sightings WHERE ip_address = :ip AND seen_on = :d', ['ip' => $ip, 'd' => $day ?? date('Y-m-d')]);
    }

    /**
     * Makes $ip an office network. 'replace' drops the single old addresses (ranges and
     * dynamic-DNS names stay); 'add' keeps them.
     */
    public function useAsOfficeNetwork(string $ip, string $mode, ?int $userId): void
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new BusinessRuleException('Not a valid IP address.');
        }
        $old = IpMatcher::parseList((string) $this->settings()->get('office_ips', ''));
        $keep = $mode === 'replace'
            ? array_values(array_filter($old, fn ($x) => str_contains($x, '/') || IpMatcher::isHostname($x)))
            : $old;
        $new = array_values(array_unique(array_merge($keep, [$ip])));
        $this->settings()->set('office_ips', implode("\n", $new), $userId);
        App::audit()->log('settings.office_network_changed', 'setting', null,
            ($mode === 'replace' ? 'Office network changed to ' : 'Office network added: ') . $ip, ['office_ips' => $old], ['office_ips' => $new], $userId);
    }

    public function ipAllowed(string $ip): bool
    {
        $list = $this->officeIps();
        return $list === [] || IpMatcher::matches($ip, $list);
    }

    /**
     * From when signing out keeps the day a full Present day: work end minus the grace minutes.
     * On a day HR approved the employee to leave early, that is brought forward to the
     * "counts as present" time (default 4 PM) — before it, an approved early sign-out is a
     * paid Half Day Leave, not a full Present day.
     */
    public function signOutAllowedFrom(int $employeeId, string $date): DateTimeImmutable
    {
        $from = $this->time($date, 'work_end_time', '18:00')->modify('-' . max(0, $this->settings()->int('early_signout_grace_minutes', 0)) . ' minutes');
        if (App::get(LeaveRequestService::class)->approvedEarlyLeave($employeeId, $date) !== null) {
            $present = $this->earlyLeavePresentAfter($date);
            if ($present < $from) {
                $from = $present;
            }
        }
        return $from;
    }

    /**
     * On an approved "Leave early" day: signing out at or after this time keeps the day Present;
     * signing out before it makes the day a paid Half Day Leave. Default 4:00 PM, kept inside the
     * office hours.
     */
    public function earlyLeavePresentAfter(string $date): DateTimeImmutable
    {
        $raw = trim((string) $this->settings()->get('early_leave_present_after', '16:00'));
        $time = preg_match('/^([01]?\d|2[0-3]):[0-5]\d/', $raw) ? substr($raw, 0, 5) : '16:00';
        $at = new DateTimeImmutable($date . ' ' . $time);
        $start = $this->time($date, 'work_start_time', '09:00');
        $end = $this->time($date, 'work_end_time', '18:00');
        return max($start, min($at, $end));
    }

    /** The leave type an approved early leave's Half Day Leave half is taken from (setting "early_leave_leave_type", default CL). */
    public function earlyLeaveLeaveType(): ?int
    {
        $code = (string) $this->settings()->get('early_leave_leave_type', 'CL');
        $id = (int) (App::db()->fetchValue('SELECT id FROM leave_types WHERE code = :c AND is_active = 1', ['c' => $code]) ?: 0);
        return $id ?: null;
    }

    /** When sign-in closes on $date (work start + "sign_in_closes_after_minutes"), or null if it stays open all day. */
    public function signInClosesAt(string $date): ?DateTimeImmutable
    {
        $minutes = $this->settings()->int('sign_in_closes_after_minutes', 180);
        return $minutes > 0 ? $this->time($date, 'work_start_time', '09:00')->modify("+$minutes minutes") : null;
    }

    private function lateLimitLabel(): string
    {
        $m = $this->settings()->int('sign_in_closes_after_minutes', 180);
        return $m % 60 === 0 ? ($m / 60) . ' hour' . ($m === 60 ? '' : 's') : $m . ' minutes';
    }

    /** Office hours of that day: the employee's shift when set, otherwise the company hours (Saturdays included). */
    private function time(string $date, string $setting, string $default): DateTimeImmutable
    {
        if ($this->shift !== null) {
            $svc = App::get(ShiftService::class);
            return match ($setting) {
                'work_start_time' => $svc->window($this->shift, $date)[0],
                'work_end_time' => $svc->window($this->shift, $date)[1],
                default => $svc->opensAt($this->shift, $date),
            };
        }
        return WorkHours::at($date, match ($setting) {
            'work_start_time' => 'start',
            'work_end_time' => 'end',
            default => 'opens',
        });
    }

    private function graceMinutes(): int
    {
        return $this->shift && $this->shift['grace_minutes'] !== null ? (int) $this->shift['grace_minutes'] : $this->settings()->int('grace_minutes', 15);
    }

    /** @return array<string,mixed> everything the sign-in screen needs */
    public function context(array $employee, string $ip, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $date = $now->format('Y-m-d');
        $calendar = App::get(CalendarService::class);
        $this->shift = App::get(ShiftService::class)->forEmployee($employee);
        $record = App::db()->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $employee['id'], 'd' => $date]);
        $start = $this->time($date, 'work_start_time', '09:00');
        $end = $this->time($date, 'work_end_time', '18:00');
        $grace = $this->graceMinutes();
        $faceRequired = $this->settings()->bool('face_verification_enabled');
        $ctx = [
            'date' => $date,
            'ip' => $ip,
            'ip_configured' => $this->officeIps() !== [],
            'ip_allowed' => $this->ipAllowed($ip),
            'face_required' => $faceRequired,
            'face_enrolled' => !empty($employee['face_descriptor']),
            'profile_approved' => $employee['profile_status'] === 'approved',
            'working_day' => $this->shift ? App::get(ShiftService::class)->isWorkingDate($this->shift, $date) : $calendar->isWorkingDate($date),
            'holiday' => $calendar->holidays(Period::fromDate($date))[$date] ?? null,
            'record' => $record,
            'work_start' => $start->format('h:i A'),
            'late_after' => $start->modify("+$grace minutes")->format('h:i A'),
            'work_end' => $end->format('h:i A'),
            'opens_at' => $this->time($date, 'sign_in_opens_at', '08:50')->format('h:i A'),
            'opens_in' => max(0, $this->time($date, 'sign_in_opens_at', '08:50')->getTimestamp() - $now->getTimestamp()),
            'closes_at' => $this->signInClosesAt($date)?->format('h:i A'),
            'sign_out_from' => ($sof = $this->signOutAllowedFrom((int) $employee['id'], $date))->getTimestamp(),
            'sign_out_from_label' => $sof->format('h:i A'),
            'early_request' => App::get(LeaveRequestService::class)->earlyLeave((int) $employee['id'], $date),
            'late_notice' => App::get(LeaveRequestService::class)->lateNotice((int) $employee['id'], $date),
            'enabled' => $this->settings()->bool('web_attendance_enabled'),
        ];
        $ctx += $this->placeCheck($ctx['ip_configured'], $ctx['ip_allowed']);
        $ctx['block_reason'] = $this->blockReason($employee, $ctx, $now, 'in');
        $ctx['can_sign_in'] = $ctx['block_reason'] === null;
        // only the Wi-Fi is in the way (right time, working day, not signed in yet): tell HR, the office address may have changed
        if (!$ctx['place_ok'] && !$ctx['needs_location'] && $ctx['block_reason'] !== null
            && $this->blockReason($employee, ['place_ok' => true] + $ctx, $now, 'in') === null) {
            $this->recordOtherNetwork((int) $employee['id'], $ip, $now);
        }
        $ctx['can_sign_out'] = $record && $record['check_in'] && !$record['check_out'] && ($ctx['place_ok'] || $ctx['needs_location']);
        return $ctx;
    }

    // ------------------------------------------------------------------ office location (GPS)
    /** @return array{0:float,1:float}|null office latitude/longitude from the settings */
    public function officeLocation(): ?array
    {
        return self::parseLocation((string) $this->settings()->get('office_location', ''));
    }

    /** @return array{0:float,1:float}|null "31.418715, 73.079109" -> [lat, lng] */
    public static function parseLocation(string $text): ?array
    {
        if (!preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*[,\s]\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $text, $m)) {
            return null;
        }
        [$lat, $lng] = [(float) $m[1], (float) $m[2]];
        return abs($lat) <= 90 && abs($lng) <= 180 && !($lat == 0.0 && $lng == 0.0) ? [$lat, $lng] : null;
    }

    /** Allowed distance from the office in metres (at least 10). */
    public function officeRadius(): int
    {
        return max(10, $this->settings()->int('office_radius_m', 150));
    }

    /** Least precise phone location still trusted for an office area of $radius metres. */
    public static function maxAccuracy(int $radius): int
    {
        return max(50, $radius * 3);
    }

    /** Great-circle distance in metres. */
    public static function distanceMetres(float $lat1, float $lng1, float $lat2, float $lng2): int
    {
        $r = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return (int) round(2 * $r * asin(min(1.0, sqrt($a))));
    }

    /**
     * What "in the office" means before the phone's location is known.
     *  place_ok: already satisfied (by the Wi-Fi, or nothing to check);
     *  needs_location: the phone must send its location, which is checked on sign-in/out.
     *
     * @return array{place_mode:string,location_configured:bool,place_ok:bool,needs_location:bool,office_radius:int}
     */
    private function placeCheck(bool $ipConfigured, bool $ipAllowed): array
    {
        $mode = (string) $this->settings()->get('office_check', 'either');
        $loc = $this->officeLocation() !== null;
        [$ok, $needs] = match ($mode) {
            'wifi' => [$ipAllowed, false],
            'location' => $loc ? [false, true] : [true, false],
            'both' => !$ipAllowed ? [false, false] : ($loc ? [false, true] : [true, false]),
            default => !$loc ? [$ipAllowed, false] : ($ipConfigured && $ipAllowed ? [true, false] : [false, true]),
        };
        return ['place_mode' => $mode, 'location_configured' => $loc, 'place_ok' => $ok, 'needs_location' => $needs, 'office_radius' => $this->officeRadius()];
    }

    /**
     * Checks the location the phone sent against the office location.
     *
     * @param array{lat?:mixed,lng?:mixed,accuracy?:mixed}|null $location
     * @return array{ok:bool,distance:?int,reason:?string}
     */
    public function checkLocation(?array $location): array
    {
        $office = $this->officeLocation();
        if ($office === null) {
            return ['ok' => true, 'distance' => null, 'reason' => null];
        }
        $lat = $location['lat'] ?? null;
        $lng = $location['lng'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            return ['ok' => false, 'distance' => null, 'reason' => 'Your location is needed to sign in at the office. Allow location for the Crew app, turn on Location / GPS and try again.'];
        }
        $radius = $this->officeRadius();
        $accuracy = is_numeric($location['accuracy'] ?? null) ? max(0, (int) round((float) $location['accuracy'])) : 9999;
        $distance = self::distanceMetres($office[0], $office[1], (float) $lat, (float) $lng);
        // Readings are only trusted when they are precise enough for the office area: for a
        // 20 m area the phone must know where it is to within 60 m, for 150 m within 450 m.
        if ($accuracy > self::maxAccuracy($radius)) {
            return ['ok' => false, 'distance' => $distance, 'reason' => 'Your phone could not find your location precisely enough (±' . $accuracy . ' m). Turn on Location / GPS (high accuracy), stand near a window for a few seconds and try again.'];
        }
        // the reading may be off by its accuracy, but never by more than the office area itself
        if ($distance - min($accuracy, $radius) > $radius) {
            $far = $distance >= 1000 ? number_format($distance / 1000, 1) . ' km' : $distance . ' m';
            return ['ok' => false, 'distance' => $distance, 'reason' => 'You are about ' . $far . ' from the office. Sign-in is only possible at the office.'];
        }
        return ['ok' => true, 'distance' => $distance, 'reason' => null];
    }

    private function blockReason(array $employee, array $ctx, DateTimeImmutable $now, string $type): ?string
    {
        if (!$ctx['enabled']) {
            return 'Portal sign-in is turned off. Please contact HR.';
        }
        if (!$ctx['profile_approved']) {
            return 'Complete your profile and wait for HR approval before signing in.';
        }
        if ($ctx['face_required'] && !$ctx['face_enrolled']) {
            return 'Your face is not enrolled yet. Take a live selfie on your profile and wait for HR approval.';
        }
        if (!$ctx['place_ok'] && !$ctx['needs_location']) {
            return 'You are not connected to the office Wi-Fi. Sign-in is only possible from the office network. If you are in the office, HR has been told — the office internet address may have changed.';
        }
        if ($type === 'out') {
            return null;
        }
        if (!$ctx['working_day']) {
            return $ctx['holiday'] ? 'Today is a public holiday (' . $ctx['holiday'] . ').' : 'Today is not a working day.';
        }
        if ($now->format('Y-m-d') < $employee['joining_date'] || (!empty($employee['exit_date']) && $now->format('Y-m-d') > $employee['exit_date'])) {
            return 'You are not employed on this date.';
        }
        $record = $ctx['record'];
        if ($record && $record['check_in']) {
            return 'You already signed in today at ' . date('h:i A', strtotime($record['check_in'])) . '.';
        }
        if ($record && in_array($record['status'], [AttendanceStatus::LEAVE, AttendanceStatus::UNPAID_LEAVE, AttendanceStatus::HOLIDAY, AttendanceStatus::WEEKLY_OFF], true)) {
            return 'Today is marked as ' . AttendanceStatus::meta($record['status'])['label'] . '.';
        }
        if ($now >= $this->time($now->format('Y-m-d'), 'work_end_time', '18:00')) {
            return 'Office hours are over for today.';
        }
        if ($now < $this->time($now->format('Y-m-d'), 'sign_in_opens_at', '08:50')) {
            return 'Sign-in opens at ' . $this->time($now->format('Y-m-d'), 'sign_in_opens_at', '08:50')->format('h:i A') . '.';
        }
        // too late: sign-in closes (default 3 hours after start); a morning half-day leave may still come after lunch
        $closes = $this->signInClosesAt($now->format('Y-m-d'));
        if ($closes !== null && $now >= $closes && !($record && $record['status'] === AttendanceStatus::HALF_DAY_LEAVE)) {
            return 'Sign-in closed at ' . $closes->format('h:i A') . ' (more than ' . $this->lateLimitLabel() . ' late), so today is marked Absent. If there is a reason, contact HR.';
        }
        return null;
    }

    /**
     * @return array{status:string,label:string,message:string,record:array<string,mixed>}
     */
    public function punch(int $employeeId, string $type, string $ip, string $userAgent, ?string $selfieDataUrl, mixed $descriptor, ?DateTimeImmutable $now = null, ?bool $liveness = null, ?string $challenge = null, ?array $location = null): array
    {
        $this->liveness = $liveness;
        $this->location = null;
        if (is_numeric($location['lat'] ?? null) && is_numeric($location['lng'] ?? null) && abs((float) $location['lat']) <= 90 && abs((float) $location['lng']) <= 180) {
            $office = $this->officeLocation();
            $this->location = [
                'latitude' => round((float) $location['lat'], 6), 'longitude' => round((float) $location['lng'], 6),
                'location_accuracy' => is_numeric($location['accuracy'] ?? null) ? min(4294967295, max(0, (int) round((float) $location['accuracy']))) : null,
                'office_distance' => $office ? self::distanceMetres($office[0], $office[1], (float) $location['lat'], (float) $location['lng']) : null,
            ];
        }
        $this->challenge = $challenge === null ? null : mb_substr(preg_replace('/[^a-z_]/', '', $challenge) ?? '', 0, 20);
        $now ??= new DateTimeImmutable();
        if (!in_array($type, ['in', 'out'], true)) {
            throw new BusinessRuleException('Invalid request.');
        }
        $db = App::db();
        $employee = $db->fetch('SELECT * FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $employeeId]);
        if ($employee === null || $employee['status'] !== 'active') {
            throw new BusinessRuleException('Your employee profile is not active.');
        }
        $ctx = $this->context($employee, $ip, $now);
        // Crew SRM sign-out gate (sales staff): before the selfie / place check, the SRM may refuse an
        // early sign-out until the daily target is reached. No-op unless the module is on and the
        // employee is in scope; an approved early-leave / leave bypasses it (handled in signOutGate).
        if ($type === 'out') {
            $gate = App::get(\App\Services\Srm\SrmService::class)->signOutGate($employee, $now->format('Y-m-d'));
            if ($gate !== null && $gate['allowed'] === false) {
                $this->logPunch($employeeId, 'out', $now, $ip, $userAgent, null, null, 'rejected', 'SRM target: ' . $gate['message']);
                throw new BusinessRuleException((string) $gate['message']);
            }
        }
        if ($type === 'out' && !$ctx['can_sign_out']) {
            $reason = $this->blockReason($employee, $ctx, $now, 'out') ?? 'You have not signed in today, or you already signed out.';
            $this->logPunch($employeeId, $type, $now, $ip, $userAgent, null, null, 'rejected', $reason);
            throw new BusinessRuleException($reason);
        }
        if ($type === 'in' && !$ctx['can_sign_in']) {
            $this->logPunch($employeeId, $type, $now, $ip, $userAgent, null, null, 'rejected', $ctx['block_reason']);
            throw new BusinessRuleException($ctx['block_reason']);
        }
        if ($ctx['needs_location']) {
            $check = $this->checkLocation($location);
            if (!$check['ok']) {
                $this->logPunch($employeeId, $type, $now, $ip, $userAgent, null, null, 'rejected', $check['reason']);
                throw new BusinessRuleException($check['reason']);
            }
        }

        if ($ctx['face_required'] && $this->settings()->bool('liveness_required') && $liveness !== true) {
            $this->logPunch($employeeId, $type, $now, $ip, $userAgent, null, null, 'rejected', 'Liveness check not completed');
            throw new BusinessRuleException('Please complete the head-turn check in the camera before taking the photo.');
        }

        // Live selfie + face verification
        $selfiePath = null;
        $distance = null;
        if ($ctx['face_required'] || $selfieDataUrl) {
            if (!$selfieDataUrl) {
                throw new BusinessRuleException('A live selfie is required to sign in.');
            }
            $selfiePath = App::get(SelfieStorage::class)->storeDataUrl($selfieDataUrl, $employeeId);
            if ($ctx['face_required']) {
                try {
                    $vector = FaceMatcher::parse($descriptor);
                } catch (\InvalidArgumentException) {
                    $this->logPunch($employeeId, $type, $now, $ip, $userAgent, $selfiePath, null, 'rejected', 'No face detected');
                    throw new BusinessRuleException('No face was detected. Look straight at the camera in good light and try again.');
                }
                $distance = FaceMatcher::distance($vector, FaceMatcher::parse($employee['face_descriptor']));
                $threshold = (float) $this->settings()->get('face_match_threshold', '0.50');
                if ($distance > $threshold) {
                    $this->logPunch($employeeId, $type, $now, $ip, $userAgent, $selfiePath, $distance, 'rejected', 'Face did not match');
                    $this->notifyFaceRejected($employee, $type, $now);
                    $this->alertOnRepeatedFailures($employee, $now);
                    throw BusinessRuleException::withCode('Your face was rejected — we could not confirm it is you. Remove glasses or mask, face the camera in good light and try again. We have sent you a notification and an email about this.', 'face_rejected');
                }
            }
        }

        $attendance = App::get(AttendanceService::class);
        $date = $now->format('Y-m-d');
        $time = $now->format('H:i:s');
        $userId = App::auth()->id();
        $coords = is_array($location) && is_numeric($location['lat'] ?? null) && is_numeric($location['lng'] ?? null)
            ? round((float) $location['lat'], 6) . ',' . round((float) $location['lng'], 6) : null;
        $auditPunch = function (string $t, int $recordId) use ($employee, $now, $coords, $ip, $userId): void {
            App::audit()->log('attendance.sign_' . $t, 'attendance', $recordId,
                $employee['full_name'] . ' signed ' . ($t === 'in' ? 'in' : 'out') . ' at ' . $now->format('h:i A') . ($coords !== null ? ' · location ' . $coords : ' · no location'),
                null, array_filter(['ip' => $ip, 'location' => $coords, 'map' => $coords !== null ? 'https://www.google.com/maps?q=' . $coords : null]), $userId);
        };

        if ($type === 'out') {
            $record = $ctx['record'];
            $worked = max(0, intdiv($now->getTimestamp() - strtotime($date . ' ' . $record['check_in']), 60));
            $extra = ['check_out' => $time, 'worked_minutes' => $worked];
            $status = $record['status'];
            $leaveTypeId = $record['leave_type_id'] ? (int) $record['leave_type_id'] : null;
            // signed out from the office after the "no sign-out" deadline: they were there, the day goes back
            if (!empty($record['missing_signout_at']) && !empty($record['status_before_missing_signout'])) {
                $status = $record['status_before_missing_signout'];
                $leaveTypeId = $record['leave_type_before_missing_signout'] ? (int) $record['leave_type_before_missing_signout'] : null;
                $extra['remarks'] = trim(($record['remarks'] ? $record['remarks'] . ' · ' : '') . 'Signed out late at ' . $now->format('h:i A') . ' (restored)');
                App::db()->update('attendance_records', ['missing_signout_at' => null, 'status_before_missing_signout' => null, 'leave_type_before_missing_signout' => null], ['id' => $record['id']]);
            }
            // leaving before the office ends: with an approved "Leave early" it is a paid Half Day Leave
            // (Present once past the "counts as present" time); without approval it is Half Day Absent
            $allowedFrom = $this->signOutAllowedFrom($employeeId, $date);
            $early = $now < $allowedFrom && $record['status'] === AttendanceStatus::PRESENT;
            $earlyApproved = false;
            if ($early) {
                $earlyApproved = App::get(LeaveRequestService::class)->approvedEarlyLeave($employeeId, $date) !== null;
                if ($earlyApproved) {
                    $status = AttendanceStatus::HALF_DAY_LEAVE;
                    $leaveTypeId = $this->earlyLeaveLeaveType();
                    $extra['remarks'] = trim(($record['remarks'] ? $record['remarks'] . ' · ' : '') . 'Left early at ' . $now->format('h:i A') . ' (approved) — Half Day Leave');
                } else {
                    $status = AttendanceStatus::HALF_DAY_ABSENT;
                    $extra['remarks'] = trim(($record['remarks'] ? $record['remarks'] . ' · ' : '') . 'Left early at ' . $now->format('h:i A') . ' without approval (was: present)');
                }
            }
            $saved = $attendance->mark($employeeId, $date, $status, $leaveTypeId, $extra, $record['source'], $userId);
            $this->logPunch($employeeId, 'out', $now, $ip, $userAgent, $selfiePath, $distance, 'accepted', $early ? ($earlyApproved ? 'Left early (approved) — Half Day Leave' : 'Left early without approval') : null, (int) $saved['id']);
            $auditPunch('out', (int) $saved['id']);
            if ($early && $earlyApproved) {
                App::get(NotifyService::class)->toPermission('attendance.edit', $employee['full_name'] . ' left early (approved)',
                    'Signed out at ' . $now->format('h:i A') . ' with an approved "Leave early" → Half Day Leave. Signing out from ' . $allowedFrom->format('h:i A') . ' would have stayed a full Present day.', '/attendance/day?date=' . $date);
                return ['status' => $saved['status'], 'label' => AttendanceStatus::meta($saved['status'])['label'], 'record' => $saved,
                    'message' => 'Signed out at ' . $now->format('h:i A') . '. HR approved your early leave, so today is a paid Half Day Leave. (Signing out from ' . $allowedFrom->format('h:i A') . ' would have counted as a full Present day.)'];
            }
            if ($early) {
                $mins = intdiv($allowedFrom->getTimestamp() - $now->getTimestamp(), 60);
                App::get(NotifyService::class)->toPermission('attendance.edit', $employee['full_name'] . ' left ' . $mins . ' min early without approval',
                    'Signed out at ' . $now->format('h:i A') . ' → Half Day Absent. If HR approves a "Leave early" request for today, the day becomes Half Day Leave (or Present if signed out from ' . $allowedFrom->format('h:i A') . ').', '/attendance/day?date=' . $date);
                return ['status' => $saved['status'], 'label' => 'Signed out early', 'record' => $saved,
                    'message' => 'Signed out at ' . $now->format('h:i A') . ', ' . $mins . ' min before the end of office time without HR approval — marked Half Day Absent. If HR approves your "Leave early" request, it becomes a paid Half Day Leave.'];
            }
            return ['status' => $saved['status'], 'label' => 'Signed out', 'message' => 'Signed out at ' . $now->format('h:i A') . ' — worked ' . intdiv($worked, 60) . 'h ' . ($worked % 60) . 'm.', 'record' => $saved];
        }

        $decision = $this->decideSignIn($employeeId, $date, $now, $ctx['record']);
        ['status' => $status, 'leave_type_id' => $leaveTypeId, 'remarks' => $remarks, 'late_minutes' => $lateMinutes, 'message' => $message] = $decision;
        $saved = $attendance->mark($employeeId, $date, $status, $leaveTypeId, [
            'check_in' => $time, 'late_minutes' => $lateMinutes, 'remarks' => $remarks,
        ], 'web', $userId);
        $this->logPunch($employeeId, 'in', $now, $ip, $userAgent, $selfiePath, $distance, 'accepted', null, (int) $saved['id']);
        $auditPunch('in', (int) $saved['id']);
        if ($status === AttendanceStatus::HALF_DAY_ABSENT || str_contains((string) $remarks, 'Late arrival (notified)')) {
            $slack = App::get(SlackService::class);
            if ($this->settings()->bool('slack_late_alerts')) {
                $slack->toChannel(':alarm_clock: *' . $employee['full_name'] . '* signed in at ' . $now->format('h:i A') . ' — ' . $lateMinutes . ' min late → ' . AttendanceStatus::meta($status)['label'] . ($ctx['late_notice'] ? ' (late notice was sent)' : ' (no late notice)'));
            }
            if ($this->settings()->bool('slack_dm_late')) {
                $slack->toEmployee($employeeId, 'Hi ' . explode(' ', $employee['full_name'])[0] . ', you signed in late today at ' . $now->format('h:i A') . ' (' . $lateMinutes . ' min late). Attendance: ' . AttendanceStatus::meta($status)['label'] . '.'
                    . ($ctx['late_notice'] ? '' : ' Tip: use "I\'ll be late" in the HR app before ' . WorkHours::at($now->format('Y-m-d'), 'start')->format('h:i A') . ' to get a paid half day instead.'));
            }
            App::get(NotifyService::class)->toPermission('attendance.edit', $employee['full_name'] . ' signed in late (' . $lateMinutes . ' min)',
                AttendanceStatus::meta($status)['label'] . ($ctx['late_notice'] ? ' — late notice was sent.' : ' — no late notice.'), '/attendance/day?date=' . $date);
        }
        return ['status' => $status, 'label' => AttendanceStatus::meta($status)['label'], 'message' => $message, 'record' => $saved];
    }

    /**
     * The attendance a sign-in at $at results in (same rules for the app and for HR's manual entries):
     * on time -> Present; late with a late notice -> paid Half Day Leave; late without -> Half Day Absent;
     * an approved half-day leave for the day is kept.
     *
     * @return array{status:string,leave_type_id:?int,remarks:?string,late_minutes:int,message:string}
     */
    public function decideSignIn(int $employeeId, string $date, DateTimeImmutable $at, ?array $existing): array
    {
        $start = $this->time($date, 'work_start_time', '09:00');
        $grace = $this->graceMinutes();
        $lateMinutes = max(0, intdiv($at->getTimestamp() - $start->getTimestamp(), 60));
        if ($existing && $existing['status'] === AttendanceStatus::HALF_DAY_LEAVE && !str_contains((string) $existing['remarks'], 'Late arrival')) {
            return ['status' => AttendanceStatus::HALF_DAY_LEAVE, 'leave_type_id' => $existing['leave_type_id'] ? (int) $existing['leave_type_id'] : null,
                'remarks' => $existing['remarks'], 'late_minutes' => $lateMinutes, 'message' => 'Signed in at ' . $at->format('h:i A') . ' (half-day leave today).'];
        }
        if ($at <= $start->modify("+$grace minutes")) {
            return ['status' => AttendanceStatus::PRESENT, 'leave_type_id' => null, 'remarks' => null, 'late_minutes' => $lateMinutes,
                'message' => 'Signed in at ' . $at->format('h:i A') . '. Marked Present — have a great day!'];
        }
        if (App::get(LeaveRequestService::class)->lateNotice($employeeId, $date)) {
            $code = (string) $this->settings()->get('late_notice_leave_type', 'CL');
            $leaveTypeId = (int) (App::db()->fetchValue('SELECT id FROM leave_types WHERE code = :c AND is_active = 1', ['c' => $code]) ?: 0) ?: null;
            return ['status' => AttendanceStatus::HALF_DAY_LEAVE, 'leave_type_id' => $leaveTypeId, 'remarks' => 'Late arrival (notified) — ' . $lateMinutes . ' min late',
                'late_minutes' => $lateMinutes,
                'message' => 'Signed in ' . $lateMinutes . ' minutes late. Your late notice was received, so this counts as a paid half day (Half Day Leave).'];
        }
        return ['status' => AttendanceStatus::HALF_DAY_ABSENT, 'leave_type_id' => null, 'remarks' => 'Late arrival — ' . $lateMinutes . ' min late',
            'late_minutes' => $lateMinutes, 'message' => 'Signed in ' . $lateMinutes . ' minutes late without prior notice. Marked Half Day Absent.'];
    }

    /**
     * HR records a sign-in / sign-out for an employee (phone, camera or Wi-Fi problem, forgot to sign out, …).
     * $status 'auto' applies the same rules as the app; any other status is used as given. A reason is required;
     * the entry is audited, shown as "Manual (HR)" in the sign-in log, and the employee is notified.
     *
     * @return array<string,mixed> the saved attendance record
     */
    public function manualEntry(int $employeeId, string $date, ?string $checkIn, ?string $checkOut, string $status, string $reason, ?int $userId, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $this->location = null;
        $this->shift = App::get(ShiftService::class)->forEmployee(App::db()->fetch('SELECT shift_id FROM employees WHERE id = :id', ['id' => $employeeId]) ?? []);
        $reason = trim($reason);
        if ($reason === '') {
            throw \App\Core\ValidationException::withMessage('reason', 'Please give a reason (e.g. "Phone camera not working").');
        }
        if ($date > $now->format('Y-m-d')) {
            throw \App\Core\ValidationException::withMessage('date', 'Attendance cannot be entered for a future date.');
        }
        if ($status !== 'auto' && !AttendanceStatus::isValid($status)) {
            throw \App\Core\ValidationException::withMessage('status', 'Choose a valid status.');
        }
        $norm = static fn (?string $t): ?string => $t === null || trim($t) === '' ? null : substr(trim($t), 0, 5) . ':00';
        $checkIn = $norm($checkIn);
        $checkOut = $norm($checkOut);
        $db = App::db();
        $existing = $db->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $employeeId, 'd' => $date]);
        $effectiveIn = $checkIn ?? ($existing['check_in'] ?? null);
        if ($checkOut !== null && $effectiveIn === null) {
            throw \App\Core\ValidationException::withMessage('check_in', 'Enter the sign-in time as well.');
        }
        // Overnight shift: the sign-out is the next morning, so its clock time is earlier than the sign-in.
        $overnight = $this->shift !== null && App::get(ShiftService::class)->isOvernight($this->shift);
        if ($checkOut !== null && ($checkOut === $effectiveIn || ($checkOut < $effectiveIn && !$overnight))) {
            throw \App\Core\ValidationException::withMessage('check_out',
                'The sign-out time must be after the sign-in time' . ($overnight ? ', or the next morning for a night shift.' : '.'));
        }
        if ($status === 'auto' && $effectiveIn === null) {
            throw \App\Core\ValidationException::withMessage('check_in', 'Enter the sign-in time, or choose a status (e.g. Absent or Leave).');
        }
        $employee = $db->fetch('SELECT id, full_name FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $employeeId])
            ?? throw new BusinessRuleException('Employee not found.');
        $admin = $userId ? (string) $db->fetchValue('SELECT name FROM users WHERE id = :id', ['id' => $userId]) : 'HR';
        $note = 'Entered by ' . $admin . ': ' . mb_substr($reason, 0, 150);

        $extra = [];
        $leaveTypeId = null;
        if ($status === 'auto') {
            $d = $this->decideSignIn($employeeId, $date, new DateTimeImmutable($date . ' ' . $effectiveIn), $existing);
            $status = $d['status'];
            $leaveTypeId = $d['leave_type_id'];
            $extra['late_minutes'] = $d['late_minutes'];
            $extra['remarks'] = trim(($d['remarks'] ? $d['remarks'] . ' · ' : '') . $note);
        } else {
            $leaveTypeId = $existing && $existing['status'] === $status && $existing['leave_type_id'] ? (int) $existing['leave_type_id'] : null;
            // HR override is authoritative: compute late only from a sign-in time HR enters now; otherwise
            // clear any stale late (e.g. a tracker-set late) so marking a day Present removes a wrong late charge.
            if ($checkIn !== null) {
                $extra['late_minutes'] = max(0, intdiv(strtotime($date . ' ' . $checkIn) - $this->time($date, 'work_start_time', '09:00')->getTimestamp(), 60));
            } else {
                $extra['late_minutes'] = 0;
            }
            $extra['remarks'] = $note;
        }
        if ($checkIn !== null) {
            $extra['check_in'] = $checkIn;
        }
        if ($checkOut !== null) {
            $extra['check_out'] = $checkOut;
            $outTs = strtotime($date . ' ' . $checkOut);
            if ($overnight && $checkOut <= $effectiveIn) {
                $outTs += 86400; // next-day sign-out
            }
            $extra['worked_minutes'] = intdiv($outTs - strtotime($date . ' ' . $effectiveIn), 60);
        }
        $saved = App::get(AttendanceService::class)->mark($employeeId, $date, $status, $leaveTypeId, $extra, 'manual', $userId);
        // HR decided this day: the "no sign-out" rule no longer applies to it
        $db->update('attendance_records', ['missing_signout_at' => null, 'status_before_missing_signout' => null, 'leave_type_before_missing_signout' => null], ['id' => $saved['id']]);
        foreach (['in' => $checkIn, 'out' => $checkOut] as $type => $time) {
            if ($time !== null) {
                $db->insert('attendance_punches', [
                    'employee_id' => $employeeId, 'punch_type' => $type, 'punched_at' => $date . ' ' . $time, 'ip_address' => 'manual',
                    'user_agent' => mb_substr($note, 0, 255), 'result' => 'accepted', 'attendance_record_id' => (int) $saved['id'],
                ]);
            }
        }
        App::audit()->log('attendance.manual_entry', 'attendance', $saved['id'], 'Manual attendance for ' . $employee['full_name'] . ' on ' . format_date($date)
            . ($checkIn ? ' · in ' . substr($checkIn, 0, 5) : '') . ($checkOut ? ' · out ' . substr($checkOut, 0, 5) : '') . ' · ' . AttendanceStatus::meta($status)['label'],
            $existing, ['reason' => $reason, 'status' => $status, 'check_in' => $checkIn, 'check_out' => $checkOut], $userId);
        App::get(NotifyService::class)->toEmployee($employeeId, 'HR updated your attendance for ' . format_date($date, 'D, d M'),
            AttendanceStatus::meta($status)['label'] . ($effectiveIn ? ' · in ' . date('h:i A', strtotime($effectiveIn)) : '')
            . (($checkOut ?? ($existing['check_out'] ?? null)) ? ' · out ' . date('h:i A', strtotime((string) ($checkOut ?? $existing['check_out']))) : '') . ' — ' . $reason,
            '/portal/attendance', false);
        return $saved;
    }

    /** The signed-in employee's shift during the current call (set by context/punch/manualEntry/markAbsentees). */
    private ?array $shift = null;
    private ?bool $liveness = null;
    private ?string $challenge = null;
    /** @var array{latitude:float,longitude:float,location_accuracy:?int,office_distance:?int}|null where the phone was */
    private ?array $location = null;

    private function logPunch(int $employeeId, string $type, DateTimeImmutable $now, string $ip, string $ua, ?string $selfie, ?float $distance, string $result, ?string $reason, ?int $recordId = null): void
    {
        App::db()->insert('attendance_punches', ($this->location ?? []) + [
            'liveness_passed' => $this->liveness === null ? null : (int) $this->liveness,
            'liveness_challenge' => $this->challenge,
            'employee_id' => $employeeId,
            'punch_type' => $type,
            'punched_at' => $now->format('Y-m-d H:i:s'),
            'ip_address' => $ip,
            'user_agent' => mb_substr($ua, 0, 255),
            'selfie_path' => $selfie,
            'face_distance' => $distance === null ? null : number_format($distance, 4, '.', ''),
            'result' => $result,
            'reject_reason' => $reason === null ? null : mb_substr($reason, 0, 255),
            'attendance_record_id' => $recordId,
        ]);
    }

    /**
     * Tells the employee, the moment their face is rejected, with a phone push and an email as well
     * as the in-app bell. Besides letting a genuine employee retry, it is a security alert: if someone
     * else tried to sign in with their account, the real employee hears about it at once.
     *
     * The push and the email are only queued here (one quick row each); they are delivered right after
     * the response leaves, so the rejected sign-in still returns straight away.
     */
    private function notifyFaceRejected(array $employee, string $type, DateTimeImmutable $now): void
    {
        $when = $now->format('h:i A');
        App::get(NotifyService::class)->toEmployee(
            (int) $employee['id'],
            'Face rejected while signing ' . ($type === 'out' ? 'out' : 'in'),
            'We could not confirm it was you at ' . $when . ', so the attempt was not accepted. If this was you, face the camera in good light (no mask or sunglasses) and try again. If it was not you, tell HR right away.',
            '/portal/attendance',
            true // email ASAP
        );
    }

    private function alertOnRepeatedFailures(array $employee, DateTimeImmutable $now): void
    {
        $fails = (int) App::db()->fetchValue(
            "SELECT COUNT(*) FROM attendance_punches WHERE employee_id = :e AND result = 'rejected' AND reject_reason = 'Face did not match' AND DATE(punched_at) = :d",
            ['e' => $employee['id'], 'd' => $now->format('Y-m-d')]
        );
        if ($fails === self::MAX_FAILED_ATTEMPTS_ALERT) {
            App::get(NotifyService::class)->toPermission('attendance.edit', 'Face verification failed 3 times: ' . $employee['full_name'],
                'Check the sign-in photos in the sign-in log. Mark attendance manually if appropriate.', '/attendance/sign-ins?employee_id=' . $employee['id']);
        }
    }

    /**
     * Employees who signed in but left without signing out: a "Please sign out" reminder
     * some minutes after office end, and later the day counts against them
     * (Present → Half Day Absent; late → Absent). Covers yesterday too in case a run was missed.
     *
     * @return array{reminded:int,marked:int}
     */
    public function checkMissingSignOuts(?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $remindAfter = max(0, $this->settings()->int('signout_reminder_minutes', 15));
        $markAfter = max(0, $this->settings()->int('missing_signout_after_minutes', 60));
        $done = ['reminded' => 0, 'marked' => 0];
        if ($remindAfter === 0 && $markAfter === 0) {
            return $done;
        }
        $notify = App::get(NotifyService::class);
        $today = $now->format('Y-m-d');
        $rows = App::db()->fetchAll(
            "SELECT a.*, e.full_name FROM attendance_records a JOIN employees e ON e.id = a.employee_id
             WHERE a.attendance_date BETWEEN :from AND :to AND a.source = 'web' AND a.check_in IS NOT NULL AND a.check_out IS NULL
               AND a.missing_signout_at IS NULL AND a.status IN ('present','half_day_absent','half_day_leave') AND e.deleted_at IS NULL",
            ['from' => $now->modify('-1 day')->format('Y-m-d'), 'to' => $today]
        );
        foreach ($rows as $r) {
            $date = $r['attendance_date'];
            // Sales staff still working on an OPEN SRM day are not allowed to sign out yet: skip the
            // reminder and the no-sign-out penalty for them (the SRM auto-signs-them-out when it closes).
            if (App::get(\App\Services\Srm\SrmService::class)->blocksSignOut((int) $r['employee_id'], $date)) {
                continue;
            }
            $end = $this->time($date, 'work_end_time', '18:00');
            $penalty = $this->missingSignOutStatus($r);
            $deadline = $markAfter > 0 ? $end->modify("+$markAfter minutes") : null;

            if ($deadline !== null && $now >= $deadline) {
                $label = $penalty ? AttendanceStatus::meta($penalty)['label'] : null;
                try {
                    App::db()->update('attendance_records', [
                        'missing_signout_at' => $now->format('Y-m-d H:i:s'),
                        'status_before_missing_signout' => $penalty ? $r['status'] : null,
                        'leave_type_before_missing_signout' => $penalty ? $r['leave_type_id'] : null,
                        // this message replaces the general "marked absent" one
                        'absence_alert_at' => $r['absence_alert_at'] ?? $now->format('Y-m-d H:i:s'),
                    ], ['id' => $r['id']]);
                    if ($penalty) {
                        App::get(AttendanceService::class)->mark((int) $r['employee_id'], $date, $penalty, null, [
                            'remarks' => trim(($r['remarks'] ? $r['remarks'] . ' · ' : '') . 'No sign-out (was: ' . strtolower(AttendanceStatus::meta($r['status'])['label']) . ')'),
                        ], 'web', null);
                    }
                } catch (BusinessRuleException) {
                    continue; // payroll month finalized
                }
                $day = format_date($date, 'D, d M');
                if ($penalty) {
                    $notify->toEmployee((int) $r['employee_id'], 'No sign-out — ' . $day . ' is now ' . $label,
                        'You signed in at ' . date('h:i A', strtotime($r['check_in'])) . ' but did not sign out by ' . $deadline->format('h:i A') . ', so the day counts as ' . $label . '. If you were still in the office, sign out now from the office or tell HR.',
                        '/portal/attendance', true);
                    $notify->toPermission('attendance.edit', $r['full_name'] . ' did not sign out (' . $day . ')',
                        'Signed in at ' . date('h:i A', strtotime($r['check_in'])) . ', no sign-out by ' . $deadline->format('h:i A') . ' → ' . $label . '.', '/attendance/day?date=' . $date, $penalty === AttendanceStatus::ABSENT);
                } else {
                    // a half-day leave day: the leave half stands, the day stays Half Day Leave (decided automatically)
                    $notify->toEmployee((int) $r['employee_id'], 'Remember to sign out',
                        'You did not sign out on ' . $day . '. Your half-day leave stays as it is; please sign out every day.', '/portal/attendance', false);
                }
                $done['marked']++;
                continue;
            }
            if ($remindAfter > 0 && $r['signout_reminder_at'] === null && $date === $today && $now >= $end->modify("+$remindAfter minutes")) {
                App::db()->update('attendance_records', ['signout_reminder_at' => $now->format('Y-m-d H:i:s')], ['id' => $r['id']]);
                $notify->toEmployee((int) $r['employee_id'], 'Please sign out',
                    'The office closed at ' . $end->format('h:i A') . '. Open Crew and tap Sign out.'
                    . ($deadline && $penalty ? ' Not signed out by ' . $deadline->format('h:i A') . ' → today becomes ' . AttendanceStatus::meta($penalty)['label'] . '.' : ''),
                    '/portal', false);
                $done['reminded']++;
            }
        }
        return $done;
    }

    /** What a day becomes without a sign-out: Present → Half Day Absent; a late day → Absent; null = unchanged. */
    private function missingSignOutStatus(array $record): ?string
    {
        return match (true) {
            $record['status'] === AttendanceStatus::PRESENT => AttendanceStatus::HALF_DAY_ABSENT,
            $record['status'] === AttendanceStatus::HALF_DAY_ABSENT => AttendanceStatus::ABSENT,
            // late with a late notice (paid half day): came late as well
            $record['status'] === AttendanceStatus::HALF_DAY_LEAVE && str_contains((string) $record['remarks'], 'Late arrival') => AttendanceStatus::ABSENT,
            default => null,
        };
    }

    /**
     * Marks Absent for portal-sign-in employees who did not sign in, once the
     * working day is over. Covers the last few days so a missed cron run
     * catches up. Pending leave requests and locked payroll months are skipped.
     *
     * @return int records created
     */
    /**
     * Work-from-home workers who do not use the tracker (employees.auto_present = 1) are marked Present
     * on every working day automatically, so HR never has to track or sign them in.
     */
    public function markAutoPresent(?DateTimeImmutable $now = null, int $lookbackDays = 3): int
    {
        if (!$this->settings()->bool('web_attendance_enabled')) {
            return 0;
        }
        $now ??= new DateTimeImmutable();
        $db = App::db();
        $calendar = App::get(CalendarService::class);
        $locks = App::get(PayrollLockService::class);
        $attendance = App::get(AttendanceService::class);
        $shifts = App::get(ShiftService::class);
        $count = 0;
        for ($i = $lookbackDays; $i >= 0; $i--) {
            $date = $now->modify("-$i days")->format('Y-m-d');
            if ($locks->isLocked(Period::fromDate($date))) {
                continue;
            }
            $employees = $db->fetchAll(
                "SELECT e.id, e.full_name, e.shift_id FROM employees e
                 WHERE e.deleted_at IS NULL AND e.status = 'active' AND e.auto_present = 1 AND e.profile_status = 'approved'
                   AND e.joining_date <= :d AND (e.exit_date IS NULL OR e.exit_date >= :d2)
                   AND NOT EXISTS (SELECT 1 FROM attendance_records a WHERE a.employee_id = e.id AND a.attendance_date = :d3)",
                ['d' => $date, 'd2' => $date, 'd3' => $date]
            );
            foreach ($employees as $e) {
                $shift = $shifts->forEmployee($e);
                $working = $shift ? $shifts->isWorkingDate($shift, $date) : $calendar->isWorkingDate($date);
                if (!$working) {
                    continue;
                }
                $attendance->mark((int) $e['id'], $date, AttendanceStatus::PRESENT, null, ['remarks' => 'Work from home (no tracker) — always present'], 'auto', null);
                $count++;
            }
        }
        return $count;
    }

    public function markAbsentees(?DateTimeImmutable $now = null, int $lookbackDays = 3, bool $force = false): int
    {
        // $force = HR pressed "Mark absentees now": run even if the automatic toggle is off
        if ((!$force && !$this->settings()->bool('auto_absent_enabled')) || !$this->settings()->bool('web_attendance_enabled')) {
            return 0;
        }
        $now ??= new DateTimeImmutable();
        $db = App::db();
        $calendar = App::get(CalendarService::class);
        $locks = App::get(PayrollLockService::class);
        $requests = App::get(LeaveRequestService::class);
        $attendance = App::get(AttendanceService::class);
        $shifts = App::get(ShiftService::class);
        $count = 0;
        for ($i = $lookbackDays; $i >= 0; $i--) {
            $date = $now->modify("-$i days")->format('Y-m-d');
            if ($locks->isLocked(Period::fromDate($date))) {
                continue;
            }
            $employees = $db->fetchAll(
                "SELECT e.id, e.full_name, e.shift_id FROM employees e
                 WHERE e.deleted_at IS NULL AND e.status = 'active' AND e.attendance_provider IN ('web','remote') AND e.profile_status = 'approved'
                   AND e.auto_present = 0
                   AND e.joining_date <= :d AND (e.exit_date IS NULL OR e.exit_date >= :d2)
                   AND NOT EXISTS (SELECT 1 FROM attendance_records a WHERE a.employee_id = e.id AND a.attendance_date = :d3)",
                ['d' => $date, 'd2' => $date, 'd3' => $date]
            );
            foreach ($employees as $e) {
                $this->shift = $shifts->forEmployee($e);
                $working = $this->shift ? $shifts->isWorkingDate($this->shift, $date) : $calendar->isWorkingDate($date);
                if (!$working) {
                    continue;
                }
                // wait until sign-in has closed, or the shift / office hours are over
                if ($now < ($this->signInClosesAt($date) ?? $this->time($date, 'work_end_time', '18:00')->modify('+30 minutes'))) {
                    continue;
                }
                // work-from-home day: the time tracker decides it after the WFH hours
                if ($requests->hasOpenRequest((int) $e['id'], $date) || $requests->remoteDay((int) $e['id'], $date) !== null) {
                    continue;
                }
                // the employee and HR are told by AttendanceService (email, app and phone)
                $attendance->mark((int) $e['id'], $date, AttendanceStatus::ABSENT, null, ['remarks' => 'No sign-in'], 'auto', null);
                $count++;
            }
        }
        $this->shift = null;
        return $count;
    }

    /**
     * Reminds app sign-in employees who have not marked attendance yet on a working day:
     * an app notification, a phone alert and an email ("Your attendance is not marked").
     * At most "signin_reminder_max" per day (default 2), one "signin_reminder_interval_minutes"
     * apart (default 60), starting one interval after the shift begins and stopping once sign-in
     * closes (auto-absent then takes over). Anyone on pending or approved leave is skipped.
     * @return int reminders sent
     */
    public function remindUnmarked(?DateTimeImmutable $now = null): int
    {
        $s = $this->settings();
        if (!$s->bool('signin_reminder_enabled') || !$s->bool('web_attendance_enabled')) {
            return 0;
        }
        $now ??= new DateTimeImmutable();
        $date = $now->format('Y-m-d');
        $max = max(1, $s->int('signin_reminder_max', 2));
        $interval = max(5, $s->int('signin_reminder_interval_minutes', 60));
        $db = App::db();
        $calendar = App::get(CalendarService::class);
        $requests = App::get(LeaveRequestService::class);
        $shifts = App::get(ShiftService::class);
        $notify = App::get(NotifyService::class);
        // app sign-in employees only (remote workers are nudged by the tracker's away alerts)
        $employees = $db->fetchAll(
            "SELECT e.id, e.full_name, e.shift_id FROM employees e
             WHERE e.deleted_at IS NULL AND e.status = 'active' AND e.attendance_provider = 'web' AND e.profile_status = 'approved'
               AND e.joining_date <= :d AND (e.exit_date IS NULL OR e.exit_date >= :d2)
               AND NOT EXISTS (SELECT 1 FROM attendance_records a WHERE a.employee_id = e.id AND a.attendance_date = :d3)",
            ['d' => $date, 'd2' => $date, 'd3' => $date]
        );
        $sent = 0;
        foreach ($employees as $e) {
            $this->shift = $shifts->forEmployee($e);
            $working = $this->shift ? $shifts->isWorkingDate($this->shift, $date) : $calendar->isWorkingDate($date);
            if (!$working) {
                continue;
            }
            // on (pending or approved) leave → do not remind. Approved leave already has a
            // record so it is excluded above; this also covers a leave request still awaiting HR.
            if ($requests->hasOpenRequest((int) $e['id'], $date) || $requests->remoteDay((int) $e['id'], $date) !== null) {
                continue; // on leave, or working from home (the tracker app reminds them)
            }
            $start = $this->shift ? $shifts->window($this->shift, $date)[0] : $this->time($date, 'work_start_time', '09:00');
            $close = $this->signInClosesAt($date);
            if ($now < $start || ($close !== null && $now >= $close)) {
                continue; // before the shift starts, or sign-in already closed (auto-absent handles it)
            }
            $row = $db->fetch('SELECT * FROM attendance_reminders WHERE employee_id = :e AND remind_date = :d', ['e' => $e['id'], 'd' => $date]);
            if ($row && (int) $row['sent_count'] >= $max) {
                continue;
            }
            // first reminder one interval after the shift started; later ones one interval apart
            $since = $row && $row['last_sent_at'] ? new DateTimeImmutable($row['last_sent_at']) : $start;
            if ($now < $since->modify("+$interval minutes")) {
                continue;
            }
            $notify->toEmployee((int) $e['id'], 'Your attendance is not marked',
                'You have not signed in yet today. Please open the Crew app and mark your attendance now — or apply for leave if you are off. Without a sign-in you will be marked Absent for the day.',
                '/portal/attendance', true);
            if ($row) {
                $db->query('UPDATE attendance_reminders SET sent_count = sent_count + 1, last_sent_at = :t WHERE id = :id', ['t' => $now->format('Y-m-d H:i:s'), 'id' => $row['id']]);
            } else {
                $db->insert('attendance_reminders', ['employee_id' => (int) $e['id'], 'remind_date' => $date, 'sent_count' => 1, 'last_sent_at' => $now->format('Y-m-d H:i:s')]);
            }
            $sent++;
        }
        $this->shift = null;
        $db->query('DELETE FROM attendance_reminders WHERE remind_date < :d', ['d' => $now->modify('-7 days')->format('Y-m-d')]);
        return $sent;
    }

    /**
     * Why each active app/remote employee without a record today is NOT (yet) marked Absent.
     * Used by the "Mark absentees now" button to explain what is happening.
     * @return list<array{name:string,reason:string}>
     */
    public function absenteeReasons(?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $date = $now->format('Y-m-d');
        $db = App::db();
        $calendar = App::get(CalendarService::class);
        $requests = App::get(LeaveRequestService::class);
        $shifts = App::get(ShiftService::class);
        $out = [];
        if (!$this->settings()->bool('web_attendance_enabled')) {
            return [['name' => '', 'reason' => 'Portal sign-in is turned off (Settings → Employee portal), so auto-absent does not run.']];
        }
        // everyone active with no record today (any attendance source)
        $rows = $db->fetchAll(
            "SELECT e.id, e.full_name, e.attendance_provider, e.shift_id, e.profile_status FROM employees e
             WHERE e.deleted_at IS NULL AND e.status = 'active' AND e.joining_date <= :d AND (e.exit_date IS NULL OR e.exit_date >= :d2)
               AND NOT EXISTS (SELECT 1 FROM attendance_records a WHERE a.employee_id = e.id AND a.attendance_date = :d3)
             ORDER BY e.full_name",
            ['d' => $date, 'd2' => $date, 'd3' => $date]
        );
        foreach ($rows as $e) {
            $this->shift = $shifts->forEmployee($e);
            $reason = null;
            if (!in_array($e['attendance_provider'], ['web', 'remote'], true)) {
                $reason = 'Attendance source is "' . $e['attendance_provider'] . '", not app sign-in — auto-absent does not apply. Mark by hand if needed.';
            } elseif ($e['profile_status'] !== 'approved') {
                $reason = 'Profile is not approved yet.';
            } elseif (!($this->shift ? $shifts->isWorkingDate($this->shift, $date) : $calendar->isWorkingDate($date))) {
                $reason = 'Today is a day off (weekly off or holiday) for them.';
            } elseif ($requests->hasOpenRequest((int) $e['id'], $date)) {
                $reason = 'They have a pending leave request for today — decide the leave first.';
            } else {
                $close = $this->signInClosesAt($date) ?? $this->time($date, 'work_end_time', '18:00')->modify('+30 minutes');
                if ($now < $close) {
                    $reason = 'Sign-in is still open until ' . $close->format('h:i A') . '; they can still sign in. Marked after that.';
                }
            }
            if ($reason !== null) {
                $out[] = ['name' => $e['full_name'], 'reason' => $reason];
            }
        }
        $this->shift = null;
        return $out;
    }

    /** Deletes sign-in selfies older than the retention period (minimum 180 days). Records stay. */
    /**
     * Permanently deletes sign-in / sign-out photos to save storage (no trash: the files are unlinked).
     * The sign-in log rows (who, when, IP, face-match score, liveness) and attendance records are kept,
     * and so are the employees' enrolled face photos.
     *  - selfie_retention_days = 0 (default): photos of earlier days are removed straight away, and today's
     *    once everyone who signed in has signed out after office hours (or 3 hours after office end at the latest).
     *  - N > 0: photos older than N days are removed.
     */
    /**
     * Deletes sign-in log entries (and their photos) older than "sign_in_log_keep_minutes"
     * (default 60). Attendance records keep the sign-in / sign-out times; enrolled face photos stay.
     */
    public function pruneSignInLog(?DateTimeImmutable $now = null): int
    {
        $minutes = $this->settings()->int('sign_in_log_keep_minutes', 60);
        if ($minutes <= 0) {
            return 0;
        }
        $now ??= new DateTimeImmutable();
        $cutoff = $now->modify("-$minutes minutes")->format('Y-m-d H:i:s');
        $rows = App::db()->fetchAll('SELECT id, selfie_path FROM attendance_punches WHERE punched_at < :c ORDER BY id LIMIT 5000', ['c' => $cutoff]);
        if (!$rows) {
            return 0;
        }
        $storage = App::get(SelfieStorage::class);
        $keep = $this->enrolledPhotoPaths();
        foreach ($rows as $row) {
            if ($row['selfie_path'] && !isset($keep[$row['selfie_path']]) && ($path = $storage->path($row['selfie_path'])) !== null) {
                @unlink($path); // permanent delete
            }
        }
        [$in, $params] = Database::in(array_map(fn ($r) => (int) $r['id'], $rows), 'p');
        App::db()->query("DELETE FROM attendance_punches WHERE id IN $in", $params);
        return count($rows);
    }

    /** @return array<string,true> photo paths used as an employee's enrolled face */
    private function enrolledPhotoPaths(): array
    {
        $keep = [];
        foreach (App::db()->fetchAll('SELECT face_selfie_path, pending_face_selfie_path FROM employees') as $e) {
            foreach ($e as $path) {
                if ($path) {
                    $keep[$path] = true;
                }
            }
        }
        return $keep;
    }

    public function pruneSelfies(?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable();
        $days = max(0, $this->settings()->int('selfie_retention_days', 0));
        if ($days > 0) {
            $cutoff = $now->modify("-$days days");
        } else {
            $today = $now->format('Y-m-d');
            $cutoff = new DateTimeImmutable($today . ' 00:00:00');
            $end = $this->time($today, 'work_end_time', '18:00');
            if ($now >= $end) {
                $stillIn = (int) App::db()->fetchValue(
                    'SELECT COUNT(*) FROM attendance_records WHERE attendance_date = :d AND check_in IS NOT NULL AND check_out IS NULL', ['d' => $today]);
                if ($stillIn === 0 || $now >= $end->modify('+3 hours')) {
                    $cutoff = $now;
                }
            }
        }
        $rows = App::db()->fetchAll(
            'SELECT id, selfie_path FROM attendance_punches WHERE selfie_path IS NOT NULL AND punched_at < :c ORDER BY id LIMIT 5000',
            ['c' => $cutoff->format('Y-m-d H:i:s')]
        );
        $storage = App::get(SelfieStorage::class);
        $keep = array_flip(array_filter(array_merge(...array_map('array_values', App::db()->fetchAll('SELECT face_selfie_path, pending_face_selfie_path FROM employees')) ?: [[]])));
        foreach ($rows as $row) {
            $path = isset($keep[$row['selfie_path']]) ? null : $storage->path($row['selfie_path']);
            if ($path !== null) {
                @unlink($path); // permanent delete
            }
            App::db()->update('attendance_punches', ['selfie_path' => null], ['id' => $row['id']]);
        }
        return count($rows);
    }

    /** @return list<array<string,mixed>> */
    public function log(array $filters, int $limit = 100): array
    {
        $where = ['1=1'];
        $params = [];
        if (!empty($filters['employee_id'])) {
            $where[] = 'p.employee_id = :e';
            $params['e'] = (int) $filters['employee_id'];
        }
        if (!empty($filters['date'])) {
            $where[] = 'DATE(p.punched_at) = :d';
            $params['d'] = $filters['date'];
        }
        if (!empty($filters['result'])) {
            $where[] = 'p.result = :r';
            $params['r'] = $filters['result'];
        }
        return App::db()->fetchAll(
            'SELECT p.*, e.full_name, e.employee_code FROM attendance_punches p JOIN employees e ON e.id = p.employee_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY p.id DESC LIMIT ' . max(1, $limit),
            $params
        );
    }
}
