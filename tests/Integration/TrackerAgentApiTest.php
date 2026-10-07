<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Models\AttendanceStatus;
use App\Services\AgentTokenService;
use App\Services\TimeTrackerService;
use DateTimeImmutable;

/**
 * Crew Tracker desktop-app API layer (v1.14): per-employee agent tokens and the
 * config/start/beat/stop flow the TrackerApiController delegates to.
 */
final class TrackerAgentApiTest extends DatabaseTestCase
{
    private AgentTokenService $tokens;
    private TimeTrackerService $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdmin();
        App::settings()->set('work_start_time', '09:00');
        App::settings()->set('work_end_time', '17:00');
        App::settings()->set('sign_in_opens_at', '08:50');
        App::settings()->set('grace_minutes', '15');
        App::settings()->set('remote_full_day_minutes', '420');
        App::settings()->set('break_enabled', '0');
        $this->tokens = App::get(AgentTokenService::class);
        $this->t = App::get(TimeTrackerService::class);
    }

    private function remote(string $name): int
    {
        $id = $this->createEmployee($name, '60000', '2026-09-01', ['attendance_provider' => 'remote']);
        $this->db->update('employees', ['profile_status' => 'approved'], ['id' => $id]);
        return $id;
    }

    public function testTokenResolvesToTheEmployeeAndRotates(): void
    {
        $id = $this->remote('Agent Ayesha');
        $first = $this->tokens->issue($id, 'Office laptop', null);
        $this->assertStringStartsWith('cta_', $first['token']);

        $agent = $this->tokens->verify($first['token'], '1.2.3.4', 'windows', '1.0.0');
        $this->assertNotNull($agent);
        $this->assertSame($id, (int) $agent['employee_id']);
        $this->assertSame('windows', $agent['platform']);

        // issuing a new token rotates: the old one stops working at once
        $second = $this->tokens->issue($id, 'New PC', null);
        $this->assertNull($this->tokens->verify($first['token'], '1.2.3.4'));
        $this->assertNotNull($this->tokens->verify($second['token'], '1.2.3.4'));

        // only one active token per employee, and it is the newest one
        $active = $this->tokens->activeFor($id);
        $this->assertNotNull($active);
        $this->assertSame(substr($second['token'], 0, 12), $active['token_prefix']);
    }

    public function testRevokedAndGarbageTokensAreRejected(): void
    {
        $id = $this->remote('Agent Bilal');
        $issued = $this->tokens->issue($id, null, null);
        $agent = $this->tokens->verify($issued['token'], null);
        $this->tokens->revoke((int) $agent['id']);
        $this->assertNull($this->tokens->verify($issued['token'], null));
        $this->assertNull($this->tokens->verify('cta_not_a_real_token', null));
        $this->assertNull($this->tokens->verify('totally-wrong', null));
    }

    public function testTokenOfADeletedOrInactiveEmployeeStopsWorking(): void
    {
        $id = $this->remote('Agent Carol');
        $issued = $this->tokens->issue($id, null, null);
        $this->assertNotNull($this->tokens->verify($issued['token'], null));
        $this->db->update('employees', ['status' => 'inactive'], ['id' => $id]);
        $this->assertNull($this->tokens->verify($issued['token'], null));
    }

    public function testAgentConfigReportsWhetherToCaptureNow(): void
    {
        $id = $this->remote('Agent Dawood');
        $during = $this->t->agentConfig($id, new DateTimeImmutable('2026-09-28 11:00:00'));
        $this->assertTrue($during['can_track']);
        $this->assertNull($during['block']);
        $this->assertSame(TimeTrackerService::BEAT_SECONDS, $during['beat_seconds']);
        $this->assertGreaterThan(0, $during['shots_per_hour']);

        $before = $this->t->agentConfig($id, new DateTimeImmutable('2026-09-28 06:00:00'));
        $this->assertFalse($before['can_track']);
        $this->assertNotNull($before['block']);
    }

    public function testStartBeatStopFlowMarksAttendanceLikeTheController(): void
    {
        $id = $this->remote('Agent Emaan');
        $start = $this->t->start($id, true, '5.6.7.8', 'CrewTracker/1.0', new DateTimeImmutable('2026-09-28 09:00:00'));
        $this->assertArrayHasKey('token', $start);
        $token = $start['token'];

        // seven hours of active beats = a full day
        $from = new DateTimeImmutable('2026-09-28 09:00:00');
        for ($m = 1; $m <= 420; $m++) {
            $this->t->beat($id, $token, 'active', $from->modify("+$m minutes"));
        }
        $this->t->stop($id, $token, 'stopped', new DateTimeImmutable('2026-09-28 16:05:00'));

        $this->t->finalize(new DateTimeImmutable('2026-09-28 17:30:00'));
        $record = $this->db->fetch("SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = '2026-09-28'", ['e' => $id]);
        $this->assertSame(AttendanceStatus::PRESENT, $record['status']);
        $this->assertSame('remote', $record['source']);
    }
}
