<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\ValidationException;
use App\Exceptions\BusinessRuleException;
use App\Services\EmployeeService;
use App\Services\FileCompressor;
use App\Services\OnboardingService;
use App\Services\PayrollService;
use App\Services\SelfieStorage;
use App\Support\Period;

/**
 * Version 1.3 onboarding: HR creates name + email + temporary password + role; the employee
 * must change the password, completes picture -> selfie -> documents -> details, HR approves,
 * then HR adds employment details. Plus stored-file compression.
 */
final class OnboardingWorkflowTest extends DatabaseTestCase
{
    private function onboarding(): OnboardingService
    {
        return App::get(OnboardingService::class);
    }

    private function employee(int $id): array
    {
        return $this->db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $id]);
    }

    private function tmpImage(int $w, int $h, string $type = 'jpeg'): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'onb');
        $img = imagecreatetruecolor($w, $h);
        for ($i = 0; $i < $w; $i += 5) {
            imageline($img, $i, 0, $w - $i, $h, imagecolorallocate($img, $i % 255, ($i * 3) % 255, ($i * 7) % 255));
        }
        $type === 'png' ? imagepng($img, $tmp) : imagejpeg($img, $tmp, 95);
        return ['name' => 'scan.' . ($type === 'png' ? 'png' : 'jpg'), 'type' => 'image/' . $type, 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
    }

    private function tmpPdf(): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'onb');
        file_put_contents($tmp, "%PDF-1.4\n" . str_repeat("1 0 obj << /Type /Page /Contents (Transcript of records) >> endobj\n", 400) . "%%EOF\n");
        return ['name' => 'transcript.pdf', 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
    }

    private function selfie(): string
    {
        $img = imagecreatetruecolor(640, 480);
        for ($i = 0; $i < 640; $i += 9) {
            imageline($img, $i, 0, 640 - $i, 480, imagecolorallocate($img, $i % 255, 90, 160));
        }
        ob_start();
        imagejpeg($img, null, 90);
        return 'data:image/jpeg;base64,' . base64_encode((string) ob_get_clean());
    }

    private function descriptor(): array
    {
        return array_map(fn ($i) => round(sin($i) * 0.1, 6), range(0, 127));
    }

    public function testHrCreatesAccountWithOnlyNameEmailPasswordAndRole(): void
    {
        $admin = $this->createAdmin();
        $role = (int) $this->db->fetchValue("SELECT id FROM roles WHERE slug = 'employee'");
        $acc = $this->onboarding()->createAccount(['full_name' => 'Zara Ahmed', 'email' => 'Zara@Example.com', 'password' => 'Welcome2026x', 'role_id' => $role], $admin);

        $e = $this->employee($acc['employee_id']);
        $this->assertNull($e['joining_date']);
        $this->assertSame('pending', $e['profile_status']);
        $this->assertSame('profile', OnboardingService::stage($e));
        $user = $this->db->fetch('SELECT * FROM users WHERE id = :id', ['id' => $acc['user_id']]);
        $this->assertSame('zara@example.com', $user['email']);
        $this->assertSame(1, (int) $user['must_change_password']);
        $this->assertTrue(password_verify('Welcome2026x', $user['password_hash']));
        $this->assertSame($role, (int) $user['role_id']);

        $mail = $this->db->fetch("SELECT * FROM email_logs WHERE to_email = 'zara@example.com' ORDER BY id DESC");
        $this->assertStringContainsString('Temporary password: Welcome2026x', $mail['body']);
        $this->assertStringContainsString('/login', $mail['body']);

        // generated passwords satisfy the password rule
        $generated = OnboardingService::temporaryPassword();
        $this->assertMatchesRegularExpression('/^(?=.*[A-Za-z])(?=.*\d).{10,}$/', $generated);

        $this->expectException(ValidationException::class);
        $this->onboarding()->createAccount(['full_name' => 'Someone Else', 'email' => 'zara@example.com'], $admin);
    }

    public function testStepsMustBeDoneInOrderThenHrApprovesAndSetsUpEmployment(): void
    {
        $admin = $this->createAdmin();
        $acc = $this->onboarding()->createAccount(['full_name' => 'Ali Hassan', 'email' => 'ali@example.com'], $admin);
        $id = $acc['employee_id'];

        // selfie before picture -> refused
        try {
            $this->onboarding()->saveSelfie($id, $this->selfie(), $this->descriptor(), null);
            $this->fail('Selfie before picture must be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('profile picture first', $e->getMessage());
        }
        $this->onboarding()->savePhoto($id, $this->tmpImage(3000, 2000), null);
        [$w] = getimagesize(storage_path('uploads/photos/' . $this->employee($id)['photo_path']));
        $this->assertSame(800, $w, 'profile pictures are stored at max 800 px');

        // documents before selfie -> refused
        try {
            $this->onboarding()->assertCanUploadDocuments($this->employee($id));
            $this->fail('Documents before selfie must be refused');
        } catch (ValidationException) {
        }
        $this->onboarding()->saveSelfie($id, $this->selfie(), $this->descriptor(), null);
        $this->assertTrue($this->onboarding()->progress($this->employee($id))['selfie']);

        $details = ['date_of_birth' => '1998-04-02', 'cnic' => '35202-1234567-1', 'gender' => 'male', 'phone' => '03001234567', 'address' => 'Faisalabad',
            'education' => 'BS CS', 'emergency_contact_name' => 'Hassan', 'emergency_contact_phone' => '03007654321', 'emergency_contact_relation' => 'Father'];
        try {
            $this->onboarding()->submitProfile($id, $details, 1);
            $this->fail('Submit without documents must be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('documents', $e->errors);
        }
        $this->onboarding()->assertCanUploadDocuments($this->employee($id));
        $this->onboarding()->addDocument($id, $this->tmpImage(2500, 3500, 'png'), 'cnic', 'CNIC', null);
        $this->onboarding()->addDocument($id, $this->tmpPdf(), 'transcript', null, null);
        $this->onboarding()->submitProfile($id, $details, 1);
        $this->assertSame('review', OnboardingService::stage($this->employee($id)));

        $this->onboarding()->approve($id, $admin);
        $e = $this->employee($id);
        $this->assertSame('setup', OnboardingService::stage($e), 'approved but no joining date yet: still locked');
        $this->assertNotNull($e['face_descriptor']);
        // not in payroll while employment details are missing
        $eligible = App::get(PayrollService::class)->eligibleEmployees(Period::current());
        $this->assertNotContains($id, array_map(fn ($x) => (int) $x['id'], $eligible));

        App::get(EmployeeService::class)->update($id, array_merge(array_intersect_key($e, array_flip(EmployeeService::FIELDS)), ['joining_date' => '2026-09-01', 'designation' => 'Developer']), $admin);
        $this->assertSame('active', OnboardingService::stage($this->employee($id)));
        $this->expectException(BusinessRuleException::class);
        $this->onboarding()->savePhoto($id, $this->tmpImage(400, 400), null); // approved profiles are no longer editable by the employee
    }

    public function testNoAdvanceForEmployeesStillOnboarding(): void
    {
        $admin = $this->createAdmin();
        $acc = $this->onboarding()->createAccount(['full_name' => 'New Joiner', 'email' => 'new.joiner@example.com'], $admin);
        $this->expectException(BusinessRuleException::class);
        App::get(\App\Services\AdvanceService::class)->create(['employee_id' => $acc['employee_id'], 'amount' => '5000', 'advance_date' => '2026-09-10',
            'settlement_start' => '2026-10', 'payment_method' => 'cash'], $admin);
    }

    public function testDocumentsAreCompressed(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Doc Person');
        $png = $this->tmpImage(2600, 3600, 'png');
        $pngSize = $png['size'];
        $imgDoc = $this->onboarding()->addDocument($id, $png, 'cnic', null, null);
        $row = $this->db->fetch('SELECT * FROM employee_documents WHERE id = :id', ['id' => $imgDoc]);
        $this->assertSame('image/jpeg', $row['mime_type']);
        $this->assertStringEndsWith('.jpg', $row['file_path']);
        [$w, $h] = getimagesize($this->onboarding()->documentPath($row));
        $this->assertSame(1600, max($w, $h));
        $this->assertLessThan($pngSize, (int) $row['file_size']);

        $pdf = $this->tmpPdf();
        $original = (string) file_get_contents($pdf['tmp_name']);
        $pdfDoc = $this->onboarding()->addDocument($id, $pdf, 'transcript', null, null);
        $row = $this->db->fetch('SELECT * FROM employee_documents WHERE id = :id', ['id' => $pdfDoc]);
        $this->assertSame(1, (int) $row['stored_gzip']);
        $path = $this->onboarding()->documentPath($row);
        $this->assertLessThan(strlen($original) / 2, filesize($path));
        $this->assertSame($original, gzdecode((string) file_get_contents($path)), 'decompresses to the exact original');
        $this->assertSame(strlen($original), FileCompressor::gzipOriginalSize($path));
    }

    public function testExistingFilesAreCompressedInTheBackground(): void
    {
        $id = $this->createEmployee('Old Upload');
        $dir = storage_path('uploads/documents/' . $id);
        @mkdir($dir, 0777, true);
        $name = bin2hex(random_bytes(16)) . '.png';
        $img = imagecreatetruecolor(3000, 2000);
        imagefilledrectangle($img, 100, 100, 2900, 1900, imagecolorallocate($img, 30, 120, 200));
        for ($i = 0; $i < 3000; $i += 3) {
            imageline($img, $i, 0, 3000 - $i, 2000, imagecolorallocate($img, $i % 255, 40, 90));
        }
        imagepng($img, "$dir/$name");
        $docId = $this->db->insert('employee_documents', ['employee_id' => $id, 'doc_type' => 'cnic', 'file_path' => "$id/$name", 'original_name' => 'old.png',
            'mime_type' => 'image/png', 'file_size' => filesize("$dir/$name")]);
        $result = App::get(FileCompressor::class)->compressExisting();
        $this->assertSame(1, $result['files']);
        $this->assertGreaterThan(0, $result['saved_bytes']);
        $row = $this->db->fetch('SELECT * FROM employee_documents WHERE id = :id', ['id' => $docId]);
        $this->assertSame('image/jpeg', $row['mime_type']);
        $this->assertNotNull($this->onboarding()->documentPath($row));
        $this->assertSame(0, App::get(FileCompressor::class)->compressExisting()['files'], 'each file is processed once');
    }

    public function testSelfiesAreStoredSmall(): void
    {
        $id = $this->createEmployee('Selfie Size');
        $rel = App::get(SelfieStorage::class)->storeDataUrl($this->selfie(), $id);
        $path = App::get(SelfieStorage::class)->path($rel);
        [$w, $h] = getimagesize($path);
        $this->assertSame([480, 360], [$w, $h]);
        $this->assertLessThan(60 * 1024, filesize($path));
    }
}
