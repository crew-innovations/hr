<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Web Push without extra libraries (only PHP's OpenSSL):
 *  - message encryption "aes128gcm" (RFC 8188 / RFC 8291),
 *  - server identification "VAPID" (RFC 8292) with an ES256 JWT.
 * Keys are P-256; public keys travel as base64url of the 65-byte uncompressed point.
 */
final class WebPush
{
    private const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';
    private const RECORD_SIZE = 4096;

    public static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function unb64(string $text): string
    {
        $bin = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
        if ($bin === false) {
            throw new RuntimeException('Invalid base64url value.');
        }
        return $bin;
    }

    /** @return array{public:string,private_pem:string} new VAPID key pair (public as base64url) */
    public static function generateKeys(): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            throw new RuntimeException('OpenSSL could not create a P-256 key.');
        }
        return ['public' => self::b64(self::publicPoint($key)), 'private_pem' => $pem];
    }

    /** 65-byte uncompressed public point of an EC key (private or public). */
    public static function publicPoint(\OpenSSLAsymmetricKey|string $key): string
    {
        $key = is_string($key) ? (openssl_pkey_get_private($key) ?: openssl_pkey_get_public($key)) : $key;
        $details = $key ? openssl_pkey_get_details($key) : false;
        if (!$details || !isset($details['ec']['x'], $details['ec']['y'])) {
            throw new RuntimeException('Not a P-256 key.');
        }
        return "\x04" . str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
    }

    /** PEM public key from a 65-byte uncompressed point. */
    public static function publicPem(string $point): string
    {
        if (strlen($point) !== 65 || $point[0] !== "\x04") {
            throw new RuntimeException('The browser key is not a P-256 public key.');
        }
        $der = hex2bin(self::SPKI_PREFIX) . $point;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** PEM private key from its raw 32-byte scalar and public point (used for fixed test keys). */
    public static function privatePem(string $d, string $point): string
    {
        $der = hex2bin('30770201010420') . $d . hex2bin('a00a06082a8648ce3d030107a144034200') . $point;
        return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
    }

    /**
     * Encrypts a message for one browser subscription (RFC 8291, aes128gcm).
     * $serverPrivatePem / $salt are only given in tests; normally both are fresh for every message.
     */
    public static function encrypt(string $payload, string $p256dh, string $auth, ?string $serverPrivatePem = null, ?string $salt = null): string
    {
        $uaPublic = self::unb64($p256dh);
        $authSecret = self::unb64($auth);
        if (strlen($authSecret) !== 16) {
            throw new RuntimeException('Invalid subscription auth secret.');
        }
        $server = $serverPrivatePem !== null
            ? openssl_pkey_get_private($serverPrivatePem)
            : openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if (!$server) {
            throw new RuntimeException('OpenSSL could not create a P-256 key.');
        }
        $asPublic = self::publicPoint($server);
        $shared = openssl_pkey_derive(openssl_pkey_get_public(self::publicPem($uaPublic)), $server, 32);
        if ($shared === false) {
            throw new RuntimeException('Key agreement failed.');
        }
        $salt ??= random_bytes(16);

        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPublic . $asPublic, $authSecret);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

        $tag = '';
        $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false) {
            throw new RuntimeException('Encryption failed.');
        }
        return $salt . pack('N', self::RECORD_SIZE) . chr(strlen($asPublic)) . $asPublic . $cipher . $tag;
    }

    /** "Authorization" header value identifying this server to the push service (VAPID, ES256). */
    public static function vapidAuthorization(string $endpoint, string $privatePem, string $publicB64, string $subject, ?int $expires = null): string
    {
        $parts = parse_url($endpoint);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            throw new RuntimeException('Invalid push endpoint.');
        }
        $audience = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $header = self::b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64(json_encode(['aud' => $audience, 'exp' => $expires ?? time() + 12 * 3600, 'sub' => $subject], JSON_UNESCAPED_SLASHES));
        $signature = '';
        if (!openssl_sign($header . '.' . $claims, $signature, $privatePem, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the VAPID token.');
        }
        return 'vapid t=' . $header . '.' . $claims . '.' . self::b64(self::derToRaw($signature)) . ', k=' . $publicB64;
    }

    /** ECDSA signature: ASN.1 DER SEQUENCE{r, s} -> 64 raw bytes r||s (what JWT ES256 expects). */
    public static function derToRaw(string $der): string
    {
        $pos = 2;
        if (ord($der[1]) & 0x80) {
            $pos += ord($der[1]) & 0x7f;
        }
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            if (ord($der[$pos]) !== 0x02) {
                throw new RuntimeException('Unexpected signature format.');
            }
            $len = ord($der[$pos + 1]);
            $int = ltrim(substr($der, $pos + 2, $len), "\0");
            $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $len;
        }
        return $out;
    }
}
