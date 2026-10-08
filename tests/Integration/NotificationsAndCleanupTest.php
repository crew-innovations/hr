<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\ValidationException;
use App\Models\AttendanceStatus;
use App\Services\AttendanceService;
use App\Services\NotifyService;
use App\Services\PushService;
use App\Services\Scheduler;
use App\Services\WebAttendanceService;
use App\Support\WebPush;
use DateTimeImmutable;

/** Absence emails, phone push notifications and automatic clean-up (v1.7). */
final class NotificationsAndCleanupTest extends DatabaseTestCase
{
    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createAdmin();
    }

    /** An employee with a portal login. @return array{0:int,1:int} [employee id, user id] */
    private function employeeWithLogin(string $name = 'Ali Raza'): array
    {
        $id = $this->createEmployee($name);
        $role = (int) $this->db->fetchValue("SELECT id FROM roles WHERE slug = 'employee'");
        $user = $this->db->insert('users', ['role_id' => $role, 'employee_id' => $id, 'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)) . '@staff.example.com', 'password_hash' => password_hash('Secret12345', PASSWORD_DEFAULT)]);
        return [$id, $user];
    }

    private function rows(string $sql, array $params = []): int
    {
        return (int) $this->db->fetchValue($sql, $params);
    }

    // ------------------------------------------------------------------ absence alerts
    public function testAbsenceIsEmailedToTheEmployeeAndHrOnce(): void
    {
        [$id, $user] = $this->employeeWithLogin();
        App::settings()->set('absence_alert_email', 'hr-team@example.com');
        $today = date('Y-m-d');
        $attendance = App::get(AttendanceService::class);
        $attendance->mark($id, $today, AttendanceStatus::ABSENT, null, ['remarks' => 'No sign-in'], 'auto', null);

        $this->assertSame(1, $this->rows("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND title LIKE 'You were marked absent%'", ['u' => $user]));
        $this->assertSame(1, $this->rows("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND title LIKE 'Ali Raza absent on%'", ['u' => $this->admin]));
        $this->assertSame(1, $this->rows("SELECT COUNT(*) FROM email_logs WHERE to_email = 'ali.raza@staff.example.com' AND subject LIKE 'You were marked absent%' AND body LIKE '%no sign-in%'"));
        $this->assertSame(1, $this->rows("SELECT COUNT(*) FROM email_logs WHERE to_email = 'admin@example.com' AND subject LIKE 'Ali Raza absent%'"));
        $this->assertSame(1, $this->rows("SELECT COUNT(*) FROM email_logs WHERE to_email = 'hr-team@example.com'"));

        // corrected to present and back to absent the same day: nobody is told twice
        $attendance->mark($id, $today, AttendanceStatus::PRESENT, null, [], 'manual', $this->admin);
        $attendance->mark($id, $today, AttendanceStatus::ABSENT, null, [], 'manual', $this->admin);
        $this->assertSame(3, $this->rows('SELECT COUNT(*) FROM email_logs'));
    }

    public function testOldCorrectionsAndDisabledSettingsSendNothing(): void
    {
        [$id] = $this->employeeWithLogin();
        $attendance = App::get(AttendanceService::class);
        $attendance->mark($id, date('Y-m-d', strtotime('-20 days')), AttendanceStatus::ABSENT, null, [], 'manual', $this->admin);
        $this->assertSame(0, $this->rows('SELECT COUNT(*) FROM email_logs'));

        App::settings()->set('absence_alert_employee', '0');
        App::settings()->set('absence_alert_hr', '0');
        $attendance->mark($id, date('Y-m-d'), AttendanceStatus::ABSENT, null, [], 'manual', $this->admin);
        $this->assertSame(0, $this->rows('SELECT COUNT(*) FROM email_logs'));
        $this->assertSame(0, $this->rows("SELECT COUNT(*) FROM notifications WHERE title LIKE '%absent%'"));
    }

    // ------------------------------------------------------------------ "attendance not marked" reminders
    public function testUnmarkedEmployeesAreRemindedHourlyUpToTwiceAndLeaveIsSkipped(): void
    {
        App::settings()->set('web_attendance_enabled', '1');
        App::settings()->set('signin_reminder_enabled', '1');
        App::settings()->set('signin_reminder_interval_minutes', '60');
        App::settings()->set('signin_reminder_max', '2');
        App::settings()->set('work_start_time', '09:00');
        App::settings()->set('sign_in_closes_after_minutes', '180'); // sign-in open until 12:00
        App::settings()->set('weekend_days', '7'); // only Sunday off; test date is a Monday

        [$id, $user] = $this->employeeWithLogin('Sana Khan');
        $this->db->update('employees', ['attendance_provider' => 'web', 'profile_status' => 'approved'], ['id' => $id]);

        // an employee already on leave today must NOT be reminded
        [$onLeave] = $this->employeeWithLogin('Bilal Ahmed');
        $this->db->update('employees', ['attendance_provider' => 'web', 'profile_status' => 'approved'], ['id' => $onLeave]);
        App::get(AttendanceService::class)->mark($onLeave, '2026-09-28', AttendanceStatus::LEAVE, 1, ['remarks' => 'Approved leave'], 'manual', $this->admin);

        $web = App::get(WebAttendanceService::class);
        $reminders = fn () => $this->rows("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND title = 'Your attendance is not marked'", ['u' => $user]);
        $at = fn (string $t) => new DateTimeImmutable('2026-09-28 ' . $t);

        $this->assertSame(0, $web->remindUnmarked($at('09:30:00')), 'too early (less than one interval after start)');
        $this->assertSame(1, $web->remindUnmarked($at('10:00:00')), 'first reminder one interval after start');
        $this->assertSame(0, $web->remindUnmarked($at('10:30:00')), 'within the interval → no second yet');
        $this->assertSame(1, $web->remindUnmarked($at('11:00:00')), 'second reminder one interval later');
        $this->assertSame(0, $web->remindUnmarked($at('11:30:00')), 'max of 2 reached');
        $this->assertSame(0, $web->remindUnmarked($at('12:30:00')), 'sign-in closed, nothing more');

        $this->assertSame(2, $reminders(), 'exactly two app notifications');
        $this->assertSame(2, $this->rows("SELECT COUNT(*) FROM email_logs WHERE to_email = 'sana.khan@staff.example.com' AND subject = 'Your attendance is not marked'"), 'two emails');
        // the employee on leave got nothing
        $this->assertSame(0, $this->rows("SELECT COUNT(*) FROM notifications WHERE title = 'Your attendance is not marked' AND user_id <> :u", ['u' => $user]));
    }

    public function testRemindersStopOnceAttendanceIsMarkedAndRespectTheToggle(): void
    {
        App::settings()->set('web_attendance_enabled', '1');
        App::settings()->set('work_start_time', '09:00');
        App::settings()->set('sign_in_closes_after_minutes', '600');
        App::settings()->set('weekend_days', '7');
        [$id, $user] = $this->employeeWithLogin('Omar Farooq');
        $this->db->update('employees', ['attendance_provider' => 'web', 'profile_status' => 'approved'], ['id' => $id]);
        $web = App::get(WebAttendanceService::class);
        $at = fn (string $t) => new DateTimeImmutable('2026-09-28 ' . $t);

        $this->assertSame(1, $web->remindUnmarked($at('10:00:00')));
        // once they sign in (a record exists) there are no more reminders
        App::get(AttendanceService::class)->mark($id, '2026-09-28', AttendanceStatus::PRESENT, null, [], 'web', null);
        $this->assertSame(0, $web->remindUnmarked($at('11:00:00')));

        // the toggle switches the whole feature off
        [$id2] = $this->employeeWithLogin('Zara Sheikh');
        $this->db->update('employees', ['attendance_provider' => 'web', 'profile_status' => 'approved'], ['id' => $id2]);
        App::settings()->set('signin_reminder_enabled', '0');
        $this->assertSame(0, $web->remindUnmarked($at('10:00:00')));
    }

    // ------------------------------------------------------------------ push
    /** A fake browser subscription. @return array{0:\OpenSSLAsymmetricKey,1:string,2:array} [browser key, auth secret, subscription] */
    private function browser(string $endpoint = 'https://fcm.googleapis.com/fcm/send/abc:123'): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $auth = random_bytes(16);
        return [$key, $auth, ['endpoint' => $endpoint, 'keys' => ['p256dh' => WebPush::b64(WebPush::publicPoint($key)), 'auth' => WebPush::b64($auth)]]];
    }

    public function testNotificationsArePushedEncryptedToTheSubscribedPhone(): void
    {
        [, $user] = $this->employeeWithLogin();
        [$key, $auth, $sub] = $this->browser();
        $push = App::get(PushService::class);
        $push->subscribe($user, $sub, 'phpunit');
        $this->assertTrue($push->isSubscribed($user));

        App::get(NotifyService::class)->toUser($user, 'Leave approved', 'Casual Leave on 30 Sep', '/portal/leave');
        $this->assertSame(1, $this->rows("SELECT COUNT(*) FROM push_messages WHERE status = 'pending'"));

        $sent = [];
        $delivered = $push->flush(10, function (string $endpoint, array $headers, string $body) use (&$sent): int {
            $sent[] = compact('endpoint', 'headers', 'body');
            return 201;
        });
        $this->assertSame(1, $delivered);
        $this->assertSame('https://fcm.googleapis.com/fcm/send/abc:123', $sent[0]['endpoint']);
        $this->assertContains('Content-Encoding: aes128gcm', $sent[0]['headers']);
        $this->assertMatchesRegularExpression('/^Authorization: vapid t=[\w-]+\.[\w-]+\.[\w-]+, k=' . preg_quote($push->publicKey(), '/') . '$/', $sent[0]['headers'][0]);

        // the phone can decrypt it
        $body = $sent[0]['body'];
        $asPublic = substr($body, 21, ord($body[20]));
        $shared = openssl_pkey_derive(openssl_pkey_get_public(WebPush::publicPem($asPublic)), $key, 32);
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . WebPush::publicPoint($key) . $asPublic, $auth);
        $salt = substr($body, 0, 16);
        $cipher = substr($body, 21 + strlen($asPublic));
        $plain = openssl_decrypt(substr($cipher, 0, -16), 'aes-128-gcm', hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt),
            OPENSSL_RAW_DATA, hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt), substr($cipher, -16));
        $message = json_decode(substr((string) $plain, 0, -1), true);
        $this->assertSame('Leave approved', $message['title']);
        $this->assertSame('Casual Leave on 30 Sep', $message['body']);
        $this->assertStringEndsWith('/portal/leave', $message['url']);
        $this->assertSame(1, $this->rows("SELECT COUNT(*) FROM push_messages WHERE status = 'sent'"));
    }

    public function testRemovedPhoneIsForgottenAndUnknownServicesAreRefused(): void
    {
        [, $user] = $this->employeeWithLogin();
        $push = App::get(PushService::class);
        $push->subscribe($user, $this->browser()[2], null);
        App::get(NotifyService::class)->toUser($user, 'Payslip ready');
        $push->flush(10, fn () => 410); // the app was removed from the phone
        $this->assertFalse($push->isSubscribed($user));
        $this->assertSame(1, $this->rows("SELECT COUNT(*) FROM push_messages WHERE status = 'failed'"));

        // no pushes are queued for users without a phone
        App::get(NotifyService::class)->toUser($user, 'Another one');
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM push_messages'));

        foreach (['https://evil.example.com/push', 'http://fcm.googleapis.com/x', 'https://fcm.googleapis.com.evil.io/x'] as $bad) {
            try {
                $push->subscribe($user, $this->browser($bad)[2], null);
                $this->fail("$bad must be refused");
            } catch (ValidationException) {
            }
        }
    }

    // ------------------------------------------------------------------ clean-up
    public function testSignInLogIsDeletedAfterAnHourButAttendanceStays(): void
    {
        [$id] = $this->employeeWithLogin();
        $today = date('Y-m-d');
        App::get(AttendanceService::class)->mark($id, $today, AttendanceStatus::PRESENT, null, ['check_in' => '09:00:00'], 'manual', $this->admin);
        $now = new DateTimeImmutable($today . ' 12:00:00');
        foreach (['09:00:00', '10:30:00', '11:30:00'] as $t) {
            $this->db->insert('attendance_punches', ['employee_id' => $id, 'punch_type' => 'in', 'punched_at' => "$today $t", 'ip_address' => '203.0.113.25', 'result' => 'accepted']);
        }
        $this->assertSame(2, App::get(WebAttendanceService::class)->pruneSignInLog($now));
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM attendance_punches'));
        $this->assertSame('09:00:00', $this->db->fetchValue('SELECT check_in FROM attendance_records WHERE employee_id = :e', ['e' => $id]));

        App::settings()->set('sign_in_log_keep_minutes', '0');
        $this->assertSame(0, App::get(WebAttendanceService::class)->pruneSignInLog($now->modify('+1 day')));
    }

    public function testHousekeepingDeletesOldNotificationsAndTemporaryRecords(): void
    {
        [, $user] = $this->employeeWithLogin();
        $old = date('Y-m-d H:i:s', strtotime('-8 days'));
        $this->db->insert('notifications', ['user_id' => $user, 'title' => 'Old', 'created_at' => $old]);
        $this->db->insert('notifications', ['user_id' => $user, 'title' => 'New']);
        $this->db->insert('login_attempts', ['email' => 'x@example.com', 'ip_address' => '1.2.3.4', 'success' => 0, 'attempted_at' => $old]);
        $this->db->insert('email_logs', ['to_email' => 'x@example.com', 'subject' => 's', 'body' => 'b', 'status' => 'sent', 'created_at' => date('Y-m-d H:i:s', strtotime('-31 days'))]);
        $this->db->insert('email_logs', ['to_email' => 'y@example.com', 'subject' => 's', 'body' => 'b', 'status' => 'pending', 'created_at' => date('Y-m-d H:i:s', strtotime('-31 days'))]);

        $result = App::get(Scheduler::class)->runTask('housekeeping');
        $this->assertStringContainsString('1 notification(s)', $result);
        $this->assertSame(['New'], $this->db->fetchColumn('SELECT title FROM notifications'));
        $this->assertSame(0, $this->rows('SELECT COUNT(*) FROM login_attempts'));
        $this->assertSame(['pending'], $this->db->fetchColumn('SELECT status FROM email_logs'), 'unsent emails are never deleted');
    }

    public function testTestButtonSendsNowAndReportsWhatThePushServiceSaid(): void
    {
        [, $user] = $this->employeeWithLogin();
        $push = App::get(PushService::class);
        $this->assertSame([], $push->sendTestNow($user), 'no device yet');
        [, , $sub] = $this->browser();
        $push->subscribe($user, $sub, 'Mozilla/5.0 (Linux; Android 14; Pixel 7) Chrome/141.0 Mobile Safari/537.36');
        $ok = $push->sendTestNow($user, fn () => 201);
        $this->assertSame([['device' => 'Android (Google push)', 'ok' => true, 'status' => 201, 'answer' => '']], $ok);
        $this->assertSame(0, $this->rows("SELECT COUNT(*) FROM push_messages"), 'the test is sent directly, not queued');
        $gone = $push->sendTestNow($user, fn () => 410);
        $this->assertFalse($gone[0]['ok']);
        $this->assertFalse($push->isSubscribed($user), 'an expired registration is removed');
    }

    public function testOnlyPayslipEmailsCarryTheSalaryNote(): void
    {
        $mail = App::get(\App\Services\MailService::class);
        $html = new \ReflectionMethod($mail, 'htmlBody');
        $this->assertStringNotContainsString('salary', $html->invoke($mail, 'You were marked absent.', false));
        $this->assertStringContainsString('automatic message', $html->invoke($mail, 'You were marked absent.', false));
        $this->assertStringContainsString('confidential salary information', $html->invoke($mail, 'Your payslip is attached.', true));
    }

    public function testNotificationsScreenWaitsUntilTheProfileIsComplete(): void
    {
        [$id, $user] = $this->employeeWithLogin('New Joiner');
        App::settings()->set('require_push', '1');
        App::settings()->set('push_after_onboarding', '1');
        $this->db->update('employees', ['profile_status' => 'pending'], ['id' => $id]);
        App::auth()->actingAs($user);
        $this->assertFalse(\App\Services\PortalAppGate::pushRequired(), 'still completing the profile');

        $this->db->update('employees', ['profile_status' => 'approved'], ['id' => $id]);
        $this->assertTrue(\App\Services\PortalAppGate::pushRequired(), 'profile complete');

        App::settings()->set('require_push', '0');
        $this->assertFalse(\App\Services\PortalAppGate::pushRequired(), 'switched off by the admin');

        App::settings()->set('require_push', '1');
        App::settings()->set('push_after_onboarding', '0');
        $this->db->update('employees', ['profile_status' => 'pending'], ['id' => $id]);
        $this->assertTrue(\App\Services\PortalAppGate::pushRequired(), 'asked straight away when the option is off');
    }

    public function testBackupIsEmailedOffServer(): void
    {
        App::settings()->set('backup_email_to', 'owner@example.com, bad-addr, boss@example.com');
        $r = App::get(\App\Services\BackupService::class)->emailBackup();
        $this->assertTrue($r['sent']);
        $this->assertSame(['owner@example.com', 'boss@example.com'], $r['recipients'], 'valid addresses only');
        $this->assertGreaterThan(0, $r['size']);
        $this->assertSame(1, $this->rows("SELECT COUNT(*) FROM audit_logs WHERE action = 'backup.emailed'"));

        // no address set -> falls back to admin accounts
        App::settings()->set('backup_email_to', '');
        $r = App::get(\App\Services\BackupService::class)->emailBackup();
        $this->assertTrue($r['sent']);
        $this->assertContains((string) $this->db->fetchValue('SELECT email FROM users WHERE id = :id', ['id' => $this->admin]), $r['recipients']);
    }

    public function testCronStaleRaisesOneAlertForAdmins(): void
    {
        $sched = App::get(\App\Services\Scheduler::class);
        App::settings()->set('cron_alert_enabled', '1');
        App::settings()->set('cron_alert_minutes', '30');
        $alerts = fn () => $this->rows("SELECT COUNT(*) FROM notifications WHERE title = 'Background jobs are not running'");

        // nothing has ever run -> not flagged (fresh install / no visitors yet)
        $this->db->query('DELETE FROM scheduled_tasks');
        $this->assertFalse($sched->cronStale());

        // last run 45 minutes ago -> stale, one alert
        $this->db->query("INSERT INTO scheduled_tasks (task_name, last_run_at) VALUES ('x', :t)", ['t' => date('Y-m-d H:i:s', time() - 45 * 60)]);
        $this->assertTrue($sched->cronStale());
        $this->assertSame(1, $alerts());
        $this->assertTrue($sched->cronStale(), 'still stale');
        $this->assertSame(1, $alerts(), 'but only one alert per stretch');

        // cron recovers -> not stale, no banner
        $this->db->query("UPDATE scheduled_tasks SET last_run_at = NOW()");
        $this->assertFalse($sched->cronStale());

        // switched off -> never flagged
        $this->db->query("UPDATE scheduled_tasks SET last_run_at = :t", ['t' => date('Y-m-d H:i:s', time() - 120 * 60)]);
        App::settings()->set('cron_alert_enabled', '0');
        $this->assertFalse($sched->cronStale());
    }
}
