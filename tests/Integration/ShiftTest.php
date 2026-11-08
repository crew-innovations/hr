<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Services\ShiftService;
use App\Services\TimeTrackerService;
use App\Exceptions\BusinessRuleException;
use DateTimeImmutable;

/** Custom work shifts, incl. overnight tracked night shift (v1.12). */
final class ShiftTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdmin();
        App::settings()->set('work_start_time', '09:00');
        App::settings()->set('work_end_time', '18:00');
        App::settings()->set('weekend_days', '7');
        App::settings()->set('break_enabled', '0');
    }

    private function nightShift(): int
    {
        return App::get(ShiftService::class)->save([
            'name' => 'Night US', 'mode' => 'remote', 'start_time' => '18:00', 'end_time' => '04:00',
            'weekly_off' => [6], 'full_day_minutes_h' => '9', 'break_flexible' => '1',
        ], null, 1);
    }

    private int $seq = 0;
    private function remoteOnShift(int $shiftId): int
    {
        $id = $this->createEmployee('Night Worker ' . (++$this->seq), '80000', '2026-09-01', ['attendance_provider' => 'remote', 'shift_id' => $shiftId]);
        $this->db->update('employees', ['profile_status' => 'approved'], ['id' => $id]);
        return $id;
    }

    public function testNightShiftWeeklyOffIsSaturdayNotSundayInPayroll(): void
    {
        // company weekly off is Sunday (weekend_days = 7), but this night shift is off on Saturday.
        $id = $this->remoteOnShift($this->nightShift());
        $employee = $this->db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $id]);
        $summary = App::get(\App\Services\PayrollService::class)->attendanceSummary($employee, \App\Support\Period::fromString('2026-09'));
        $unmarked = array_column(array_filter($summary['problem_days'], fn ($p) => $p['what'] === 'Not marked'), 'date');
        // Saturday is this employee's weekly-off → never counted against them
        $this->assertNotContains('2026-09-05', $unmarked, 'Saturday is the night-shift weekly off');
        $this->assertNotContains('2026-09-12', $unmarked);
        // Sunday IS a working day for this shift → an unmarked day that needs attendance
        $this->assertContains('2026-09-06', $unmarked, 'Sunday is a working day for the night shift');
        $this->assertContains('2026-09-13', $unmarked);
    }

    public function testOvernightShiftWindowAndWorkDate(): void
    {
        $sid = $this->nightShift();
        $shift = App::get(ShiftService::class)->find($sid);
        $svc = App::get(ShiftService::class);
        $this->assertTrue($svc->isOvernight($shift));
        // Mon 2026-09-28 18:00 -> Tue 04:00
        [$start, $end] = $svc->window($shift, '2026-09-28');
        $this->assertSame('2026-09-28 18:00', $start->format('Y-m-d H:i'));
        $this->assertSame('2026-09-29 04:00', $end->format('Y-m-d H:i'));
        $this->assertSame(540, $svc->fullDayMinutes($shift, '2026-09-28'), '9 hours');
        // a moment after midnight still belongs to Monday's shift
        $this->assertSame('2026-09-28', $svc->workDateFor($shift, new DateTimeImmutable('2026-09-29 01:30')));
        $this->assertSame('2026-09-28', $svc->workDateFor($shift, new DateTimeImmutable('2026-09-28 18:30')));
        $this->assertNull($svc->workDateFor($shift, new DateTimeImmutable('2026-09-29 10:00')), 'daytime = outside the shift');
        // Saturday off
        $this->assertFalse($svc->isWorkingDate($shift, '2026-10-03'));
        $this->assertTrue($svc->isWorkingDate($shift, '2026-10-02'));
    }

    public function testNightShiftCorrectionAllowsNextMorningSignOut(): void
    {
        $requests = App::get(\App\Services\LeaveRequestService::class);
        $id = $this->remoteOnShift($this->nightShift()); // 18:00 -> 04:00 overnight
        $now = new DateTimeImmutable('2026-09-29 10:00:00'); // the morning after the Monday shift

        // in 05:16 PM, out 04:58 AM (next day) must be accepted for an overnight shift
        $reqId = $requests->createCorrection($id, [
            'date' => '2026-09-28', 'check_in' => '17:16', 'check_out' => '04:58', 'reason' => 'tracker disconnected, 3 AM auto-logout',
        ], null, '127.0.0.1', null, $now);
        $row = $this->db->fetch('SELECT * FROM leave_requests WHERE id = :id', ['id' => $reqId]);
        $this->assertSame('17:16:00', $row['corr_check_in']);
        $this->assertSame('04:58:00', $row['corr_check_out']);

        // HR approves -> Present, with the hours counted across midnight (~11h42m, not negative)
        $requests->approve($reqId, 1);
        $rec = $this->db->fetch("SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = '2026-09-28'", ['e' => $id]);
        $this->assertSame('present', $rec['status']);
        $this->assertSame(702, (int) $rec['worked_minutes'], '17:16 -> next-day 04:58 = 11h42m');
    }

    public function testDayShiftStillRejectsSignOutBeforeSignIn(): void
    {
        $requests = App::get(\App\Services\LeaveRequestService::class);
        // a normal day-shift (remote) worker: out before in is still an error
        $sid = App::get(ShiftService::class)->save([
            'name' => 'Day', 'mode' => 'remote', 'start_time' => '09:00', 'end_time' => '18:00',
            'weekly_off' => [7], 'full_day_minutes_h' => '8', 'break_flexible' => '1',
        ], null, 1);
        $id = $this->remoteOnShift($sid);
        $this->expectException(\App\Core\ValidationException::class);
        $requests->createCorrection($id, [
            'date' => '2026-09-28', 'check_in' => '09:10', 'check_out' => '04:58', 'reason' => 'typo',
        ], null, '127.0.0.1', null, new DateTimeImmutable('2026-09-29 10:00:00'));
    }

    public function testNightWorkerTrackedHoursDecideTheDay(): void
    {
        $t = App::get(TimeTrackerService::class);
        $id = $this->remoteOnShift($this->nightShift());
        $emp = fn () => $this->db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $id]);

        // cannot start in the afternoon (before the shift)
        $this->assertStringContainsString('shift', (string) $t->blockReason($emp(), new DateTimeImmutable('2026-09-28 15:00')));
        // starts at 18:10, works 9h active across midnight (18:10 -> 03:30 with beats)
        $s = $t->start($id, true, null, null, new DateTimeImmutable('2026-09-28 18:10:00'));
        $this->assertNull($s['break_from'], 'flexible break: no fixed window');
        $rec = $this->db->fetch("SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = '2026-09-28'", ['e' => $id]);
        $this->assertSame('present', $rec['status'], 'shift start marks present (hours decide later)');

        $start = new DateTimeImmutable('2026-09-28 18:10:00');
        for ($m = 1; $m <= 560; $m++) { // beat each minute for ~9h20m, past midnight
            $t->beat($id, $s['token'], 'active', $start->modify("+$m minutes"));
        }
        $today = $t->today($id, '2026-09-28', new DateTimeImmutable('2026-09-29 03:40:00'));
        $this->assertGreaterThanOrEqual(540 * 60, $today['active_seconds'], 'at least 9 active hours');

        // finalize after the shift ends (04:00) — decides Present
        $t->finalize(new DateTimeImmutable('2026-09-29 04:20:00'));
        $this->assertSame('present', $this->db->fetchValue("SELECT status FROM attendance_records WHERE employee_id = :e AND attendance_date = '2026-09-28'", ['e' => $id]));

        // a short night (only 3h) becomes absent
        $id2 = $this->remoteOnShift($this->nightShift());
        $s2 = $t->start($id2, true, null, null, new DateTimeImmutable('2026-09-28 18:00:00'));
        $base = new DateTimeImmutable('2026-09-28 18:00:00');
        for ($m = 1; $m <= 180; $m++) { $t->beat($id2, $s2['token'], 'active', $base->modify("+$m minutes")); }
        $t->stop($id2, $s2['token'], 'stopped', $base->modify('+180 minutes'));
        $t->finalize(new DateTimeImmutable('2026-09-29 04:20:00'));
        $this->assertSame('absent', $this->db->fetchValue("SELECT status FROM attendance_records WHERE employee_id = :e AND attendance_date = '2026-09-28'", ['e' => $id2]));
    }

    public function testBeatCountsPastMidnightUntilShiftEnd(): void
    {
        $t = App::get(TimeTrackerService::class);
        $id = $this->remoteOnShift($this->nightShift());
        $s = $t->start($id, true, null, null, new DateTimeImmutable('2026-09-28 18:00:00'));
        $base = new DateTimeImmutable('2026-09-28 18:00:00');
        // beat each minute right up to and past the shift end; only time up to 04:00 counts, then it stops
        $stopped = false;
        for ($m = 1; $m <= 610 && !$stopped; $m++) {
            $stopped = $t->beat($id, $s['token'], 'active', $base->modify("+$m minutes"))['stop'];
        }
        $this->assertTrue($stopped, 'tracking stops at the shift end past midnight');
        $secs = (int) $this->db->fetchValue('SELECT active_seconds FROM time_sessions WHERE token = :t', ['t' => $s['token']]);
        $this->assertSame(10 * 3600, $secs, '18:00 -> 04:00 = 10 hours counted');
    }
}
