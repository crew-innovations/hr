<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Controllers\Api\SrmWebhookController;
use App\Core\App;
use App\Core\Request;
use App\Models\AttendanceStatus;
use App\Services\AttendanceService;
use App\Services\Srm\SrmClient;
use App\Services\Srm\SrmException;
use App\Services\Srm\SrmService;

/**
 * A fake SRM so the whole integration is tested without any network. Records the PUT /employees
 * calls (to prove the password is sent and never logged) and returns scripted answers.
 */
final class FakeSrmClient extends SrmClient
{
    /** @var list<array<string,mixed>> */
    public array $putCalls = [];
    /** @var list<array<string,mixed>> */
    public array $employees = [];
    public ?array $signOut = null;
    public ?\Throwable $signOutThrow = null;
    public ?\Throwable $putThrow = null;
    /** @var list<array{0:string,1:string}> */
    public array $officeHours = [];

    public function putOfficeHours(string $start, string $end): array
    {
        $this->officeHours[] = [$start, $end];
        return ['ok' => true];
    }

    public function apiKey(): string
    {
        return 'srmhr_testkey';
    }

    public function configured(): bool
    {
        return true;
    }

    public function getEmployees(): array
    {
        return $this->employees;
    }

    public function putEmployee(array $fields): array
    {
        $this->putCalls[] = $fields;
        if ($this->putThrow !== null) {
            throw $this->putThrow;
        }
        return ['created' => false, 'email' => $fields['email'], 'role' => 'TEAM_MEMBER', 'active' => true,
            'changed' => array_values(array_intersect(['password', 'name', 'active'], array_keys($fields)))];
    }

    public function signOutCheck(string $email): array
    {
        if ($this->signOutThrow !== null) {
            throw $this->signOutThrow;
        }
        return $this->signOut ?? ['allowed' => true, 'reason' => 'NO_TARGET'];
    }
}

final class SrmIntegrationTest extends DatabaseTestCase
{
    private FakeSrmClient $fake;
    private SrmService $srm;
    private const KEY = 'srmhr_testkey';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAdmin();
        App::settings()->set('srm_enabled', '1');
        App::settings()->set('app_url', 'https://hr.example.com');
        $this->fake = new FakeSrmClient();
        App::set(SrmClient::class, $this->fake);
        $this->srm = App::get(SrmService::class);
    }

    /** @return array{0:int,1:string} employee id + email of a scoped (business-developer) employee with a login. */
    private function bdEmployee(string $name = 'Ali BD', string $provider = 'web', ?string $srmEmail = null): array
    {
        $empId = $this->createEmployee($name, '40000', '2025-01-01', ['attendance_provider' => $provider]);
        $email = strtolower(str_replace(' ', '.', $name)) . '@example.com';
        $roleId = (int) $this->db->fetchValue("SELECT id FROM roles WHERE slug = 'employee'");
        $this->db->insert('users', ['role_id' => $roleId, 'name' => $name, 'email' => $email, 'employee_id' => $empId,
            'password_hash' => password_hash('Initial-12345', PASSWORD_DEFAULT), 'password_changed_at' => date('Y-m-d H:i:s', time() - 3600), 'status' => 'active']);
        $this->db->update('employees', ['srm_access' => 1] + ($srmEmail !== null ? ['srm_email' => $srmEmail] : []), ['id' => $empId]);
        return [$empId, $srmEmail ?? $email];
    }

    private function day(string $srmId, string $email, string $date, string $result, string $mark, array $extra = []): array
    {
        return $extra + ['id' => $srmId, 'email' => $email, 'name' => 'X', 'date' => $date,
            'target' => 150, 'submitted' => 130, 'left' => 20, 'result' => $result, 'mark' => $mark,
            'deadline' => $date . 'T13:00:00.000Z', 'checkIn' => $date . 'T04:00:00.000Z', 'checkOut' => null,
            'missNo' => null, 'warning' => null, 'halfDay' => false];
    }

    // ---------------------------------------------------------------- webhook
    public function testWebhookRejectsBadSignatureAndAcceptsGoodOneAndIsIdempotent(): void
    {
        [$empId, $email] = $this->bdEmployee();
        $this->attendance()->mark($empId, '2026-12-01', AttendanceStatus::PRESENT, null, [], 'web', null);
        $payload = json_encode(['event' => 'attendance.day', 'sentAt' => '2026-12-01T13:00:05Z', 'data' => $this->day('d1', $email, '2026-12-01', 'COMPLETED', 'PRESENT')]);

        // wrong signature -> 401, nothing stored
        $bad = $this->webhook($payload, 'sha256=deadbeef');
        $this->assertSame(401, $bad->status());
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM srm_attendance_days'));

        // correct signature -> 200, stored once
        $sig = 'sha256=' . hash_hmac('sha256', $payload, self::KEY);
        $this->assertSame(200, $this->webhook($payload, $sig)->status());
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM srm_attendance_days'));

        // duplicate delivery -> still one row (upsert by id)
        $this->assertSame(200, $this->webhook($payload, $sig)->status());
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM srm_attendance_days'));
    }

    public function testWebhookStoresNothingWhenModuleOff(): void
    {
        App::settings()->set('srm_enabled', '0');
        $payload = json_encode(['event' => 'attendance.day', 'data' => $this->day('d1', 'a@b.com', '2026-12-01', 'MISSED', 'HALF_DAY')]);
        $res = $this->webhook($payload, 'sha256=' . hash_hmac('sha256', $payload, self::KEY));
        $this->assertSame(200, $res->status());
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM srm_attendance_days'));
    }

    private function webhook(string $raw, string $sig)
    {
        $req = new Request('POST', '/api/srm/webhook', [], [], [], ['HTTP_X_SRM_SIGNATURE' => $sig, 'CONTENT_TYPE' => 'application/json'], [], $raw);
        return (new SrmWebhookController())->handle($req);
    }

    // ---------------------------------------------------------------- status mapping (table C)
    public function testHalfDayDowngradeMapping(): void
    {
        foreach ([
            [AttendanceStatus::PRESENT, AttendanceStatus::HALF_DAY_ABSENT],
            [AttendanceStatus::HALF_DAY_LEAVE, AttendanceStatus::HALF_LEAVE_HALF_ABSENT],
            [AttendanceStatus::HALF_DAY_ABSENT, AttendanceStatus::ABSENT],
        ] as $i => [$from, $expected]) {
            [$empId, $email] = $this->bdEmployee('BD ' . $i);
            $leaveType = $from === AttendanceStatus::HALF_DAY_LEAVE ? (int) $this->db->fetchValue("SELECT id FROM leave_types WHERE code='CL'") : null;
            $this->attendance()->mark($empId, '2026-12-01', $from, $leaveType, [], 'web', null);
            $this->srm->upsertDay($this->day('m' . $i, $email, '2026-12-01', 'MISSED', 'HALF_DAY', ['halfDay' => true, 'missNo' => 3]), 'pull');
            $status = $this->db->fetchValue('SELECT status FROM attendance_records WHERE employee_id = :e AND attendance_date = :d', ['e' => $empId, 'd' => '2026-12-01']);
            $this->assertSame($expected, $status, "$from should downgrade to $expected");
        }
    }

    public function testRestoreWhenDayNoLongerMissed(): void
    {
        [$empId, $email] = $this->bdEmployee();
        $this->attendance()->mark($empId, '2026-12-02', AttendanceStatus::PRESENT, null, [], 'web', null);
        $this->srm->upsertDay($this->day('r1', $email, '2026-12-02', 'MISSED', 'HALF_DAY', ['halfDay' => true]), 'pull');
        $this->assertSame(AttendanceStatus::HALF_DAY_ABSENT, $this->db->fetchValue('SELECT status FROM attendance_records WHERE employee_id=:e AND attendance_date=:d', ['e' => $empId, 'd' => '2026-12-02']));
        // excused later -> restored to present
        $this->srm->upsertDay($this->day('r1', $email, '2026-12-02', 'EXCUSED', 'PRESENT'), 'pull');
        $this->assertSame(AttendanceStatus::PRESENT, $this->db->fetchValue('SELECT status FROM attendance_records WHERE employee_id=:e AND attendance_date=:d', ['e' => $empId, 'd' => '2026-12-02']));
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT applied FROM srm_attendance_days WHERE srm_day_id='r1'"));
    }

    public function testLockedMonthIsNotChanged(): void
    {
        [$empId, $email] = $this->bdEmployee();
        $this->attendance()->mark($empId, '2026-12-03', AttendanceStatus::PRESENT, null, [], 'web', null);
        $this->db->insert('payroll_runs', ['period' => '2026-12', 'status' => 'finalized', 'working_days' => 26]);
        $this->srm->upsertDay($this->day('l1', $email, '2026-12-03', 'MISSED', 'HALF_DAY', ['halfDay' => true]), 'pull');
        // unchanged, and a LOCKED note was logged
        $this->assertSame(AttendanceStatus::PRESENT, $this->db->fetchValue('SELECT status FROM attendance_records WHERE employee_id=:e AND attendance_date=:d', ['e' => $empId, 'd' => '2026-12-03']));
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM srm_sync_log WHERE error_code='LOCKED'"));
    }

    public function testLeaveDayIsIgnored(): void
    {
        [$empId, $email] = $this->bdEmployee();
        $cl = (int) $this->db->fetchValue("SELECT id FROM leave_types WHERE code='CL'");
        $this->attendance()->mark($empId, '2026-12-04', AttendanceStatus::LEAVE, $cl, [], 'manual', null);
        $this->srm->upsertDay($this->day('v1', $email, '2026-12-04', 'MISSED', 'HALF_DAY', ['halfDay' => true]), 'pull');
        $this->assertSame(AttendanceStatus::LEAVE, $this->db->fetchValue('SELECT status FROM attendance_records WHERE employee_id=:e AND attendance_date=:d', ['e' => $empId, 'd' => '2026-12-04']));
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT applied FROM srm_attendance_days WHERE srm_day_id='v1'"));
    }

    // ---------------------------------------------------------------- warnings
    public function testWarningCreatedOnceAndWithdrawnWhenExcused(): void
    {
        [$empId, $email] = $this->bdEmployee();
        $userId = (int) $this->db->fetchValue('SELECT id FROM users WHERE employee_id=:e', ['e' => $empId]);
        $this->attendance()->mark($empId, '2026-12-05', AttendanceStatus::PRESENT, null, [], 'web', null);
        $this->srm->upsertDay($this->day('w1', $email, '2026-12-05', 'MISSED', 'PRESENT', ['warning' => 1, 'missNo' => 1]), 'pull');
        $count1 = (int) $this->db->fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id=:u AND title LIKE 'SRM%'", ['u' => $userId]);
        $this->assertGreaterThanOrEqual(1, $count1);
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT warning_notified FROM srm_attendance_days WHERE srm_day_id='w1'"));
        // duplicate -> no new warning notification
        $this->srm->upsertDay($this->day('w1', $email, '2026-12-05', 'MISSED', 'PRESENT', ['warning' => 1, 'missNo' => 1]), 'pull');
        $this->assertSame($count1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id=:u AND title LIKE 'SRM%'", ['u' => $userId]));
        // excused -> withdrawn
        $this->srm->upsertDay($this->day('w1', $email, '2026-12-05', 'EXCUSED', 'PRESENT'), 'pull');
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT warning_notified FROM srm_attendance_days WHERE srm_day_id='w1'"));
    }

    // ---------------------------------------------------------------- sign-out gate
    public function testSignOutGateBlocksBelowTarget(): void
    {
        [$empId] = $this->bdEmployee();
        $emp = $this->db->fetch('SELECT * FROM employees WHERE id=:id', ['id' => $empId]);
        $this->fake->signOut = ['allowed' => false, 'reason' => 'TARGET_NOT_REACHED', 'message' => 'Send 20 more rows (130/150).'];
        $gate = $this->srm->signOutGate($emp, '2026-12-01');
        $this->assertNotNull($gate);
        $this->assertFalse($gate['allowed']);
        $this->assertStringContainsString('20 more rows', $gate['message']);
    }

    public function testSignOutGateAllowsWhenReached(): void
    {
        [$empId] = $this->bdEmployee();
        $emp = $this->db->fetch('SELECT * FROM employees WHERE id=:id', ['id' => $empId]);
        $this->fake->signOut = ['allowed' => true, 'reason' => 'TARGET_REACHED'];
        $gate = $this->srm->signOutGate($emp, '2026-12-01');
        $this->assertNotNull($gate);
        $this->assertTrue($gate['allowed']);
    }

    public function testSignOutGateAllowsWhenSrmUnavailable(): void
    {
        [$empId] = $this->bdEmployee();
        $emp = $this->db->fetch('SELECT * FROM employees WHERE id=:id', ['id' => $empId]);
        $this->fake->signOutThrow = SrmException::unavailable('timeout');
        $this->assertNull($this->srm->signOutGate($emp, '2026-12-01'), 'SRM down must never lock people in');
    }

    public function testSignOutGateIgnoresNonScopeAndNonWeb(): void
    {
        // not in the SRM list
        $other = $this->createEmployee('Not BD', '40000', '2025-01-01', ['attendance_provider' => 'web']);
        $emp = $this->db->fetch('SELECT * FROM employees WHERE id=:id', ['id' => $other]);
        $this->assertNull($this->srm->signOutGate($emp, '2026-12-01'));
        // in scope but biometric source -> gate does not apply
        [$empId] = $this->bdEmployee('Bio BD', 'biometric');
        $emp2 = $this->db->fetch('SELECT * FROM employees WHERE id=:id', ['id' => $empId]);
        $this->fake->signOut = ['allowed' => false, 'reason' => 'TARGET_NOT_REACHED', 'message' => 'x'];
        $this->assertNull($this->srm->signOutGate($emp2, '2026-12-01'));
    }

    // ---------------------------------------------------------------- one login (passwords)
    public function testPasswordSyncSendsPasswordAndNeverLogsIt(): void
    {
        [$empId, $email] = $this->bdEmployee();
        $this->srm->syncPassword($empId, 'Secret-pw-999');
        $this->assertCount(1, $this->fake->putCalls);
        $this->assertSame('Secret-pw-999', $this->fake->putCalls[0]['password']);
        $this->assertSame($email, $this->fake->putCalls[0]['email']);
        $this->assertNotNull($this->db->fetchValue('SELECT srm_password_synced_at FROM employees WHERE id=:e', ['e' => $empId]));
        // the plaintext never appears in any log row
        $logs = $this->db->fetchAll('SELECT * FROM srm_sync_log');
        foreach ($logs as $l) {
            $this->assertStringNotContainsStringIgnoringCase('Secret-pw-999', json_encode($l));
        }
    }

    public function testSignInSyncSendsOnlyOnce(): void
    {
        [$empId] = $this->bdEmployee();
        $userId = (int) $this->db->fetchValue('SELECT id FROM users WHERE employee_id=:e', ['e' => $empId]);
        $this->srm->syncPasswordOnSignIn($userId, 'Pw-abc-123');
        $this->srm->syncPasswordOnSignIn($userId, 'Pw-abc-123');
        $this->assertCount(1, $this->fake->putCalls, 'password sent once, then skipped until it changes');
    }

    public function testProtectedAccountIsNotRetried(): void
    {
        [$empId] = $this->bdEmployee();
        $this->fake->putThrow = new SrmException('managed in the SRM', 'PROTECTED_ACCOUNT', 409);
        $this->srm->syncPassword($empId, 'whatever-123'); // must not throw
        $this->assertCount(1, $this->fake->putCalls);
        $this->assertNull($this->db->fetchValue('SELECT srm_password_synced_at FROM employees WHERE id=:e', ['e' => $empId]));
        $this->assertStringContainsString('PROTECTED_ACCOUNT', (string) $this->db->fetchValue('SELECT srm_last_error FROM employees WHERE id=:e', ['e' => $empId]));
    }

    public function testUsesSrmEmailToAvoidDuplicateAccount(): void
    {
        [$empId, $email] = $this->bdEmployee('Dup BD', 'web', 'existing@srm.example');
        $this->srm->syncPassword($empId, 'pw-xyz-123');
        $this->assertSame('existing@srm.example', $this->fake->putCalls[0]['email']);
    }

    public function testFieldSyncQueuesWithoutPassword(): void
    {
        [$empId] = $this->bdEmployee();
        $this->srm->queueFieldSync($empId, ['name' => 'New Name', 'active' => false, 'password' => 'should-be-dropped']);
        $row = $this->db->fetch('SELECT * FROM srm_sync_queue WHERE employee_id=:e', ['e' => $empId]);
        $this->assertNotNull($row);
        $this->assertStringNotContainsString('password', (string) $row['payload']);
        $this->srm->processQueue();
        $this->assertSame('done', $this->db->fetchValue('SELECT status FROM srm_sync_queue WHERE id=:id', ['id' => $row['id']]));
        $this->assertArrayNotHasKey('password', $this->fake->putCalls[0]);
    }

    public function testDisabledModuleDoesNothing(): void
    {
        App::settings()->set('srm_enabled', '0');
        [$empId] = $this->bdEmployee();
        $this->srm->syncPassword($empId, 'pw-123-abc');
        $emp = $this->db->fetch('SELECT * FROM employees WHERE id=:id', ['id' => $empId]);
        $this->assertCount(0, $this->fake->putCalls);
        $this->assertNull($this->srm->signOutGate($emp, '2026-12-01'));
    }

    // ---------------------------------------------------------------- extra time / auto sign-out
    public function testAutoSignOutWhenClosedAfterOfficeEnd(): void
    {
        [$empId, $email] = $this->bdEmployee();
        // signed in, not signed out
        $this->attendance()->mark($empId, '2026-12-08', AttendanceStatus::PRESENT, null, ['check_in' => '09:05:00'], 'web', null);
        // SRM day COMPLETED at 18:30 local = 13:30 UTC (Asia/Karachi is +5)
        $this->srm->upsertDay($this->day('a1', $email, '2026-12-08', 'COMPLETED', 'PRESENT', ['checkOut' => '2026-12-08T13:30:00.000Z']), 'pull');
        $rec = $this->db->fetch('SELECT * FROM attendance_records WHERE employee_id=:e AND attendance_date=:d', ['e' => $empId, 'd' => '2026-12-08']);
        $this->assertSame('18:30:00', $rec['check_out'], 'auto signed out at the SRM close time');
        $this->assertNotNull($this->db->fetchValue("SELECT auto_signout_at FROM srm_attendance_days WHERE srm_day_id='a1'"));
    }

    public function testNoAutoSignOutWhenCompletedBeforeOfficeEnd(): void
    {
        [$empId, $email] = $this->bdEmployee();
        $this->attendance()->mark($empId, '2026-12-08', AttendanceStatus::PRESENT, null, ['check_in' => '09:05:00'], 'web', null);
        // COMPLETED at 14:00 local = 09:00 UTC — before office end, normal HR flow keeps them signed in
        $this->srm->upsertDay($this->day('a2', $email, '2026-12-08', 'COMPLETED', 'PRESENT', ['checkOut' => '2026-12-08T09:00:00.000Z']), 'pull');
        $this->assertNull($this->db->fetchValue('SELECT check_out FROM attendance_records WHERE employee_id=:e AND attendance_date=:d', ['e' => $empId, 'd' => '2026-12-08']));
    }

    public function testMissingSignOutSkippedWhileSrmDayOpen(): void
    {
        [$empId, $email] = $this->bdEmployee();
        $this->attendance()->mark($empId, '2026-12-09', AttendanceStatus::PRESENT, null, ['check_in' => '09:05:00'], 'web', null);
        $this->srm->upsertDay($this->day('o1', $email, '2026-12-09', 'OPEN', 'PENDING'), 'pull');
        $this->assertTrue($this->srm->blocksSignOut($empId, '2026-12-09'));
        // run the missing-sign-out check long after office end: the penalty must be skipped
        App::settings()->set('missing_signout_after_minutes', '60');
        App::get(\App\Services\WebAttendanceService::class)->checkMissingSignOuts(new \DateTimeImmutable('2026-12-09 22:00:00'));
        $this->assertSame(AttendanceStatus::PRESENT, $this->db->fetchValue('SELECT status FROM attendance_records WHERE employee_id=:e AND attendance_date=:d', ['e' => $empId, 'd' => '2026-12-09']));
    }

    // ---------------------------------------------------------------- sign-out message to employee
    public function testSignOutNoteGoodWorkAndPending(): void
    {
        [$empId] = $this->bdEmployee();
        $emp = $this->db->fetch('SELECT * FROM employees WHERE id=:id', ['id' => $empId]);
        $this->fake->signOut = ['allowed' => true, 'reason' => 'TARGET_REACHED', 'day' => ['target' => 150, 'submitted' => 150]];
        $this->srm->signOutGate($emp, '2026-12-01');
        $this->assertStringContainsString('Good work', (string) $this->srm->lastSignOutNote());
        // below target but allowed (deadline passed)
        $this->fake->signOut = ['allowed' => true, 'reason' => 'DEADLINE_PASSED', 'day' => ['target' => 150, 'submitted' => 130]];
        $this->srm->signOutGate($emp, '2026-12-01');
        $note = (string) $this->srm->lastSignOutNote();
        $this->assertStringContainsString('130 of 150', $note);
        $this->assertStringContainsString('pending', $note);
    }

    // ---------------------------------------------------------------- logic check + fix
    public function testLogicCheckFindsAndFixesUnappliedHalfDay(): void
    {
        [$empId, $email] = $this->bdEmployee();
        $date = '2026-12-10'; // a Thursday (working day); widen the check window so the test is time-stable
        $this->attendance()->mark($empId, $date, AttendanceStatus::PRESENT, null, [], 'web', null);
        // store a MISSED/HALF_DAY day but pretend it was never applied
        $this->db->insert('srm_attendance_days', ['srm_day_id' => 'lc1', 'employee_id' => $empId, 'email' => $email, 'srm_date' => $date,
            'result' => 'MISSED', 'srm_mark' => 'HALF_DAY', 'half_day' => 1, 'applied' => 0, 'target' => 150, 'submitted' => 100]);
        $this->assertNotEmpty($this->srm->logicCheck(3650));
        $this->srm->reapply('lc1');
        $this->assertSame(AttendanceStatus::HALF_DAY_ABSENT, $this->db->fetchValue('SELECT status FROM attendance_records WHERE employee_id=:e AND attendance_date=:d', ['e' => $empId, 'd' => $date]));
        $this->assertEmpty($this->srm->logicCheck(3650), 'fixed → no more differences');
    }

    public function testSalesTargetCard(): void
    {
        [$empId, $email] = $this->bdEmployee();
        $this->fake->signOut = ['allowed' => false, 'reason' => 'TARGET_NOT_REACHED', 'day' => ['target' => 150, 'submitted' => 90, 'deadlineTime' => '18:00']];
        $this->db->insert('srm_attendance_days', ['srm_day_id' => 'c1', 'employee_id' => $empId, 'email' => $email, 'srm_date' => date('Y-m-05'),
            'result' => 'MISSED', 'srm_mark' => 'PRESENT', 'warning' => 1, 'half_day' => 0]);
        $card = $this->srm->salesTargetCard($empId);
        $this->assertNotNull($card);
        $this->assertSame(150, (int) $card['today']['target']);
        $this->assertSame(90, (int) $card['today']['submitted']);
        $this->assertSame(1, $card['warnings']);
    }

    // ---------------------------------------------------------------- SRM access / role / hours (14 Dec)
    public function testSyncEmployeeSendsRoleAndOfficeHoursNotPassword(): void
    {
        [$empId] = $this->bdEmployee();
        // pretend the SRM account already exists so syncEmployee queues the update
        $this->db->update('employees', ['srm_linked' => 1, 'srm_role' => 'ADMIN', 'srm_password_synced_at' => date('Y-m-d H:i:s')], ['id' => $empId]);
        $this->srm->syncEmployee($empId);
        $this->srm->processQueue();
        $sent = end($this->fake->putCalls);
        $this->assertSame('ADMIN', $sent['role']);
        $this->assertSame('09:00', $sent['workStart']);
        $this->assertSame('18:00', $sent['workEnd']);
        $this->assertTrue($sent['active']);
        $this->assertArrayNotHasKey('password', $sent);
    }

    public function testTurningOffSrmAccessDeactivatesInSrm(): void
    {
        [$empId] = $this->bdEmployee();
        $this->db->update('employees', ['srm_linked' => 1, 'srm_password_synced_at' => date('Y-m-d H:i:s'), 'srm_access' => 0], ['id' => $empId]);
        // still "managed" via srm_linked, so turning access off must push active:false
        $this->srm->syncEmployee($empId);
        $this->srm->processQueue();
        $sent = end($this->fake->putCalls);
        $this->assertFalse($sent['active']);
    }

    public function testPasswordSyncCarriesRoleAndHours(): void
    {
        [$empId] = $this->bdEmployee();
        $this->db->update('employees', ['srm_role' => 'ADMIN'], ['id' => $empId]);
        $this->srm->syncPassword($empId, 'Pw-abc-123456');
        $sent = $this->fake->putCalls[0];
        $this->assertSame('ADMIN', $sent['role']);
        $this->assertSame('09:00', $sent['workStart']);
        $this->assertSame('18:00', $sent['workEnd']);
        $this->assertArrayHasKey('password', $sent);
    }

    public function testDifferentSrmEmailSendsHrEmail(): void
    {
        [$empId, $hrEmail] = $this->bdEmployee('Faizan BD');
        $this->db->update('employees', ['srm_email' => 'faizan.sheets@gmail.com'], ['id' => $empId]);
        $this->srm->syncPassword($empId, 'Pw-abc-123456');
        $sent = $this->fake->putCalls[0];
        $this->assertSame('faizan.sheets@gmail.com', $sent['email'], 'email = the SRM email');
        $this->assertSame($hrEmail, $sent['hrEmail'], 'hrEmail = the HR login email when different');
    }

    public function testSameEmailOmitsHrEmail(): void
    {
        [$empId] = $this->bdEmployee();
        $this->srm->syncPassword($empId, 'Pw-abc-123456');
        $this->assertArrayNotHasKey('hrEmail', $this->fake->putCalls[0]);
    }

    public function testEmailInUseNotifiesAndIsNotRetried(): void
    {
        [$empId] = $this->bdEmployee();
        $this->fake->putThrow = new SrmException('already used', 'EMAIL_IN_USE', 409);
        $this->srm->syncPassword($empId, 'pw-123456'); // must not throw
        $this->assertCount(1, $this->fake->putCalls);
        $this->assertStringContainsString('EMAIL_IN_USE', (string) $this->db->fetchValue('SELECT srm_last_error FROM employees WHERE id=:e', ['e' => $empId]));
        $this->assertGreaterThanOrEqual(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM notifications WHERE title LIKE 'SRM login not updated%'"));
    }

    public function testCountResetWithdrawsWarningAndZeroesTheMonth(): void
    {
        [$empId, $email] = $this->bdEmployee();
        $this->attendance()->mark($empId, '2026-12-10', AttendanceStatus::PRESENT, null, [], 'web', null);
        $this->srm->upsertDay($this->day('cr1', $email, '2026-12-10', 'MISSED', 'PRESENT', ['warning' => 1, 'missNo' => 1]), 'pull');
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT warning_notified FROM srm_attendance_days WHERE srm_day_id='cr1'"));
        // SRM Admin resets the month → same id resent, warning null + countReset true (still MISSED)
        $this->srm->upsertDay($this->day('cr1', $email, '2026-12-10', 'MISSED', 'PRESENT', ['warning' => null, 'countReset' => true]), 'pull');
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT warning_notified FROM srm_attendance_days WHERE srm_day_id='cr1'"));
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT count_reset FROM srm_attendance_days WHERE srm_day_id='cr1'"));
        $this->assertSame(0, $this->srm->salesTargetCard($empId)['warnings'], 'this month shows 0 warnings after the reset');
    }

    public function testSyncOfficeHours(): void
    {
        App::settings()->set('work_start_time', '10:00');
        App::settings()->set('work_end_time', '17:00');
        $this->srm->syncOfficeHours();
        $this->assertSame([['10:00', '17:00']], $this->fake->officeHours);
    }

    public function testMissingSignOutPenaltyAppliesWhenNoOpenSrmDay(): void
    {
        [$empId] = $this->bdEmployee();
        $this->attendance()->mark($empId, '2026-12-10', AttendanceStatus::PRESENT, null, ['check_in' => '09:05:00'], 'web', null);
        // no OPEN SRM day → the normal 6pm no-sign-out rule applies
        App::settings()->set('missing_signout_after_minutes', '60');
        App::get(\App\Services\WebAttendanceService::class)->checkMissingSignOuts(new \DateTimeImmutable('2026-12-10 22:00:00'));
        $this->assertSame(AttendanceStatus::HALF_DAY_ABSENT, $this->db->fetchValue('SELECT status FROM attendance_records WHERE employee_id=:e AND attendance_date=:d', ['e' => $empId, 'd' => '2026-12-10']));
    }

    // ---------------------------------------------------------------- safety: no effect on HR
    public function testModuleOffLeavesEveryHookInert(): void
    {
        App::settings()->set('srm_enabled', '0');
        [$empId, $email] = $this->bdEmployee();
        $userId = (int) $this->db->fetchValue('SELECT id FROM users WHERE employee_id=:e', ['e' => $empId]);
        $emp = $this->db->fetch('SELECT * FROM employees WHERE id=:id', ['id' => $empId]);
        // every entry point is a no-op
        $this->srm->syncPassword($empId, 'pw-123456');
        $this->srm->syncPasswordByUser($userId, 'pw-123456');
        $this->srm->syncPasswordOnSignIn($userId, 'pw-123456');
        $this->srm->queueFieldSync($empId, ['name' => 'X', 'active' => false]);
        $this->assertNull($this->srm->signOutGate($emp, '2026-12-01'));
        $this->srm->upsertDay($this->day('x1', $email, '2026-12-01', 'MISSED', 'HALF_DAY', ['halfDay' => true]), 'pull');
        // nothing was sent, queued, stored or changed
        $this->assertCount(0, $this->fake->putCalls);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM srm_sync_queue'));
    }

    public function testHrSignInStillSucceedsWhenSrmSyncFails(): void
    {
        [, $email] = $this->bdEmployee();
        $this->fake->putThrow = SrmException::unavailable('SRM down'); // sync will fail
        $req = new Request('POST', '/login', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $res = App::auth()->attempt($email, 'Initial-12345', false, $req);
        $this->assertTrue($res['ok'], 'HR sign-in must never be broken by an SRM failure');
    }

    public function testEmployeesOutsideTheListAreNeverTouched(): void
    {
        // module ON, but this ordinary employee is not in the SRM list and not linked
        $other = $this->createEmployee('Reg Ular', '40000', '2025-01-01', ['attendance_provider' => 'web']);
        $roleId = (int) $this->db->fetchValue("SELECT id FROM roles WHERE slug='employee'");
        $uid = (int) $this->db->insert('users', ['role_id' => $roleId, 'name' => 'Reg Ular', 'email' => 'reg.ular@example.com',
            'employee_id' => $other, 'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'status' => 'active']);
        $emp = $this->db->fetch('SELECT * FROM employees WHERE id=:id', ['id' => $other]);
        $this->srm->syncPasswordByUser($uid, 'pw-123456');
        $this->srm->queueFieldSync($other, ['name' => 'Y']);
        $this->assertCount(0, $this->fake->putCalls);
        $this->assertNull($this->srm->signOutGate($emp, '2026-12-01'), 'non-sales staff must never hit the SRM gate');
    }

    public function testApiKeyIsStoredEncryptedAndReadsBackExactly(): void
    {
        // use the REAL client (not the fake) to exercise the encrypt/store/decrypt path
        App::set(SrmClient::class, new SrmClient());
        $key = 'srmhr_AbCdEf0123456789wXyZ';
        App::settings()->set('srm_api_key', \App\Support\Crypto::encrypt($key));
        $stored = (string) $this->db->fetchValue("SELECT setting_value FROM settings WHERE setting_key='srm_api_key'");
        $this->assertStringStartsWith('v1:', $stored, 'the key is stored encrypted, not in plain text');
        $this->assertStringNotContainsString($key, $stored);
        $this->assertSame($key, App::get(SrmClient::class)->apiKey(), 'reads back exactly');
    }

    // ---------------------------------------------------------------- readiness
    public function testLoginReadinessCounts(): void
    {
        [$empId, $email] = $this->bdEmployee();
        $this->fake->employees = [
            ['email' => $email, 'name' => 'Ali BD', 'role' => 'TEAM_MEMBER', 'active' => true, 'protected' => false],
            ['email' => 'owner@srm.example', 'name' => 'Owner', 'role' => 'SUPER_ADMIN', 'active' => true, 'protected' => true],
            ['email' => 'ghost@srm.example', 'name' => 'Ghost', 'role' => 'TEAM_MEMBER', 'active' => true, 'protected' => false],
        ];
        $r = $this->srm->loginReadiness();
        $this->assertSame(2, $r['total']); // protected super admin excluded
        $this->assertSame(0, $r['sent']);
        $this->assertContains('Ali BD', $r['waiting']);
        $this->assertNotEmpty($r['problems']); // ghost has no HR match

        $this->srm->syncPassword($empId, 'pw-ready-123');
        $r2 = $this->srm->loginReadiness();
        $this->assertSame(1, $r2['sent']);
    }
}
