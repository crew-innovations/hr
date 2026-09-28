<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\ValidationException;

/**
 * Stores camera captures (JPEG data URLs from the browser) privately under
 * storage/uploads/selfies. The image is decoded, validated and — when GD is
 * available — re-encoded, which strips metadata and anything that is not a
 * genuine image.
 */
class SelfieStorage
{
    private const MAX_BYTES = 1_500_000;

    /** @return string path relative to storage/uploads/selfies */
    public function storeDataUrl(string $dataUrl, int $employeeId): string
    {
        if (!preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) {
            throw ValidationException::withMessage('selfie', 'The camera photo is missing or invalid. Please retake it.');
        }
        $binary = base64_decode($m[2], true);
        if ($binary === false || strlen($binary) < 2000 || strlen($binary) > self::MAX_BYTES) {
            throw ValidationException::withMessage('selfie', 'The camera photo is missing or too large. Please retake it.');
        }
        $info = @getimagesizefromstring($binary);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] < 120 || $info[1] < 120 || $info[0] > 4000 || $info[1] > 4000) {
            throw ValidationException::withMessage('selfie', 'The camera photo could not be read. Please retake it.');
        }
        if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
            $img = @imagecreatefromstring($binary);
            if ($img !== false && max(imagesx($img), imagesy($img)) > 480) {
                // audit copy only (matching uses the face signature): 480 px is plenty and ~20 KB
                $scale = 480 / max(imagesx($img), imagesy($img));
                $small = imagecreatetruecolor((int) round(imagesx($img) * $scale), (int) round(imagesy($img) * $scale));
                imagecopyresampled($small, $img, 0, 0, 0, 0, imagesx($small), imagesy($small), imagesx($img), imagesy($img));
                imagedestroy($img);
                $img = $small;
            }
            if ($img !== false) {
                ob_start();
                imagejpeg($img, null, 72);
                $binary = (string) ob_get_clean();
                imagedestroy($img);
            }
        }
        $dir = storage_path('uploads/selfies/' . date('Y-m'));
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Selfie directory is not writable.');
        }
        $relative = date('Y-m') . '/' . $employeeId . '_' . bin2hex(random_bytes(10)) . '.jpg';
        file_put_contents(storage_path('uploads/selfies/' . $relative), $binary, LOCK_EX);
        return $relative;
    }

    public function path(?string $relative): ?string
    {
        if (!$relative || !preg_match('#^\d{4}-\d{2}/\d+_[a-f0-9]{20}\.jpg$#', $relative)) {
            return null;
        }
        $path = storage_path('uploads/selfies/' . $relative);
        return is_file($path) ? $path : null;
    }
}
