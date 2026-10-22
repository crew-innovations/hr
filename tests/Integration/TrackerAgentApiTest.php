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
        $this->assertGreaterThan(0, $during['full_day_minutes']); // the app uses this for the "shift done" congrats

        $before = $this->t->agentConfig($id, new DateTimeImmutable('2026-09-28 06:00:00'));
        $this->assertFalse($before['can_track']);
        $this->assertNotNull($before['block']);
    }

    public function testExternalStorageReturnsPresignedUploadAndConfirms(): void
    {
        App::settings()->set('remote_storage_driver', 's3');
        App::settings()->set('s3_endpoint', 'https://acct.r2.cloudflarestorage.com');
        App::settings()->set('s3_region', 'auto');
        App::settings()->set('s3_bucket', 'crew-shots');
        App::settings()->set('s3_access_key', 'AKIAEXAMPLE');
        App::settings()->set('s3_secret_key', 'secret');

        $this->assertSame('s3', $this->t->storageDriver());
        $id = $this->remote('Agent Farah');
        $start = $this->t->start($id, true, null, null, new DateTimeImmutable('2026-09-28 10:00:00'));
        $token = $start['token'];

        $intent = $this->t->screenshotIntent($id, $token, 'active', new DateTimeImmutable('2026-09-28 10:05:00'));
        $this->assertArrayHasKey('upload_url', $intent);
        $this->assertStringContainsString('X-Amz-Signature=', $intent['upload_url']);
        $this->assertStringContainsString('crew-shots/screens/2026-09-28/', $intent['upload_url']);

        // the row exists but is not viewable until the app confirms the upload
        $shot = $this->db->fetch('SELECT * FROM time_screenshots WHERE id = :id', ['id' => $intent['id']]);
        $this->assertSame('s3', $shot['storage']);
        $this->assertNull($this->t->screenshotViewUrl($shot));

        $this->t->confirmScreenshot($id, (int) $intent['id'], 12345);
        $shot = $this->db->fetch('SELECT * FROM time_screenshots WHERE id = :id', ['id' => $intent['id']]);
        $this->assertNotNull($shot['confirmed_at']);
        $this->assertSame(12345, (int) $shot['file_size']);
        $this->assertStringContainsString('X-Amz-Signature=', (string) $this->t->screenshotViewUrl($shot));

        // with external storage on, the agent config tells the app to upload direct
        $this->assertSame('s3', $this->t->agentConfig($id, new DateTimeImmutable('2026-09-28 10:05:00'))['storage']);
    }

    public function testGoogleDriveStorageConfigAndAuthUrl(): void
    {
        \App\Core\Config::set('app.url', 'https://hr.example.com');
        App::settings()->set('remote_storage_driver', 'gdrive');
        App::settings()->set('gdrive_client_id', '123.apps.googleusercontent.com');
        App::settings()->set('gdrive_client_secret', 'topsecret');
        $drive = App::get(\App\Services\GoogleDriveStorage::class);

        $this->assertTrue($drive->configured());
        $this->assertFalse($drive->connected(), 'no refresh token yet');
        // storageDriver falls back to server until OAuth is actually connected
        $this->assertSame('server', $this->t->storageDriver());

        $this->assertSame('https://hr.example.com/settings/gdrive/callback', $drive->redirectUri());
        $url = $drive->authUrl();
        $this->assertStringContainsString('accounts.google.com/o/oauth2', $url);
        $this->assertStringContainsString('client_id=123.apps.googleusercontent.com', $url);
        $this->assertStringContainsString('access_type=offline', $url);
        $this->assertStringContainsString(rawurlencode('https://www.googleapis.com/auth/drive.file'), $url);

        // once a refresh token exists, the driver is active and config tells the app 'gdrive'
        App::settings()->set('gdrive_refresh_token', 'fake-refresh-token');
        $this->assertTrue($drive->connected());
        $this->assertSame('gdrive', $this->t->storageDriver());
        $id = $this->remote('Agent Gina');
        $this->assertSame('gdrive', $this->t->agentConfig($id, new DateTimeImmutable('2026-09-28 10:00:00'))['storage']);
    }

    public function testStorageSelfTestWorksInServerMode(): void
    {
        // default driver is "server" (no external storage configured): the HR self-test should pass
        $r = $this->t->testStorage();
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame('server', $r['driver']);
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

    public function testScreenshotNowIsSentOnceOnTheNextBeatAndAppVersionIsReported(): void
    {
        $id = $this->remote('Agent Shot');
        $token = $this->t->start($id, true, '5.6.7.8', 'CrewTracker/1.1', new DateTimeImmutable('2026-09-28 09:00:00'))['token'];
        $this->assertFalse($this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:01:00'))['shoot_now']);
        $this->db->update('employees', ['shot_requested_at' => '2026-09-28 09:01:30'], ['id' => $id]);
        $this->assertTrue($this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:02:00'))['shoot_now']);
        $this->assertFalse($this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:03:00'))['shoot_now']);
        // an old (1.0.0) app can't do it: the request is kept, not wasted
        $agentToken = $this->tokens->issue($id, '', null)['token'];
        $this->tokens->verify($agentToken, '5.6.7.8', 'windows', '1.0.0');
        $this->db->update('employees', ['shot_requested_at' => '2026-09-28 09:03:30'], ['id' => $id]);
        $this->assertFalse(TimeTrackerService::canShootNow($id));
        $this->assertTrue(TimeTrackerService::needsAppUpdate($this->tokens->activeFor($id)), 'old app: portal shows the update notice');
        $this->db->update('tracker_agents', ['skip_update_notice' => 1], ['employee_id' => $id]);
        $this->assertFalse(TimeTrackerService::needsAppUpdate($this->tokens->activeFor($id)), 'HR switched it off for this employee');
        $this->assertFalse($this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:04:00'))['shoot_now']);
        $this->tokens->verify($agentToken, '5.6.7.8', 'windows', '1.1.0');
        $this->assertTrue($this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:05:00'))['shoot_now']);
        // a failed screenshot is shown to HR, and cleared again by a good one
        $agentId = (int) $this->tokens->activeFor($id)['id'];
        $this->tokens->shotProblem($agentId, 'Could not capture the screen');
        $this->assertSame('Could not capture the screen', $this->tokens->activeFor($id)['shot_error']);
        $this->tokens->shotProblem($agentId, null);
        $this->assertNull($this->tokens->activeFor($id)['shot_error']);
        $this->assertGreaterThan(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'tracker.problem'"));
        // HR "Restart tracker" ends the open session and clears the problem
        $this->tokens->shotProblem($agentId, 'App error: boom');
        $this->t->restartFor($id, null);
        $this->assertNull($this->tokens->activeFor($id)['shot_error']);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM time_sessions WHERE employee_id = :e AND ended_at IS NULL', ['e' => $id]));
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', (string) TimeTrackerService::latestAgentVersion());
        $this->assertSame(TimeTrackerService::latestAgentVersion(), $this->t->agentConfig($id, new DateTimeImmutable('2026-09-28 10:00:00'))['agent_version']);
    }

    public function testSwitchingNetworksResumesTheSameSession(): void
    {
        $id = $this->remote('Agent Wifi');
        $token = $this->t->start($id, true, '5.6.7.8', 'CrewTracker/1.2', new DateTimeImmutable('2026-09-28 09:00:00'))['token'];
        $this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:01:00'));
        // offline for 8 minutes: the server closes the session as lost
        $this->t->closeStale(new DateTimeImmutable('2026-09-28 09:08:00'));
        $this->assertSame('lost', $this->db->fetchValue('SELECT end_reason FROM time_sessions WHERE token = :t', ['t' => $token]));
        // back online on Wi-Fi: same session continues, no stop
        $r = $this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 09:09:00'));
        $this->assertFalse($r['stop']);
        $this->assertNull($this->db->fetchValue('SELECT ended_at FROM time_sessions WHERE token = :t', ['t' => $token]));
        // a session lost long ago is not revived
        $this->t->closeStale(new DateTimeImmutable('2026-09-28 09:20:00'));
        $this->assertTrue($this->t->beat($id, $token, 'active', new DateTimeImmutable('2026-09-28 11:00:00'))['stop']);
    }
}
