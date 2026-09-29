<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\WebPush;
use PHPUnit\Framework\TestCase;

final class WebPushTest extends TestCase
{
    /** The worked example of RFC 8291 section 5 (fixed keys and salt). */
    public function testEncryptionMatchesTheRfc8291Example(): void
    {
        $asPrivate = WebPush::unb64('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw');
        $asPublic = WebPush::unb64('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8');
        $body = WebPush::encrypt(
            'When I grow up, I want to be a watermelon',
            'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4',
            'BTBZMqHH6r4Tts7J_aSIgg',
            WebPush::privatePem($asPrivate, $asPublic),
            WebPush::unb64('DGv6ra1nlYgDCS1FRnbzlw')
        );
        $this->assertSame(
            'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN',
            WebPush::b64($body)
        );
    }

    public function testVapidTokenIsAValidEs256Signature(): void
    {
        $keys = WebPush::generateKeys();
        $this->assertSame(65, strlen(WebPush::unb64($keys['public'])));
        $header = WebPush::vapidAuthorization('https://fcm.googleapis.com/fcm/send/abc123', $keys['private_pem'], $keys['public'], 'mailto:hr@example.com', 2000000000);
        $this->assertMatchesRegularExpression('/^vapid t=[\w-]+\.[\w-]+\.[\w-]+, k=[\w-]+$/', $header);
        preg_match('/t=([\w-]+)\.([\w-]+)\.([\w-]+)/', $header, $m);
        $claims = json_decode(WebPush::unb64($m[2]), true);
        $this->assertSame(['aud' => 'https://fcm.googleapis.com', 'exp' => 2000000000, 'sub' => 'mailto:hr@example.com'], $claims);
        // raw r||s back to DER and verify with the public key
        $raw = WebPush::unb64($m[3]);
        $this->assertSame(64, strlen($raw));
        $int = fn (string $x) => ($x = ltrim($x, "\0")) !== '' && ord($x[0]) > 0x7f ? "\0" . $x : ($x === '' ? "\0" : $x);
        $r = $int(substr($raw, 0, 32));
        $s = $int(substr($raw, 32));
        $seq = "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($s)) . $s;
        $der = "\x30" . chr(strlen($seq)) . $seq;
        $this->assertSame(1, openssl_verify($m[1] . '.' . $m[2], $der, WebPush::publicPem(WebPush::unb64($keys['public'])), OPENSSL_ALGO_SHA256));
    }

    public function testEncryptedMessageDecryptsWithTheBrowserKey(): void
    {
        // act as the browser: own key pair + auth secret, then decrypt what the server sent
        $ua = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $uaPublic = WebPush::publicPoint($ua);
        $auth = random_bytes(16);
        $body = WebPush::encrypt('{"title":"Hello"}', WebPush::b64($uaPublic), WebPush::b64($auth));

        $salt = substr($body, 0, 16);
        $idLen = ord($body[20]);
        $asPublic = substr($body, 21, $idLen);
        $cipher = substr($body, 21 + $idLen);
        $shared = openssl_pkey_derive(openssl_pkey_get_public(WebPush::publicPem($asPublic)), $ua, 32);
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPublic . $asPublic, $auth);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $plain = openssl_decrypt(substr($cipher, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($cipher, -16));
        $this->assertSame("{\"title\":\"Hello\"}\x02", $plain);
    }
}
