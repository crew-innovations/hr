<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Services\TimeTrackerService;
use DateTimeImmutable;

/** Hidden penalties: long idle (-10 per 30 min) and low activity (<90% → -10), deducted from worked minutes. */
final class TrackerPenaltyTest extends DatabaseTestCase
{
    private TimeTrackerService $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdmin();
        App::settings()->set('work_start_time', '09:00');
        App::settings()->set('work_end_time', '17:00');
        App::settings()->set('remote_full_day_minutes', '420');
        App::settings()->set('tracker_idle_penalty_minutes', '10');
        App::settings()->set('tracker_idle_penalty_after', '30');
        App::settings()->set('tracker_low_activity_percent', '90');
        $this->t = App::get(TimeTrackerService::class);
    }

    private function remote(string $name): int
    {
        $id = $this->createEmployee($name, '60000', '2026-09-01', ['attendance_provider' => 'remote']);
        $this->db->update('employees', ['profile_status' => 'approved'], ['id' => $id]);
        return $id;
    }

    public function testLongIdleGivesPenalty(): void
    {
        $id = $this->remote('Idle Pen');
        $start = new DateTimeImmutable('2026-09-28 09:00:00');
        $token = $this->t->start($id, true, '1.2.3.4', 'test', $start)['token'];
        // 35 minutes of continuous idle beats, one per minute
        for ($m = 1; $m <= 35; $m++) {
            $r = $this->t->beat($id, $token, 'idle', $start->modify("+$m minutes"));
        }
        // one 30-minute idle block => 10 minute penalty
        $this->assertSame(10, $this->t->penaltyMinutes($id, '2026-09-28'));
        // crossing 60 minutes gives another 10
        for ($m = 36; $m <= 65; $m++) {
            $this->t->beat($id, $token, 'idle', $start->modify("+$m minutes"));
        }
        $this->assertSame(20, $this->t->penaltyMinutes($id, '2026-09-28'));
        // activity resets the idle run: no new penalty right after becoming active
        $this->t->beat($id, $token, 'active', $start->modify('+66 minutes'));
        $this->t->beat($id, $token, 'idle', $start->modify('+67 minutes'));
        $this->assertSame(20, $this->t->penaltyMinutes($id, '2026-09-28'));
    }

    public function testEffectiveMinutesSubtractPenalty(): void
    {
        $id = $this->remote('Eff Pen');
        $this->t->addPenalty($id, '2026-09-28', 10, 'test');
        $start = new DateTimeImmutable('2026-09-28 09:00:00');
        $token = $this->t->start($id, true, '1.2.3.4', 'test', $start)['token'];
        for ($m = 1; $m <= 30; $m++) {
            $this->t->beat($id, $token, 'active', $start->modify("+$m minutes"));
        }
        $active = intdiv($this->t->today($id, '2026-09-28')['active_seconds'], 60);
        $this->assertSame(max(0, $active - 10), $this->t->effectiveMinutes($id, '2026-09-28'));
        // the employee's attendance record shows the reduced minutes (no penalty label)
        $worked = (int) $this->db->fetchValue("SELECT worked_minutes FROM attendance_records WHERE employee_id = :e AND attendance_date = '2026-09-28'", ['e' => $id]);
        $this->assertSame(max(0, $active - 10), $worked);
    }
}
