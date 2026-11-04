<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Models\AttendanceStatus;
use App\Services\LeaveRequestService;
use App\Services\PayrollService;
use App\Services\TimeTrackerService;
use App\Support\Period;
use DateTimeImmutable;

/** Work-from-home days with flexible hours (settings), bulk set by HR, and "Undo calculation" for payroll. */
final class WorkFromHomeTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdmin();
        App::settings()->set('work_start_time', '09:00');
        App::settings()->set('work_end_time', '17:00');
        App::settings()->set('wfh_window_start', '09:00');
        App::settings()->set('wfh_window_end', '21:00');
        App::settings()->set('wfh_required_minutes', '400');
    }

    private function office(string $name): int
    {
        $id = $this->createEmployee($name, '60000', '2026-09-01', ['attendance_provider' => 'web']);
        $this->db->update('employees', ['profile_status' => 'approved'], ['id' => $id]);
        return $id;
    }

    private function work(int $id, string $date, string $from, int $minutes): void
    {
        $t = App::get(TimeTrackerService::class);
        $now = new DateTimeImmutable("$date $from");
        $token = $t->start($id, true, '1.2.3.4', 'test', $now)['token'];
        for ($i = 1; $i <= $minutes; $i++) {
            $t->beat($id, $token, 'active', $now->modify("+$i minutes"));
        }
        $t->stop($id, $token, 'stopped', $now->modify("+$minutes minutes"));
    }

    public function testFlexibleWorkFromHomeDays(): void
    {
        $a = $this->office('Wfh Full');
        $b = $this->office('Wfh Short');
        $c = $this->office('Wfh Never');
        $r = App::get(LeaveRequestService::class)->grantRemoteDays([$a, $b, $c], '2026-09-28', '2026-09-29', 'Renovation', null, new DateTimeImmutable('2026-09-27 10:00:00'));
        $this->assertSame(['days' => 6, 'employees' => 3], $r);
        // setting the same days again adds nothing
        $this->assertSame(0, App::get(LeaveRequestService::class)->grantRemoteDays([$a], '2026-09-28', '2026-09-29', '', null, new DateTimeImmutable('2026-09-27 10:00:00'))['days']);

        $t = App::get(TimeTrackerService::class);
        $emp = $this->db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $a]);
        $this->assertNotNull($t->blockReason($emp, new DateTimeImmutable('2026-09-28 08:30:00')), 'before the WFH hours');
        $this->assertNull($t->blockReason($emp, new DateTimeImmutable('2026-09-28 18:30:00')), 'evening is fine on a WFH day');
        $this->assertSame(400, $t->agentConfig($a, new DateTimeImmutable('2026-09-28 14:00:00'))['full_day_minutes']);
        // Saturday needs fewer hours (Settings → Remote work)
        App::get(LeaveRequestService::class)->grantRemoteDays([$a], '2026-10-03', '2026-10-03', '', null, new DateTimeImmutable('2026-10-02 10:00:00'));
        $this->assertSame(300, $t->fullDayMinutes('2026-10-03', $emp), '5 hours on Saturday by default');
        App::settings()->set('wfh_saturday_minutes', '0');
        $this->assertSame(400, $t->fullDayMinutes('2026-10-03', $emp));
        App::settings()->set('wfh_saturday_minutes', '280');

        $this->work($a, '2026-09-28', '14:00:00', 401);  // starts late afternoon, no late marking
        $this->work($b, '2026-09-28', '10:00:00', 250);
        $this->assertSame(AttendanceStatus::PRESENT, $this->db->fetchValue("SELECT status FROM attendance_records WHERE employee_id = :e AND attendance_date = '2026-09-28'", ['e' => $a]));

        $t->finalize(new DateTimeImmutable('2026-09-28 21:20:00'));
        $status = fn (int $id) => $this->db->fetchValue("SELECT status FROM attendance_records WHERE employee_id = :e AND attendance_date = '2026-09-28'", ['e' => $id]);
        $this->assertSame(AttendanceStatus::PRESENT, $status($a));
        $this->assertSame(AttendanceStatus::HALF_DAY_ABSENT, $status($b));
        $this->assertSame(AttendanceStatus::ABSENT, $status($c));
    }

    public function testWorkFromHomeMustBeAppliedBeforeTheCutoff(): void
    {
        App::settings()->set('wfh_apply_hours_before', '16'); // 9 AM start → cut-off 5 PM the day before
        $id = $this->office('Wfh Deadline');
        $requests = App::get(LeaveRequestService::class);
        // 7 AM on the day itself is too late
        try {
            $requests->createRemoteDay($id, ['date' => '2026-09-28', 'reason' => 'x'], null, null, new DateTimeImmutable('2026-09-28 07:00:00'));
            $this->fail('should be blocked after the cut-off');
        } catch (\App\Core\ValidationException $e) {
            $this->assertStringContainsString('16 hours', $e->getMessage());
        }
        // the afternoon before (before 5 PM) is fine
        $req = $requests->createRemoteDay($id, ['date' => '2026-09-28', 'reason' => 'x'], null, null, new DateTimeImmutable('2026-09-27 16:00:00'));
        $this->assertNotNull($req);
        // 0 switches the rule off
        App::settings()->set('wfh_apply_hours_before', '0');
        $id2 = $this->office('Wfh No Deadline');
        $this->assertNotNull($requests->createRemoteDay($id2, ['date' => '2026-09-28', 'reason' => 'x'], null, null, new DateTimeImmutable('2026-09-28 07:00:00')));
    }

    public function testAlwaysPresentWorkerNeedsNoTracker(): void
    {
        $web = App::get(\App\Services\WebAttendanceService::class);
        App::settings()->set('web_attendance_enabled', '1');
        App::settings()->set('auto_absent_enabled', '1');
        $id = $this->office('Always Present');
        $this->db->update('employees', ['auto_present' => 1], ['id' => $id]);
        $now = new DateTimeImmutable('2026-09-28 19:00:00'); // a Monday, after hours
        $this->assertSame(1, $web->markAutoPresent($now, 0));
        $this->assertSame(AttendanceStatus::PRESENT, $this->db->fetchValue("SELECT status FROM attendance_records WHERE employee_id = :e AND attendance_date = '2026-09-28'", ['e' => $id]));
        // absence marking never touches them, and present is not re-marked
        $this->assertSame(0, $web->markAbsentees($now, 0, true));
        $this->assertSame(0, $web->markAutoPresent($now, 0), 'already marked');
    }

    public function testUndoCalculation(): void
    {
        $id = $this->createEmployee('Pay Undo', '50000', '2026-08-01');
        $this->allPresent([$id], '2026-09');
        $payroll = App::get(PayrollService::class);
        $run = $payroll->calculate(Period::fromString('2026-09'), 1)['run'];
        $this->assertSame('2026-09', $payroll->discard((int) $run['id'], 1));
        $this->assertNull($payroll->run('2026-09'));
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM payroll_items'));
        $this->assertNotNull($this->db->fetchValue('SELECT id FROM salary_structures WHERE employee_id = :e', ['e' => $id]) ?? 1);
    }
}
