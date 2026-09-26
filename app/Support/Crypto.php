<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\Env;
use RuntimeException;

/**
 * Authenticated encryption (AES-256-GCM) for secrets stored in the database,
 * such as the SMTP password and biometric device API keys. Uses APP_KEY.
 */
final class Crypto
{
    private static function key(): string
    {
        $key = (string) Env::get('APP_KEY', '');
        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7), true);
        }
        if (strlen($key) !== 32) {
            throw new RuntimeException('APP_KEY is missing or invalid. Generate one with: php bin/console key:generate');
        }
        return $key;
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new RuntimeException('Encryption failed.');
        }
        return 'v1:' . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(?string $payload): ?string
    {
        if ($payload === null || $payload === '') {
            return null;
        }
        if (!str_starts_with($payload, 'v1:')) {
            throw new RuntimeException('Unknown encrypted payload format.');
        }
        $raw = base64_decode(substr($payload, 3), true);
        if ($raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Corrupted encrypted payload.');
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($plain === false) {
            throw new RuntimeException('Unable to decrypt value (APP_KEY changed?).');
        }
        return $plain;
    }

    public static function generateKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    public static function randomToken(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }
}
