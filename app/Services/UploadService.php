<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\ValidationException;

/**
 * Validates and stores uploads under storage/uploads (outside the web root):
 * MIME sniffed from content, extension whitelist, size limit, random name.
 */
class UploadService
{
    private const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    private const SHEET_TYPES = [
        'text/csv' => 'csv', 'text/plain' => 'csv', 'application/csv' => 'csv', 'application/vnd.ms-excel' => 'csv',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx', 'application/zip' => 'xlsx',
        'application/octet-stream' => null,
    ];

    /**
     * @param array<string,mixed> $file entry from $_FILES
     * @param int|null $maxKb size limit (default: app.upload_max_kb)
     * @param int|null $maxDimension downscale (and fix phone rotation) so the longest side is at most this many pixels
     */
    public function storeImage(array $file, string $directory, string $field = 'photo', ?int $maxKb = null, ?int $maxDimension = null): string
    {
        $this->assertUploaded($file, $field, $maxKb ?? (int) Config::get('app.upload_max_kb', 2048));
        $mime = $this->mime($file['tmp_name']);
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if (!isset(self::IMAGE_TYPES[$mime]) || !in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            throw ValidationException::withMessage($field, 'Only JPG, PNG or WEBP images are allowed.');
        }
        if (@getimagesize($file['tmp_name']) === false) {
            throw ValidationException::withMessage($field, 'The file is not a valid image.');
        }
        if ($maxDimension !== null) {
            $this->downscale($file['tmp_name'], $mime, $maxDimension);
            $mime = $this->mime($file['tmp_name']);
        }
        return $this->move($file, $directory, self::IMAGE_TYPES[$mime] ?? 'jpg');
    }

    /** Rewrites a large or rotated phone photo in place as a JPEG no larger than $max px. Leaves the file alone on failure. */
    private function downscale(string $path, string $mime, int $max): void
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return;
        }
        $info = @getimagesize($path);
        if ($info === false || $info[0] * $info[1] > 50_000_000) {
            return;
        }
        $orientation = 1;
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($path);
            $orientation = (int) ($exif['Orientation'] ?? 1);
        }
        if (max($info[0], $info[1]) <= $max && $orientation === 1) {
            return;
        }
        $src = @imagecreatefromstring((string) file_get_contents($path));
        if ($src === false) {
            return;
        }
        $src = match ($orientation) {
            3 => imagerotate($src, 180, 0) ?: $src,
            6 => imagerotate($src, -90, 0) ?: $src,
            8 => imagerotate($src, 90, 0) ?: $src,
            default => $src,
        };
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, $max / max($w, $h));
        $dst = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
        imagejpeg($dst, $path, 85);
        imagedestroy($src);
        imagedestroy($dst);
        clearstatcache(true, $path);
    }

    /** @return array{path:string,name:string} */
    public function storeSpreadsheet(array $file, string $field = 'file'): array
    {
        $this->assertUploaded($file, $field, (int) Config::get('app.import_max_kb', 5120));
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $mime = $this->mime($file['tmp_name']);
        if (!in_array($ext, ['csv', 'xlsx'], true) || !array_key_exists($mime, self::SHEET_TYPES)) {
            throw ValidationException::withMessage($field, 'Upload a .csv or .xlsx file.');
        }
        $name = $this->move($file, 'imports', $ext);
        return ['path' => storage_path('uploads/imports/' . $name), 'name' => (string) $file['name']];
    }

    private function assertUploaded(array $file, string $field, int $maxKb): void
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $message = match ($file['error'] ?? null) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is too large.',
                UPLOAD_ERR_NO_FILE => 'Please choose a file.',
                default => 'The upload failed. Please try again.',
            };
            throw ValidationException::withMessage($field, $message);
        }
        if (!is_uploaded_file($file['tmp_name']) && PHP_SAPI !== 'cli') {
            throw ValidationException::withMessage($field, 'Invalid upload.');
        }
        if ((int) $file['size'] > $maxKb * 1024) {
            throw ValidationException::withMessage($field, "The file may not be larger than {$maxKb} KB.");
        }
    }

    private function mime(string $path): string
    {
        return (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
    }

    private function move(array $file, string $directory, string $ext): string
    {
        $dir = storage_path('uploads/' . trim($directory, '/'));
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Upload directory is not writable.');
        }
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $target = $dir . '/' . $name;
        $moved = PHP_SAPI === 'cli' ? rename($file['tmp_name'], $target) : move_uploaded_file($file['tmp_name'], $target);
        if (!$moved) {
            throw new \RuntimeException('Unable to store the uploaded file.');
        }
        @chmod($target, 0640);
        return $name;
    }

    public function delete(string $directory, ?string $name): void
    {
        if (!$name) {
            return;
        }
        $path = storage_path('uploads/' . trim($directory, '/') . '/' . basename($name));
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
