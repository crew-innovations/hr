<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Exceptions\BusinessRuleException;
use App\Services\TimeTrackerService;
use DateTimeImmutable;

/** Remote workers' time tracker (v1.9). */
final class TimeTrackerTest extends DatabaseTestCase
{
    private TimeTrackerService $t;

    public function testActiveAppCountsAsWorkButStaysRecorded(): void
    {
        App::settings()->set('remote_distraction_words', 'whatsapp,youtube,netflix');
        $emp = $this->createEmployee('Ali Akbar');
        // WhatsApp counts as work for Ali, but is NOT in allowed_distractions, so it stays recorded
        $this->db->update('employees', ['active_apps' => 'whatsapp', 'allowed_distractions' => 'youtube'], ['id' => $emp]);
        $svc = new TimeTrackerService();

        // counts as active work
        $this->assertTrue($svc->isAllowedApp('WhatsApp - Google Chrome', $emp));
        // still flagged as a distraction, so the client keeps recording the clip
        $words = $svc->distractionWords($emp);
        $this->assertContains('whatsapp', $words, 'WhatsApp stays in the distraction list -> still recorded');
        $this->assertSame('distraction', $svc->classifyApp('WhatsApp Web', $emp)['category']);
        // a fully-allowed app (youtube) is removed from the distraction list -> not recorded
        $this->assertNotContains('youtube', $words);
        $this->assertTrue($svc->isAllowedApp('YouTube - Chrome', $emp), 'allowed apps also count as active');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdmin();
        App::settings()->set('work_start_time', '09:00');
        App::settings()->set('work_end_time', '17:00');
        App::settings()->set('sign_in_opens_at', '08:50');
        App::settings()->set('grace_minutes', '15');
        App::settings()->set('remote_full_day_minutes', '420');
        App::settings()->set('wfh_apply_hours_before', '0'); // the apply-deadline has its own coverage
        App::settings()->set('break_enabled', '0'); // the break has its own test
        $this->t = App::get(TimeTrackerService::class);
    }

    private function remote(string $name): int
    {
        $id = $this->createEmployee($name, '60000', '2026-09-01', ['attendance_provider' => 'remote']);
        $this->db->update('employees', ['profile_status' => 'approved'], ['id' => $id]);
        return $id;
    }

    private function at(string $t): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-09-28 ' . $t);
    }

    private function record(int $id): ?array
    {
        return $this->db->fetch("SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = '2026-09-28'", ['e' => $id]);
    }

    /** Beats every minute from $from for $minutes minutes with the given state. */
    private function work(int $id, string $token, string $from, int $minutes, string $state = 'active'): void
    {
        $start = $this->at($from);
        for ($m = 1; $m <= $minutes; $m++) {
            $this->t->beat($id, $token, $state, $start->modify("+$m minutes"));
        }
    }

    private function jpeg(int $w = 1920, int $h = 1080): string
    {
        $img = imagecreatetruecolor($w, $h);
        for ($i = 0; $i < 200; $i++) {
            imagefilledrectangle($img, ($i * 97) % $w, ($i * 61) % $h, ($i * 97) % $w + 40, ($i * 61) % $h + 30, imagecolorallocate($img, ($i * 7) % 255, ($i * 13) % 255, ($i * 29) % 255));
        }
        ob_start();
        imagejpeg($img, null, 80);
        return (string) ob_get_clean();
    }

    public function testFirstStartIsTheSignInAndOnlyActiveTimeCounts(): void
    {
        $id = $this->remote('Remote Rida');
        try {
            $this->t->start($id, true, '1.2.3.4', 'phpunit', $this->at('08:30:00'));
            $this->fail('before the opening time');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('08:50 AM', $e->getMessage());
        }
        $s = $this->t->start($id, true, '1.2.3.4', 'phpunit', $this->at('09:05:00'));
        $this->assertSame(10, $s['shots_per_hour']);
        $rec = $this->record($id);
        $this->assertSame(['present', '09:05:00', 'remote'], [$rec['status'], $rec['check_in'], $rec['source']]);

        $this->work($id, $s['token'], '09:05:00', 30);            // 30 min active
        $this->work($id, $s['token'], '09:35:00', 10, 'idle');    // 10 min idle
        $this->work($id, $s['token'], '09:45:00', 5, 'locked');   // 5 min locked
        $today = $this->t->today($id, '2026-09-28', $this->at('09:50:00'));
        $this->assertSame(30 * 60, $today['active_seconds']);
        $this->assertSame(15 * 60, $today['idle_seconds']);
        $this->assertSame(67, $today['activity_percent'], '30 active of 45 total = 67%');
        $this->assertTrue($today['online']);
        $this->assertSame(30, (int) $this->record($id)['worked_minutes']);

        // PC off for 20 minutes: the gap is not counted
        $this->t->beat($id, $s['token'], 'active', $this->at('10:10:00'));
        $this->assertSame(30 * 60, $this->t->today($id, '2026-09-28', $this->at('10:10:00'))['active_seconds']);

        // a second window takes over; the first one is told to stop
        $s2 = $this->t->start($id, true, null, null, $this->at('10:11:00'));
        $this->assertTrue($this->t->beat($id, $s['token'], 'active', $this->at('10:12:00'))['stop']);
        $this->work($id, $s2['token'], '10:11:00', 3);
        $this->assertSame(33 * 60, $this->t->today($id, '2026-09-28', $this->at('10:15:00'))['active_seconds']);
        $this->assertSame('09:05:00', $this->record($id)['check_in'], 'the sign-in stays the first start');
    }

    public function testLateStartAndOfficeEndStopTracking(): void
    {
        $id = $this->remote('Late Remote');
        $s = $this->t->start($id, true, null, null, $this->at('09:40:00'));
        $this->assertSame('half_day_absent', $this->record($id)['status']);
        $this->work($id, $s['token'], '16:55:00', 4);
        $r = $this->t->beat($id, $s['token'], 'active', $this->at('17:02:00'));
        $this->assertTrue($r['stop']);
        $this->assertNotNull($this->db->fetchValue('SELECT ended_at FROM time_sessions WHERE token = :t', ['t' => $s['token']]));
        // the first beat after a long gap (16:56) does not count; 16:57–17:00 does; time after 17:00 does not
        $this->assertSame(4 * 60, $this->t->today($id, '2026-09-28')['active_seconds']);
        try {
            $this->t->start($id, true, null, null, $this->at('17:05:00'));
            $this->fail('after office hours');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('is over', $e->getMessage());
        }
        // the activity check is required by default
        $other = $this->remote('No Activity Check');
        $this->expectException(BusinessRuleException::class);
        $this->t->start($other, false, null, null, $this->at('09:00:00'));
    }

    public function testTrackedHoursDecideTheDayAfterOfficeHours(): void
    {
        $full = $this->remote('Full Day');       // 7 h active
        $half = $this->remote('Half Day');       // 4 h active
        $short = $this->remote('Short Day');     // 1 h active
        $lateFull = $this->remote('Late But Full'); // late start, 7 h
        foreach ([[$full, '09:00:00', 420], [$half, '09:00:00', 240], [$short, '09:00:00', 60], [$lateFull, '09:30:00', 420]] as [$id, $from, $min]) {
            $s = $this->t->start($id, true, null, null, $this->at($from));
            $this->work($id, $s['token'], $from, $min);
            $this->t->stop($id, $s['token'], 'stopped', $this->at($from)->modify("+$min minutes"));
        }
        $this->assertSame(0, $this->t->finalize($this->at('17:05:00')), 'waits until 10 minutes after office end');
        $this->t->finalize($this->at('17:15:00'));
        $this->assertSame('present', $this->record($full)['status']);
        $this->assertStringContainsString('Tracked 7h 0m of 7h', $this->record($full)['remarks']);
        $this->assertSame('half_day_absent', $this->record($half)['status']);
        $this->assertSame('absent', $this->record($short)['status']);
        $this->assertSame('half_day_absent', $this->record($lateFull)['status'], 'late stays late');
        // re-running gives the same result and does not stack the remark
        $this->t->finalize($this->at('17:30:00'));
        $this->assertSame('half_day_absent', $this->record($half)['status']);
        $this->assertSame(1, substr_count((string) $this->record($half)['remarks'], 'Tracked'));
        // no start at all: absent like an office worker without sign-in
        $none = $this->remote('Never Started');
        App::get(\App\Services\WebAttendanceService::class)->markAbsentees($this->at('17:45:00'), 0);
        $this->assertSame('absent', $this->record($none)['status']);
        // HR notified once to download the ZIP? (no screenshots in this test -> no notice)
        $this->assertSame('2026-09-28', App::settings()->get('remote_zip_notice_date'));
    }

    public function testScreenshotsAreStoredShownAndDeletedAfter24Hours(): void
    {
        $id = $this->remote('Shot Person');
        $s = $this->t->start($id, true, null, null, $this->at('09:00:00'));
        $shot = $this->t->screenshot($id, $s['token'], $this->jpeg(), 'active', $this->at('09:07:00'));
        $row = $this->db->fetch('SELECT * FROM time_screenshots WHERE id = :id', ['id' => $shot]);
        $path = $this->t->screenshotPath($row);
        $this->assertNotNull($path);
        $this->assertSame(1600, getimagesize($path)[0], 'scaled down to 1600 px');
        $this->t->screenshot($id, $s['token'], $this->jpeg(1280, 800), 'idle', $this->at('09:15:00'));
        try {
            $this->t->screenshot($id, $s['token'], 'not an image at all, just text that is long enough ' . str_repeat('x', 2000), 'active', $this->at('09:16:00'));
            $this->fail('not an image');
        } catch (\App\Core\ValidationException) {
        }

        $zip = $this->t->zip('2026-09-28');
        $this->assertNotNull($zip);
        $za = new \ZipArchive();
        $za->open($zip);
        $names = [];
        for ($i = 0; $i < $za->numFiles; $i++) {
            $names[] = $za->getNameIndex($i);
        }
        $za->close();
        @unlink($zip);
        $this->assertContains('summary.csv', $names);
        $this->assertCount(1, preg_grep('#^Shot Person( \(.+\))?/09-07-00\.jpg$#', $names), implode(', ', $names));
        $this->assertCount(1, preg_grep('#^Shot Person( \(.+\))?/09-15-00-idle\.jpg$#', $names));

        $this->assertSame(0, $this->t->purgeScreenshots($this->at('09:30:00')->modify('+23 hours')));
        $this->assertSame(2, $this->t->purgeScreenshots($this->at('09:30:00')->modify('+25 hours')));
        $this->assertFileDoesNotExist($path);
        $this->assertNull($this->t->zip('2026-09-28'), 'nothing left to download');
        $this->assertSame(2, (int) $this->db->fetchValue('SELECT COUNT(*) FROM time_screenshots WHERE deleted_at IS NOT NULL'));
    }

    public function testOnlyRemoteWorkersAndLostSessionsAreClosed(): void
    {
        $office = $this->createEmployee('Office Person', '50000', '2026-09-01', ['attendance_provider' => 'web']);
        try {
            $this->t->start($office, true, null, null, $this->at('09:00:00'));
            $this->fail('office staff do not use the tracker');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('remote workers', $e->getMessage());
        }
        $id = $this->remote('Lost Connection');
        $s = $this->t->start($id, true, null, null, $this->at('09:00:00'));
        $this->t->beat($id, $s['token'], 'active', $this->at('09:01:00'));
        $this->assertSame(0, $this->t->closeStale($this->at('09:04:00')));
        $this->assertSame(1, $this->t->closeStale($this->at('09:07:00')));
        $this->assertSame('lost', $this->db->fetchValue('SELECT end_reason FROM time_sessions WHERE token = :t', ['t' => $s['token']]));
    }

    public function testLunchBreakIsNotTrackedAndNotPartOfTheFullDay(): void
    {
        App::settings()->set('break_enabled', '1');
        App::settings()->set('break_start_time', '13:00');
        App::settings()->set('break_end_time', '14:00');
        App::settings()->set('remote_full_day_minutes', '0');
        $this->assertSame(420, $this->t->fullDayMinutes('2026-09-28'), '09:00–17:00 minus the 1-hour break');

        $id = $this->remote('Lunch Person');
        $s = $this->t->start($id, true, null, null, $this->at('09:00:00'));
        $this->assertNotNull($s['break_from']);
        $this->work($id, $s['token'], '09:00:00', 270); // until 13:30, in the break
        try {
            $this->t->screenshot($id, $s['token'], $this->jpeg(), 'active', $this->at('13:30:00'));
            $this->fail('no screenshots during the break');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('Break', $e->getMessage());
        }
        $this->work($id, $s['token'], '13:30:00', 210); // beats until 17:00, also during lunch
        $this->assertSame(420 * 60, $this->t->today($id, '2026-09-28')['active_seconds'], '13:00–14:00 not counted');
        $this->t->finalize($this->at('17:15:00'));
        $this->assertSame('present', $this->record($id)['status']);
    }

    public function testOfficeStaffCanTrackOnlyOnAnApprovedWorkFromHomeDay(): void
    {
        $requests = App::get(\App\Services\LeaveRequestService::class);
        $office = $this->createEmployee('Office Then Home', '50000', '2026-09-01', ['attendance_provider' => 'web']);
        $this->db->update('employees', ['profile_status' => 'approved'], ['id' => $office]);
        $emp = fn () => $this->db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $office]);
        $this->assertFalse($this->t->canTrack($emp(), '2026-09-28'));
        $this->assertStringContainsString('work-from-home day', (string) $this->t->blockReason($emp(), $this->at('09:00:00')));

        // asks; pending is not enough; HR approves
        $req = $requests->createRemoteDay($office, ['date' => '2026-09-28', 'reason' => 'Repair visit at home'], null, null, $this->at('08:00:00'));
        $this->assertFalse($this->t->canTrack($emp(), '2026-09-28'));
        $requests->approve($req, 1);
        $this->assertTrue($this->t->canTrack($emp(), '2026-09-28'));
        $this->assertFalse($this->t->canTrack($emp(), '2026-09-29'), 'only that day');
        $s = $this->t->start($office, true, null, null, $this->at('09:00:00'));
        $this->work($office, $s['token'], '09:00:00', 420);
        $this->t->finalize($this->at('17:15:00'));
        $this->assertSame('present', $this->record($office)['status']);
        $this->assertContains($office, array_map('intval', array_column($this->t->overview('2026-09-28'), 'id')), 'HR sees them that day');
        $this->assertNotContains($office, array_map('intval', array_column($this->t->overview('2026-09-29'), 'id')));

        // HR can also allow a day directly
        $requests->grantRemoteDay($office, '2026-09-30', 'Allowed', 1, $this->at('10:00:00'));
        $this->assertTrue($this->t->canTrack($emp(), '2026-09-30'));
        try {
            $requests->grantRemoteDay($office, '2026-09-30', '', 1, $this->at('10:00:00'));
            $this->fail('one per day');
        } catch (\App\Core\ValidationException) {
        }
    }

    public function testWarnsAfterAnHourWithoutActivity(): void
    {
        App::settings()->set('break_enabled', '1');
        App::settings()->set('remote_away_alert_minutes', '60');
        $count = fn (int $id) => (int) $this->db->fetchValue('SELECT COUNT(*) FROM remote_availability_alerts WHERE employee_id = :e', ['e' => $id]);
        $late = $this->remote('Not Started Yet');
        $this->assertSame(0, $this->t->warnAway($this->at('09:50:00')));
        $this->assertSame(1, $this->t->warnAway($this->at('10:01:00')), 'office started 09:00, nothing for an hour');
        $this->assertSame(0, $this->t->warnAway($this->at('10:30:00')), 'once per stretch');

        $idle = $this->remote('Went Away');
        $s = $this->t->start($idle, true, null, null, $this->at('09:00:00'));
        $this->work($idle, $s['token'], '09:00:00', 60);            // active until 10:00
        $this->work($idle, $s['token'], '10:00:00', 50, 'idle');    // idle until 10:50
        $this->assertSame(0, $this->t->warnAway($this->at('10:50:00')) - 0 * $count($late));
        $this->work($idle, $s['token'], '10:50:00', 15, 'idle');
        $this->t->warnAway($this->at('11:05:00'));
        $this->assertSame(1, $count($idle));
        // back to work, away again later -> a new warning; the lunch break does not count as away
        $this->work($idle, $s['token'], '11:05:00', 115);           // active until 13:00
        $this->t->stop($idle, $s['token'], 'stopped', $this->at('13:00:00'));
        $this->t->warnAway($this->at('13:45:00'));                  // during the break: nothing
        $this->t->warnAway($this->at('14:30:00'));                  // 13:00–13:00 + 30 min after the break = 30 min away
        $this->assertSame(1, $count($idle));
        $this->t->warnAway($this->at('15:01:00'));                  // 61 min away outside the break
        $this->assertSame(2, $count($idle));

        // after office hours, on leave, or switched off: nothing
        $this->assertSame(0, $this->t->warnAway($this->at('17:30:00')));
        App::settings()->set('remote_away_alert_minutes', '0');
        $this->assertSame(0, $this->t->warnAway($this->at('16:00:00')));
    }
}
