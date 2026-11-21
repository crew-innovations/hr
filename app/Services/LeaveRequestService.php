<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Database;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Exceptions\BusinessRuleException;
use App\Models\AttendanceStatus;
use App\Support\Days;
use App\Support\Period;
use DateTimeImmutable;

/**
 * Leave requests from the employee portal.
 *
 * Rules (per leave type, editable under Leaves → Leave types):
 *  - min_notice_hours: the request must be made at least this many hours before
 *    the first requested working day starts (work start time). Casual leave = 12.
 *    NULL = may be requested any time (sick leave), including up to
 *    backdate_days in the past.
 *  - Approving writes Leave / Half Day Leave into attendance for each working
 *    day (paid from the balance, remainder unpaid, as everywhere else).
 *  - Rejecting marks past working days without a sign-in as Absent; future days
 *    become Absent automatically if the employee does not sign in.
 *
 * Late-arrival notices: sent before the work start time of that day. A late
 * sign-in covered by a (pending or approved) notice becomes a paid Half Day
 * Leave instead of Half Day Absent; if HR rejects the notice it reverts to
 * Half Day Absent.
 */
class LeaveRequestService
{
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now');
    }

    private function workStart(string $date): DateTimeImmutable
    {
        return WorkHours::at($date, 'start');
    }

    /** @return list<string> working dates inside the employee's employment */
    public function workingDates(array $employee, string $from, string $to): array
    {
        $calendar = App::get(CalendarService::class);
        $dates = [];
        for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) {
            $d = date('Y-m-d', $t);
            if ($calendar->isWorkingDate($d) && $d >= $employee['joining_date'] && (empty($employee['exit_date']) || $d <= $employee['exit_date'])) {
                $dates[] = $d;
            }
        }
        return $dates;
    }

    /** @return array<string,mixed> */
    private function employee(int $employeeId): array
    {
        $e = App::db()->fetch('SELECT * FROM employees WHERE id = :id AND deleted_at IS NULL', ['id' => $employeeId]);
        if ($e === null) {
            throw new BusinessRuleException('Employee not found.');
        }
        return $e;
    }

    /** @return list<array<string,mixed>> leave types employees may request */
    public function requestableTypes(): array
    {
        return App::db()->fetchAll('SELECT * FROM leave_types WHERE is_active = 1 AND requestable = 1 ORDER BY sort_order, name');
    }

    public function create(int $employeeId, array $input, ?int $userId, ?string $ip, ?DateTimeImmutable $now = null): int
    {
        $now ??= $this->now();
        $employee = $this->employee($employeeId);
        $data = Validator::validate($input, [
            'leave_type_id' => 'required|int', 'day_part' => 'required|in:full,half',
            'start_date' => 'required|date', 'end_date' => 'nullable|date', 'reason' => 'required|max:1000',
        ], ['leave_type_id' => 'Leave type', 'start_date' => 'Date', 'end_date' => 'End date']);
        $type = App::db()->fetch('SELECT * FROM leave_types WHERE id = :id AND is_active = 1 AND requestable = 1', ['id' => $data['leave_type_id']]);
        if ($type === null) {
            throw ValidationException::withMessage('leave_type_id', 'Choose a valid leave type.');
        }
        $start = $data['start_date'];
        $end = $data['day_part'] === 'half' ? $start : ($data['end_date'] ?: $start);
        if ($end < $start) {
            throw ValidationException::withMessage('end_date', 'The end date must be on or after the start date.');
        }
        if ((strtotime($end) - strtotime($start)) / 86400 > 31) {
            throw ValidationException::withMessage('end_date', 'A single request can cover at most 31 days.');
        }
        $dates = $this->workingDates($employee, $start, $end);
        if (!$dates) {
            throw ValidationException::withMessage('start_date', 'The selected dates contain no working days.');
        }
        $this->assertNotice($type, $dates[0], $now);
        foreach (array_unique(array_map(fn ($d) => substr($d, 0, 7), $dates)) as $period) {
            App::get(PayrollLockService::class)->assertUnlocked($period, 'Payroll for ' . period_label($period) . ' is already finalized; leave can no longer be requested for that month.');
        }
        $overlap = App::db()->fetchValue(
            "SELECT id FROM leave_requests WHERE employee_id = :e AND kind = 'leave' AND status IN ('pending','approved')
             AND start_date <= :end AND end_date >= :start LIMIT 1",
            ['e' => $employeeId, 'start' => $start, 'end' => $end]
        );
        if ($overlap) {
            throw ValidationException::withMessage('start_date', 'You already have a leave request for these dates.');
        }
        $rejected = App::db()->fetchValue(
            "SELECT id FROM leave_requests WHERE employee_id = :e AND kind = 'leave' AND status = 'rejected'
             AND start_date <= :end AND end_date >= :start LIMIT 1",
            ['e' => $employeeId, 'start' => $start, 'end' => $end]
        );
        if ($rejected) {
            throw ValidationException::withMessage('start_date', 'HR already rejected a leave request for these dates. You cannot request again — please talk to HR.');
        }
        $halves = count($dates) * ($data['day_part'] === 'half' ? 1 : 2);
        $id = App::db()->insert('leave_requests', [
            'employee_id' => $employeeId, 'kind' => 'leave', 'leave_type_id' => $type['id'],
            'start_date' => $start, 'end_date' => $end, 'day_part' => $data['day_part'],
            'working_days' => Days::fromHalves($halves), 'reason' => $data['reason'],
            'submitted_by' => $userId, 'submitted_ip' => $ip,
        ]);
        $what = $type['name'] . ' · ' . Days::format(Days::fromHalves($halves)) . ' day(s) from ' . format_date($start);
        App::audit()->log('leave_request.created', 'leave_request', $id, $employee['full_name'] . ' requested ' . $what, null, $data, $userId);
        $this->dispatchNewRequest($id, $employeeId, $employee, 'Leave request: ' . $employee['full_name'], $what . ' — ' . mb_substr($data['reason'], 0, 120));
        if (App::settings()->bool('slack_leave_alerts')) {
            App::get(SlackService::class)->toChannel(':palm_tree: *Leave request* from ' . $employee['full_name'] . ': ' . $what . ' — "' . mb_substr($data['reason'], 0, 150) . '"');
        }
        return $id;
    }

    /** Applies the leave type's notice / backdating rule. */
    public function assertNotice(array $type, string $firstDate, DateTimeImmutable $now): void
    {
        $startsAt = $this->workStart($firstDate);
        if ($type['min_notice_hours'] !== null) {
            $deadline = $startsAt->modify('-' . (int) $type['min_notice_hours'] . ' hours');
            if ($now > $deadline) {
                throw ValidationException::withMessage('start_date', sprintf(
                    '%s must be requested at least %d hours before the working day starts. For %s the deadline was %s.',
                    $type['name'], (int) $type['min_notice_hours'], format_date($firstDate, 'D, d M'), $deadline->format('d M, h:i A')
                ));
            }
            return;
        }
        $earliest = $now->setTime(0, 0)->modify('-' . (int) $type['backdate_days'] . ' days')->format('Y-m-d');
        if ($firstDate < $earliest) {
            throw ValidationException::withMessage('start_date', sprintf('%s can be requested at most %d day(s) in the past.', $type['name'], (int) $type['backdate_days']));
        }
    }

    public function createLateNotice(int $employeeId, array $input, ?int $userId, ?string $ip, ?DateTimeImmutable $now = null): int
    {
        $now ??= $this->now();
        $employee = $this->employee($employeeId);
        $data = Validator::validate($input, ['date' => 'required|date', 'expected_arrival' => 'required|time', 'reason' => 'required|max:1000'],
            ['expected_arrival' => 'Expected arrival time']);
        if (!$this->workingDates($employee, $data['date'], $data['date'])) {
            throw ValidationException::withMessage('date', 'That day is not a working day.');
        }
        if ($now >= $this->workStart($data['date'])) {
            throw ValidationException::withMessage('date', 'A late-arrival notice must be sent before the work start time (' . WorkHours::start($data['date']) . ') of that day.');
        }
        if (App::db()->fetchValue("SELECT id FROM leave_requests WHERE employee_id = :e AND kind = 'late_arrival' AND start_date = :d AND status IN ('pending','approved')", ['e' => $employeeId, 'd' => $data['date']])) {
            throw ValidationException::withMessage('date', 'You already sent a late-arrival notice for this day.');
        }
        $id = App::db()->insert('leave_requests', [
            'employee_id' => $employeeId, 'kind' => 'late_arrival', 'start_date' => $data['date'], 'end_date' => $data['date'],
            'day_part' => 'half', 'expected_arrival' => $data['expected_arrival'], 'working_days' => '0.5', 'reason' => $data['reason'],
            'submitted_by' => $userId, 'submitted_ip' => $ip,
        ]);
        App::audit()->log('leave_request.late_notice', 'leave_request', $id, $employee['full_name'] . ' will arrive late on ' . format_date($data['date']), null, $data, $userId);
        if (App::settings()->bool('slack_leave_alerts')) {
            App::get(SlackService::class)->toChannel(':hourglass: *' . $employee['full_name'] . '* will be late on ' . format_date($data['date'], 'D, d M') . ' (around ' . substr($data['expected_arrival'], 0, 5) . '): ' . mb_substr($data['reason'], 0, 150));
        }
        App::get(NotifyService::class)->toPermission('leave_requests.manage', 'Late arrival: ' . $employee['full_name'],
            format_date($data['date'], 'D, d M') . ' around ' . substr($data['expected_arrival'], 0, 5) . ' — ' . mb_substr($data['reason'], 0, 120), '/leave-requests');
        return $id;
    }

    /**
     * "Leave early": the employee asks HR to sign out before the office ends. Only an APPROVED
     * request allows an early sign-out without penalty; otherwise it counts as Half Day Absent.
     */
    public function createEarlyLeave(int $employeeId, array $input, ?int $userId, ?string $ip, ?DateTimeImmutable $now = null): int
    {
        $now ??= $this->now();
        $employee = $this->employee($employeeId);
        $data = Validator::validate($input, ['date' => 'required|date', 'leave_at' => 'required|time', 'reason' => 'required|max:1000'],
            ['leave_at' => 'Leaving at']);
        if (!$this->workingDates($employee, $data['date'], $data['date'])) {
            throw ValidationException::withMessage('date', 'That day is not a working day.');
        }
        if ($data['date'] < $now->format('Y-m-d')) {
            throw ValidationException::withMessage('date', 'Choose today or a later day.');
        }
        $start = WorkHours::start($data['date']);
        $end = WorkHours::end($data['date']);
        $at = substr($data['leave_at'], 0, 5);
        if ($at <= $start || $at >= $end) {
            throw ValidationException::withMessage('leave_at', 'Choose a time between ' . $start . ' and ' . $end . '.');
        }
        if (App::db()->fetchValue("SELECT id FROM leave_requests WHERE employee_id = :e AND kind = 'early_leave' AND start_date = :d AND status IN ('pending','approved')", ['e' => $employeeId, 'd' => $data['date']])) {
            throw ValidationException::withMessage('date', 'You already asked to leave early on this day.');
        }
        $id = App::db()->insert('leave_requests', [
            'employee_id' => $employeeId, 'kind' => 'early_leave', 'start_date' => $data['date'], 'end_date' => $data['date'],
            'day_part' => 'half', 'leave_at' => $data['leave_at'], 'working_days' => '0.0', 'reason' => $data['reason'],
            'submitted_by' => $userId, 'submitted_ip' => $ip,
        ]);
        App::audit()->log('leave_request.early_leave', 'leave_request', $id, $employee['full_name'] . ' asks to leave early on ' . format_date($data['date']) . ' at ' . $at, null, $data, $userId);
        if (App::settings()->bool('slack_leave_alerts')) {
            App::get(SlackService::class)->toChannel(':runner: *' . $employee['full_name'] . '* asks to leave early on ' . format_date($data['date'], 'D, d M') . ' at ' . $at . ': ' . mb_substr($data['reason'], 0, 150));
        }
        $this->dispatchNewRequest($id, $employeeId, $employee, 'Leave early: ' . $employee['full_name'],
            format_date($data['date'], 'D, d M') . ' at ' . $at . ' — ' . mb_substr($data['reason'], 0, 120));
        return $id;
    }

    // ---------------------------------------------------------------- team-lead (two-step) approval
    private function teamApprovalOn(): bool
    {
        return App::settings()->bool('team_approval_enabled');
    }

    /**
     * The team lead who approves this employee's leave / early-go first, or null when the feature is
     * off, the employee has no team lead, or the lead has no active login (then it goes straight to HR).
     *
     * @return array{id:int,full_name:string}|null
     */
    public function managerFor(int $employeeId): ?array
    {
        if (!$this->teamApprovalOn()) {
            return null;
        }
        $mid = (int) (App::db()->fetchValue('SELECT manager_id FROM employees WHERE id = :id', ['id' => $employeeId]) ?: 0);
        if ($mid <= 0 || $mid === $employeeId) {
            return null;
        }
        $lead = App::db()->fetch(
            "SELECT e.id, e.full_name FROM employees e JOIN users u ON u.employee_id = e.id AND u.status = 'active' AND u.deleted_at IS NULL
             WHERE e.id = :id AND e.deleted_at IS NULL AND e.status = 'active'",
            ['id' => $mid]
        );
        return $lead ?: null;
    }

    /** True when this employee is a team lead of at least one active report (and the feature is on). */
    public function isManager(int $employeeId): bool
    {
        if (!$this->teamApprovalOn()) {
            return false;
        }
        return (bool) App::db()->fetchValue("SELECT 1 FROM employees WHERE manager_id = :m AND deleted_at IS NULL AND status = 'active' LIMIT 1", ['m' => $employeeId]);
    }

    /**
     * Routes a brand-new leave / early-go request: to the team lead first when team approval is on and
     * the employee has one, otherwise straight to HR exactly as before.
     */
    private function dispatchNewRequest(int $requestId, int $employeeId, array $employee, string $title, string $body): void
    {
        $lead = $this->managerFor($employeeId);
        if ($lead !== null) {
            App::db()->update('leave_requests', ['manager_status' => 'pending', 'manager_id' => (int) $lead['id']], ['id' => $requestId]);
            App::get(NotifyService::class)->toEmployee((int) $lead['id'], 'Team request to review: ' . $employee['full_name'],
                $body . "\n\nOpen the Team tab to approve or reject.", '/portal/team');
            return;
        }
        App::get(NotifyService::class)->toPermission('leave_requests.manage', $title, $body, '/leave-requests');
    }

    private function kindLabel(array $r): string
    {
        return $r['kind'] === 'early_leave' ? 'early-go request' : 'leave request';
    }

    /** HR cannot approve or reject while the request is still waiting on the team lead. */
    private function assertHrMayAct(array $r): void
    {
        if ($this->teamApprovalOn() && ($r['manager_status'] ?? null) === 'pending') {
            throw new BusinessRuleException('This request is waiting for the team lead to approve first. You can act on it once the team lead has approved.');
        }
    }

    /** @return array{0:int,1:?int} [lead employee id, lead user id] after checking this request is this lead's to decide */
    private function assertManagerStage(array $r, int $leadEmployeeId): array
    {
        if (!$this->teamApprovalOn()) {
            throw new BusinessRuleException('Team-lead approval is turned off.');
        }
        if (!in_array($r['kind'], ['leave', 'early_leave'], true) || ($r['manager_status'] ?? null) !== 'pending' || $r['status'] !== 'pending') {
            throw new BusinessRuleException('This request is not waiting for your approval.');
        }
        if ((int) ($r['manager_id'] ?? 0) !== $leadEmployeeId || (int) $r['employee_id'] === $leadEmployeeId) {
            throw new BusinessRuleException('You are not the team lead for this request.');
        }
        $leadUserId = App::db()->fetchValue("SELECT id FROM users WHERE employee_id = :e AND status = 'active' AND deleted_at IS NULL LIMIT 1", ['e' => $leadEmployeeId]);
        return [$leadEmployeeId, $leadUserId !== null ? (int) $leadUserId : null];
    }

    /** Team lead approves (stage 1): the request now reaches HR for the final decision. Employee is not told yet. */
    public function managerApprove(int $requestId, int $leadEmployeeId, ?string $note = null): void
    {
        $r = $this->load($requestId);
        [, $leadUserId] = $this->assertManagerStage($r, $leadEmployeeId);
        App::db()->update('leave_requests', [
            'manager_status' => 'approved', 'manager_reviewed_by' => $leadUserId,
            'manager_reviewed_at' => $this->now()->format('Y-m-d H:i:s'), 'manager_note' => $note !== null ? mb_substr($note, 0, 500) : null,
        ], ['id' => $requestId]);
        App::audit()->log('leave_request.manager_approved', 'leave_request', $requestId,
            'Team lead approved ' . $r['full_name'] . "'s " . $this->kindLabel($r), null, ['note' => $note], $leadUserId);
        App::get(NotifyService::class)->toPermission('leave_requests.manage', 'Ready for HR: ' . $r['full_name'],
            'The team lead approved the ' . $this->kindLabel($r) . ' — ready for your final decision.', '/leave-requests');
    }

    /** Team lead rejects (stage 1): this is final. The employee is told (rejected) and HR is informed. */
    public function managerReject(int $requestId, int $leadEmployeeId, ?string $note = null): void
    {
        $r = $this->load($requestId);
        [, $leadUserId] = $this->assertManagerStage($r, $leadEmployeeId);
        App::db()->update('leave_requests', [
            'manager_status' => 'rejected', 'manager_reviewed_by' => $leadUserId,
            'manager_reviewed_at' => $this->now()->format('Y-m-d H:i:s'), 'manager_note' => $note !== null ? mb_substr($note, 0, 500) : null,
        ], ['id' => $requestId]);
        // a team-lead rejection is a final rejection: mark the days and tell the employee, as HR's reject does
        $this->reject($requestId, $leadUserId, trim('Team lead: ' . ((string) $note ?: 'not approved')));
        App::audit()->log('leave_request.manager_rejected', 'leave_request', $requestId,
            'Team lead rejected ' . $r['full_name'] . "'s " . $this->kindLabel($r), null, ['note' => $note], $leadUserId);
        App::get(NotifyService::class)->toPermission('leave_requests.manage', 'Team lead rejected: ' . $r['full_name'],
            'The team lead rejected the ' . $this->kindLabel($r) . '. No action needed.', '/leave-requests');
    }

    /** Requests that go through a given team lead. @return list<array<string,mixed>> */
    public function forManager(int $leadEmployeeId, bool $pendingOnly = true): array
    {
        $where = 'r.manager_id = :m';
        if ($pendingOnly) {
            $where .= " AND r.manager_status = 'pending' AND r.status = 'pending'";
        }
        return App::db()->fetchAll(
            "SELECT r.*, e.full_name, e.employee_code, lt.name AS leave_type_name
             FROM leave_requests r JOIN employees e ON e.id = r.employee_id LEFT JOIN leave_types lt ON lt.id = r.leave_type_id
             WHERE $where ORDER BY (r.manager_status = 'pending') DESC, r.id DESC LIMIT 100",
            ['m' => $leadEmployeeId]
        );
    }

    /** @return array<string,mixed>|null the APPROVED early-leave request for the date */
    public function approvedEarlyLeave(int $employeeId, string $date): ?array
    {
        return App::db()->fetch(
            "SELECT * FROM leave_requests WHERE employee_id = :e AND kind = 'early_leave' AND start_date = :d AND status = 'approved' ORDER BY id DESC LIMIT 1",
            ['e' => $employeeId, 'd' => $date]
        );
    }

    /** @return array<string,mixed>|null a pending or approved early-leave request for the date */
    public function earlyLeave(int $employeeId, string $date): ?array
    {
        return App::db()->fetch(
            "SELECT * FROM leave_requests WHERE employee_id = :e AND kind = 'early_leave' AND start_date = :d AND status IN ('pending','approved') ORDER BY id DESC LIMIT 1",
            ['e' => $employeeId, 'd' => $date]
        );
    }

    /**
     * "Fix my attendance": the employee tells HR the correct sign-in / sign-out times of a recent day
     * (forgot to sign out, phone problem, ...). Nothing changes until HR approves; then the same rules
     * as the app apply to the corrected times (late, leaving early).
     */
    public function createCorrection(int $employeeId, array $input, ?int $userId, ?string $ip, ?string $proofPath = null, ?DateTimeImmutable $now = null): int
    {
        $now ??= $this->now();
        $employee = $this->employee($employeeId);
        $data = Validator::validate($input, ['date' => 'required|date', 'check_in' => 'nullable|time', 'check_out' => 'nullable|time', 'reason' => 'required|max:1000'],
            ['check_in' => 'Signed in at', 'check_out' => 'Signed out at']);
        $in = !empty($data['check_in']) ? substr($data['check_in'], 0, 5) : null;
        $out = !empty($data['check_out']) ? substr($data['check_out'], 0, 5) : null;
        $days = max(1, App::settings()->int('correction_days_back', 7));
        if ($data['date'] > $now->format('Y-m-d')) {
            throw ValidationException::withMessage('date', 'Choose today or an earlier day.');
        }
        if ($data['date'] < $now->modify("-$days days")->format('Y-m-d')) {
            throw ValidationException::withMessage('date', "Only the last $days days can be corrected. Please talk to HR.");
        }
        if (!$this->workingDates($employee, $data['date'], $data['date'])) {
            throw ValidationException::withMessage('date', 'That day is not a working day.');
        }
        if ($in === null && $out === null) {
            throw ValidationException::withMessage('check_out', 'Enter the time you signed in, signed out, or both.');
        }
        $record = App::db()->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $employeeId, 'd' => $data['date']]);
        if ($in === null && empty($record['check_in'])) {
            throw ValidationException::withMessage('check_in', 'There is no sign-in on that day: enter the time you arrived as well.');
        }
        $effectiveIn = $in ?? substr((string) $record['check_in'], 0, 5);
        // Night-shift workers sign out the next morning, so the sign-out clock time is earlier
        // than the sign-in. Allow that for an overnight shift (e.g. in 05:16 PM, out 04:58 AM).
        $shifts = App::get(ShiftService::class);
        $shift = $shifts->forEmployee($employee);
        $overnight = $shift !== null && $shifts->isOvernight($shift);
        $nextDayOut = $out !== null && $overnight && $out <= $effectiveIn;
        if ($out !== null && ($out === $effectiveIn || ($out < $effectiveIn && !$overnight))) {
            throw ValidationException::withMessage('check_out', $overnight
                ? 'The sign-out must be after the sign-in (' . $effectiveIn . '), or the next morning for a night shift.'
                : 'The sign-out time must be after the sign-in time (' . $effectiveIn . ').');
        }
        if ($data['date'] === $now->format('Y-m-d')) {
            $inMoment = new DateTimeImmutable($data['date'] . ' ' . $effectiveIn);
            $outMoment = $out !== null ? (new DateTimeImmutable($data['date'] . ' ' . $out))->modify($nextDayOut ? '+1 day' : '+0 day') : null;
            if ($inMoment > $now || ($outMoment !== null && $outMoment > $now)) {
                throw ValidationException::withMessage('check_out', 'That time has not come yet.');
            }
        }
        $existing = App::db()->fetch("SELECT status FROM leave_requests WHERE employee_id = :e AND kind = 'correction' AND start_date = :d AND status IN ('pending','rejected') ORDER BY id DESC LIMIT 1", ['e' => $employeeId, 'd' => $data['date']]);
        if ($existing && $existing['status'] === 'pending') {
            throw ValidationException::withMessage('date', 'You already asked HR to fix this day. Wait for the answer or cancel it first.');
        }
        if ($existing && $existing['status'] === 'rejected') {
            throw ValidationException::withMessage('date', 'HR already rejected a fix request for this day. You cannot request again — please talk to HR.');
        }
        $id = App::db()->insert('leave_requests', [
            'employee_id' => $employeeId, 'kind' => 'correction', 'start_date' => $data['date'], 'end_date' => $data['date'],
            'day_part' => 'full', 'working_days' => '0.0', 'corr_check_in' => $in, 'corr_check_out' => $out, 'reason' => $data['reason'],
            'proof_path' => $proofPath, 'submitted_by' => $userId, 'submitted_ip' => $ip,
        ]);
        $what = trim(($in ? 'in ' . $in : '') . ($in && $out ? ', ' : '') . ($out ? 'out ' . $out : ''));
        App::audit()->log('leave_request.correction', 'leave_request', $id, $employee['full_name'] . ' asks to fix attendance of ' . format_date($data['date']) . ' (' . $what . ')', $record, $data, $userId);
        App::get(NotifyService::class)->toPermission('leave_requests.manage', 'Fix attendance: ' . $employee['full_name'],
            format_date($data['date'], 'D, d M') . ' — ' . $what . ' — ' . mb_substr($data['reason'], 0, 120), '/leave-requests');
        return $id;
    }

    /** "Work from home": the employee asks to work remotely on a day (time tracker on the PC). HR approves. */
    public function createRemoteDay(int $employeeId, array $input, ?int $userId, ?string $ip, ?DateTimeImmutable $now = null): int
    {
        $now ??= $this->now();
        $employee = $this->employee($employeeId);
        $data = Validator::validate($input, ['date' => 'required|date', 'reason' => 'required|max:1000']);
        $this->assertRemoteDay($employee, $data['date'], $now);
        $id = App::db()->insert('leave_requests', [
            'employee_id' => $employeeId, 'kind' => 'remote_day', 'start_date' => $data['date'], 'end_date' => $data['date'],
            'day_part' => 'full', 'working_days' => '0.0', 'reason' => $data['reason'], 'submitted_by' => $userId, 'submitted_ip' => $ip,
        ]);
        App::audit()->log('leave_request.remote_day', 'leave_request', $id, $employee['full_name'] . ' asks to work from home on ' . format_date($data['date']), null, $data, $userId);
        App::get(NotifyService::class)->toPermission('leave_requests.manage', 'Work from home: ' . $employee['full_name'],
            format_date($data['date'], 'D, d M') . ' — ' . mb_substr($data['reason'], 0, 120), '/leave-requests');
        return $id;
    }

    /** HR allows an office employee to work from home on a day (approved straight away). */
    public function grantRemoteDay(int $employeeId, string $date, string $note, ?int $hrUserId, ?DateTimeImmutable $now = null): int
    {
        $now ??= $this->now();
        $employee = $this->employee($employeeId);
        $data = Validator::validate(['date' => $date, 'reason' => $note], ['date' => 'required|date', 'reason' => 'max:1000']);
        $this->assertRemoteDay($employee, $data['date'], $now);
        $id = App::db()->insert('leave_requests', [
            'employee_id' => $employeeId, 'kind' => 'remote_day', 'start_date' => $data['date'], 'end_date' => $data['date'],
            'day_part' => 'full', 'working_days' => '0.0', 'reason' => trim((string) $data['reason']) ?: 'Allowed by HR', 'status' => 'approved',
            'submitted_by' => $hrUserId, 'reviewed_by' => $hrUserId, 'reviewed_at' => $now->format('Y-m-d H:i:s'),
        ]);
        App::audit()->log('leave_request.remote_day_granted', 'leave_request', $id, $employee['full_name'] . ' may work from home on ' . format_date($data['date']), null, $data, $hrUserId);
        App::get(NotifyService::class)->toEmployee($employeeId, 'Work from home on ' . format_date($data['date'], 'D, d M'),
            'HR allowed you to work from home. Open the Crew Tracker app on your computer and press Start — it records your time and attendance automatically.', '/portal/attendance', true);
        return $id;
    }

    /**
     * HR picks several employees and a date range to work from home (e.g. office renovation).
     * Every working day from today on is approved; days already set are skipped. One message per employee.
     * @param list<int> $employeeIds
     * @return array{days:int,employees:int}
     */
    public function grantRemoteDays(array $employeeIds, string $from, string $to, string $note, ?int $hrUserId, ?DateTimeImmutable $now = null): array
    {
        $now ??= $this->now();
        $data = Validator::validate(['from' => $from, 'to' => $to, 'note' => $note], ['from' => 'required|date', 'to' => 'required|date', 'note' => 'max:1000']);
        if ($data['to'] < $data['from']) {
            throw ValidationException::withMessage('to', 'The last day must be on or after the first day.');
        }
        if ((new DateTimeImmutable($data['from']))->diff(new DateTimeImmutable($data['to']))->days > 92) {
            throw ValidationException::withMessage('to', 'Choose at most 3 months at a time.');
        }
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if (!$employeeIds) {
            throw ValidationException::withMessage('employee_ids', 'Select at least one employee.');
        }
        $from = max($data['from'], $now->format('Y-m-d'));
        $reason = trim((string) $data['note']) ?: 'Allowed by HR';
        $days = 0;
        $people = 0;
        foreach ($employeeIds as $id) {
            $employee = App::db()->fetch("SELECT * FROM employees WHERE id = :id AND deleted_at IS NULL AND status = 'active'", ['id' => $id]);
            if ($employee === null || $employee['attendance_provider'] === 'remote' || $from > $data['to']) {
                continue;
            }
            $added = [];
            foreach ($this->workingDates($employee, $from, $data['to']) as $date) {
                $cutoff = $this->remoteApplyCutoff($employee, $date);
                if ($cutoff !== null && $now > $cutoff) {
                    continue; // too close to the start of that day (within the apply-hours-before window)
                }
                if (App::db()->fetchValue("SELECT id FROM leave_requests WHERE employee_id = :e AND kind = 'remote_day' AND start_date = :d AND status IN ('pending','approved')", ['e' => $id, 'd' => $date])) {
                    continue;
                }
                App::db()->insert('leave_requests', [
                    'employee_id' => $id, 'kind' => 'remote_day', 'start_date' => $date, 'end_date' => $date,
                    'day_part' => 'full', 'working_days' => '0.0', 'reason' => $reason, 'status' => 'approved',
                    'submitted_by' => $hrUserId, 'reviewed_by' => $hrUserId, 'reviewed_at' => $now->format('Y-m-d H:i:s'),
                ]);
                $added[] = $date;
            }
            if (!$added) {
                continue;
            }
            $days += count($added);
            $people++;
            $range = format_date(min($added), 'D, d M') . (count($added) > 1 ? ' – ' . format_date(max($added), 'D, d M') : '');
            App::audit()->log('leave_request.remote_days_granted', 'employee', $id, $employee['full_name'] . ' works from home ' . $range . ' (' . count($added) . ' day(s))', null, ['dates' => $added], $hrUserId);
            App::get(NotifyService::class)->toEmployee($id, 'Work from home: ' . $range,
                'HR set ' . count($added) . ' work-from-home day(s) for you. On those days open the Crew Tracker app on your computer and press Start — it records your time and attendance automatically.', '/portal/attendance', true);
        }
        return ['days' => $days, 'employees' => $people];
    }

    /** HR removes a work-from-home day that has not started yet. */
    public function cancelRemoteDay(int $requestId, ?int $hrUserId): void
    {
        $r = App::db()->fetch("SELECT * FROM leave_requests WHERE id = :id AND kind = 'remote_day' AND status IN ('pending','approved')", ['id' => $requestId])
            ?? throw new BusinessRuleException('Work-from-home day not found.');
        if (App::db()->fetchValue('SELECT id FROM time_sessions WHERE employee_id = :e AND work_date = :d LIMIT 1', ['e' => $r['employee_id'], 'd' => $r['start_date']])) {
            throw new BusinessRuleException('The employee already worked from home on that day, so it cannot be removed.');
        }
        App::db()->update('leave_requests', ['status' => 'cancelled', 'reviewed_by' => $hrUserId], ['id' => $requestId]);
        App::audit()->log('leave_request.remote_day_cancelled', 'leave_request', $requestId, 'Work-from-home day ' . format_date($r['start_date']) . ' removed', $r, null, $hrUserId);
    }

    /** @return list<array<string,mixed>> upcoming (and today's) work-from-home days */
    public function upcomingRemoteDays(string $from): array
    {
        return App::db()->fetchAll(
            "SELECT r.id, r.start_date, r.status, r.reason, e.id AS employee_id, e.full_name, e.employee_code FROM leave_requests r JOIN employees e ON e.id = r.employee_id
             WHERE r.kind = 'remote_day' AND r.status IN ('pending','approved') AND r.start_date >= :d AND e.deleted_at IS NULL ORDER BY r.start_date, e.full_name LIMIT 1000",
            ['d' => $from]
        );
    }

    private function assertRemoteDay(array $employee, string $date, DateTimeImmutable $now): void
    {
        if ($employee['attendance_provider'] === 'remote') {
            throw ValidationException::withMessage('date', 'You are a remote worker already; the time tracker is available every working day.');
        }
        if ($date < $now->format('Y-m-d')) {
            throw ValidationException::withMessage('date', 'Choose today or a later day.');
        }
        if (!$this->workingDates($employee, $date, $date)) {
            throw ValidationException::withMessage('date', 'That day is not a working day.');
        }
        $cutoff = $this->remoteApplyCutoff($employee, $date);
        if ($cutoff !== null && $now > $cutoff) {
            $hours = App::settings()->int('wfh_apply_hours_before', 16);
            throw ValidationException::withMessage('date', sprintf(
                'Work from home must be requested at least %d hours before the day starts. The cut-off for %s was %s.',
                $hours,
                format_date($date, 'D, d M'),
                $cutoff->format('D, d M \a\t g:i A')
            ));
        }
        if (App::db()->fetchValue("SELECT id FROM leave_requests WHERE employee_id = :e AND kind = 'remote_day' AND start_date = :d AND status IN ('pending','approved')", ['e' => $employee['id'], 'd' => $date])) {
            throw ValidationException::withMessage('date', 'There is already a work-from-home request for this day.');
        }
    }

    /**
     * The latest moment a work-from-home day may be applied for: that day's shift start minus the
     * configured hours (default 16). Returns null when the rule is switched off (hours = 0).
     */
    private function remoteApplyCutoff(array $employee, string $date): ?DateTimeImmutable
    {
        $hours = App::settings()->int('wfh_apply_hours_before', 16);
        if ($hours <= 0) {
            return null;
        }
        $shifts = App::get(ShiftService::class);
        $shift = $shifts->forEmployee($employee);
        $start = $shift
            ? $shifts->window($shift, $date)[0]
            : new DateTimeImmutable($date . ' ' . substr((string) App::settings()->get('work_start_time', '09:00'), 0, 5));
        return $start->modify("-$hours hours");
    }

    /** @return array<string,mixed>|null the approved work-from-home day */
    public function remoteDay(int $employeeId, string $date): ?array
    {
        return App::db()->fetch(
            "SELECT * FROM leave_requests WHERE employee_id = :e AND kind = 'remote_day' AND start_date = :d AND status = 'approved' ORDER BY id DESC LIMIT 1",
            ['e' => $employeeId, 'd' => $date]
        );
    }

    public function cancel(int $requestId, int $employeeId, ?int $userId): void
    {
        $r = App::db()->fetch('SELECT * FROM leave_requests WHERE id = :id AND employee_id = :e', ['id' => $requestId, 'e' => $employeeId]);
        if ($r === null || $r['status'] !== 'pending') {
            throw new BusinessRuleException('Only pending requests can be cancelled.');
        }
        App::db()->update('leave_requests', ['status' => 'cancelled'], ['id' => $requestId]);
        App::audit()->log('leave_request.cancelled', 'leave_request', $requestId, 'Leave request cancelled by employee', null, null, $userId);
    }

    private function load(int $requestId): array
    {
        $r = App::db()->fetch(
            'SELECT r.*, lt.name AS leave_type_name, e.full_name FROM leave_requests r JOIN employees e ON e.id = r.employee_id
             LEFT JOIN leave_types lt ON lt.id = r.leave_type_id WHERE r.id = :id',
            ['id' => $requestId]
        );
        if ($r === null) {
            throw new BusinessRuleException('Request not found.');
        }
        if ($r['status'] !== 'pending') {
            throw new BusinessRuleException('This request has already been ' . $r['status'] . '.');
        }
        return $r;
    }

    /**
     * @param string|null $exceptionReason approve as Exception Leave: paid, NOT taken from the monthly balance
     *                                      (bad weather, personal matter, extra leave beyond the balance, ...)
     */
    /**
     * @param ?string $correctionStatus for a "fix attendance" request, the status HR chose on approval
     *   (present / half_day_leave / half_day_absent), or 'auto' to let the corrected times decide.
     *   Defaults to Present, so approving a fix actually clears the absence instead of silently
     *   recomputing it back to Half Day Absent.
     */
    public function approve(int $requestId, ?int $reviewerId, ?string $note = null, ?string $exceptionReason = null, ?string $correctionStatus = null): void
    {
        $attendance = App::get(AttendanceService::class);
        $exceptionTypeId = null;
        if ($exceptionReason !== null) {
            $exceptionReason = trim($exceptionReason);
            if ($exceptionReason === '') {
                throw ValidationException::withMessage('exception_reason', 'Give the reason for the exception (e.g. bad weather, personal matter).');
            }
            $exceptionTypeId = (int) App::db()->fetchValue('SELECT id FROM leave_types WHERE always_paid = 1 AND is_active = 1 ORDER BY sort_order, id LIMIT 1')
                ?: throw new BusinessRuleException('No active exception leave type exists (Leaves → Leave types).');
        }
        App::db()->transaction(function (Database $db) use ($requestId, $reviewerId, $note, $attendance, $exceptionTypeId, $exceptionReason, $correctionStatus): void {
            $r = $this->load($requestId);
            $this->assertHrMayAct($r);
            $employee = $this->employee((int) $r['employee_id']);
            if ($r['kind'] === 'leave') {
                $status = $r['day_part'] === 'half' ? AttendanceStatus::HALF_DAY_LEAVE : AttendanceStatus::LEAVE;
                $typeId = $exceptionTypeId ?? (int) $r['leave_type_id'];
                $remarks = 'Leave request #' . $r['id'] . ' approved' . ($exceptionTypeId ? ' as exception — ' . mb_substr((string) $exceptionReason, 0, 150) : '');
                foreach ($this->workingDates($employee, $r['start_date'], $r['end_date']) as $date) {
                    $attendance->mark((int) $r['employee_id'], $date, $status, $typeId, ['remarks' => $remarks], 'request', $reviewerId);
                }
                if ($exceptionTypeId) {
                    $note = trim('Approved as exception leave (paid, not from your balance): ' . $exceptionReason . '. ' . (string) $note);
                }
            }
            if ($r['kind'] === 'correction') {
                $this->applyCorrection($r, $reviewerId, $correctionStatus ?? AttendanceStatus::PRESENT);
            }
            // late notice: nothing to write — the sign-in already used (or will use) the notice
            if ($r['kind'] === 'early_leave') {
                // signed out early before HR answered (Half Day Absent): now re-decide it by the sign-out time —
                // at/after the "counts as present" time it goes back to Present, before it a paid Half Day Leave
                $record = $db->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $r['employee_id'], 'd' => $r['start_date']]);
                if ($record && $record['status'] === AttendanceStatus::HALF_DAY_ABSENT && preg_match('/Left early at [0-9:APM ]+ without approval \(was: ([a-z_]+)\)/', (string) $record['remarks'], $m)) {
                    $web = App::get(WebAttendanceService::class);
                    $out = $record['check_out'] ? new DateTimeImmutable($r['start_date'] . ' ' . $record['check_out']) : null;
                    if ($out !== null && $out >= $web->earlyLeavePresentAfter($r['start_date'])) {
                        $attendance->mark((int) $r['employee_id'], $r['start_date'], $m[1], null,
                            ['remarks' => 'Left early at ' . $out->format('h:i A') . ' — approved by HR (request #' . $r['id'] . '), counts as Present'], 'request', $reviewerId);
                    } else {
                        $attendance->mark((int) $r['employee_id'], $r['start_date'], AttendanceStatus::HALF_DAY_LEAVE, $web->earlyLeaveLeaveType(),
                            ['remarks' => 'Left early' . ($out ? ' at ' . $out->format('h:i A') : '') . ' — approved by HR (request #' . $r['id'] . '), Half Day Leave'], 'request', $reviewerId);
                    }
                }
            }
            $db->update('leave_requests', ['status' => 'approved', 'reviewed_by' => $reviewerId, 'reviewed_at' => date('Y-m-d H:i:s'), 'review_note' => $note], ['id' => $requestId]);
            App::audit()->log('leave_request.approved', 'leave_request', $requestId, 'Request of ' . $r['full_name'] . ' approved', null, ['note' => $note], $reviewerId);
            App::get(NotifyService::class)->toEmployee((int) $r['employee_id'],
                match ($r['kind']) {
                    'leave' => 'Leave approved: ' . $r['leave_type_name'],
                    'early_leave' => 'You may leave early at ' . date('h:i A', strtotime('2000-01-01 ' . $r['leave_at'])),
                    'correction' => 'Attendance fixed',
                    'remote_day' => 'Work from home approved — use the time tracker on your computer',
                    default => 'Late arrival accepted',
                } . ' (' . format_date($r['start_date'], 'd M') . ($r['end_date'] !== $r['start_date'] ? ' – ' . format_date($r['end_date'], 'd M') : '') . ')',
                $note ?: null, '/portal/leave');
        });
    }

    public function reject(int $requestId, ?int $reviewerId, ?string $note = null, ?DateTimeImmutable $now = null): void
    {
        $now ??= $this->now();
        $attendance = App::get(AttendanceService::class);
        App::db()->transaction(function (Database $db) use ($requestId, $reviewerId, $note, $now, $attendance): void {
            $r = $this->load($requestId);
            $this->assertHrMayAct($r);
            $employee = $this->employee((int) $r['employee_id']);
            if ($r['kind'] === 'leave') {
                foreach ($this->workingDates($employee, $r['start_date'], $r['end_date']) as $date) {
                    $dayOver = $now >= WorkHours::at($date, 'end');
                    $record = $db->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $r['employee_id'], 'd' => $date]);
                    if ($dayOver && $record === null && !App::get(PayrollLockService::class)->isLocked(Period::fromDate($date))) {
                        $attendance->mark((int) $r['employee_id'], $date, AttendanceStatus::ABSENT, null, ['remarks' => 'Leave request #' . $r['id'] . ' rejected — no sign-in'], 'request', $reviewerId);
                    }
                }
            } elseif ($r['kind'] === 'late_arrival') {
                // A late sign-in that was treated as paid half day reverts to Half Day Absent.
                $record = $db->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $r['employee_id'], 'd' => $r['start_date']]);
                if ($record && $record['status'] === AttendanceStatus::HALF_DAY_LEAVE && str_contains((string) $record['remarks'], 'Late arrival (notified)')) {
                    $attendance->mark((int) $r['employee_id'], $r['start_date'], AttendanceStatus::HALF_DAY_ABSENT, null, ['remarks' => 'Late arrival — notice rejected'], 'request', $reviewerId);
                }
            }
            $db->update('leave_requests', ['status' => 'rejected', 'reviewed_by' => $reviewerId, 'reviewed_at' => date('Y-m-d H:i:s'), 'review_note' => $note], ['id' => $requestId]);
            App::audit()->log('leave_request.rejected', 'leave_request', $requestId, 'Request of ' . $r['full_name'] . ' rejected', null, ['note' => $note], $reviewerId);
            App::get(NotifyService::class)->toEmployee((int) $r['employee_id'],
                match ($r['kind']) { 'leave' => 'Leave not approved', 'early_leave' => 'Leaving early not approved', 'correction' => 'Attendance not changed', 'remote_day' => 'Work from home not approved', default => 'Late arrival notice not accepted' }
                    . ' (' . format_date($r['start_date'], 'd M') . ')',
                ($note ? $note . ' ' : '') . match ($r['kind']) {
                    'leave' => 'Days without a sign-in are marked absent.',
                    'early_leave' => 'Please stay until the end of office time; signing out early counts as Half Day Absent.',
                    'correction' => 'HR kept the attendance as it was.',
                    'remote_day' => 'Please come to the office and sign in as usual.',
                    default => 'The late sign-in counts as Half Day Absent.',
                }, '/portal/leave');
        });
    }

    /**
     * Writes the corrected times. $status is the result HR chose on approval:
     *  - a concrete status (present / half_day_leave / half_day_absent) is applied as-is — HR has
     *    accepted the fix, so the late/early penalties are NOT re-applied on top;
     *  - 'auto' lets the corrected times decide (late = half day, leaving early = half day).
     */
    private function applyCorrection(array $r, ?int $reviewerId, string $status = 'auto'): void
    {
        $web = App::get(WebAttendanceService::class);
        $date = $r['start_date'];
        $in = $r['corr_check_in'] ? substr($r['corr_check_in'], 0, 5) : null;
        $out = $r['corr_check_out'] ? substr($r['corr_check_out'], 0, 5) : null;
        $reason = 'Fix request #' . $r['id'] . ': ' . mb_substr((string) $r['reason'], 0, 120);
        $saved = $web->manualEntry((int) $r['employee_id'], $date, $in, $out, $status, $reason, $reviewerId);
        // Only when HR left it to the times ('auto') do the late/early rules apply; a status HR picked stands.
        $shifts = App::get(ShiftService::class);
        $shift = $shifts->forEmployee(App::db()->fetch('SELECT shift_id FROM employees WHERE id = :id', ['id' => $r['employee_id']]) ?? []);
        $effIn = !empty($saved['check_in']) ? substr((string) $saved['check_in'], 0, 5) : null;
        $outMoment = $out !== null
            ? (new DateTimeImmutable($date . ' ' . $out))->modify($shift !== null && $shifts->isOvernight($shift) && $effIn !== null && $out <= $effIn ? '+1 day' : '+0 day')
            : null;
        if ($status === 'auto' && $out !== null && $saved['status'] === AttendanceStatus::PRESENT
            && $outMoment < $web->signOutAllowedFrom((int) $r['employee_id'], $date)) {
            // an approved "Leave early" on that day makes it a paid Half Day Leave instead of Half Day Absent
            $approved = $this->approvedEarlyLeave((int) $r['employee_id'], $date) !== null;
            $outLabel = date('h:i A', strtotime('2000-01-01 ' . $out));
            if ($approved) {
                App::get(AttendanceService::class)->mark((int) $r['employee_id'], $date, AttendanceStatus::HALF_DAY_LEAVE, $web->earlyLeaveLeaveType(), [
                    'remarks' => trim($saved['remarks'] . ' · Left early at ' . $outLabel . ' (approved) — Half Day Leave'),
                ], 'manual', $reviewerId);
            } else {
                App::get(AttendanceService::class)->mark((int) $r['employee_id'], $date, AttendanceStatus::HALF_DAY_ABSENT, null, [
                    'remarks' => trim($saved['remarks'] . ' · Left early at ' . $outLabel . ' without approval (was: present)'),
                ], 'manual', $reviewerId);
            }
        }
    }

    /** A pending leave request covers the date (auto-absent waits for HR). */
    public function hasOpenRequest(int $employeeId, string $date): bool
    {
        return (bool) App::db()->fetchValue(
            "SELECT id FROM leave_requests WHERE employee_id = :e AND kind = 'leave' AND status = 'pending' AND start_date <= :d AND end_date >= :d2 LIMIT 1",
            ['e' => $employeeId, 'd' => $date, 'd2' => $date]
        );
    }

    /** @return array<string,mixed>|null pending/approved late notice for the date */
    public function lateNotice(int $employeeId, string $date): ?array
    {
        return App::db()->fetch(
            "SELECT * FROM leave_requests WHERE employee_id = :e AND kind = 'late_arrival' AND start_date = :d AND status IN ('pending','approved') LIMIT 1",
            ['e' => $employeeId, 'd' => $date]
        );
    }

    /** @return list<array<string,mixed>> */
    public function forEmployee(int $employeeId, int $limit = 50): array
    {
        return App::db()->fetchAll(
            'SELECT r.*, lt.name AS leave_type_name, u.name AS reviewer FROM leave_requests r LEFT JOIN leave_types lt ON lt.id = r.leave_type_id
             LEFT JOIN users u ON u.id = r.reviewed_by WHERE r.employee_id = :e ORDER BY r.id DESC LIMIT ' . max(1, $limit),
            ['e' => $employeeId]
        );
    }
}
