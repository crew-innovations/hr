<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Keeps stored files small:
 *  - photos / scans: downscaled and re-encoded as JPEG (phone rotation fixed);
 *  - PDFs: gzip-compressed at rest (flag stored_gzip = 1) and decompressed on download.
 * Every operation is best-effort: if a file cannot be improved it is left untouched.
 */
class FileCompressor
{
    public const DOCUMENT_MAX_PX = 1600;
    public const DOCUMENT_QUALITY = 75;
    public const PHOTO_MAX_PX = 800;
    public const PHOTO_QUALITY = 80;

    /** stored_gzip values: 0 = not checked yet, 1 = gzip, 2 = checked, kept as is */
    public const GZIP_NO = 0;
    public const GZIP_YES = 1;
    public const GZIP_CHECKED = 2;

    /**
     * Rewrites an image in place as a JPEG no larger than $max px (EXIF rotation applied), when that
     * makes it smaller or it needs rotating. Returns the resulting MIME type.
     */
    public function image(string $path, string $mime, int $max, int $quality): string
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg') || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return $mime;
        }
        $info = @getimagesize($path);
        if ($info === false || $info[0] * $info[1] > 50_000_000) {
            return $mime;
        }
        $orientation = 1;
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($path);
            $orientation = (int) ($exif['Orientation'] ?? 1);
        }
        $size = (int) filesize($path);
        if (max($info[0], $info[1]) <= $max && $orientation === 1 && ($size <= 150 * 1024 || $mime !== 'image/jpeg' && $size <= 60 * 1024)) {
            return $mime; // already small
        }
        $src = @imagecreatefromstring((string) file_get_contents($path));
        if ($src === false) {
            return $mime;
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
        ob_start();
        imagejpeg($dst, null, $quality);
        $jpeg = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);
        if ($jpeg === '' || (strlen($jpeg) >= $size && $orientation === 1 && $scale >= 1)) {
            return $mime;
        }
        file_put_contents($path, $jpeg, LOCK_EX);
        clearstatcache(true, $path);
        return 'image/jpeg';
    }

    /** gzip-compresses a file in place when that saves at least 8 %. Returns true if compressed. */
    public function gzipInPlace(string $path): bool
    {
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '' || str_starts_with($raw, "\x1f\x8b")) {
            return false;
        }
        $gz = gzencode($raw, 9);
        if ($gz === false || strlen($gz) > strlen($raw) * 0.92) {
            return false;
        }
        file_put_contents($path, $gz, LOCK_EX);
        clearstatcache(true, $path);
        return true;
    }

    /** Uncompressed size of a gzip file (from its trailer). */
    public static function gzipOriginalSize(string $path): ?int
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        fseek($fh, -4, SEEK_END);
        $size = unpack('V', (string) fread($fh, 4));
        fclose($fh);
        return is_array($size) ? (int) $size[1] : null;
    }

    /**
     * Compresses files uploaded before 1.3 a few at a time (runs from the daily clean-up).
     *
     * @return array{files:int,saved_bytes:int}
     */
    public function compressExisting(int $limit = 40): array
    {
        $db = App::db();
        $done = 0;
        $saved = 0;
        foreach ([
            ['employee_documents', 'uploads/documents/', 'deleted_at IS NULL AND '],
            ['allowance_claim_receipts', 'uploads/receipts/', ''],
        ] as [$table, $dir, $extra]) {
            $rows = $db->fetchAll("SELECT id, file_path, mime_type, file_size FROM $table WHERE {$extra}stored_gzip = 0 ORDER BY id LIMIT " . max(1, $limit));
            foreach ($rows as $row) {
                $path = storage_path($dir . $row['file_path']);
                if (!preg_match('#^\d+/[a-f0-9]{32}\.(pdf|jpg|png|webp)$#', (string) $row['file_path']) || !is_file($path)) {
                    $db->update($table, ['stored_gzip' => self::GZIP_CHECKED], ['id' => $row['id']]);
                    continue;
                }
                $before = (int) filesize($path);
                $update = ['stored_gzip' => self::GZIP_CHECKED];
                if ($row['mime_type'] === 'application/pdf') {
                    if ($this->gzipInPlace($path)) {
                        $update['stored_gzip'] = self::GZIP_YES;
                    }
                } else {
                    $mime = $this->image($path, (string) $row['mime_type'], self::DOCUMENT_MAX_PX, self::DOCUMENT_QUALITY);
                    if ($mime !== $row['mime_type']) {
                        $newRelative = preg_replace('/\.(png|webp)$/', '.jpg', (string) $row['file_path']);
                        if ($newRelative !== $row['file_path'] && @rename($path, storage_path($dir . $newRelative))) {
                            $update['file_path'] = $newRelative;
                            $path = storage_path($dir . $newRelative);
                        }
                        $update['mime_type'] = $mime;
                    }
                }
                clearstatcache(true, $path);
                $after = (int) filesize($path);
                $update['file_size'] = $row['mime_type'] === 'application/pdf' ? $row['file_size'] : $after;
                $db->update($table, $update, ['id' => $row['id']]);
                $saved += max(0, $before - $after);
                $done++;
            }
        }
        return ['files' => $done, 'saved_bytes' => $saved];
    }
}
