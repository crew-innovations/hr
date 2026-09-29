<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\ValidationException;
use App\Services\OnboardingService;

/** CNIC front and back become one document (v1.7.3). */
final class CnicDocumentTest extends DatabaseTestCase
{
    /** A temporary upload of a coloured photo. */
    private function photo(int $w, int $h, array $rgb, string $name = 'side.jpg'): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'cnic');
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, ...$rgb));
        imagejpeg($img, $tmp, 90);
        return ['name' => $name, 'type' => 'image/jpeg', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
    }

    public function testFrontAndBackAreJoinedIntoOneDocument(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Card Holder');
        $files = ['cnic_front' => $this->photo(1000, 630, [200, 30, 30]), 'cnic_back_file' => $this->photo(800, 504, [30, 30, 200])];
        $svc = App::get(OnboardingService::class);
        $docId = $svc->addDocumentFromForm($id, 'cnic', null, fn (string $n) => $files[$n] ?? null, 1);

        $doc = $this->db->fetch('SELECT * FROM employee_documents WHERE id = :id', ['id' => $docId]);
        $this->assertSame('cnic', $doc['doc_type']);
        $this->assertSame('CNIC front and back', $doc['title']);
        $this->assertSame('image/jpeg', $doc['mime_type']);
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM employee_documents WHERE employee_id = :e", ['e' => $id]));

        // one image: both sides at the same width, front (red) above back (blue)
        [$w, $h] = getimagesize((string) $svc->documentPath($doc));
        $this->assertSame(1000, $w);
        $this->assertSame(30 + 630 + 16 + 30 + 630, $h);
        $img = imagecreatefromjpeg((string) $svc->documentPath($doc));
        $top = imagecolorsforindex($img, imagecolorat($img, 500, 300));
        $bottom = imagecolorsforindex($img, imagecolorat($img, 500, $h - 200));
        $this->assertGreaterThan(150, $top['red']);
        $this->assertGreaterThan(150, $bottom['blue']);
    }

    public function testBothSidesAreNeededOrOneScan(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('One Side');
        $svc = App::get(OnboardingService::class);
        $front = ['cnic_front' => $this->photo(600, 380, [10, 10, 10])];
        try {
            $svc->addDocumentFromForm($id, 'cnic', null, fn (string $n) => $front[$n] ?? null, 1);
            $this->fail('Only the front must be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('both sides', $e->getMessage());
        }
        // a single scan that already shows both sides is fine
        $scan = ['cnic_scan' => $this->photo(900, 1200, [240, 240, 240], 'scan.jpg')];
        $docId = $svc->addDocumentFromForm($id, 'cnic', null, fn (string $n) => $scan[$n] ?? null, 1);
        $this->assertSame('cnic', $this->db->fetchValue('SELECT doc_type FROM employee_documents WHERE id = :id', ['id' => $docId]));
        // other document types still need a file
        $this->expectException(ValidationException::class);
        $svc->addDocumentFromForm($id, 'degree', null, fn () => null, 1);
    }
}
