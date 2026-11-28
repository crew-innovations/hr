<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Time-based one-time passwords (RFC 6238), compatible with Google Authenticator,
 * Authy, Microsoft Authenticator, etc. Pure PHP, no dependencies.
 *
 * A 6-digit code changes every 30 seconds; verification allows ±1 step for clock drift.
 */
class TotpService
{
    private const PERIOD = 30;
    private const DIGITS = 6;
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; // RFC 4648 base32

    /** A fresh base32 secret (160 bits) to show the user when they set up their authenticator. */
    public function generateSecret(int $bytes = 20): string
    {
        return $this->base32encode(random_bytes($bytes));
    }

    /** The otpauth:// URI an authenticator app reads (also the content of the QR code). */
    public function provisioningUri(string $secret, string $account, string $issuer): string
    {
        $label = rawurlencode($issuer . ':' . $account);
        $query = http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ]);
        return 'otpauth://totp/' . $label . '?' . $query;
    }

    /** True when $code is valid for $secret right now (±1 time step). */
    public function verify(string $secret, string $code, ?int $now = null): bool
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($code) !== self::DIGITS) {
            return false;
        }
        $key = $this->base32decode($secret);
        if ($key === '') {
            return false;
        }
        $counter = intdiv($now ?? time(), self::PERIOD);
        for ($i = -1; $i <= 1; $i++) {
            if (hash_equals($this->code($key, $counter + $i), $code)) {
                return true;
            }
        }
        return false;
    }

    /** The code for a counter value (HOTP). */
    private function code(string $key, int $counter): string
    {
        $binCounter = pack('N*', 0) . pack('N*', $counter); // 64-bit big-endian
        $hash = hash_hmac('sha1', $binCounter, $key, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);
        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public function base32encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $b) {
            $bits .= str_pad(decbin(ord($b)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }
        return $out;
    }

    public function base32decode(string $secret): string
    {
        $secret = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $secret) ?? '');
        if ($secret === '') {
            return '';
        }
        $bits = '';
        foreach (str_split($secret) as $c) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $c)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }

    /** Groups a secret into blocks of 4 for easier manual entry: "ABCD EFGH …". */
    public function formatSecret(string $secret): string
    {
        return trim(chunk_split($secret, 4, ' '));
    }
}
