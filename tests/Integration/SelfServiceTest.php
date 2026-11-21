<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\ValidationException;
use App\Exceptions\BusinessRuleException;
use App\Services\LeaveRequestService;
use App\Services\LeaveService;
use App\Services\WebAttendanceService;
use App\Support\FaceMatcher;
use App\Support\Period;
use DateTimeImmutable;

/**
 * Portal sign-in (office IP + face), late rules, leave requests and auto-absent.
 * Dates: 2026-09-28 is a Monday (weekly off = Sunday).
 */
final class SelfServiceTest extends DatabaseTestCase
{
    private array $face;

    protected function setUp(): void
    {
        parent::setUp();
        $this->face = array_map(fn ($i) => round(sin($i * 1.7) * 0.12, 6), range(0, 127));
        App::settings()->set('office_ips', '203.0.113.25');
        App::settings()->set('work_start_time', '09:00');
        App::settings()->set('work_end_time', '18:00');
        App::settings()->set('grace_minutes', '15');
    }

    private function enrolledEmployee(string $name = 'Sara Malik'): int
    {
        $id = $this->createEmployee($name, '60000', '2026-09-01', ['attendance_provider' => 'web']);
        $this->db->update('employees', ['profile_status' => 'approved', 'face_descriptor' => FaceMatcher::encode($this->face), 'face_enrolled_at' => '2026-09-01 10:00:00'], ['id' => $id]);
        return $id;
    }

    private function selfie(): string
    {
        $img = imagecreatetruecolor(320, 240);
        for ($i = 0; $i < 300; $i++) {
            imagefilledrectangle($img, ($i * 37) % 320, ($i * 53) % 240, ($i * 37) % 320 + 18, ($i * 53) % 240 + 18, imagecolorallocate($img, ($i * 7) % 255, ($i * 13) % 255, ($i * 29) % 255));
        }
        ob_start();
        imagejpeg($img, null, 90);
        return 'data:image/jpeg;base64,' . base64_encode((string) ob_get_clean());
    }

    private function punch(int $id, string $time, string $type = 'in', ?array $face = null, string $ip = '203.0.113.25'): array
    {
        return App::get(WebAttendanceService::class)->punch($id, $type, $ip, 'phpunit', $this->selfie(), $face ?? $this->face, new DateTimeImmutable($time));
    }

    private function record(int $id, string $date): ?array
    {
        return $this->db->fetch('SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $id, 'd' => $date]);
    }

    public function testOnTimeSignInIsPresent(): void
    {
        $id = $this->enrolledEmployee();
        $r = $this->punch($id, '2026-09-28 09:14:00');
        $this->assertSame('present', $r['status']);
        $rec = $this->record($id, '2026-09-28');
        $this->assertSame('09:14:00', $rec['check_in']);
        $this->assertSame('web', $rec['source']);
        $out = $this->punch($id, '2026-09-28 18:04:00', 'out');
        $this->assertSame('present', $out['status']);
        $this->assertSame(530, (int) $this->record($id, '2026-09-28')['worked_minutes']);
    }

    public function testLateWithoutNoticeIsHalfDayAbsent(): void
    {
        $id = $this->enrolledEmployee();
        $r = $this->punch($id, '2026-09-28 09:40:00');
        $this->assertSame('half_day_absent', $r['status']);
        $rec = $this->record($id, '2026-09-28');
        $this->assertSame('0.5', $rec['unpaid_days']);
        $this->assertSame(40, (int) $rec['late_minutes']);
    }

    public function testLateWithAdvanceNoticeIsPaidHalfDay(): void
    {
        $id = $this->enrolledEmployee();
        App::get(LeaveRequestService::class)->createLateNotice($id, ['date' => '2026-09-28', 'expected_arrival' => '11:00', 'reason' => 'Bank work'], null, null, new DateTimeImmutable('2026-09-28 08:30:00'));
        $r = $this->punch($id, '2026-09-28 10:50:00');
        $this->assertSame('half_day_leave', $r['status']);
        $rec = $this->record($id, '2026-09-28');
        $this->assertSame(['0.5', '0.0'], [$rec['paid_leave_days'], $rec['unpaid_days']]);
        // HR rejects the notice -> becomes Half Day Absent
        $reqId = (int) $this->db->fetchValue("SELECT id FROM leave_requests WHERE kind = 'late_arrival'");
        App::get(LeaveRequestService::class)->reject($reqId, null, 'Not acceptable');
        $this->assertSame('half_day_absent', $this->record($id, '2026-09-28')['status']);
    }

    public function testLateNoticeMustBeBeforeWorkStarts(): void
    {
        $id = $this->enrolledEmployee();
        $this->expectException(ValidationException::class);
        App::get(LeaveRequestService::class)->createLateNotice($id, ['date' => '2026-09-28', 'expected_arrival' => '11:00', 'reason' => 'x'], null, null, new DateTimeImmutable('2026-09-28 09:05:00'));
    }

    public function testSignInOutsideOfficeNetworkIsRefused(): void
    {
        $id = $this->enrolledEmployee();
        try {
            $this->punch($id, '2026-09-28 09:00:00', 'in', null, '198.51.100.9');
            $this->fail('Sign-in from home network must be refused');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('office Wi-Fi', $e->getMessage());
        }
        $this->assertNull($this->record($id, '2026-09-28'));
        $this->assertSame('rejected', $this->db->fetchValue('SELECT result FROM attendance_punches WHERE employee_id = :e', ['e' => $id]));
    }

    public function testDifferentFaceIsRefused(): void
    {
        $id = $this->enrolledEmployee();
        $other = array_map(fn ($i) => round(cos($i * 0.9) * 0.12, 6), range(0, 127));
        try {
            $this->punch($id, '2026-09-28 09:00:00', 'in', $other);
            $this->fail('A different face must be refused');
        } catch (BusinessRuleException $e) {
            $this->assertSame('face_rejected', $e->reasonCode);
            $this->assertStringContainsString('rejected', $e->getMessage());
        }
        $this->assertNull($this->record($id, '2026-09-28'));
        $punch = $this->db->fetch('SELECT * FROM attendance_punches WHERE employee_id = :e', ['e' => $id]);
        $this->assertSame('Face did not match', $punch['reject_reason']);
        $this->assertNotNull($punch['selfie_path'], 'the failed selfie is kept for HR');
    }

    public function testSignInRequiresApprovedProfileAndWorkingDay(): void
    {
        $id = $this->createEmployee('New Joiner', '50000', '2026-09-01', ['attendance_provider' => 'web']);
        $this->db->update('employees', ['profile_status' => 'pending'], ['id' => $id]);
        $ctx = App::get(WebAttendanceService::class)->context($this->db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $id]), '203.0.113.25', new DateTimeImmutable('2026-09-28 09:00:00'));
        $this->assertFalse($ctx['can_sign_in']);
        $enrolled = $this->enrolledEmployee('Ali');
        $this->expectException(BusinessRuleException::class);
        $this->punch($enrolled, '2026-09-27 09:00:00'); // Sunday
    }

    public function testCasualLeaveNeeds12HoursNotice(): void
    {
        $id = $this->enrolledEmployee();
        $svc = App::get(LeaveRequestService::class);
        $cl = (int) $this->db->fetchValue("SELECT id FROM leave_types WHERE code = 'CL'");
        // Tue 29 Sep starts 09:00 -> deadline Mon 28 Sep 21:00
        $svc->create($id, ['leave_type_id' => $cl, 'day_part' => 'full', 'start_date' => '2026-09-29', 'end_date' => '2026-09-29', 'reason' => 'Family'], null, null, new DateTimeImmutable('2026-09-28 20:59:00'));
        $this->expectException(ValidationException::class);
        $svc->create($id, ['leave_type_id' => $cl, 'day_part' => 'full', 'start_date' => '2026-09-30', 'end_date' => '2026-09-30', 'reason' => 'Family'], null, null, new DateTimeImmutable('2026-09-29 21:01:00'));
    }

    public function testSickLeaveAnyTimeIncludingBackdated(): void
    {
        $id = $this->enrolledEmployee();
        $sl = (int) $this->db->fetchValue("SELECT id FROM leave_types WHERE code = 'SL'");
        $svc = App::get(LeaveRequestService::class);
        $reqId = $svc->create($id, ['leave_type_id' => $sl, 'day_part' => 'full', 'start_date' => '2026-09-28', 'end_date' => '2026-09-29', 'reason' => 'Fever'], null, null, new DateTimeImmutable('2026-09-29 11:00:00'));
        $this->assertSame('2.0', $this->db->fetchValue('SELECT working_days FROM leave_requests WHERE id = :id', ['id' => $reqId]));
        $svc->approve($reqId, null);
        $this->assertSame('leave', $this->record($id, '2026-09-28')['status']);
        $this->assertSame('request', $this->record($id, '2026-09-29')['source']);
        $this->assertSame('0.0', App::get(LeaveService::class)->summary($id, Period::fromString('2026-09'))['remaining']);
        $this->expectException(ValidationException::class); // more than 7 days back
        $svc->create($id, ['leave_type_id' => $sl, 'day_part' => 'full', 'start_date' => '2026-09-15', 'end_date' => '2026-09-15', 'reason' => 'Old'], null, null, new DateTimeImmutable('2026-09-29 11:00:00'));
    }

    public function testRejectedLeaveMarksPastDaysAbsent(): void
    {
        $id = $this->enrolledEmployee();
        $sl = (int) $this->db->fetchValue("SELECT id FROM leave_types WHERE code = 'SL'");
        $svc = App::get(LeaveRequestService::class);
        $reqId = $svc->create($id, ['leave_type_id' => $sl, 'day_part' => 'full', 'start_date' => '2026-09-28', 'end_date' => '2026-09-30', 'reason' => 'Unwell'], null, null, new DateTimeImmutable('2026-09-28 10:00:00'));
        $svc->reject($reqId, null, 'No medical certificate', new DateTimeImmutable('2026-09-29 19:00:00'));
        $this->assertSame('absent', $this->record($id, '2026-09-28')['status']);
        $this->assertSame('absent', $this->record($id, '2026-09-29')['status']);
        $this->assertNull($this->record($id, '2026-09-30'), 'future day stays open until the day is over');
    }

    public function testAutoAbsentSkipsPendingRequestsAndSignedInDays(): void
    {
        $a = $this->enrolledEmployee('Present Person');
        $b = $this->enrolledEmployee('No Show');
        $c = $this->enrolledEmployee('Pending Request');
        $this->punch($a, '2026-09-28 09:00:00');
        $sl = (int) $this->db->fetchValue("SELECT id FROM leave_types WHERE code = 'SL'");
        App::get(LeaveRequestService::class)->create($c, ['leave_type_id' => $sl, 'day_part' => 'full', 'start_date' => '2026-09-28', 'end_date' => '2026-09-28', 'reason' => 'Sick'], null, null, new DateTimeImmutable('2026-09-28 08:00:00'));
        $svc = App::get(WebAttendanceService::class);
        $this->assertSame(0, $svc->markAbsentees(new DateTimeImmutable('2026-09-28 11:55:00'), 0), 'not before sign-in closes (09:00 + 180 min)');
        $this->assertSame(1, $svc->markAbsentees(new DateTimeImmutable('2026-09-28 12:05:00'), 0));
        $this->assertSame('absent', $this->record($b, '2026-09-28')['status']);
        $this->assertSame('auto', $this->record($b, '2026-09-28')['source']);
        $this->assertSame('present', $this->record($a, '2026-09-28')['status']);
        $this->assertNull($this->record($c, '2026-09-28'));
    }

    public function testSignInClosesThreeHoursAfterStartAndTheDayBecomesAbsent(): void
    {
        $svc = App::get(WebAttendanceService::class);
        $late = $this->enrolledEmployee('Very Late');
        $employee = fn (int $id) => $this->db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $id]);

        // 2 h 59 min late: still allowed (Half Day Absent under the late rules)
        $this->assertTrue($svc->context($employee($late), '203.0.113.25', new DateTimeImmutable('2026-09-28 11:59:00'))['can_sign_in']);
        // 3 hours late: closed
        $ctx = $svc->context($employee($late), '203.0.113.25', new DateTimeImmutable('2026-09-28 12:00:00'));
        $this->assertFalse($ctx['can_sign_in']);
        $this->assertStringContainsString('Sign-in closed at 12:00 PM (more than 3 hours late)', $ctx['block_reason']);
        $this->assertSame('12:00 PM', $ctx['closes_at']);
        try {
            $this->punch($late, '2026-09-28 12:10:00');
            $this->fail('Signing in after the cut-off must be refused');
        } catch (\App\Exceptions\BusinessRuleException $e) {
            $this->assertStringContainsString('marked Absent', $e->getMessage());
        }
        $this->assertSame(1, $svc->markAbsentees(new DateTimeImmutable('2026-09-28 12:15:00'), 0));
        $this->assertSame('absent', $this->record($late, '2026-09-28')['status']);

        // an approved morning half-day leave may still sign in after lunch
        $halfDay = $this->enrolledEmployee('Morning Off');
        App::get(\App\Services\AttendanceService::class)->mark($halfDay, '2026-09-28', 'half_day_leave', null, ['remarks' => 'Doctor'], 'manual', null);
        $this->assertTrue($svc->context($employee($halfDay), '203.0.113.25', new DateTimeImmutable('2026-09-28 13:30:00'))['can_sign_in']);

        // 0 = open until the end of the day (the old behaviour)
        App::settings()->set('sign_in_closes_after_minutes', '0');
        $this->assertTrue($svc->context($employee($this->enrolledEmployee('Open All Day')), '203.0.113.25', new DateTimeImmutable('2026-09-29 15:00:00'))['can_sign_in']);
        $this->assertSame(0, $svc->markAbsentees(new DateTimeImmutable('2026-09-29 17:00:00'), 0));
    }

    // ------------------------------------------------------------------ leaving early (v1.8)
    public function testLeavingEarlyWithoutApprovalIsHalfDayAbsentUntilHrApproves(): void
    {
        $this->createAdmin();
        $id = $this->enrolledEmployee('Early Bird');
        $this->punch($id, '2026-09-28 09:00:00');
        $out = $this->punch($id, '2026-09-28 17:20:00', 'out');
        $this->assertSame('half_day_absent', $out['status']);
        $this->assertStringContainsString('40 min before the end of office time without HR approval', $out['message']);
        $this->assertStringContainsString('Left early at 05:20 PM without approval (was: present)', $this->record($id, '2026-09-28')['remarks']);

        // asks afterwards; HR approves -> Present again
        $requests = App::get(LeaveRequestService::class);
        $req = $requests->createEarlyLeave($id, ['date' => '2026-09-28', 'leave_at' => '17:15', 'reason' => 'Doctor'], null, null, new DateTimeImmutable('2026-09-28 17:25:00'));
        $requests->approve($req, 1);
        $this->assertSame('present', $this->record($id, '2026-09-28')['status']);
        $this->assertSame('17:20:00', $this->record($id, '2026-09-28')['check_out']);
    }

    public function testApprovedEarlyLeaveAndGraceKeepPresent(): void
    {
        $this->createAdmin();
        $requests = App::get(LeaveRequestService::class);
        $a = $this->enrolledEmployee('Approved Leaver');
        $req = $requests->createEarlyLeave($a, ['date' => '2026-09-28', 'leave_at' => '16:00', 'reason' => 'Family'], null, null, new DateTimeImmutable('2026-09-28 08:00:00'));
        $this->punch($a, '2026-09-28 09:00:00');
        // pending is not enough
        $this->assertSame(strtotime('2026-09-28 18:00:00'), App::get(WebAttendanceService::class)->signOutAllowedFrom($a, '2026-09-28')->getTimestamp());
        $requests->approve($req, 1);
        $this->assertSame('present', $this->punch($a, '2026-09-28 16:05:00', 'out')['status']);

        $b = $this->enrolledEmployee('Before Approved Time');
        $req = $requests->createEarlyLeave($b, ['date' => '2026-09-28', 'leave_at' => '16:00', 'reason' => 'Family'], null, null, new DateTimeImmutable('2026-09-28 08:00:00'));
        $requests->approve($req, 1);
        $this->punch($b, '2026-09-28 09:00:00');
        $this->assertSame('half_day_leave', $this->punch($b, '2026-09-28 15:30:00', 'out')['status'], 'approved, but before the 4 PM cut-off → paid half day leave');

        App::settings()->set('early_signout_grace_minutes', '10');
        $c = $this->enrolledEmployee('Grace Minutes');
        $this->punch($c, '2026-09-28 09:00:00');
        $this->assertSame('present', $this->punch($c, '2026-09-28 17:52:00', 'out')['status']);

        // a late (half day absent) day is not punished twice
        $d = $this->enrolledEmployee('Late And Early');
        $this->punch($d, '2026-09-28 09:40:00');
        $this->assertSame('half_day_absent', $this->punch($d, '2026-09-28 17:00:00', 'out')['status']);

        try {
            $requests->createEarlyLeave($c, ['date' => '2026-09-29', 'leave_at' => '19:00', 'reason' => 'x'], null, null, new DateTimeImmutable('2026-09-28 20:00:00'));
            $this->fail('A time after the office ends must be refused');
        } catch (\App\Core\ValidationException $e) {
            $this->assertArrayHasKey('leave_at', $e->errors);
        }
    }

    // ------------------------------------------------------------------ Saturday hours (v1.8.1)
    public function testSaturdayHasItsOwnOfficeHours(): void
    {
        $this->createAdmin();
        App::settings()->set('sign_in_opens_at', '08:50');
        App::settings()->set('saturday_hours_enabled', '1');
        App::settings()->set('saturday_start_time', '10:00');
        App::settings()->set('saturday_end_time', '14:00');
        $svc = App::get(WebAttendanceService::class);
        $employee = fn (int $id) => $this->db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $id]);
        $sat = '2026-10-03';

        $this->assertSame(['10:00', '14:00', '09:50'], [\App\Services\WorkHours::start($sat), \App\Services\WorkHours::end($sat), \App\Services\WorkHours::opensAt($sat)]);
        $this->assertSame(['09:00', '18:00', '08:50'], [\App\Services\WorkHours::start('2026-10-02'), \App\Services\WorkHours::end('2026-10-02'), \App\Services\WorkHours::opensAt('2026-10-02')]);

        // opens 10 minutes before the Saturday start, late only after 10:15, closes 3 hours after 10:00
        $a = $this->enrolledEmployee('Saturday Worker');
        $ctx = $svc->context($employee($a), '203.0.113.25', new DateTimeImmutable("$sat 09:30:00"));
        $this->assertFalse($ctx['can_sign_in']);
        $this->assertSame('09:50 AM', $ctx['opens_at']);
        $this->assertSame('01:00 PM', $svc->signInClosesAt($sat)->format('h:i A'));
        $this->assertSame('present', $this->punch($a, "$sat 10:12:00")['status']);
        // leaving at 14:05 is not early on a Saturday; 13:30 would be
        $this->assertSame(strtotime("$sat 14:00:00"), $svc->signOutAllowedFrom($a, $sat)->getTimestamp());
        $this->assertSame('present', $this->punch($a, "$sat 14:05:00", 'out')['status']);

        $b = $this->enrolledEmployee('Saturday Late');
        $this->assertSame('half_day_absent', $this->punch($b, "$sat 10:30:00")['status']);

        // an early-leave request must fall inside the Saturday hours
        try {
            App::get(LeaveRequestService::class)->createEarlyLeave($a, ['date' => '2026-10-10', 'leave_at' => '15:00', 'reason' => 'x'], null, null, new DateTimeImmutable("$sat 20:00:00"));
            $this->fail('15:00 is after the Saturday end');
        } catch (\App\Core\ValidationException $e) {
            $this->assertStringContainsString('between 10:00 and 14:00', $e->errors['leave_at'] ?? implode(' ', (array) $e->errors));
        }

        // switched off: Saturdays follow the normal hours again
        App::settings()->set('saturday_hours_enabled', '0');
        $this->assertSame('18:00', \App\Services\WorkHours::end($sat));
    }

    // ------------------------------------------------------------------ no sign-out (v1.8.2)
    public function testNoSignOutRemindsThenCountsAgainstTheDay(): void
    {
        $this->createAdmin();
        App::settings()->set('work_end_time', '17:00');
        App::settings()->set('signout_reminder_minutes', '15');
        App::settings()->set('missing_signout_after_minutes', '60');
        $svc = App::get(WebAttendanceService::class);
        $d = '2026-09-28';
        $onTime = $this->enrolledEmployee('On Time Forgot');
        $late = $this->enrolledEmployee('Late Forgot');
        $notified = $this->enrolledEmployee('Notified Late Forgot');
        $good = $this->enrolledEmployee('Signed Out');
        $this->punch($onTime, "$d 09:00:00");
        $this->punch($late, "$d 09:40:00");
        App::get(LeaveRequestService::class)->createLateNotice($notified, ['date' => $d, 'expected_arrival' => '10:30', 'reason' => 'Traffic'], null, null, new DateTimeImmutable("$d 07:00:00"));
        $this->assertSame('half_day_leave', $this->punch($notified, "$d 10:20:00")['status']);
        $this->punch($good, "$d 09:00:00");
        $this->punch($good, "$d 17:05:00", 'out');

        $this->assertSame(['reminded' => 0, 'marked' => 0], $svc->checkMissingSignOuts(new DateTimeImmutable("$d 17:10:00")));
        $this->assertSame(['reminded' => 3, 'marked' => 0], $svc->checkMissingSignOuts(new DateTimeImmutable("$d 17:15:00")));
        $this->assertSame(['reminded' => 0, 'marked' => 0], $svc->checkMissingSignOuts(new DateTimeImmutable("$d 17:30:00")), 'reminded once');
        $this->assertSame(['reminded' => 0, 'marked' => 3], $svc->checkMissingSignOuts(new DateTimeImmutable("$d 18:00:00")));
        $this->assertSame(['reminded' => 0, 'marked' => 0], $svc->checkMissingSignOuts(new DateTimeImmutable("$d 18:30:00")), 'marked once');

        $this->assertSame('half_day_absent', $this->record($onTime, $d)['status']);
        $this->assertStringContainsString('No sign-out (was: present)', $this->record($onTime, $d)['remarks']);
        $this->assertSame('absent', $this->record($late, $d)['status'], 'late and no sign-out = full day absent');
        $this->assertSame('absent', $this->record($notified, $d)['status']);
        $this->assertNull($this->record($notified, $d)['leave_type_id']);
        $this->assertSame('present', $this->record($good, $d)['status']);

        // still in the office (overtime) and signs out later that day: the day goes back
        $out = $this->punch($onTime, "$d 18:40:00", 'out');
        $this->assertSame('present', $out['status']);
        $this->assertStringContainsString('Signed out late at 06:40 PM (restored)', $this->record($onTime, $d)['remarks']);
        $this->assertSame('half_day_leave', $this->punch($notified, "$d 19:00:00", 'out')['status']);
        $this->assertNotNull($this->record($notified, $d)['leave_type_id']);

        // switched off
        App::settings()->set('signout_reminder_minutes', '0');
        App::settings()->set('missing_signout_after_minutes', '0');
        $x = $this->enrolledEmployee('Off Switch');
        $this->punch($x, '2026-09-29 09:00:00');
        $this->assertSame(['reminded' => 0, 'marked' => 0], $svc->checkMissingSignOuts(new DateTimeImmutable('2026-09-29 20:00:00')));
    }

    // ------------------------------------------------------------------ fix my attendance (v1.9)
    public function testFixMyAttendanceChangesNothingUntilHrApproves(): void
    {
        $admin = $this->createAdmin();
        App::settings()->set('work_end_time', '17:00');
        $requests = App::get(LeaveRequestService::class);
        $d = '2026-09-28';
        $now = new DateTimeImmutable('2026-09-29 10:00:00');

        // forgot to sign out -> penalised at 18:00 -> asks HR -> approved -> Present with the real sign-out time
        $a = $this->enrolledEmployee('Forgot Sign Out');
        $this->punch($a, "$d 09:00:00");
        App::get(WebAttendanceService::class)->checkMissingSignOuts(new DateTimeImmutable("$d 18:05:00"));
        $this->assertSame('half_day_absent', $this->record($a, $d)['status']);
        $req = $requests->createCorrection($a, ['date' => $d, 'check_out' => '17:10', 'reason' => 'Forgot to sign out'], null, null, null, $now);
        $this->assertSame('half_day_absent', $this->record($a, $d)['status'], 'nothing changes while pending');
        try {
            $requests->createCorrection($a, ['date' => $d, 'check_out' => '17:20', 'reason' => 'again'], null, null, null, $now);
            $this->fail('one pending request per day');
        } catch (\App\Core\ValidationException $e) {
            $this->assertArrayHasKey('date', $e->errors);
        }
        $requests->approve($req, $admin);
        $rec = $this->record($a, $d);
        $this->assertSame(['present', '09:00:00', '17:10:00'], [$rec['status'], $rec['check_in'], $rec['check_out']]);
        $this->assertNull($rec['missing_signout_at']);

        // HR chooses the result when approving a fix; the default is Present, applied as-is
        $b = $this->enrolledEmployee('Phone Broken');
        $req = $requests->createCorrection($b, ['date' => $d, 'check_in' => '09:40', 'check_out' => '17:05', 'reason' => 'Phone was broken'], null, null, null, $now);
        $requests->approve($req, $admin); // default → Present
        $this->assertSame('present', $this->record($b, $d)['status'], 'an approved fix defaults to Present, never pushed back to half day');

        // HR can instead let the corrected times decide (late / leaving early = half day)
        $c = $this->enrolledEmployee('Left At Four');
        $req = $requests->createCorrection($c, ['date' => $d, 'check_in' => '09:00', 'check_out' => '16:00', 'reason' => 'Phone was broken'], null, null, null, $now);
        $requests->approve($req, $admin, null, null, 'auto');
        $this->assertSame('half_day_absent', $this->record($c, $d)['status']);
        $this->assertStringContainsString('Left early at 04:00 PM', $this->record($c, $d)['remarks']);

        // or mark it a Half Day Leave
        $e3 = $this->enrolledEmployee('Half Day Leave Fix');
        $req = $requests->createCorrection($e3, ['date' => $d, 'check_in' => '09:00', 'check_out' => '13:00', 'reason' => 'Appointment'], null, null, null, $now);
        $requests->approve($req, $admin, null, null, 'half_day_leave');
        $this->assertSame('half_day_leave', $this->record($e3, $d)['status']);

        // rejected: unchanged
        $e2 = $this->enrolledEmployee('Rejected Fix');
        $this->punch($e2, "$d 09:00:00");
        $req = $requests->createCorrection($e2, ['date' => $d, 'check_out' => '17:30', 'reason' => 'x'], null, null, null, $now);
        $requests->reject($req, $admin, 'You left at 3 PM');
        $this->assertNull($this->record($e2, $d)['check_out']);

        // limits: not older than 7 days, not in the future, sign-out after sign-in, sign-in needed when there is none
        foreach ([['date' => '2026-09-20', 'check_out' => '17:00'], ['date' => '2026-09-30', 'check_out' => '17:00'],
                  ['date' => $d, 'check_in' => '10:00', 'check_out' => '09:00'], ['date' => '2026-09-25', 'check_out' => '17:00']] as $bad) {
            try {
                $requests->createCorrection($this->enrolledEmployee('Bad ' . uniqid()), $bad + ['reason' => 'x'], null, null, null, $now);
                $this->fail('must be refused: ' . json_encode($bad));
            } catch (\App\Core\ValidationException) {
            }
        }
    }
}
