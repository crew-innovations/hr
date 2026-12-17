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

    /** @return list<int> employee ids marked as SRM people (employee form "SRM access" = yes) */
    public function scopeIds(): array
    {
        return array_map('intval', $this->db()->fetchColumn("SELECT id FROM employees WHERE srm_access = 1 AND deleted_at IS NULL"));
    }

    /** The SRM role for an employee: ADMIN or TEAM_MEMBER (never SUPER_ADMIN — that is managed in the SRM). */
    public function roleFor(int $employeeId): string
    {
        return (string) $this->db()->fetchValue('SELECT srm_role FROM employees WHERE id = :id', ['id' => $employeeId]) === 'ADMIN' ? 'ADMIN' : 'TEAM_MEMBER';
    }

    /**
     * The employee's office hours as [workStart, workEnd] in "HH:MM" (their shift if set, else company
     * hours). The SRM uses workEnd as that person's deadline.
     * @return array{0:string,1:string}
     */
    public function officeHoursFor(int $employeeId): array
    {
        $emp = $this->db()->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $employeeId]);
        $shift = $emp ? App::get(ShiftService::class)->forEmployee($emp) : null;
        if ($shift !== null) {
            return [substr((string) $shift['start_time'], 0, 5), substr((string) $shift['end_time'], 0, 5)];
        }
        return $this->companyHours();
    }

    /** Company office hours [start, end] as "HH:MM". @return array{0:string,1:string} */
    public function companyHours(): array
    {
        $hm = static fn (string $v, string $d): string => preg_match('/^([01]?\d|2[0-3]):[0-5]\d/', trim($v)) ? substr(trim($v), 0, 5) : $d;
        return [
            $hm((string) App::settings()->get('work_start_time', '09:00'), '09:00'),
            $hm((string) App::settings()->get('work_end_time', '18:00'), '18:00'),
        ];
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

    /** The employee's HR login email (sent as hrEmail when it differs from the SRM email). */
    public function hrEmailFor(int $employeeId): ?string
    {
        $e = $this->db()->fetchValue('SELECT email FROM users WHERE employee_id = :id AND deleted_at IS NULL ORDER BY id LIMIT 1', ['id' => $employeeId]);
        $e = $e !== null ? strtolower(trim((string) $e)) : '';
        return $e !== '' ? $e : null;
    }

    /** Adds hrEmail to the SRM payload when the HR login email differs from the SRM email. @param array<string,mixed> $fields */
    private function withHrEmail(int $employeeId, string $srmEmail, array $fields): array
    {
        $hr = $this->hrEmailFor($employeeId);
        if ($hr !== null && $hr !== $srmEmail) {
            $fields['hrEmail'] = $hr;
        }
        return $fields;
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
        $emp = $this->db()->fetch('SELECT full_name, status, srm_access FROM employees WHERE id = :id', ['id' => $employeeId]);
        $name = (string) ($emp['full_name'] ?? '');
        $active = ($emp['status'] ?? '') === 'active' && (int) ($emp['srm_access'] ?? 0) === 1;
        [$workStart, $workEnd] = $this->officeHoursFor($employeeId);
        try {
            // the password sync creates/updates the account with everything (role + hours too).
            // email = the SRM email; hrEmail = the HR login email when it differs (different-email accounts).
            $res = $this->client()->putEmployee($this->withHrEmail($employeeId, $email, [
                'email' => $email, 'name' => $name, 'password' => $plainPassword,
                'role' => $this->roleFor($employeeId), 'workStart' => $workStart, 'workEnd' => $workEnd, 'active' => $active,
            ]));
            $this->db()->update('employees', [
                'srm_linked' => 1,
                'srm_last_sync_at' => date('Y-m-d H:i:s'), 'srm_password_synced_at' => date('Y-m-d H:i:s'),
                'srm_last_error' => null,
            ], ['id' => $employeeId]);
            $this->log('put_employee', 'out', $employeeId, $email, true, 200, null, 'password', $res['created'] ?? false ? 'created' : 'password synced');
        } catch (SrmException $e) {
            // PROTECTED_ACCOUNT / EMAIL_OF_DELETED_USER / EMAIL_IN_USE are definite: show HR, never auto-retry.
            $this->db()->update('employees', ['srm_last_error' => mb_substr($e->srmCode . ': ' . $e->getMessage(), 0, 255)], ['id' => $employeeId]);
            $this->log('put_employee', 'out', $employeeId, $email, false, $e->httpStatus, $e->srmCode, 'password', $e->getMessage());
            $this->notifyKeyError($e, $name);
        } catch (\Throwable $e) {
            $this->log('put_employee', 'out', $employeeId, $email, false, null, 'ERROR', 'password', $e->getMessage());
        }
    }

    /** Tell HR when the SRM refuses a definite reason (never auto-retry these). */
    private function notifyKeyError(SrmException $e, string $name): void
    {
        $msg = match ($e->srmCode) {
            'PROTECTED_ACCOUNT' => 'This account is the SRM Super Admin — it is managed in the SRM and cannot be changed from HR.',
            'EMAIL_OF_DELETED_USER' => 'This email belonged to a deleted SRM account; use a different email or ask the SRM owner.',
            'EMAIL_IN_USE' => 'This HR email is already used by another SRM account. Set the person\'s SRM email to their existing account, or ask the SRM owner.',
            default => null,
        };
        if ($msg !== null) {
            $this->notify()->toPermission('srm.manage', 'SRM login not updated: ' . $name, $msg, '/settings/srm');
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

    /** Queue a NON-password field change (name / role / hours / active) for background delivery. Never carries a password. */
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
        $payload = array_intersect_key($fields, ['name' => 1, 'role' => 1, 'workStart' => 1, 'workEnd' => 1, 'active' => 1, 'hrEmail' => 1]);
        if ($payload === []) {
            return;
        }
        $this->db()->insert('srm_sync_queue', ['employee_id' => $employeeId, 'email' => $email, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * HR decides an SRM person's details: queue name + role + office hours + active to the SRM.
     * Called when SRM access, role, name, shift/hours or employment status change. Skips the queue
     * for a person with no SRM account yet (the password sync creates them with these details).
     */
    public function syncEmployee(int $employeeId): void
    {
        if (!$this->manages($employeeId)) {
            return;
        }
        $emp = $this->db()->fetch('SELECT full_name, status, srm_access, srm_linked, srm_password_synced_at FROM employees WHERE id = :id', ['id' => $employeeId]);
        if ($emp === null) {
            return;
        }
        // not created in the SRM yet → the password sync will create it with role + hours
        if ($emp['srm_password_synced_at'] === null && (int) $emp['srm_linked'] === 0) {
            return;
        }
        [$workStart, $workEnd] = $this->officeHoursFor($employeeId);
        $srmEmail = $this->emailFor($employeeId) ?? '';
        $this->queueFieldSync($employeeId, $this->withHrEmail($employeeId, $srmEmail, [
            'name' => $emp['full_name'],
            'role' => $this->roleFor($employeeId),
            'workStart' => $workStart,
            'workEnd' => $workEnd,
            'active' => ($emp['status'] === 'active') && (int) $emp['srm_access'] === 1,
        ]));
    }

    /** Tell the SRM the company office hours (PUT /office-hours). Call when the module is enabled and when company hours change. */
    public function syncOfficeHours(): void
    {
        if (!$this->enabled() || !$this->client()->configured()) {
            return;
        }
        [$start, $end] = $this->companyHours();
        try {
            $this->client()->putOfficeHours($start, $end);
            $this->log('office_hours', 'out', null, null, true, 200, null, null, "$start-$end");
        } catch (SrmException $e) {
            $this->log('office_hours', 'out', null, null, false, $e->httpStatus, $e->srmCode, null, $e->getMessage());
        }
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
                $this->notifyKeyError($e, (string) $this->db()->fetchValue('SELECT full_name FROM employees WHERE id = :id', ['id' => $row['employee_id']]));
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
        $this->lastSignOut = $res;
        $this->log('sign_out_check', 'out', $employeeId, $email, true, 200, null, null, (string) ($res['reason'] ?? ''));
        if (($res['allowed'] ?? true) === false) {
            return ['allowed' => false, 'message' => (string) ($res['message'] ?? 'Reach your SRM target before signing out.')];
        }
        return ['allowed' => true, 'message' => null];
    }

    /** @var array<string,mixed>|null the last sign-out-check answer, for the employee's sign-out message */
    private ?array $lastSignOut = null;

    /**
     * A short, friendly line to show a sales employee when they sign out: how much is done / left,
     * or "Good work" when the target is complete. Null when the SRM did not apply today.
     */
    public function lastSignOutNote(): ?string
    {
        $r = $this->lastSignOut;
        if ($r === null) {
            return null;
        }
        $day = is_array($r['day'] ?? null) ? $r['day'] : [];
        $target = (int) ($day['target'] ?? 0);
        if ($target <= 0) {
            return null;
        }
        $sent = (int) ($day['submitted'] ?? 0);
        $left = max(0, $target - $sent);
        $reason = (string) ($r['reason'] ?? '');
        if ($reason === 'TARGET_REACHED' || $sent >= $target) {
            return "🎉 Good work! You completed today's target — $sent of $target done.";
        }
        if ($reason === 'EXCUSED') {
            return "Signed out. Today was excused in the SRM ($sent of $target done).";
        }
        // deadline passed below target (allowed to leave)
        return "Signed out with $sent of $target done — $left still pending for today's target.";
    }

    /** Is this employee not allowed to sign out yet (SRM day still OPEN)? Used to skip the missing-sign-out penalty. */
    public function blocksSignOut(int $employeeId, string $date): bool
    {
        if (!$this->manages($employeeId)) {
            return false;
        }
        $open = $this->db()->fetchValue(
            "SELECT 1 FROM srm_attendance_days WHERE employee_id = :e AND srm_date = :d AND result = 'OPEN' LIMIT 1",
            ['e' => $employeeId, 'd' => $date]
        );
        return (bool) $open;
    }

    /**
     * When an extra-time SRM day closes, sign the employee out automatically (no selfie / place check,
     * no penalty, no early-leave effect): COMPLETED after office end, MISSED (at the deadline) or EXCUSED.
     * A day COMPLETED before office end is left to the normal HR flow.
     */
    private function autoSignOut(?array $stored): void
    {
        if ($stored === null || (int) $stored['employee_id'] <= 0) {
            return;
        }
        $result = (string) $stored['result'];
        if (!in_array($result, ['COMPLETED', 'MISSED', 'EXCUSED'], true)) {
            return;
        }
        $employeeId = (int) $stored['employee_id'];
        $date = (string) $stored['srm_date'];
        $record = $this->db()->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $employeeId, 'd' => $date]);
        if ($record === null || ($record['source'] ?? '') !== 'web' || empty($record['check_in']) || !empty($record['check_out'])) {
            return; // not signed in via the app, or already signed out
        }
        $officeEnd = WorkHours::at($date, 'end');
        $closeLocal = $this->toLocal($stored['check_out']) ?? $this->toLocal($stored['deadline']) ?? $officeEnd;
        if ($result === 'COMPLETED' && $closeLocal < $officeEnd) {
            return; // finished before office end → normal HR sign-out applies
        }
        $time = $closeLocal->format('H:i:s');
        $worked = max(0, intdiv(strtotime($date . ' ' . $time) - strtotime($date . ' ' . $record['check_in']), 60));
        try {
            App::get(AttendanceService::class)->mark($employeeId, $date, (string) $record['status'], $record['leave_type_id'] ? (int) $record['leave_type_id'] : null, [
                'check_out' => $time, 'worked_minutes' => $worked,
                'remarks' => $this->appendRemark($record['remarks'], 'SRM auto sign-out (' . strtolower($result) . ')'),
            ], 'srm', null);
            $this->db()->update('attendance_records', ['missing_signout_at' => null, 'status_before_missing_signout' => null, 'leave_type_before_missing_signout' => null], ['id' => $record['id']]);
            $this->db()->update('srm_attendance_days', ['auto_signout_at' => date('Y-m-d H:i:s')], ['id' => $stored['id']]);
        } catch (PayrollLockedException) {
            // locked month — leave it, the restore/mapping guard already notifies HR
        }
    }

    /**
     * Compare the last N days' SRM days with HR and list what is out of step (for the HR admin page,
     * each fixable with "Fix" = re-apply). @return list<array{srm_day_id:string,date:string,employee:string,issue:string}>
     */
    public function logicCheck(int $days = 7): array
    {
        $diffs = [];
        $from = date('Y-m-d', strtotime("-$days days"));
        $rows = $this->db()->fetchAll(
            'SELECT d.*, e.full_name FROM srm_attendance_days d JOIN employees e ON e.id = d.employee_id
             WHERE d.srm_date >= :f ORDER BY d.srm_date DESC',
            ['f' => $from]
        );
        foreach ($rows as $d) {
            $rec = $this->db()->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :dt', ['e' => $d['employee_id'], 'dt' => $d['srm_date']]);
            $name = (string) $d['full_name'];
            if ((string) $d['srm_mark'] === 'HALF_DAY' && (string) $d['result'] === 'MISSED' && (int) $d['applied'] === 0
                && $rec !== null && !in_array($rec['status'], self::IGNORE_STATUSES, true) && $this->downgrade((string) $rec['status']) !== null) {
                $diffs[] = ['srm_day_id' => $d['srm_day_id'], 'date' => $d['srm_date'], 'employee' => $name, 'issue' => 'Half-day not applied to HR'];
            }
            if (((int) $d['warning'] === 1 || (int) $d['warning'] === 2 || (int) $d['half_day'] === 1) && (string) $d['result'] === 'MISSED' && (int) $d['warning_notified'] === 0) {
                $diffs[] = ['srm_day_id' => $d['srm_day_id'], 'date' => $d['srm_date'], 'employee' => $name, 'issue' => 'Warning/half-day notice not sent'];
            }
        }
        return $diffs;
    }

    /** Re-apply one SRM day to HR (the "Fix" button). */
    public function reapply(string $srmDayId): void
    {
        $d = $this->db()->fetch('SELECT * FROM srm_attendance_days WHERE srm_day_id = :id', ['id' => $srmDayId]);
        if ($d !== null) {
            $this->applyDay($d);
            $this->autoSignOut($this->db()->fetch('SELECT * FROM srm_attendance_days WHERE srm_day_id = :id', ['id' => $srmDayId]));
        }
    }

    /**
     * First-link helper: match SRM accounts to HR employees by email.
     * @return array{matched:list<array<string,mixed>>,srm_only:list<array<string,mixed>>,hr_only:list<array<string,mixed>>,error:?string}
     */
    public function firstLinkLists(): array
    {
        $out = ['matched' => [], 'srm_only' => [], 'hr_only' => [], 'error' => null];
        try {
            $srm = $this->client()->getEmployees();
        } catch (SrmException $e) {
            $out['error'] = $e->getMessage();
            return $out;
        }
        $hr = $this->db()->fetchAll(
            "SELECT e.id, e.full_name, COALESCE(e.srm_email, u.email) AS email FROM employees e
             LEFT JOIN users u ON u.employee_id = e.id WHERE e.deleted_at IS NULL AND e.status = 'active'"
        );
        $hrByEmail = [];
        foreach ($hr as $row) {
            if ($row['email']) {
                $hrByEmail[strtolower((string) $row['email'])] = $row;
            }
        }
        $srmEmails = [];
        foreach ($srm as $acct) {
            $email = strtolower((string) ($acct['email'] ?? ''));
            $srmEmails[$email] = true;
            if (isset($hrByEmail[$email])) {
                $out['matched'][] = ['email' => $email, 'srm_name' => $acct['name'] ?? '', 'hr_name' => $hrByEmail[$email]['full_name'], 'protected' => !empty($acct['protected'])];
            } else {
                $out['srm_only'][] = ['email' => $email, 'name' => $acct['name'] ?? '', 'protected' => !empty($acct['protected'])];
            }
        }
        foreach ($this->scopeIds() as $id) {
            $emp = $this->db()->fetch("SELECT e.full_name, COALESCE(e.srm_email, u.email) AS email FROM employees e LEFT JOIN users u ON u.employee_id = e.id WHERE e.id = :id", ['id' => $id]);
            if ($emp !== null && (!$emp['email'] || !isset($srmEmails[strtolower((string) $emp['email'])]))) {
                $out['hr_only'][] = ['name' => $emp['full_name'], 'email' => $emp['email']];
            }
        }
        return $out;
    }

    /**
     * The employee's "Sales target" card: today's live figures (from sign-out-check) plus this month's
     * warnings / half-days / days from the stored SRM days. @return array<string,mixed>|null
     */
    public function salesTargetCard(int $employeeId): ?array
    {
        if (!$this->manages($employeeId)) {
            return null;
        }
        $email = $this->emailFor($employeeId);
        if ($email === null) {
            return null;
        }
        $today = null;
        try {
            $res = $this->client()->signOutCheck($email);
            $today = is_array($res['day'] ?? null) ? $res['day'] : null;
        } catch (SrmException) {
            $today = null; // fall back to stored data
        }
        $monthStart = date('Y-m-01');
        $days = $this->db()->fetchAll(
            'SELECT * FROM srm_attendance_days WHERE employee_id = :e AND srm_date >= :m ORDER BY srm_date DESC',
            ['e' => $employeeId, 'm' => $monthStart]
        );
        $warnings = 0;
        $halfDays = 0;
        foreach ($days as $d) {
            if ((string) $d['result'] === 'MISSED' && ((int) $d['warning'] === 1 || (int) $d['warning'] === 2)) {
                $warnings++;
            }
            if ((int) $d['half_day'] === 1 && (string) $d['result'] === 'MISSED') {
                $halfDays++;
            }
        }
        return ['today' => $today, 'warnings' => $warnings, 'half_days' => $halfDays, 'days' => $days];
    }

    /** UTC "Y-m-d H:i:s" → DateTimeImmutable in the app timezone (Asia/Karachi). */
    private function toLocal(?string $utc): ?DateTimeImmutable
    {
        if (!is_string($utc) || trim($utc) === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone((string) \App\Core\Config::get('app.timezone', 'Asia/Karachi')));
        } catch (\Throwable) {
            return null;
        }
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
            'half_day' => !empty($day['halfDay']) ? 1 : 0, 'count_reset' => !empty($day['countReset']) ? 1 : 0,
            'raw' => json_encode($day, JSON_UNESCAPED_UNICODE),
        ];
        $this->db()->query(
            'INSERT INTO srm_attendance_days (srm_day_id, employee_id, email, srm_date, target, submitted, rows_left, deadline, deadline_time, extended, check_in, check_out, result, srm_mark, miss_no, warning, half_day, count_reset, raw)
             VALUES (:srm_day_id, :employee_id, :email, :srm_date, :target, :submitted, :rows_left, :deadline, :deadline_time, :extended, :check_in, :check_out, :result, :srm_mark, :miss_no, :warning, :half_day, :count_reset, :raw)
             ON DUPLICATE KEY UPDATE employee_id=VALUES(employee_id), srm_date=VALUES(srm_date), target=VALUES(target), submitted=VALUES(submitted),
               rows_left=VALUES(rows_left), deadline=VALUES(deadline), deadline_time=VALUES(deadline_time), extended=VALUES(extended),
               check_in=VALUES(check_in), check_out=VALUES(check_out), result=VALUES(result), srm_mark=VALUES(srm_mark),
               miss_no=VALUES(miss_no), warning=VALUES(warning), half_day=VALUES(half_day), count_reset=VALUES(count_reset), raw=VALUES(raw)',
            $row
        );
        $stored = $this->db()->fetch('SELECT * FROM srm_attendance_days WHERE srm_day_id = :id', ['id' => $srmId]);
        $this->log('webhook', 'in', $employeeId ?: null, $email ?: null, true, null, null, null, $source . ': ' . ($day['result'] ?? '') . '/' . ($day['mark'] ?? ''));
        if ($employeeId > 0) {
            $this->applyDay($stored);
            // working past office end on an extra-time day: when the SRM day closes, sign them out
            $this->autoSignOut($this->db()->fetch('SELECT * FROM srm_attendance_days WHERE srm_day_id = :id', ['id' => $srmId]));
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
        $reset = (int) ($stored['count_reset'] ?? 0) === 1; // SRM Admin reset this month's warnings

        if (!$reset && $isMiss && ($warning === 1 || $warning === 2 || (int) $stored['half_day'] === 1) && !$notified) {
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
        } elseif ($notified && (!$isMiss || $reset)) {
            // no longer a miss (excused/completed), or the SRM Admin reset this month → withdraw, keep the day
            $body = $reset
                ? 'The SRM admin reset your sales-target warnings for this month. This warning no longer counts; the next miss starts again at warning 1.'
                : 'Your sales-target miss on ' . $stored['srm_date'] . ' was resolved in the SRM. The warning/half-day no longer applies.';
            $this->notify()->toEmployee($employeeId, 'SRM target notice withdrawn (' . $stored['srm_date'] . ')', $body, '/portal/attendance', false);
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
