<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\ValidationException;
use App\Exceptions\BusinessRuleException;
use App\Services\AllowanceService;
use App\Services\BackupService;
use App\Services\PayrollService;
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

    private function punch(int $id, string $time, string $type = 'in', ?bool $liveness = true, string $ip = '203.0.113.25'): array
    {
        return App::get(WebAttendanceService::class)->punch($id, $type, $ip, 'phpunit', $this->selfie(), $this->face, new DateTimeImmutable($time), $liveness, $liveness === null ? null : 'left');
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
        $this->allowances()->assign($with, ['allowance_type_id' => $this->typeId('HEALTH'), 'monthly_amount' => '5000', 'requires_receipt' => '1', 'effective_from' => '2026-01'], 1);

        $this->assertTrue($this->allowances()->hasAllowances($with));
        $this->assertFalse($this->allowances()->hasAllowances($without));
        $this->expectException(ValidationException::class);
        $this->claim($without);
    }

    public function testReceiptIsRequiredAndMustBeAnImageOrPdf(): void
    {
        $id = $this->createEmployee('Travel Person');
        $this->allowances()->assign($id, ['allowance_type_id' => $this->typeId('TRAVEL'), 'monthly_amount' => '0', 'requires_receipt' => '1', 'effective_from' => '2026-01'], 1);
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
        $this->allowances()->assign($id, ['allowance_type_id' => $this->typeId('TRAVEL'), 'monthly_amount' => '4000', 'requires_receipt' => '0', 'effective_from' => $period], 1);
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
        $this->allowances()->assign($id, ['allowance_type_id' => $this->typeId('HEALTH'), 'monthly_amount' => '5000', 'requires_receipt' => '1', 'effective_from' => '2026-01'], 1);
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

    public function testRejectNeedsReasonAndCancelOnlyWhilePending(): void
    {
        $id = $this->createEmployee('Claimer');
        $this->allowances()->assign($id, ['allowance_type_id' => $this->typeId('HEALTH'), 'monthly_amount' => '0', 'requires_receipt' => '1', 'effective_from' => '2026-01'], 1);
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
        $this->allowances()->assign($id, ['allowance_type_id' => $this->typeId('HEALTH'), 'monthly_amount' => '0', 'requires_receipt' => '1', 'effective_from' => '2026-01'], 1);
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
        $this->allowances()->assign($id, ['allowance_type_id' => $this->typeId('HEALTH'), 'monthly_amount' => '0', 'requires_receipt' => '1', 'effective_from' => '2026-01'], 1);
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
}
