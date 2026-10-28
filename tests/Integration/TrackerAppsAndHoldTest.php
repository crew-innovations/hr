<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Services\AgentTokenService;
use App\Services\TimeTrackerService;
use DateTimeImmutable;

/** Per-app usage, WhatsApp/YouTube not counted, and HR "mark idle" (hold) — for all trackers, no app reinstall. */
final class TrackerAppsAndHoldTest extends DatabaseTestCase
{
    private TimeTrackerService $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdmin();
        App::settings()->set('work_start_time', '09:00');
        App::settings()->set('work_end_time', '17:00');
        App::settings()->set('remote_full_day_minutes', '420');
        App::settings()->set('remote_distraction_words', 'youtube, whatsapp');
        $this->t = App::get(TimeTrackerService::class);
    }

    private function remote(string $name): int
    {
        $id = $this->createEmployee($name, '60000', '2026-09-01', ['attendance_provider' => 'remote']);
        $this->db->update('employees', ['profile_status' => 'approved'], ['id' => $id]);
        return $id;
    }

    public function testAppUsageDistractionAndManualHold(): void
    {
        $id = $this->remote('Apps User');
        $token = $this->t->start($id, true, '1.2.3.4', 'test', new DateTimeImmutable('2026-09-28 09:00:00'))['token'];

        // 3 min in VS Code (work), then 2 min on WhatsApp Web (distraction, not counted)
        $this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:01:00'), 'main.py - Visual Studio Code');
        $this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:02:00'), 'main.py - Visual Studio Code');
        $this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:03:00'), 'main.py - Visual Studio Code');
        $this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:04:00'), 'Chat - WhatsApp - Google Chrome', ['main.py - Visual Studio Code', '(2) WhatsApp', 'Lofi beats - YouTube']);
        $r = $this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:05:00'), 'Chat - WhatsApp - Google Chrome');

        // open browser tabs seen in the background are recorded (titles only)
        $tabs = [];
        foreach ($this->t->openTabs($id, '2026-09-28') as $tab) {
            $tabs[$tab['title']] = $tab['category'];
        }
        $this->assertSame('distraction', $tabs['(2) WhatsApp'] ?? null);
        $this->assertSame('distraction', $tabs['Lofi beats - YouTube'] ?? null);
        $this->assertSame('work', $tabs['main.py - Visual Studio Code'] ?? null);

        $apps = $this->t->appUsage($id, '2026-09-28');
        $byKey = [];
        foreach ($apps as $a) {
            $byKey[$a['app_key']] = $a;
        }
        $this->assertArrayHasKey('Visual Studio Code', $byKey);
        $this->assertSame('work', $byKey['Visual Studio Code']['category']);
        $this->assertArrayHasKey('Whatsapp', $byKey);
        $this->assertSame('distraction', $byKey['Whatsapp']['category']);
        // WhatsApp time was marked idle, so active time is only the VS Code minutes
        $this->assertLessThanOrEqual(180, $r['today']['active_seconds']);
        $this->assertGreaterThanOrEqual(120, $r['today']['active_seconds']);

        // HR marks them idle: the next minutes do not count as work even on a real app
        $this->t->setHold($id, true, null);
        $r = $this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:06:00'), 'main.py - Visual Studio Code');
        $this->assertTrue($r['held']);
        $before = $r['today']['active_seconds'];
        $r = $this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:07:00'), 'main.py - Visual Studio Code');
        $this->assertSame($before, $r['today']['active_seconds'], 'held: active time does not grow');

        // Resume: work counts again
        $this->t->setHold($id, false, null);
        $r = $this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:08:00'), 'main.py - Visual Studio Code');
        $this->assertGreaterThan($before, $r['today']['active_seconds']);
    }
}
