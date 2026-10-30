<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Services\TimeTrackerService;
use DateTimeImmutable;

/** Office auto-capture: silent distraction video during office hours, no session, no HR request. */
final class OfficeMonitorTest extends DatabaseTestCase
{
    public function testOfficeClipOnlyDuringWorkHours(): void
    {
        $this->createAdmin();
        App::settings()->set('work_start_time', '09:00');
        App::settings()->set('work_end_time', '17:00');
        App::settings()->set('weekend_days', '7');
        $id = $this->createEmployee('Office Mon', '60000', '2026-09-01', ['attendance_provider' => 'web']);
        $this->db->update('employees', ['profile_status' => 'approved'], ['id' => $id]);
        $t = App::get(TimeTrackerService::class);
        $emp = $this->db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $id]);

        // Monday 2026-09-28 is a working day
        $this->assertTrue($t->withinWorkHours($emp, new DateTimeImmutable('2026-09-28 11:00:00')));
        $this->assertFalse($t->withinWorkHours($emp, new DateTimeImmutable('2026-09-28 22:00:00')));

        $mp4 = "\x00\x00\x00\x18ftypmp42" . str_repeat("\x00", 2000);
        // inside hours -> stored as video, no session
        $clipId = $t->officeClip($id, $mp4, new DateTimeImmutable('2026-09-28 11:05:00'));
        $row = $this->db->fetch('SELECT * FROM time_screenshots WHERE id = :id', ['id' => $clipId]);
        $this->assertNull($row['session_id']);
        $this->assertSame('video', $row['media']);

        // outside hours -> refused
        try {
            $t->officeClip($id, $mp4, new DateTimeImmutable('2026-09-28 22:05:00'));
            $this->fail('should be refused outside hours');
        } catch (\App\Exceptions\BusinessRuleException) {
        }
    }
}
