<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\ValidationException;
use App\Exceptions\BusinessRuleException;
use App\Services\AllowanceService;
use App\Services\BackupService;
use App\Services\LeaveRequestService;
use App\Services\LeaveService;
use App\Services\PayrollService;
use App\Services\SalaryService;
use App\Services\WebAttendanceService;
use App\Support\FaceMatcher;
use App\Support\Period;
use DateTimeImmutable;

/**
 * Version 1.2: sign-in opening time, sign-out, liveness, Slack queue, selfie
 * retention, per-employee allowances with receipts, payroll and full backups.
 * 2026-09-28 is a Monday.
 */
final class AllowanceAndSignInTest extends DatabaseTestCase
{
    private array $face;

    protected function setUp(): void
    {
        parent::setUp();
        $this->face = array_map(fn ($i) => round(cos($i * 1.3) * 0.11, 6), range(0, 127));
        App::settings()->set('office_ips', '203.0.113.25');
        App::settings()->set('work_start_time', '09:00');
        App::settings()->set('work_end_time', '18:00');
        App::settings()->set('grace_minutes', '15');
        App::settings()->set('sign_in_opens_at', '08:50');
        // receipts any day and approved by HR, unless a test says otherwise
        App::settings()->set('allowance_receipts_open_day', '0');
        App::settings()->set('allowance_claims_auto_approve', '0');
        $this->createAdmin();
    }

    protected function tearDown(): void
    {
        foreach (glob(sys_get_temp_dir() . '/rcpt*') ?: [] as $left) {
            @unlink($left); // uploads that were refused (never moved)
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------ helpers
    private function enrolled(string $name = 'Ali Raza'): int
    {
        $id = $this->createEmployee($name, '50000', '2026-01-01', ['attendance_provider' => 'web']);
        $this->db->update('employees', ['profile_status' => 'approved', 'face_descriptor' => FaceMatcher::encode($this->face)], ['id' => $id]);
        return $id;
    }

    private function selfie(): string
    {
        $img = imagecreatetruecolor(160, 120);
        imagefilledrectangle($img, 10, 10, 90, 90, imagecolorallocate($img, 200, 120, 40));
        ob_start();
        imagejpeg($img, null, 85);
        return 'data:image/jpeg;base64,' . base64_encode((string) ob_get_clean());
    }

    private function punch(int $id, string $time, string $type = 'in', ?bool $liveness = true, string $ip = '203.0.113.25', ?array $location = null): array
    {
        return App::get(WebAttendanceService::class)->punch($id, $type, $ip, 'phpunit', $this->selfie(), $this->face, new DateTimeImmutable($time), $liveness, $liveness === null ? null : 'left', $location);
    }

    /** A real temporary upload (CLI mode moves it with rename()). */
    private function upload(string $kind = 'png', string $name = 'receipt.png'): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'rcpt');
        if ($kind === 'png') {
            $img = imagecreatetruecolor(40, 40);
            imagepng($img, $tmp);
        } elseif ($kind === 'pdf') {
            file_put_contents($tmp, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
        } else {
            file_put_contents($tmp, '<?php echo "not a receipt";');
        }
        return ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
    }

    private function allowances(): AllowanceService
    {
        return App::get(AllowanceService::class);
    }

    /** Adds an allowance to the employee's salary (new salary record from $from, same basic). */
    private function give(int $employeeId, string $code, string $amount, bool $receipts, string $from = '2025-01-01'): void
    {
        $salaries = App::get(SalaryService::class);
        $latest = $salaries->latest($employeeId);
        $lines = array_map(fn ($l) => ['allowance_type_id' => (int) $l['allowance_type_id'], 'amount' => $l['amount'], 'requires_receipt' => (int) $l['requires_receipt']], $salaries->allowances((int) $latest['id']));
        $lines[] = ['allowance_type_id' => $this->typeId($code), 'amount' => $amount, 'requires_receipt' => $receipts ? 1 : 0];
        $salaries->change($employeeId, ['basic_salary' => $latest['basic_salary']], $from, 'Allowance', 1, $lines, ['change_type' => 'revision']);
    }

    private function typeId(string $code): int
    {
        return (int) $this->db->fetchValue('SELECT id FROM allowance_types WHERE code = :c', ['c' => $code]);
    }

    private function claim(int $employeeId, string $amount = '3000', string $type = 'HEALTH'): int
    {
        return $this->allowances()->submitClaim($employeeId, [
            'allowance_type_id' => $this->typeId($type), 'expense_date' => date('Y-m-d'), 'amount' => $amount, 'description' => 'Doctor visit',
        ], [$this->upload()], null);
    }

    private function payrollLines(int $employeeId, string $period): array
    {
        $run = App::get(PayrollService::class)->calculate(Period::fromString($period), 1)['run'];
        $item = $this->db->fetch('SELECT * FROM payroll_items WHERE payroll_run_id = :r AND employee_id = :e', ['r' => $run['id'], 'e' => $employeeId]);
        $lines = $this->db->fetchAll("SELECT label, amount, source_type FROM payroll_item_lines WHERE payroll_item_id = :i AND type = 'allowance'", ['i' => $item['id']]);
        return ['item' => $item, 'lines' => $lines, 'warnings' => json_decode((string) $item['warnings'], true) ?: []];
    }

    // ------------------------------------------------------------------ sign-in
    public function testSignInOpensAt0850(): void
    {
        $id = $this->enrolled();
        try {
            $this->punch($id, '2026-09-28 08:49:00');
            $this->fail('Sign-in before 08:50 must be refused');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('08:50', $e->getMessage());
        }
        $ctx = App::get(WebAttendanceService::class)->context($this->db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $id]), '203.0.113.25', new DateTimeImmutable('2026-09-28 08:45:00'));
        $this->assertSame(300, $ctx['opens_in']);
        $this->assertFalse($ctx['can_sign_in']);
        $this->assertSame('present', $this->punch($id, '2026-09-28 08:50:00')['status']);
    }

    public function testSignOutNeedsSignInAndOfficeNetwork(): void
    {
        $id = $this->enrolled();
        try {
            $this->punch($id, '2026-09-28 17:00:00', 'out');
            $this->fail('Sign-out without sign-in must be refused');
        } catch (BusinessRuleException) {
        }
        $this->punch($id, '2026-09-28 08:55:00');
        try {
            $this->punch($id, '2026-09-28 18:05:00', 'out', true, '198.51.100.7');
            $this->fail('Sign-out from home must be refused');
        } catch (BusinessRuleException) {
        }
        $this->punch($id, '2026-09-28 18:05:00', 'out');
        $rec = $this->db->fetch('SELECT * FROM attendance_records WHERE employee_id = :e', ['e' => $id]);
        $this->assertSame('18:05:00', $rec['check_out']);
        $this->assertSame(550, (int) $rec['worked_minutes']);
    }

    public function testLivenessRequiredSettingAndLog(): void
    {
        $id = $this->enrolled();
        App::settings()->set('liveness_required', '1');
        try {
            $this->punch($id, '2026-09-28 08:55:00', 'in', false);
            $this->fail('Sign-in without liveness must be refused when required');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('head-turn', $e->getMessage());
        }
        $this->punch($id, '2026-09-28 08:56:00', 'in', true);
        $row = $this->db->fetch("SELECT * FROM attendance_punches WHERE employee_id = :e AND result = 'accepted'", ['e' => $id]);
        $this->assertSame(1, (int) $row['liveness_passed']);
        $this->assertSame('left', $row['liveness_challenge']);
    }

    public function testFaceRejectionAlertsTheEmployeeAtOnce(): void
    {
        $id = $this->enrolled();
        // the employee's portal login, so they can be notified / emailed / pushed
        $uid = (int) $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue("SELECT id FROM roles WHERE slug = 'super_admin'"),
            'name' => 'Ali Raza', 'email' => 'ali.portal@example.com',
            'password_hash' => password_hash('Portal12345', PASSWORD_DEFAULT), 'employee_id' => $id, 'status' => 'active',
        ]);
        // a subscribed phone, so a push is actually queued
        $this->db->insert('push_subscriptions', [
            'user_id' => $uid, 'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'endpoint_hash' => hash('sha256', 'abc'),
            'p256dh' => str_repeat('A', 87), 'auth' => str_repeat('B', 22), 'user_agent' => 'phpunit',
        ]);

        // sign in with a face that is nothing like the enrolled one
        $wrongFace = array_map(fn ($i) => round(sin($i * 0.7) * 0.6, 6), range(0, 127));
        try {
            App::get(WebAttendanceService::class)->punch($id, 'in', '203.0.113.25', 'phpunit', $this->selfie(), $wrongFace,
                new DateTimeImmutable('2026-09-28 08:55:00'), true, 'left');
            $this->fail('a face that does not match must be rejected');
        } catch (BusinessRuleException $e) {
            $this->assertSame('face_rejected', $e->reasonCode, 'the app is told this is a face rejection');
            $this->assertStringContainsString('rejected', $e->getMessage());
        }

        // the attempt is logged, and no attendance was marked
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM attendance_punches WHERE employee_id = :e AND result = 'rejected' AND reject_reason = 'Face did not match'", ['e' => $id]));
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM attendance_records WHERE employee_id = :e', ['e' => $id]));

        // the employee is told at once: in-app bell, a queued push and a queued email
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = :u', ['u' => $uid]));
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM push_messages WHERE user_id = :u', ['u' => $uid]));
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM email_logs WHERE to_email = 'ali.portal@example.com' AND status = 'pending'"));
    }

    /** Creates and approves a "Leave early" request for the date. */
    private function approveEarlyLeave(int $id, string $date, string $leaveAt): void
    {
        $svc = App::get(LeaveRequestService::class);
        $reqId = $svc->createEarlyLeave($id, ['date' => $date, 'leave_at' => $leaveAt, 'reason' => 'Appointment'], 1, '127.0.0.1', new DateTimeImmutable($date . ' 08:00'));
        $svc->approve($reqId, 1);
    }

    public function testApprovedEarlyLeaveBeforeCutoffIsHalfDayLeave(): void
    {
        // default "counts as present" time is 4:00 PM
        $id = $this->enrolled();
        $this->approveEarlyLeave($id, '2026-09-28', '13:00');
        $this->assertSame('present', $this->punch($id, '2026-09-28 09:00:00')['status']);
        $out = $this->punch($id, '2026-09-28 14:00:00', 'out'); // before 4 PM
        $this->assertSame('half_day_leave', $out['status'], 'approved early leave before the cut-off is a paid half day');

        $rec = $this->db->fetch('SELECT * FROM attendance_records WHERE employee_id = :e', ['e' => $id]);
        $this->assertSame((int) $this->db->fetchValue("SELECT id FROM leave_types WHERE code = 'CL'"), (int) $rec['leave_type_id']);
        $this->assertSame('0.5', App::get(LeaveService::class)->summary($id, Period::fromString('2026-09'))['used'], 'half a day comes off the leave balance');
    }

    public function testApprovedEarlyLeaveAfterCutoffStaysPresent(): void
    {
        $id = $this->enrolled();
        $this->approveEarlyLeave($id, '2026-09-28', '16:30');
        $this->punch($id, '2026-09-28 09:00:00');
        $out = $this->punch($id, '2026-09-28 16:30:00', 'out'); // at/after 4 PM
        $this->assertSame('present', $out['status'], 'signing out from the cut-off keeps a full present day');
        $this->assertSame('0.0', App::get(LeaveService::class)->summary($id, Period::fromString('2026-09'))['used']);
    }

    public function testLeavingEarlyWithoutApprovalStaysHalfDayAbsent(): void
    {
        $id = $this->enrolled();
        $this->punch($id, '2026-09-28 09:00:00');
        $out = $this->punch($id, '2026-09-28 14:00:00', 'out');
        $this->assertSame('half_day_absent', $out['status'], 'no approval → half day absent');
    }

    public function testLateSignInQueuesSlackMessages(): void
    {
        $id = $this->enrolled();
        $this->punch($id, '2026-09-28 09:30:00');
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM slack_messages'), 'nothing is queued while Slack is not configured');

        $other = $this->enrolled('Hina Khan');
        $this->db->update('employees', ['slack_user_id' => 'U04ABC123'], ['id' => $other]);
        App::settings()->set('slack_webhook_url', 'https://hooks.slack.com/services/T000/B000/XXXX');
        App::settings()->set('slack_bot_token', 'xoxb-test-token');
        $this->punch($other, '2026-09-28 09:31:00');
        $rows = $this->db->fetchAll('SELECT * FROM slack_messages ORDER BY id');
        $this->assertCount(2, $rows);
        $this->assertSame('channel', $rows[0]['target']);
        $this->assertStringContainsString('Hina Khan', $rows[0]['text']);
        $this->assertSame('dm', $rows[1]['target']);
        $this->assertSame('U04ABC123', $rows[1]['recipient']);
    }

    private function selfieFile(int $punchId): ?string
    {
        $rel = $this->db->fetchValue('SELECT selfie_path FROM attendance_punches WHERE id = :id', ['id' => $punchId]);
        return $rel ? App::get(\App\Services\SelfieStorage::class)->path((string) $rel) : null;
    }

    private function lastPunchId(): int
    {
        return (int) $this->db->fetchValue('SELECT MAX(id) FROM attendance_punches');
    }

    public function testSignInPhotosAreDeletedPermanentlyOnceEveryoneHasSignedOut(): void
    {
        $a = $this->enrolled('Ali Raza');
        $b = $this->enrolled('Bilal Khan');
        $this->punch($a, '2026-09-25 08:55:00');
        $old = $this->selfieFile($this->lastPunchId());
        $this->punch($a, '2026-09-28 08:55:00');
        $aIn = $this->lastPunchId();
        $this->punch($b, '2026-09-28 08:58:00');
        $bIn = $this->lastPunchId();
        // b's sign-in photo is also b's enrolled face photo: the file must survive
        $this->db->update('employees', ['face_selfie_path' => $this->db->fetchValue('SELECT selfie_path FROM attendance_punches WHERE id = :id', ['id' => $bIn])], ['id' => $b]);
        $aFile = $this->selfieFile($aIn);
        $bFile = $this->selfieFile($bIn);
        $this->assertFileExists($old);
        $this->assertFileExists($aFile);

        $this->assertSame('0', (string) App::settings()->get('selfie_retention_days'));
        $service = App::get(WebAttendanceService::class);
        // during the day only earlier days' photos go
        $this->assertSame(1, $service->pruneSelfies(new DateTimeImmutable('2026-09-28 12:00:00')));
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($aFile);

        $this->punch($a, '2026-09-28 18:05:00', 'out');
        // b has not signed out yet: nothing from today is deleted
        $this->assertSame(0, $service->pruneSelfies(new DateTimeImmutable('2026-09-28 18:10:00')));

        $this->punch($b, '2026-09-28 18:20:00', 'out');
        $this->assertSame(4, $service->pruneSelfies(new DateTimeImmutable('2026-09-28 18:25:00')));
        $this->assertFileDoesNotExist($aFile);
        $this->assertFileExists($bFile, 'an enrolled face photo is never deleted');

        // the sign-in log and attendance stay
        $this->assertSame(5, (int) $this->db->fetchValue('SELECT COUNT(*) FROM attendance_punches'));
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM attendance_punches WHERE selfie_path IS NOT NULL'));
        $this->assertSame(3, (int) $this->db->fetchValue('SELECT COUNT(*) FROM attendance_records WHERE employee_id IN (:a, :b)', ['a' => $a, 'b' => $b]));
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM attendance_punches WHERE face_distance IS NULL AND ip_address <> 'manual'"));
    }

    public function testTodaysPhotosGoThreeHoursAfterOfficeEndEvenIfSomeoneForgotToSignOut(): void
    {
        $a = $this->enrolled();
        $this->punch($a, '2026-09-28 08:55:00');
        $service = App::get(WebAttendanceService::class);
        $this->assertSame(0, $service->pruneSelfies(new DateTimeImmutable('2026-09-28 20:00:00')));
        $this->assertSame(1, $service->pruneSelfies(new DateTimeImmutable('2026-09-28 21:05:00')));
    }

    public function testRetentionDaysKeepPhotosForThatLong(): void
    {
        $a = $this->enrolled();
        $this->punch($a, '2026-09-25 08:55:00');
        App::settings()->set('selfie_retention_days', '7');
        $service = App::get(WebAttendanceService::class);
        $this->assertSame(0, $service->pruneSelfies(new DateTimeImmutable('2026-09-30 23:00:00')));
        $this->assertSame(1, $service->pruneSelfies(new DateTimeImmutable('2026-10-03 09:00:00')));
    }

    // ------------------------------------------------------------------ manual entry by HR
    private function manual(int $id, string $date, ?string $in, ?string $out, string $status = 'auto', string $reason = 'Phone camera broken'): array
    {
        return App::get(WebAttendanceService::class)->manualEntry($id, $date, $in, $out, $status, $reason, 1, new DateTimeImmutable('2026-09-30 20:00:00'));
    }

    public function testManualEntryAppliesTheSameLateRules(): void
    {
        $id = $this->enrolled();
        $onTime = $this->manual($id, '2026-09-28', '09:05', '18:00');
        $this->assertSame('present', $onTime['status']);
        $this->assertSame('manual', $onTime['source']);
        $this->assertSame(535, (int) $onTime['worked_minutes']);
        $this->assertStringContainsString('Phone camera broken', (string) $onTime['remarks']);

        $late = $this->manual($id, '2026-09-29', '09:40', null);
        $this->assertSame('half_day_absent', $late['status']);
        $this->assertSame(40, (int) $late['late_minutes']);
        // sign-out added later keeps the status and computes worked time from the stored sign-in
        $out = $this->manual($id, '2026-09-29', null, '17:40');
        $this->assertSame('half_day_absent', $out['status']);
        $this->assertSame(480, (int) $out['worked_minutes']);

        $this->assertSame(4, (int) $this->db->fetchValue("SELECT COUNT(*) FROM attendance_punches WHERE employee_id = :e AND ip_address = 'manual'", ['e' => $id]));
        $this->assertSame(2, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'attendance.manual_entry' AND entity_id = :r", ['r' => $late['id']]));
    }

    public function testManualEntryCanOverrideStatusAndValidates(): void
    {
        $id = $this->enrolled();
        $saved = $this->manual($id, '2026-09-28', '09:50', '18:00', 'present', 'App outage this morning');
        $this->assertSame('present', $saved['status']);
        $this->assertSame(50, (int) $saved['late_minutes']);

        $cases = [
            ['2026-09-29', '09:00', null, 'auto', '  '],          // reason required
            ['2026-10-05', '09:00', null, 'auto', 'x'],           // future date
            ['2026-09-29', '10:00', '09:00', 'auto', 'x'],        // out before in
            ['2026-09-29', null, '18:00', 'auto', 'x'],           // out without any sign-in
            ['2026-09-29', null, null, 'auto', 'x'],              // auto needs a time
        ];
        foreach ($cases as [$date, $in, $out, $status, $reason]) {
            try {
                $this->manual($id, $date, $in, $out, $status, $reason);
                $this->fail("Manual entry must be refused: $date $in $out '$reason'");
            } catch (ValidationException) {
            }
        }
        $absent = $this->manual($id, '2026-09-29', null, null, 'absent', 'Did not come, confirmed by phone');
        $this->assertSame('absent', $absent['status']);
    }

    public function testLargeProfilePhotoIsAcceptedAndDownscaled(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'rcpt');
        $img = imagecreatetruecolor(4000, 3000);
        for ($i = 0; $i < 4000; $i += 7) {
            imageline($img, $i, 0, 4000 - $i, 3000, imagecolorallocate($img, $i % 255, ($i * 3) % 255, ($i * 7) % 255));
        }
        imagejpeg($img, $tmp, 95);
        $file = ['name' => 'IMG_2031.jpg', 'type' => 'image/jpeg', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
        $name = App::get(\App\Services\UploadService::class)->storeImage($file, 'photos', 'photo', 10240, 1024);
        [$w, $h] = getimagesize(storage_path('uploads/photos/' . $name));
        $this->assertSame([1024, 768], [$w, $h]);
    }

    // ------------------------------------------------------------------ allowances
    public function testOnlyAssignedEmployeesCanClaim(): void
    {
        $with = $this->createEmployee('With Allowance');
        $without = $this->createEmployee('Without Allowance');
        $this->give($with, 'HEALTH', '5000', true);

        $this->assertTrue($this->allowances()->hasAllowances($with));
        $this->assertFalse($this->allowances()->hasAllowances($without));
        $this->expectException(ValidationException::class);
        $this->claim($without);
    }

    public function testReceiptIsRequiredAndMustBeAnImageOrPdf(): void
    {
        $id = $this->createEmployee('Travel Person');
        $this->give($id, 'TRAVEL', '0', true);
        $base = ['allowance_type_id' => $this->typeId('TRAVEL'), 'expense_date' => date('Y-m-d'), 'amount' => '1200', 'description' => 'Fuel'];
        foreach ([[], [$this->upload('php', 'receipt.jpg')]] as $files) {
            try {
                $this->allowances()->submitClaim($id, $base, $files, null);
                $this->fail('Claim must be refused');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('receipts', $e->errors);
            }
        }
        $claimId = $this->allowances()->submitClaim($id, $base, [$this->upload('png'), $this->upload('pdf', 'bill.pdf')], null);
        $receipts = $this->allowances()->receipts($claimId);
        $this->assertCount(2, $receipts);
        $this->assertSame('application/pdf', $receipts[1]['mime_type']);
        $this->assertNotNull($this->allowances()->receiptPath($receipts[0]));
        $this->assertNull($this->allowances()->receiptPath(['file_path' => '../../.env']));
    }

    public function testFixedAllowanceIsPaidAutomatically(): void
    {
        $id = $this->createEmployee('Fixed Travel');
        $other = $this->createEmployee('No Allowance');
        $period = Period::current()->key();
        $this->give($id, 'TRAVEL', '4000', false, $period . '-01');
        $this->allPresent([$id, $other], $period);

        $mine = $this->payrollLines($id, $period);
        $this->assertCount(1, $mine['lines']);
        $this->assertSame('4000.00', $mine['lines'][0]['amount']);
        $this->assertSame('allowance', $mine['lines'][0]['source_type']);
        $this->assertSame('44000.00', $mine['item']['gross_earnings']);
        // the attendance deduction base stays the basic salary
        $this->assertSame('44000.00', $mine['item']['net_salary']);

        $theirs = $this->db->fetch('SELECT gross_earnings FROM payroll_items WHERE employee_id = :e', ['e' => $other]);
        $this->assertSame('40000.00', $theirs['gross_earnings']);
    }

    public function testReceiptClaimsArePaidOnlyAfterApprovalWithinLimit(): void
    {
        $id = $this->createEmployee('Health Person');
        $period = Period::current()->key();
        $this->give($id, 'HEALTH', '5000', true);
        $this->allPresent([$id], $period);
        $first = $this->claim($id, '3000');
        $second = $this->claim($id, '2500');

        $before = $this->payrollLines($id, $period);
        $this->assertSame([], $before['lines'], 'pending claims are not paid');
        $this->assertStringContainsString('waiting for approval', implode(' ', $before['warnings']));

        $this->allowances()->approve($first, [], 1);
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT needs_recalculation FROM payroll_runs WHERE period = :p', ['p' => $period]));
        try {
            $this->allowances()->approve($second, [], 1); // 3000 + 2500 > 5000 limit
            $this->fail('Approval above the monthly limit must be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('2,000.00', $e->getMessage());
        }
        $this->allowances()->approve($second, ['approved_amount' => '2000', 'note' => 'Limit reached'], 1);

        $after = $this->payrollLines($id, $period);
        $this->assertCount(1, $after['lines']);
        $this->assertSame('5000.00', $after['lines'][0]['amount']);
        $this->assertSame('45000.00', $after['item']['net_salary']);
        $this->assertSame('2000.00', $this->db->fetchValue('SELECT approved_amount FROM allowance_claims WHERE id = :id', ['id' => $second]));
    }

    public function testConditionalApprovalHoldsOutOfSalaryUntilFullApproval(): void
    {
        $id = $this->createEmployee('Conditional Person');
        $period = Period::current()->key();
        $this->give($id, 'HEALTH', '5000', true);
        $this->allPresent([$id], $period);
        $claim = $this->claim($id, '3000');

        // Approve on condition: accepted in principle, but NOT paid.
        $this->allowances()->approveWithCondition($claim, '', 1);
        $row = $this->db->fetch('SELECT * FROM allowance_claims WHERE id = :id', ['id' => $claim]);
        $this->assertSame('conditional', $row['status']);
        $this->assertNull($row['approved_amount']);
        $this->assertNull($row['pay_period']);
        $this->assertSame(AllowanceService::DEFAULT_CONDITION, $row['condition_note']);

        $held = $this->payrollLines($id, $period);
        $this->assertSame([], $held['lines'], 'a conditional claim must not be in the salary');

        // Bills received -> approve fully -> now it pays and the condition is cleared.
        $this->allowances()->approve($claim, [], 1);
        $done = $this->db->fetch('SELECT * FROM allowance_claims WHERE id = :id', ['id' => $claim]);
        $this->assertSame('approved', $done['status']);
        $this->assertSame('3000.00', $done['approved_amount']);
        $this->assertNull($done['condition_note']);

        $paid = $this->payrollLines($id, $period);
        $this->assertCount(1, $paid['lines']);
        $this->assertSame('3000.00', $paid['lines'][0]['amount']);
    }

    public function testConditionalClaimCanBeRejectedAndNeverPays(): void
    {
        $id = $this->createEmployee('No Bills Person');
        $period = Period::current()->key();
        $this->give($id, 'HEALTH', '5000', true);
        $this->allPresent([$id], $period);
        $claim = $this->claim($id, '3000');

        $this->allowances()->approveWithCondition($claim, 'Bring the original pharmacy bill', 1);
        $this->assertSame('Bring the original pharmacy bill', $this->db->fetchValue('SELECT condition_note FROM allowance_claims WHERE id = :id', ['id' => $claim]));

        $this->allowances()->reject($claim, 'Original bills never submitted', 1);
        $row = $this->db->fetch('SELECT * FROM allowance_claims WHERE id = :id', ['id' => $claim]);
        $this->assertSame('rejected', $row['status']);
        $this->assertNull($row['condition_note']);
        $this->assertSame([], $this->payrollLines($id, $period)['lines']);
    }

    public function testOnlyPendingClaimsCanBeConditioned(): void
    {
        $id = $this->createEmployee('Already Approved');
        $this->give($id, 'HEALTH', '5000', true);
        $claim = $this->claim($id, '1000');
        $this->allowances()->approve($claim, [], 1);
        $this->expectException(BusinessRuleException::class);
        $this->allowances()->approveWithCondition($claim, '', 1);
    }

    public function testPartialApprovalRequiresAReason(): void
    {
        $id = $this->createEmployee('Partial Person');
        $this->give($id, 'HEALTH', '5000', true);
        $claim = $this->claim($id, '4400'); // 1200 + 3200 receipts in one PDF
        try {
            $this->allowances()->approve($claim, ['approved_amount' => '3200'], 1); // less than claimed, no reason
            $this->fail('Approving less than claimed must require a reason.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('not approved', $e->getMessage());
        }
        $this->assertSame('pending', $this->db->fetchValue('SELECT status FROM allowance_claims WHERE id = :id', ['id' => $claim]));
    }

    public function testPartialApprovalPaysOnlyApprovedPartAndKeepsReason(): void
    {
        $id = $this->createEmployee('Partial Pay');
        $period = Period::current()->key();
        $this->give($id, 'HEALTH', '5000', true);
        $this->allPresent([$id], $period);
        $claim = $this->claim($id, '4400');
        $this->allowances()->approve($claim, ['approved_amount' => '3200', 'note' => 'Rs 1,200 receipt is not a medical expense'], 1);
        $row = $this->db->fetch('SELECT * FROM allowance_claims WHERE id = :id', ['id' => $claim]);
        $this->assertSame('approved', $row['status']);
        $this->assertSame('3200.00', $row['approved_amount']);
        $this->assertSame('Rs 1,200 receipt is not a medical expense', $row['review_note']);
        $paid = $this->payrollLines($id, $period);
        $this->assertCount(1, $paid['lines']);
        $this->assertSame('3200.00', $paid['lines'][0]['amount']);
    }

    public function testConditionalClaimCanBePartlyApprovedWithReason(): void
    {
        $id = $this->createEmployee('Cond Partial');
        $period = Period::current()->key();
        $this->give($id, 'HEALTH', '5000', true);
        $this->allPresent([$id], $period);
        $claim = $this->claim($id, '4400');
        $this->allowances()->approveWithCondition($claim, '', 1);
        // originals received: approve only 3200, reject the other 1200 with a reason
        $this->allowances()->approve($claim, ['approved_amount' => '3200', 'note' => 'Only the pharmacy bill is covered'], 1);
        $row = $this->db->fetch('SELECT * FROM allowance_claims WHERE id = :id', ['id' => $claim]);
        $this->assertSame('approved', $row['status']);
        $this->assertSame('3200.00', $row['approved_amount']);
        $this->assertNull($row['condition_note']);
        $this->assertSame('3200.00', $this->payrollLines($id, $period)['lines'][0]['amount']);
    }

    public function testFullApprovalStillWorksWithoutAReason(): void
    {
        $id = $this->createEmployee('Full Approve');
        $period = Period::current()->key();
        $this->give($id, 'HEALTH', '5000', true);
        $this->allPresent([$id], $period);
        $claim = $this->claim($id, '3200');
        $this->allowances()->approve($claim, [], 1); // full amount, no note needed
        $this->assertSame('3200.00', $this->db->fetchValue('SELECT approved_amount FROM allowance_claims WHERE id = :id', ['id' => $claim]));
        $this->assertSame('3200.00', $this->payrollLines($id, $period)['lines'][0]['amount']);
    }

    public function testRejectNeedsReasonAndCancelOnlyWhilePending(): void
    {
        $id = $this->createEmployee('Claimer');
        $this->give($id, 'HEALTH', '0', true);
        $claim = $this->claim($id, '800');
        try {
            $this->allowances()->reject($claim, '  ', 1);
            $this->fail('A reason is required');
        } catch (ValidationException) {
        }
        $this->allowances()->reject($claim, 'Receipt unreadable', 1);
        $this->expectException(BusinessRuleException::class);
        $this->allowances()->cancel($claim, $id, null);
    }

    public function testApprovalSkipsFinalizedMonth(): void
    {
        $id = $this->createEmployee('Late Claimer');
        $this->give($id, 'HEALTH', '0', true);
        $claim = $this->claim($id, '1500');
        $current = Period::current();
        $this->allPresent([$id], $current->key());
        $run = App::get(PayrollService::class)->calculate($current, 1)['run'];
        foreach (['reviewed', 'approved', 'finalized'] as $status) {
            $run = App::get(PayrollService::class)->transition((int) $run['id'], $status, 1);
        }
        $this->assertSame($current->next()->key(), $this->allowances()->defaultPayPeriod(date('Y-m-d')));
        try {
            $this->allowances()->approve($claim, ['pay_period' => $current->key()], 1);
            $this->fail('Paying in a finalized month must be refused');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('finalized', $e->getMessage());
        }
        $this->allowances()->approve($claim, [], 1);
        $this->assertSame($current->next()->key(), $this->db->fetchValue('SELECT pay_period FROM allowance_claims WHERE id = :id', ['id' => $claim]));
    }

    public function testFullBackupContainsDatabaseAndReceipts(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('zip extension missing');
        }
        $id = $this->createEmployee('Backup Person');
        $this->give($id, 'HEALTH', '0', true);
        $claim = $this->claim($id);
        $receipt = $this->allowances()->receipts($claim)[0];
        $file = App::get(BackupService::class)->runFull(false);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($file) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        $this->assertNotEmpty(preg_grep('#^database/backup-.*\.sql\.gz$#', $names));
        $this->assertContains('storage/uploads/receipts/' . $receipt['file_path'], $names);
        $this->assertContains('README.txt', $names);
        $this->assertSame(basename($file), App::get(BackupService::class)->list()[0]['name']);
    }

    // ------------------------------------------------------------------ allowances inside the salary (v1.5)
    public function testSalaryAllowancesArePaidOnceAndOldLumpBecomesGeneralAllowance(): void
    {
        $period = Period::current()->key();
        $id = $this->createEmployee('Salary Person', '30000');
        $salaries = App::get(SalaryService::class);
        // an old-style lump "Allowances" amount is kept as one General Allowance line, never twice
        $salaries->change($id, ['basic_salary' => '30000', 'allowances' => '5000'], '2025-06-01', 'Old form', 1);
        $latest = $salaries->latest($id);
        $this->assertSame('0.00', $latest['allowances']);
        $this->assertSame(['General Allowance'], array_column($salaries->allowances((int) $latest['id']), 'type_name'));

        // HR sets the real allowances in the salary: health fixed, travel with receipts
        $salaries->change($id, ['basic_salary' => '30000'], $period . '-01', 'Allowances split', 1, [
            ['allowance_type_id' => $this->typeId('HEALTH'), 'amount' => '2500', 'requires_receipt' => 0],
            ['allowance_type_id' => $this->typeId('TRAVEL'), 'amount' => '2500', 'requires_receipt' => 1],
        ], ['change_type' => 'revision']);
        $this->allPresent([$id], $period);
        $result = $this->payrollLines($id, $period);
        $this->assertSame([['label' => 'Health Allowance', 'amount' => '2500.00', 'source_type' => 'allowance']], $result['lines']);
        $this->assertSame('32500.00', $result['item']['gross_earnings'], 'basic + fixed health only; travel waits for receipts');
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM payroll_item_lines WHERE payroll_item_id = :i AND label = 'Allowances'", ['i' => $result['item']['id']]));
        $this->assertSame(['HEALTH' => 0, 'TRAVEL' => 1], array_column(array_map(fn ($a) => ['c' => $a['type_code'], 'r' => (int) $a['requires_receipt']], $this->allowances()->forEmployee($id)), 'r', 'c'));
    }

    public function testFixedAllowancesCountInTheBasicPlusAllowancesDeductionBase(): void
    {
        App::settings()->set('deduction_base', 'basic_allowances');
        $period = Period::current()->key();
        $id = $this->createEmployee('Base Person', '26000');
        $this->give($id, 'HEALTH', '2600', false);
        $this->allPresent([$id], $period);
        $run = App::get(PayrollService::class)->calculate(Period::fromString($period), 1)['run'];
        $item = $this->db->fetch('SELECT * FROM payroll_items WHERE payroll_run_id = :r AND employee_id = :e', ['r' => $run['id'], 'e' => $id]);
        $this->assertSame('28600.00', (string) json_decode((string) $item['calculation_snapshot'], true)['deduction_base_amount']);
    }

    public function testReceiptsArePaidAutomaticallyWithinTheMonthlyAmount(): void
    {
        App::settings()->set('allowance_claims_auto_approve', '1');
        $period = Period::current()->key();
        $id = $this->createEmployee('Auto Receipts', '30000');
        $this->give($id, 'TRAVEL', '2500', true);
        $first = $this->claim($id, '1500', 'TRAVEL');
        $claim = $this->allowances()->claim($first);
        $this->assertSame('approved', $claim['status']);
        $this->assertSame('1500.00', $claim['approved_amount']);
        $this->assertSame($period, $claim['pay_period']);
        try {
            $this->claim($id, '1500', 'TRAVEL');
            $this->fail('More than the monthly amount must be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('1,000.00', $e->getMessage());
        }
        $second = $this->claim($id, '1000', 'TRAVEL');
        try {
            $this->claim($id, '10', 'TRAVEL');
            $this->fail('Nothing is left this month');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('full', $e->getMessage());
        }
        $this->allPresent([$id], $period);
        $paid = $this->payrollLines($id, $period);
        $this->assertSame('2500.00', $paid['lines'][0]['amount']);
        $this->assertSame('32500.00', $paid['item']['gross_earnings']);
        $this->assertSame([], array_filter($paid['warnings'], fn ($w) => str_contains($w, 'waiting')));

        // HR reverses a claim (e.g. unreadable receipt) before payroll is finalized
        $this->allowances()->reject($second, 'Receipt not readable', 1);
        $this->assertSame('rejected', $this->allowances()->claim($second)['status']);
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT needs_recalculation FROM payroll_runs WHERE period = :p', ['p' => $period]));
        $this->assertSame('1500.00', $this->payrollLines($id, $period)['lines'][0]['amount']);
    }

    public function testReceiptUploadsOpenOnThe28th(): void
    {
        App::settings()->set('allowance_receipts_open_day', '28');
        $service = $this->allowances();
        $early = $service->receiptWindow(new DateTimeImmutable('2026-09-10 10:00'));
        $this->assertFalse($early['open']);
        $this->assertSame('2026-09-28', $early['opens']);
        $this->assertSame('2026-09-30', $early['closes']);
        $this->assertTrue($service->receiptWindow(new DateTimeImmutable('2026-09-28 00:05'))['open']);
        $this->assertTrue($service->receiptWindow(new DateTimeImmutable('2026-09-30 23:00'))['open']);
        App::settings()->set('allowance_receipts_open_day', '31');
        $this->assertSame('2026-02-28', $service->receiptWindow(new DateTimeImmutable('2026-02-10'))['opens'], 'short months open on their last day');
        App::settings()->set('allowance_receipts_open_day', '28');

        // reminder once a month, only to employees paid from receipts
        $withReceipts = $this->createEmployee('Receipt Holder');
        $this->give($withReceipts, 'HEALTH', '3000', true);
        $fixedOnly = $this->createEmployee('Fixed Holder');
        $this->give($fixedOnly, 'TRAVEL', '3000', false);
        $this->assertSame(0, $service->remindReceiptWindow(new DateTimeImmutable('2026-09-27 12:00')));
        $this->assertSame(1, $service->remindReceiptWindow(new DateTimeImmutable('2026-09-28 09:00')));
        $this->assertSame(0, $service->remindReceiptWindow(new DateTimeImmutable('2026-09-28 10:00')));

        // outside the window the upload is refused
        $day = (int) date('j');
        if ($day < (int) date('t')) {
            App::settings()->set('allowance_receipts_open_day', (string) ($day + 1));
            try {
                $this->claim($withReceipts, '500');
                $this->fail('Receipts before the opening day must be refused');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('receipts', $e->errors);
            }
        }
    }

    public function testPromotionUpdatesDesignationAndKeepsHistory(): void
    {
        $id = $this->createEmployee('Rising Star', '40000', '2025-01-01', ['designation' => 'Associate']);
        $this->give($id, 'HEALTH', '3000', false, '2025-02-01');
        $salaries = App::get(SalaryService::class);
        try {
            $salaries->change($id, ['basic_salary' => '50000'], date('Y-m-d'), null, 1, null, ['change_type' => 'promotion']);
            $this->fail('A promotion needs the new designation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('designation', $e->errors);
        }
        $salaries->change($id, ['basic_salary' => '50000'], date('Y-m-d'), 'Great year', 1, null, ['change_type' => 'promotion', 'designation' => 'Senior Associate']);
        $this->assertSame('Senior Associate', $this->db->fetchValue('SELECT designation FROM employees WHERE id = :id', ['id' => $id]));
        $history = $salaries->history($id);
        $this->assertSame(['promotion', 'revision', 'initial'], array_column($history, 'change_type'));
        $this->assertSame('Associate', $history[0]['previous_designation']);
        $this->assertSame(['Health Allowance'], array_column($history[0]['allowance_lines'], 'type_name'), 'allowances carry over when not changed');
        $this->assertSame('53000.00', $history[0]['monthly_total']);

        // a future promotion is applied on its date
        $future = date('Y-m-d', strtotime('+10 days'));
        $salaries->change($id, ['basic_salary' => '60000'], $future, null, 1, null, ['change_type' => 'promotion', 'designation' => 'Team Lead']);
        $this->assertSame('Senior Associate', $this->db->fetchValue('SELECT designation FROM employees WHERE id = :id', ['id' => $id]));
        $this->assertSame(0, $salaries->applyDue());
        $this->db->query('UPDATE salary_structures SET effective_from = CURDATE() WHERE employee_id = :e AND effective_from = :f', ['e' => $id, 'f' => $future]);
        $this->assertSame(1, $salaries->applyDue());
        $this->assertSame('Team Lead', $this->db->fetchValue('SELECT designation FROM employees WHERE id = :id', ['id' => $id]));
    }

    public function testUpcomingSalaryChangeCanBeCancelledButCurrentOneCannot(): void
    {
        $id = $this->createEmployee('Numan Naseer', '30000', '2025-08-01');
        $salaries = App::get(SalaryService::class);
        $first = (int) $salaries->latest($id)['id'];
        try {
            $salaries->cancelUpcoming($id, $first, 1);
            $this->fail('A salary that already applies cannot be cancelled');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('Correction', $e->getMessage());
        }
        $future = date('Y-m-01', strtotime('first day of next month'));
        $salaries->change($id, ['basic_salary' => '30000'], $future, null, 1,
            [['allowance_type_id' => $this->typeId('TRAVEL'), 'amount' => '5000', 'requires_receipt' => 0]], ['change_type' => 'correction']);
        $upcoming = (int) $salaries->latest($id)['id'];
        $this->assertNotSame($first, $upcoming);
        $salaries->cancelUpcoming($id, $upcoming, 1);
        $this->assertSame($first, (int) $salaries->latest($id)['id']);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM salary_structure_allowances WHERE salary_structure_id = :s', ['s' => $upcoming]));
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'salary.cancelled'"));

        // a correction from the current salary's start date replaces it for the current month
        $salaries->change($id, ['basic_salary' => '30000'], '2025-08-01', 'Travel, not general', 1,
            [['allowance_type_id' => $this->typeId('TRAVEL'), 'amount' => '5000', 'requires_receipt' => 0]], ['change_type' => 'correction']);
        $this->assertSame(['Travel Allowance'], array_column($this->allowances()->forEmployee($id), 'type_name'));
    }

    public function testSalaryFormAllowanceRowsAreValidated(): void
    {
        $health = $this->typeId('HEALTH');
        $travel = $this->typeId('TRAVEL');
        $rows = SalaryService::allowancesFromInput([
            $health => ['on' => '1', 'amount' => '2,500', 'mode' => 'fixed'],
            $travel => ['on' => '1', 'amount' => '', 'mode' => 'receipts'],
            999 => ['amount' => '100', 'mode' => 'fixed'], // not ticked
        ]);
        $this->assertSame([
            ['allowance_type_id' => $health, 'amount' => '2500.00', 'requires_receipt' => 0],
            ['allowance_type_id' => $travel, 'amount' => '0.00', 'requires_receipt' => 1],
        ], $rows);
        $this->expectException(ValidationException::class);
        SalaryService::allowancesFromInput([$health => ['on' => '1', 'amount' => '0', 'mode' => 'fixed']]);
    }

    // ------------------------------------------------------------------ office internet address changed (v1.5.1)
    private function signInContext(int $id, string $ip, string $time): array
    {
        $employee = $this->db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $id]);
        return App::get(WebAttendanceService::class)->context($employee, $ip, new DateTimeImmutable($time));
    }

    public function testBlockedByNewNetworkTellsHrAndOneClickSwitchesTheOfficeNetwork(): void
    {
        App::settings()->set('office_ips', "203.0.113.25\n10.20.0.0/16");
        $a = $this->enrolled('Ali Raza');
        $b = $this->enrolled('Bilal Khan');
        $service = App::get(WebAttendanceService::class);
        $alerts = fn () => (int) $this->db->fetchValue("SELECT COUNT(*) FROM notifications WHERE title LIKE 'Sign-in blocked: new network%'");

        // before sign-in opens nothing is recorded (people at home in the morning)
        $this->signInContext($a, '198.51.100.7', '2026-09-28 07:30:00');
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM network_sightings'));

        $ctx = $this->signInContext($a, '198.51.100.7', '2026-09-28 08:55:00');
        $this->assertFalse($ctx['can_sign_in']);
        $this->assertStringContainsString('HR has been told', $ctx['block_reason']);
        $this->signInContext($a, '198.51.100.7', '2026-09-28 08:56:00');
        $this->signInContext($b, '198.51.100.7', '2026-09-28 08:58:00');
        $this->assertSame(1, $alerts(), 'one alert per new network per day');
        $this->assertSame(2, $service->blockedToday('198.51.100.7', '2026-09-28'));
        $others = $service->otherNetworks(3, strtotime('2026-09-28 12:00'));
        $this->assertSame('198.51.100.7', $others[0]['ip']);
        $this->assertSame('Ali Raza, Bilal Khan', $others[0]['employees']);
        $this->assertSame(3, (int) $others[0]['attempts']);

        // one click: the new address replaces the old one, ranges stay
        $service->useAsOfficeNetwork('198.51.100.7', 'replace', 1);
        $this->assertSame("10.20.0.0/16\n198.51.100.7", App::settings()->get('office_ips'));
        $this->assertTrue($this->signInContext($a, '198.51.100.7', '2026-09-28 09:00:00')['can_sign_in']);
        $this->assertSame(0, $service->blockedToday('198.51.100.7', '2026-09-28'));
        $this->assertSame([], $service->otherNetworks(3, strtotime('2026-09-28 12:00')));
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'settings.office_network_changed'"));

        // someone who already signed in (or is on leave) does not raise an alert
        $this->punch($a, '2026-09-28 09:01:00', 'in', true, '198.51.100.7');
        $this->signInContext($a, '192.0.2.44', '2026-09-28 10:00:00');
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM network_sightings WHERE ip_address = '192.0.2.44'"));
    }

    public function testDynamicDnsNameFollowsTheOfficeAddress(): void
    {
        $this->assertTrue(\App\Support\IpMatcher::isValidEntry('crewoffice.ddns.net'));
        $this->assertFalse(\App\Support\IpMatcher::isValidEntry('not a host'));
        $this->assertFalse(\App\Support\IpMatcher::isValidEntry('999.1.1.1'));
        App::settings()->set('office_ips', "crewoffice.ddns.net\nbroken.invalid");
        // fresh cached answer: used without a lookup
        App::settings()->set('office_dns_cache', json_encode([
            'crewoffice.ddns.net' => ['ips' => ['198.51.100.9'], 'at' => time()],
            'broken.invalid' => ['ips' => ['192.0.2.10'], 'at' => 0], // stale; the lookup fails -> last known address kept
        ]));
        $service = App::get(WebAttendanceService::class);
        $this->assertSame(['198.51.100.9', '192.0.2.10'], $service->officeIps());
        $this->assertTrue($service->ipAllowed('198.51.100.9'));
        $this->assertTrue($service->ipAllowed('192.0.2.10'));
        $this->assertFalse($service->ipAllowed('203.0.113.99'));
    }

    // ------------------------------------------------------------------ office location / GPS (v1.6)
    private const OFFICE = ['lat' => 31.418715, 'lng' => 73.079109];

    private function atOffice(float $northMetres = 40, int $accuracy = 20): array
    {
        return ['lat' => self::OFFICE['lat'] + $northMetres / 111195, 'lng' => self::OFFICE['lng'], 'accuracy' => $accuracy];
    }

    private function useLocation(string $mode): void
    {
        App::settings()->set('office_location', self::OFFICE['lat'] . ', ' . self::OFFICE['lng']);
        App::settings()->set('office_radius_m', '150');
        App::settings()->set('office_check', $mode);
    }

    public function testLocationSignInWorksWhenTheOfficeInternetAddressChanged(): void
    {
        $this->useLocation('either');
        $id = $this->enrolled();
        // the office got a new internet address: Wi-Fi no longer matches, the location decides
        $ctx = $this->signInContext($id, '198.51.100.7', '2026-09-28 08:55:00');
        $this->assertTrue($ctx['can_sign_in']);
        $this->assertTrue($ctx['needs_location']);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM network_sightings'), 'no "new network" alert when location can be used');

        foreach ([[null, 'location is needed'], [['lat' => 31.5204, 'lng' => 74.3587, 'accuracy' => 15], 'km from the office']] as [$where, $message]) {
            try {
                $this->punch($id, '2026-09-28 08:56:00', 'in', true, '198.51.100.7', $where);
                $this->fail('Sign-in away from the office must be refused');
            } catch (BusinessRuleException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
        $row = $this->db->fetch("SELECT * FROM attendance_punches WHERE result = 'rejected' ORDER BY id DESC LIMIT 1");
        $this->assertGreaterThan(100000, (int) $row['office_distance'], 'rejected attempt keeps where the phone was');

        $saved = $this->punch($id, '2026-09-28 08:57:00', 'in', true, '198.51.100.7', $this->atOffice(40));
        $this->assertSame('present', $saved['status']);
        $ok = $this->db->fetch("SELECT * FROM attendance_punches WHERE result = 'accepted' ORDER BY id DESC LIMIT 1");
        $this->assertEqualsWithDelta(40, (int) $ok['office_distance'], 2);
        $this->assertSame(20, (int) $ok['location_accuracy']);

        // signing out also needs the office location
        $this->assertTrue($this->signInContext($id, '198.51.100.7', '2026-09-28 18:05:00')['can_sign_out']);
        $this->punch($id, '2026-09-28 18:05:00', 'out', true, '198.51.100.7', $this->atOffice(-60));
    }

    public function testOfficeWifiStillWorksWithoutLocationInEitherMode(): void
    {
        $this->useLocation('either');
        $id = $this->enrolled();
        $ctx = $this->signInContext($id, '203.0.113.25', '2026-09-28 08:55:00');
        $this->assertFalse($ctx['needs_location']);
        $this->assertSame('present', $this->punch($id, '2026-09-28 08:56:00')['status']);
    }

    public function testLocationOnlyAndBothModes(): void
    {
        $id = $this->enrolled();
        $this->useLocation('location');
        $this->assertTrue($this->signInContext($id, '203.0.113.25', '2026-09-28 08:55:00')['needs_location'], 'office Wi-Fi alone is not enough');
        $this->assertTrue($this->signInContext($id, '198.51.100.7', '2026-09-28 08:55:00')['can_sign_in']);

        $this->useLocation('both');
        $wrongWifi = $this->signInContext($id, '198.51.100.7', '2026-09-28 08:55:00');
        $this->assertFalse($wrongWifi['can_sign_in']);
        $this->assertStringContainsString('office Wi-Fi', $wrongWifi['block_reason']);
        $this->assertTrue($this->signInContext($id, '203.0.113.25', '2026-09-28 08:55:00')['needs_location']);
        $this->assertSame('present', $this->punch($id, '2026-09-28 08:56:00', 'in', true, '203.0.113.25', $this->atOffice(10))['status']);

        // Wi-Fi only ignores location completely
        App::settings()->set('office_check', 'wifi');
        $this->assertFalse($this->signInContext($id, '203.0.113.25', '2026-09-29 08:55:00')['needs_location']);
    }

    public function testDistanceAndAccuracyRules(): void
    {
        $this->assertSame([31.418715, 73.079109], WebAttendanceService::parseLocation(' 31.418715 , 73.079109 '));
        $this->assertSame([-33.8688, 151.2093], WebAttendanceService::parseLocation('-33.8688 151.2093'));
        $this->assertNull(WebAttendanceService::parseLocation('Faisalabad'));
        $this->assertNull(WebAttendanceService::parseLocation('95.1, 73.0'));
        $this->assertNull(WebAttendanceService::parseLocation('0, 0'));
        // Faisalabad -> Lahore is about 122 km
        $this->assertEqualsWithDelta(122000, WebAttendanceService::distanceMetres(31.418715, 73.079109, 31.5204, 74.3587), 2000);

        $this->useLocation('location');
        $service = App::get(WebAttendanceService::class);
        $this->assertTrue($service->checkLocation($this->atOffice(140, 10))['ok']);
        $this->assertTrue($service->checkLocation($this->atOffice(250, 120))['ok'], 'a fix whose accuracy circle reaches the office is accepted');
        $this->assertFalse($service->checkLocation($this->atOffice(400, 20))['ok']);
        $imprecise = $service->checkLocation($this->atOffice(0, 2000));
        $this->assertFalse($imprecise['ok']);
        $this->assertStringContainsString('precisely', $imprecise['reason']);
        $this->assertFalse($service->checkLocation(['lat' => 'abc', 'lng' => 73])['ok']);
    }

    public function testTwentyMetreOffice(): void
    {
        $this->useLocation('location');
        App::settings()->set('office_radius_m', '20');
        $service = App::get(WebAttendanceService::class);
        $this->assertTrue($service->checkLocation($this->atOffice(12, 8))['ok'], 'inside the office');
        $this->assertTrue($service->checkLocation($this->atOffice(30, 15))['ok'], 'reading 30 m away but only ±15 m precise may still be inside');
        $this->assertFalse($service->checkLocation($this->atOffice(45, 10))['ok'], 'across the street');
        $this->assertFalse($service->checkLocation($this->atOffice(100, 40))['ok']);
        $rough = $service->checkLocation($this->atOffice(5, 80));
        $this->assertFalse($rough['ok'], 'a ±80 m reading cannot prove someone is within 20 m');
        $this->assertStringContainsString('precisely', $rough['reason']);
        $this->assertSame(20, $this->signInContext($this->enrolled(), '198.51.100.7', '2026-09-28 08:55:00')['office_radius']);
    }
}
