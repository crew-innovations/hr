<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Services\TimeTrackerService;
use DateTimeImmutable;

/** A short screen video stored instead of a screenshot when WhatsApp/YouTube is used. */
final class DistractionClipTest extends DatabaseTestCase
{
    public function testClipStoredAsVideo(): void
    {
        $this->createAdmin();
        App::settings()->set('work_start_time', '09:00');
        App::settings()->set('work_end_time', '17:00');
        $id = $this->createEmployee('Clip User', '60000', '2026-09-01', ['attendance_provider' => 'remote']);
        $this->db->update('employees', ['profile_status' => 'approved'], ['id' => $id]);
        $t = App::get(TimeTrackerService::class);
        $token = $t->start($id, true, '1.2.3.4', 'test', new DateTimeImmutable('2026-09-28 09:05:00'))['token'];

        // a minimal valid mp4 header ("....ftyp....") padded to >1KB
        $mp4 = "\x00\x00\x00\x18ftypmp42" . str_repeat("\x00", 2000);
        $clipId = $t->clip($id, $token, $mp4, new DateTimeImmutable('2026-09-28 09:06:00'));
        $row = $this->db->fetch('SELECT * FROM time_screenshots WHERE id = :id', ['id' => $clipId]);
        $this->assertSame('video', $row['media']);
        $this->assertStringEndsWith('.mp4', (string) $row['file_path']);

        // a non-video is refused
        try {
            $t->clip($id, $token, str_repeat('x', 2000), new DateTimeImmutable('2026-09-28 09:07:00'));
            $this->fail('non-video should be refused');
        } catch (\App\Core\ValidationException) {
        }
    }
}
