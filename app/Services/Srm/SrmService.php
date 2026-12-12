<?php

declare(strict_types=1);

namespace App\Services\Srm;

use App\Core\App;
use App\Exceptions\PayrollLockedException;
use App\Models\AttendanceStatus;
use App\Services\AttendanceService;
use App\Services\NotifyService;
use App\Services\PayrollLockService;
use App\Services\ShiftService;
use App\Services\CalendarService;
use App\Services\WorkHours;
use App\Support\Period;
use DateTimeImmutable;

/**
 * Orchestrates the Crew SRM (sales system) integration on the HR side. Everything here is a
 * no-op unless the module is switched on (setting "srm_enabled", default OFF) AND the employee
 * is in scope — the "SRM employees" list (business developers), or already linked to an SRM
 * account by email. HR never recalculates targets/warnings; it applies exactly what the SRM says.
 */
final class SrmService
{
    /** HR statuses where SRM data is ignored (and a mismatch is noted for HR). */
    private const IGNORE_STATUSES = [
        AttendanceStatus::LEAVE, AttendanceStatus::UNPAID_LEAVE,
        AttendanceStatus::HOLIDAY, AttendanceStatus::WEEKLY_OFF,
    ];

    private function db(): \App\Core\Database
    {
        return App::db();
    }

    private function client(): SrmClient
    {
        return App::get(SrmClient::class);
    }

    private function notify(): NotifyService
    {
        return App::get(NotifyService::class);
    }

    public function enabled(): bool
    {
        return App::settings()->bool('srm_enabled');
    }

    /** @return list<int> employee ids explicitly put in the SRM (business developers) list */
    public function scopeIds(): array
    {
        $raw = json_decode((string) App::settings()->get('srm_pilot_ids', '[]'), true);
        return is_array($raw) ? array_values(array_unique(array_map('intval', $raw))) : [];
    }

    /** Does the HR module manage this employee? (in the SRM employees list, or already linked.) */
    public function manages(int $employeeId): bool
    {
        if (!$this->enabled() || $employeeId <= 0) {
            return false;
        }
        if (in_array($employeeId, $this->scopeIds(), true)) {
            return true;
        }
        return (int) ($this->db()->fetchValue('SELECT srm_linked FROM employees WHERE id = :id', ['id' => $employeeId]) ?? 0) === 1;
    }

    /** The email this employee uses in the SRM: their explicit srm_email, else their login email. */
    public function emailFor(int $employeeId): ?string
    {
        $row = $this->db()->fetch(
            'SELECT e.srm_email, u.email FROM employees e LEFT JOIN users u ON u.employee_id = e.id AND u.deleted_at IS NULL
             WHERE e.id = :id AND e.deleted_at IS NULL ORDER BY u.id LIMIT 1',
            ['id' => $employeeId]
        );
        if ($row === null) {
            return null;
        }
        $email = trim((string) ($row['srm_email'] ?: $row['email']));
        return $email !== '' ? strtolower($email) : null;
    }

    private function log(string $action, string $direction, ?int $employeeId, ?string $email, bool $ok, ?int $status, ?string $errorCode, ?string $changed, ?string $message): void
    {
        $this->db()->insert('srm_sync_log', [
            'employee_id' => $employeeId, 'email' => $email, 'action' => $action, 'direction' => $direction,
            'http_status' => $status, 'ok' => $ok ? 1 : 0, 'error_code' => $errorCode,
            'changed' => $changed, 'message' => $message === null ? null : mb_substr($message, 0, 255),
        ]);
    }

    // ================================================================= one login (passwords)

    /**
     * Send an employee's new password to the SRM, now, with the plaintext in hand. Never stores or
     * logs the password. Never throws — a failure must not block the HR action; it is recorded and
     * retried at the employee's next sign-in ("sync on sign-in").
     */
    public function syncPassword(int $employeeId, string $plainPassword): void
    {
        if (!$this->manages($employeeId) || $plainPassword === '') {
            return;
        }
        $email = $this->emailFor($employeeId);
        if ($email === null) {
            return;
        }
        $name = (string) $this->db()->fetchValue('SELECT full_name FROM employees WHERE id = :id', ['id' => $employeeId]);
        $active = (string) $this->db()->fetchValue('SELECT status FROM employees WHERE id = :id', ['id' => $employeeId]) === 'active';
        try {
            $res = $this->client()->putEmployee(['email' => $email, 'name' => $name, 'password' => $plainPassword, 'active' => $active]);
            $this->db()->update('employees', [
                'srm_email' => $email, 'srm_linked' => 1,
                'srm_last_sync_at' => date('Y-m-d H:i:s'), 'srm_password_synced_at' => date('Y-m-d H:i:s'),
                'srm_last_error' => null,
            ], ['id' => $employeeId]);
            $this->log('put_employee', 'out', $employeeId, $email, true, 200, null, 'password', $res['created'] ?? false ? 'created' : 'password synced');
        } catch (SrmException $e) {
            // PROTECTED_ACCOUNT / EMAIL_OF_DELETED_USER are definite: show HR, never auto-retry.
            $this->db()->update('employees', ['srm_last_error' => mb_substr($e->srmCode . ': ' . $e->getMessage(), 0, 255)], ['id' => $employeeId]);
            $this->log('put_employee', 'out', $employeeId, $email, false, $e->httpStatus, $e->srmCode, 'password', $e->getMessage());
            if (in_array($e->srmCode, ['PROTECTED_ACCOUNT', 'EMAIL_OF_DELETED_USER'], true)) {
                $this->notify()->toPermission('srm.manage', 'SRM login not updated: ' . $name,
                    $e->srmCode === 'PROTECTED_ACCOUNT' ? 'This account is the SRM Super Admin — it is managed in the SRM and cannot be changed from HR.'
                        : 'This email belonged to a deleted SRM account; use a different email or ask the SRM owner.', '/settings/srm');
            }
        } catch (\Throwable $e) {
            $this->log('put_employee', 'out', $employeeId, $email, false, null, 'ERROR', 'password', $e->getMessage());
        }
    }

    /** Send a password set/changed/reset in HR to the SRM, resolving the employee from the user id. */
    public function syncPasswordByUser(int $userId, string $plainPassword): void
    {
        if (!$this->enabled() || $plainPassword === '') {
            return;
        }
        $employeeId = (int) ($this->db()->fetchValue('SELECT employee_id FROM users WHERE id = :id', ['id' => $userId]) ?: 0);
        if ($employeeId > 0) {
            $this->syncPassword($employeeId, $plainPassword);
        }
    }

    /** Right after a successful HR sign-in: send the password once if the SRM has not had it since the last change. */
    public function syncPasswordOnSignIn(int $userId, string $plainPassword): void
    {
        if (!$this->enabled()) {
            return;
        }
        $row = $this->db()->fetch(
            'SELECT e.id, e.srm_password_synced_at, u.password_changed_at
             FROM users u JOIN employees e ON e.id = u.employee_id
             WHERE u.id = :id AND e.deleted_at IS NULL',
            ['id' => $userId]
        );
        if ($row === null || !$this->manages((int) $row['id'])) {
            return;
        }
        $synced = $row['srm_password_synced_at'];
        $changed = $row['password_changed_at'];
        // send once: never synced, or the password changed after the last sync
        if ($synced !== null && $changed !== null && $synced >= $changed) {
            return;
        }
        $this->syncPassword((int) $row['id'], $plainPassword);
    }

    /** Queue a NON-password field change (name / active) for background delivery. Never carries a password. */
    public function queueFieldSync(int $employeeId, array $fields): void
    {
        if (!$this->manages($employeeId)) {
            return;
        }
        $email = $this->emailFor($employeeId);
        if ($email === null) {
            return;
        }
        unset($fields['password']);
        $payload = array_intersect_key($fields, ['name' => 1, 'active' => 1]);
        if ($payload === []) {
            return;
        }
        $this->db()->insert('srm_sync_queue', ['employee_id' => $employeeId, 'email' => $email, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE)]);
    }

    /** Cron: deliver queued field syncs with backoff (1, 5, 15 min). @return array{sent:int,failed:int} */
    public function processQueue(int $limit = 25): array
    {
        if (!$this->enabled()) {
            return ['sent' => 0, 'failed' => 0];
        }
        $rows = $this->db()->fetchAll(
            "SELECT * FROM srm_sync_queue WHERE status = 'pending' AND next_attempt_at <= :now ORDER BY id LIMIT " . max(1, $limit),
            ['now' => date('Y-m-d H:i:s')]
        );
        $sent = $failed = 0;
        foreach ($rows as $row) {
            $fields = json_decode((string) $row['payload'], true) ?: [];
            $fields['email'] = $row['email'];
            try {
                $this->client()->putEmployee($fields);
                $this->db()->update('srm_sync_queue', ['status' => 'done'], ['id' => $row['id']]);
                $this->db()->update('employees', ['srm_last_sync_at' => date('Y-m-d H:i:s'), 'srm_last_error' => null], ['id' => $row['employee_id']]);
                $this->log('put_employee', 'out', (int) $row['employee_id'], (string) $row['email'], true, 200, null, implode(',', array_keys(json_decode((string) $row['payload'], true) ?: [])), 'field sync');
                $sent++;
            } catch (SrmException $e) {
                $attempts = (int) $row['attempts'] + 1;
                $retry = $e->retryable && $attempts < 5;
                $backoff = [60, 300, 900, 900, 900][min($attempts, 4)];
                $this->db()->update('srm_sync_queue', [
                    'attempts' => $attempts, 'status' => $retry ? 'pending' : 'failed',
                    'next_attempt_at' => date('Y-m-d H:i:s', time() + $backoff), 'last_error' => mb_substr($e->srmCode . ': ' . $e->getMessage(), 0, 255),
                ], ['id' => $row['id']]);
                $this->db()->update('employees', ['srm_last_error' => mb_substr($e->srmCode . ': ' . $e->getMessage(), 0, 255)], ['id' => $row['employee_id']]);
                $this->log('put_employee', 'out', (int) $row['employee_id'], (string) $row['email'], false, $e->httpStatus, $e->srmCode, null, $e->getMessage());
                $failed++;
            }
        }
        return ['sent' => $sent, 'failed' => $failed];
    }

    // ================================================================= sign-out gate

    /**
     * Should HR let this employee sign out now? Returns null when the gate does not apply
     * (module off / not in scope / not app-sign-in / approved early-leave or leave today),
     * so the caller continues with the normal HR flow. Otherwise returns allowed + message.
     *
     * @return array{allowed:bool,message:?string}|null
     */
    public function signOutGate(array $employee, string $date): ?array
    {
        $employeeId = (int) ($employee['id'] ?? 0);
        if (!$this->manages($employeeId) || ($employee['attendance_provider'] ?? '') !== 'web') {
            return null;
        }
        // an approved "Leave early" or a leave for today bypasses the gate — HR rules apply
        $requests = App::get(\App\Services\LeaveRequestService::class);
        if ($requests->approvedEarlyLeave($employeeId, $date) !== null || $requests->remoteDay($employeeId, $date) !== null) {
            return null;
        }
        $email = $this->emailFor($employeeId);
        if ($email === null) {
            return null;
        }
        try {
            $res = $this->client()->signOutCheck($email);
        } catch (SrmException $e) {
            if ($e->srmCode === 'UNKNOWN_EMPLOYEE') {
                return null; // treat as no target → HR rules only
            }
            // never lock people in if the SRM is unreachable: allow, record, tell HR
            $this->log('sign_out_check', 'out', $employeeId, $email, false, $e->httpStatus, $e->srmCode, null, 'SRM check unavailable — sign-out allowed');
            $this->notify()->toPermission('srm.manage', 'SRM sign-out check unavailable',
                ($employee['full_name'] ?? 'An employee') . ' was allowed to sign out because the SRM did not answer.', '/settings/srm');
            return null;
        }
        $this->log('sign_out_check', 'out', $employeeId, $email, true, 200, null, null, (string) ($res['reason'] ?? ''));
        if (($res['allowed'] ?? true) === false) {
            return ['allowed' => false, 'message' => (string) ($res['message'] ?? 'Reach your SRM target before signing out.')];
        }
        return ['allowed' => true, 'message' => null];
    }

    // ================================================================= attendance intake

    /**
     * Upsert one SRM Day (webhook or pull) by its id, then apply it to HR. Idempotent: duplicates
     * update the same row. @return array the stored srm_attendance_days row
     */
    public function upsertDay(array $day, string $source): array
    {
        $srmId = trim((string) ($day['id'] ?? ''));
        if ($srmId === '') {
            throw new \InvalidArgumentException('SRM day is missing its id.');
        }
        $email = strtolower(trim((string) ($day['email'] ?? '')));
        $date = (string) ($day['date'] ?? '');
        $employeeId = $email !== '' ? (int) ($this->db()->fetchValue(
            'SELECT e.id FROM employees e LEFT JOIN users u ON u.employee_id = e.id
             WHERE (LOWER(e.srm_email) = :a OR LOWER(u.email) = :b) AND e.deleted_at IS NULL ORDER BY e.id LIMIT 1',
            ['a' => $email, 'b' => $email]
        ) ?: 0) : 0;

        $row = [
            'srm_day_id' => $srmId, 'employee_id' => $employeeId ?: null, 'email' => $email, 'srm_date' => $date,
            'target' => $this->intOrNull($day['target'] ?? null), 'submitted' => $this->intOrNull($day['submitted'] ?? null),
            'rows_left' => $this->intOrNull($day['left'] ?? null),
            'deadline' => $this->utc($day['deadline'] ?? null), 'deadline_time' => $day['deadlineTime'] ?? null,
            'extended' => !empty($day['extended']) ? 1 : 0,
            'check_in' => $this->utc($day['checkIn'] ?? null), 'check_out' => $this->utc($day['checkOut'] ?? null),
            'result' => $day['result'] ?? null, 'srm_mark' => $day['mark'] ?? null,
            'miss_no' => $this->intOrNull($day['missNo'] ?? null), 'warning' => $this->intOrNull($day['warning'] ?? null),
            'half_day' => !empty($day['halfDay']) ? 1 : 0, 'raw' => json_encode($day, JSON_UNESCAPED_UNICODE),
        ];
        $this->db()->query(
            'INSERT INTO srm_attendance_days (srm_day_id, employee_id, email, srm_date, target, submitted, rows_left, deadline, deadline_time, extended, check_in, check_out, result, srm_mark, miss_no, warning, half_day, raw)
             VALUES (:srm_day_id, :employee_id, :email, :srm_date, :target, :submitted, :rows_left, :deadline, :deadline_time, :extended, :check_in, :check_out, :result, :srm_mark, :miss_no, :warning, :half_day, :raw)
             ON DUPLICATE KEY UPDATE employee_id=VALUES(employee_id), srm_date=VALUES(srm_date), target=VALUES(target), submitted=VALUES(submitted),
               rows_left=VALUES(rows_left), deadline=VALUES(deadline), deadline_time=VALUES(deadline_time), extended=VALUES(extended),
               check_in=VALUES(check_in), check_out=VALUES(check_out), result=VALUES(result), srm_mark=VALUES(srm_mark),
               miss_no=VALUES(miss_no), warning=VALUES(warning), half_day=VALUES(half_day), raw=VALUES(raw)',
            $row
        );
        $stored = $this->db()->fetch('SELECT * FROM srm_attendance_days WHERE srm_day_id = :id', ['id' => $srmId]);
        $this->log('webhook', 'in', $employeeId ?: null, $email ?: null, true, null, null, null, $source . ': ' . ($day['result'] ?? '') . '/' . ($day['mark'] ?? ''));
        if ($employeeId > 0) {
            $this->applyDay($stored);
            $stored = $this->db()->fetch('SELECT * FROM srm_attendance_days WHERE srm_day_id = :id', ['id' => $srmId]);
        }
        return $stored ?? $row;
    }

    /**
     * Apply a stored SRM day to the HR record: status mapping (HALF_DAY downgrade), restore when it
     * is no longer a miss, and warnings/notices — each once per id. Never touches a locked month.
     */
    private function applyDay(array $stored): void
    {
        $employeeId = (int) $stored['employee_id'];
        $date = (string) $stored['srm_date'];
        $mark = (string) $stored['srm_mark'];
        if ($employeeId <= 0 || $date === '') {
            return;
        }
        // only on a working day for this employee
        if (!$this->isWorkingDay($employeeId, $date)) {
            return;
        }
        $record = $this->db()->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $employeeId, 'd' => $date]);

        // Warnings / half-day notices (once per id)
        $this->handleWarnings($stored, $record);

        // On leave/holiday/weekly-off: ignore SRM, note a mismatch for HR
        if ($record !== null && in_array($record['status'], self::IGNORE_STATUSES, true)) {
            return;
        }

        $attendance = App::get(AttendanceService::class);
        $applied = (int) $stored['applied'] === 1;

        if ($mark === 'HALF_DAY') {
            if ($applied || $record === null) {
                return; // already downgraded, or no HR base to downgrade yet
            }
            $target = $this->downgrade($record['status']);
            if ($target === null) {
                return; // nothing sensible to downgrade (e.g. already Absent)
            }
            try {
                $attendance->mark($employeeId, $date, $target, $record['leave_type_id'] ? (int) $record['leave_type_id'] : null, [
                    'remarks' => $this->appendRemark($record['remarks'], 'SRM: daily target missed — downgraded ' . AttendanceStatus::meta($record['status'])['label'] . ' → ' . AttendanceStatus::meta($target)['label']),
                ], 'srm', null);
                $this->db()->update('srm_attendance_days', ['applied' => 1, 'pre_status' => $record['status'], 'pre_leave_type_id' => $record['leave_type_id']], ['id' => $stored['id']]);
                App::audit()->log('srm.status_downgrade', 'attendance', (int) $record['id'], 'SRM downgraded ' . $date . ' to ' . AttendanceStatus::meta($target)['label'], ['status' => $record['status']], ['status' => $target]);
            } catch (PayrollLockedException) {
                $this->notify()->toPermission('srm.manage', 'SRM change after payroll lock', 'An SRM half-day for ' . $date . ' could not be applied — that month is locked.', '/settings/srm');
                $this->log('webhook', 'in', $employeeId, (string) $stored['email'], false, null, 'LOCKED', null, 'SRM change after payroll lock (' . $date . ')');
            }
            return;
        }

        // PRESENT / PENDING / EXCUSED: if we had downgraded this day, restore the earlier status
        if ($applied && in_array($mark, ['PRESENT', 'PENDING'], true) || ($applied && (string) $stored['result'] === 'EXCUSED')) {
            $pre = (string) $stored['pre_status'];
            if ($pre !== '' && AttendanceStatus::isValid($pre)) {
                try {
                    $attendance->mark($employeeId, $date, $pre, $stored['pre_leave_type_id'] ? (int) $stored['pre_leave_type_id'] : null, [
                        'remarks' => $this->appendRemark($record['remarks'] ?? null, 'SRM: day no longer a miss — restored ' . AttendanceStatus::meta($pre)['label']),
                    ], 'srm', null);
                    $this->db()->update('srm_attendance_days', ['applied' => 0], ['id' => $stored['id']]);
                    App::audit()->log('srm.status_restore', 'attendance', null, 'SRM restored ' . $date . ' to ' . AttendanceStatus::meta($pre)['label']);
                } catch (PayrollLockedException) {
                    $this->notify()->toPermission('srm.manage', 'SRM change after payroll lock', 'A restore for ' . $date . ' could not be applied — that month is locked.', '/settings/srm');
                }
            }
        }
    }

    /** Create the HR warning / half-day notice once per SRM day id, and withdraw it if the day stops being a miss. */
    private function handleWarnings(array $stored, ?array $record): void
    {
        $employeeId = (int) $stored['employee_id'];
        $warning = $stored['warning'] !== null ? (int) $stored['warning'] : null;
        $isMiss = (string) $stored['result'] === 'MISSED';
        $notified = (int) $stored['warning_notified'] === 1;

        if ($isMiss && ($warning === 1 || $warning === 2 || (int) $stored['half_day'] === 1) && !$notified) {
            $sub = (int) $stored['submitted'];
            $tgt = (int) $stored['target'];
            if ((int) $stored['half_day'] === 1) {
                $title = 'SRM target missed — half day (' . $stored['srm_date'] . ')';
                $body = "You did not complete your sales target ($sub/$tgt) on {$stored['srm_date']}. This is the 3rd miss or more this month, so it counts as a half day.";
            } else {
                $title = 'SRM daily target not completed — warning ' . $warning . ' of 2';
                $body = "You sent $sub of $tgt for approval on {$stored['srm_date']}. Warning $warning of 2 this month. From the 3rd miss it becomes a half day.";
            }
            $this->notify()->toEmployee($employeeId, $title, $body, '/portal/attendance', true);
            $this->notify()->toPermission('srm.manage', $title, ($record['full_name'] ?? '') . ' — ' . $body, '/settings/srm');
            $this->db()->update('srm_attendance_days', ['warning_notified' => 1], ['id' => $stored['id']]);
        } elseif (!$isMiss && $notified) {
            // later copy is no longer a miss (excused / completed) → withdraw
            $this->notify()->toEmployee($employeeId, 'SRM target notice withdrawn (' . $stored['srm_date'] . ')',
                'Your sales-target miss on ' . $stored['srm_date'] . ' was resolved in the SRM. The warning/half-day no longer applies.', '/portal/attendance', false);
            $this->db()->update('srm_attendance_days', ['warning_notified' => 0], ['id' => $stored['id']]);
        }
    }

    /** HALF_DAY downgrade map (section 5.C). null = nothing to downgrade. */
    private function downgrade(string $status): ?string
    {
        return match ($status) {
            AttendanceStatus::PRESENT => AttendanceStatus::HALF_DAY_ABSENT,
            AttendanceStatus::HALF_DAY_LEAVE => AttendanceStatus::HALF_LEAVE_HALF_ABSENT,
            AttendanceStatus::HALF_DAY_ABSENT => AttendanceStatus::ABSENT,
            default => null,
        };
    }

    // ================================================================= pulls & checks

    /** Cron pull for a date range, upserting each day by id. @return int days processed */
    public function pullRange(string $from, string $to, ?string $email = null): int
    {
        if (!$this->enabled()) {
            return 0;
        }
        try {
            $days = $this->client()->getAttendance($from, $to, $email);
        } catch (SrmException $e) {
            $this->log('get_attendance', 'in', null, $email, false, $e->httpStatus, $e->srmCode, null, $e->getMessage());
            return 0;
        }
        $n = 0;
        foreach ($days as $day) {
            try {
                $this->upsertDay($day, 'pull');
                $n++;
            } catch (\Throwable $e) {
                $this->log('get_attendance', 'in', null, $email, false, null, 'ERROR', null, $e->getMessage());
            }
        }
        return $n;
    }

    /**
     * Compare GET /employees with HR for the "one login" readiness and problems.
     * @return array{total:int,sent:int,waiting:list<string>,problems:list<string>}
     */
    public function loginReadiness(): array
    {
        $out = ['total' => 0, 'sent' => 0, 'waiting' => [], 'problems' => []];
        if (!$this->enabled() || !$this->client()->configured()) {
            return $out;
        }
        try {
            $srm = $this->client()->getEmployees();
        } catch (SrmException $e) {
            $out['problems'][] = 'Could not read SRM employees: ' . $e->getMessage();
            return $out;
        }
        foreach ($srm as $acct) {
            if (!empty($acct['protected'])) {
                continue; // Super Admin keeps their own password
            }
            if (($acct['active'] ?? true) === false) {
                continue;
            }
            $out['total']++;
            $email = strtolower((string) ($acct['email'] ?? ''));
            $emp = $this->db()->fetch(
                'SELECT e.id, e.full_name, e.status, e.srm_password_synced_at FROM employees e
                 LEFT JOIN users u ON u.employee_id = e.id WHERE (LOWER(e.srm_email)=:a OR LOWER(u.email)=:b) AND e.deleted_at IS NULL ORDER BY e.id LIMIT 1',
                ['a' => $email, 'b' => $email]
            );
            if ($emp === null) {
                $out['problems'][] = 'SRM account ' . $email . ' has no matching HR employee.';
                $out['waiting'][] = $acct['name'] ?? $email;
            } elseif ($emp['srm_password_synced_at'] === null) {
                $out['waiting'][] = (string) $emp['full_name'];
            } else {
                $out['sent']++;
            }
        }
        return $out;
    }

    private function isWorkingDay(int $employeeId, string $date): bool
    {
        $emp = $this->db()->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $employeeId]);
        if ($emp === null) {
            return false;
        }
        $shift = App::get(ShiftService::class)->forEmployee($emp);
        return $shift ? App::get(ShiftService::class)->isWorkingDate($shift, $date) : App::get(CalendarService::class)->isWorkingDate($date);
    }

    private function appendRemark(?string $existing, string $add): string
    {
        $existing = trim((string) $existing);
        return $existing !== '' ? $existing . ' · ' . $add : $add;
    }

    private function intOrNull(mixed $v): ?int
    {
        return $v === null || $v === '' ? null : (int) $v;
    }

    /** ISO-8601 UTC → "Y-m-d H:i:s" (UTC), or null. */
    private function utc(mixed $iso): ?string
    {
        if (!is_string($iso) || trim($iso) === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }
}
