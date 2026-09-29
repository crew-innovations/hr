<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Logger;
use App\Core\ValidationException;
use App\Support\WebPush;

/**
 * Phone / browser push notifications (Web Push).
 *
 * Every in-app notification is also pushed to the user's subscribed devices. Messages are
 * queued in push_messages and sent right after the response has gone to the browser (or by
 * the scheduler), so a slow push service never delays anyone.
 */
class PushService
{
    /** Push services of Chrome/Android, Firefox, Safari/iPhone and Edge. Anything else is refused (no requests to arbitrary URLs). */
    private const ALLOWED_HOSTS = ['/(^|\.)googleapis\.com$/', '/(^|\.)push\.services\.mozilla\.com$/', '/(^|\.)push\.apple\.com$/', '/(^|\.)notify\.windows\.com$/'];
    private const MAX_ATTEMPTS = 3;

    private static bool $flushScheduled = false;

    /** Public VAPID key (base64url) the browser subscribes with; created once on first use. */
    public function publicKey(): string
    {
        $settings = App::settings();
        $public = (string) $settings->get('vapid_public_key', '');
        $private = (string) $settings->get('vapid_private_key', '');
        if ($public === '' || $private === '' || !str_contains($private, 'PRIVATE KEY')) {
            $keys = WebPush::generateKeys();
            $settings->set('vapid_private_key', $keys['private_pem']);
            $settings->set('vapid_public_key', $keys['public']);
            $public = $keys['public'];
        }
        return $public;
    }

    public function subscribe(int $userId, array $input, ?string $userAgent): void
    {
        $endpoint = (string) ($input['endpoint'] ?? '');
        $p256dh = (string) ($input['keys']['p256dh'] ?? $input['p256dh'] ?? '');
        $auth = (string) ($input['keys']['auth'] ?? $input['auth'] ?? '');
        $host = (string) parse_url($endpoint, PHP_URL_HOST);
        $allowed = false;
        foreach (self::ALLOWED_HOSTS as $pattern) {
            $allowed = $allowed || preg_match($pattern, $host) === 1;
        }
        if (!str_starts_with($endpoint, 'https://') || strlen($endpoint) > 1000 || !$allowed) {
            throw ValidationException::withMessage('endpoint', 'This browser\'s notification service (' . ($host ?: 'unknown') . ') is not supported. Please install and open Crew with Google Chrome (Android) or Safari (iPhone).');
        }
        try {
            if (strlen(WebPush::unb64($p256dh)) !== 65 || strlen(WebPush::unb64($auth)) !== 16) {
                throw new \RuntimeException('bad keys');
            }
        } catch (\RuntimeException) {
            throw ValidationException::withMessage('keys', 'Invalid notification keys.');
        }
        App::db()->query(
            'INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth, user_agent) VALUES (:u, :e, :h, :p, :a, :ua)
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth), user_agent = VALUES(user_agent), failures = 0',
            ['u' => $userId, 'e' => $endpoint, 'h' => hash('sha256', $endpoint), 'p' => $p256dh, 'a' => $auth, 'ua' => $userAgent === null ? null : mb_substr($userAgent, 0, 255)]
        );
    }

    public function unsubscribe(int $userId, string $endpoint): void
    {
        App::db()->query('DELETE FROM push_subscriptions WHERE user_id = :u AND endpoint_hash = :h', ['u' => $userId, 'h' => hash('sha256', $endpoint)]);
    }

    public function isSubscribed(int $userId): bool
    {
        return (bool) App::db()->fetchValue('SELECT 1 FROM push_subscriptions WHERE user_id = :u LIMIT 1', ['u' => $userId]);
    }

    /** Queues a push to all of a user's devices (no-op without a subscription). */
    public function queue(int $userId, string $title, ?string $body = null, ?string $url = null): void
    {
        if (!$this->isSubscribed($userId)) {
            return;
        }
        App::db()->insert('push_messages', [
            'user_id' => $userId,
            'title' => mb_substr($title, 0, 190),
            'body' => $body === null ? null : mb_substr($body, 0, 500),
            'url' => $url === null ? null : mb_substr($url, 0, 255),
        ]);
        $this->flushAfterResponse();
    }

    /** Sends queued pushes once the page has been delivered to the browser. */
    private function flushAfterResponse(): void
    {
        if (self::$flushScheduled || PHP_SAPI === 'cli') {
            return;
        }
        self::$flushScheduled = true;
        register_shutdown_function(function (): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
            try {
                $this->flush(20);
            } catch (\Throwable $e) {
                Logger::exception($e, ['context' => 'push flush']);
            }
        });
    }

    /**
     * Sends pending pushes. $transport (tests) replaces the HTTP call and returns the status code.
     *
     * @param (callable(string $endpoint, array $headers, string $body): int)|null $transport
     * @return int messages delivered to at least one device
     */
    public function flush(int $limit = 50, ?callable $transport = null): int
    {
        $db = App::db();
        $messages = $db->fetchAll("SELECT * FROM push_messages WHERE status = 'pending' ORDER BY id LIMIT " . max(1, $limit));
        if (!$messages) {
            return 0;
        }
        $publicKey = $this->publicKey();
        $privateKey = (string) App::settings()->get('vapid_private_key');
        $subject = 'mailto:' . (setting('mail_from_address') ?: 'hr@crewinnovations.tech');
        $transport ??= fn (string $endpoint, array $headers, string $body): int => $this->post($endpoint, $headers, $body);
        $delivered = 0;
        foreach ($messages as $m) {
            // claim it so a parallel run does not send it twice
            if ($db->query("UPDATE push_messages SET attempts = attempts + 1 WHERE id = :id AND status = 'pending' AND attempts = :a", ['id' => $m['id'], 'a' => $m['attempts']])->rowCount() !== 1) {
                continue;
            }
            $payload = json_encode(['title' => $m['title'], 'body' => (string) $m['body'], 'url' => url($m['url'] ?: '/notifications'), 'tag' => 'crew-' . $m['id']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $ok = false;
            $error = null;
            foreach ($db->fetchAll('SELECT * FROM push_subscriptions WHERE user_id = :u', ['u' => $m['user_id']]) as $sub) {
                try {
                    $body = WebPush::encrypt($payload, $sub['p256dh'], $sub['auth']);
                    $status = $transport($sub['endpoint'], [
                        'Authorization: ' . WebPush::vapidAuthorization($sub['endpoint'], $privateKey, $publicKey, $subject),
                        'Content-Encoding: aes128gcm',
                        'Content-Type: application/octet-stream',
                        'TTL: 86400',
                        'Urgency: high',
                    ], $body);
                } catch (\Throwable $e) {
                    $status = 0;
                    $error = $e->getMessage();
                }
                if ($status >= 200 && $status < 300) {
                    $ok = true;
                    $db->update('push_subscriptions', ['failures' => 0, 'last_success_at' => date('Y-m-d H:i:s')], ['id' => $sub['id']]);
                } elseif (in_array($status, [404, 410], true)) {
                    $db->delete('push_subscriptions', ['id' => $sub['id']]); // the phone unsubscribed / app removed
                } else {
                    $error ??= 'Push service answered ' . $status . ($this->lastAnswer !== '' ? ': ' . $this->lastAnswer : '');
                    $db->query('UPDATE push_subscriptions SET failures = failures + 1 WHERE id = :id', ['id' => $sub['id']]);
                }
            }
            if ($ok) {
                $delivered++;
                $db->update('push_messages', ['status' => 'sent', 'sent_at' => date('Y-m-d H:i:s'), 'error' => null], ['id' => $m['id']]);
            } elseif ((int) $m['attempts'] + 1 >= self::MAX_ATTEMPTS || !$this->isSubscribed((int) $m['user_id'])) {
                $db->update('push_messages', ['status' => 'failed', 'error' => mb_substr((string) ($error ?? 'No device'), 0, 255)], ['id' => $m['id']]);
            } else {
                $db->update('push_messages', ['error' => mb_substr((string) $error, 0, 255)], ['id' => $m['id']]);
            }
        }
        $db->query('DELETE FROM push_subscriptions WHERE failures >= 20');
        return $delivered;
    }

    /** @var string last answer of the push service (for the diagnostics) */
    private string $lastAnswer = '';

    /**
     * Sends a test straight away to every device of the user and reports what each push service answered.
     *
     * @return list<array{device:string,ok:bool,status:int,answer:string}>
     */
    public function sendTestNow(int $userId, ?callable $transport = null): array
    {
        $payload = json_encode(['title' => 'Notifications are working', 'body' => 'You will get alerts like this on this device.', 'url' => url('/notifications'), 'tag' => 'crew-test'], JSON_UNESCAPED_SLASHES);
        $publicKey = $this->publicKey();
        $privateKey = (string) App::settings()->get('vapid_private_key');
        $subject = 'mailto:' . (setting('mail_from_address') ?: 'hr@crewinnovations.tech');
        $transport ??= fn (string $endpoint, array $headers, string $body): int => $this->post($endpoint, $headers, $body);
        $results = [];
        foreach (App::db()->fetchAll('SELECT * FROM push_subscriptions WHERE user_id = :u ORDER BY id DESC', ['u' => $userId]) as $sub) {
            $this->lastAnswer = '';
            try {
                $status = $transport($sub['endpoint'], [
                    'Authorization: ' . WebPush::vapidAuthorization($sub['endpoint'], $privateKey, $publicKey, $subject),
                    'Content-Encoding: aes128gcm', 'Content-Type: application/octet-stream', 'TTL: 3600', 'Urgency: high',
                ], WebPush::encrypt((string) $payload, $sub['p256dh'], $sub['auth']));
            } catch (\Throwable $e) {
                $status = 0;
                $this->lastAnswer = $e->getMessage();
            }
            $ok = $status >= 200 && $status < 300;
            if ($ok) {
                App::db()->update('push_subscriptions', ['failures' => 0, 'last_success_at' => date('Y-m-d H:i:s')], ['id' => $sub['id']]);
            } elseif (in_array($status, [404, 410], true)) {
                App::db()->delete('push_subscriptions', ['id' => $sub['id']]);
            }
            $results[] = ['device' => self::deviceName((string) $sub['user_agent'], (string) $sub['endpoint']), 'ok' => $ok, 'status' => $status, 'answer' => $this->lastAnswer];
        }
        return $results;
    }

    /** "Android · Chrome"-style label for a subscription. */
    public static function deviceName(string $userAgent, string $endpoint): string
    {
        $os = match (true) {
            str_contains($userAgent, 'Android') => 'Android',
            (bool) preg_match('/iPhone|iPad/', $userAgent) => 'iPhone',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Mac OS') => 'Mac',
            default => 'Device',
        };
        $service = match (true) {
            str_contains($endpoint, 'googleapis.com') => 'Google',
            str_contains($endpoint, 'apple.com') => 'Apple',
            str_contains($endpoint, 'mozilla.com') => 'Firefox',
            str_contains($endpoint, 'windows.com') => 'Microsoft',
            default => 'other',
        };
        return "$os ($service push)";
    }

    /** @return array{checks:array<string,bool>,devices:int,users:int,recent:list<array<string,mixed>>} for the settings page */
    public function status(): array
    {
        $checks = [
            'OpenSSL with P-256 keys' => function_exists('openssl_pkey_derive') && defined('OPENSSL_KEYTYPE_EC'),
            'cURL (to reach the push services)' => function_exists('curl_init'),
            'Push keys created' => (string) App::settings()->get('vapid_public_key', '') !== '',
        ];
        return [
            'checks' => $checks,
            'devices' => (int) App::db()->fetchValue('SELECT COUNT(*) FROM push_subscriptions'),
            'users' => (int) App::db()->fetchValue('SELECT COUNT(DISTINCT user_id) FROM push_subscriptions'),
            'recent' => App::db()->fetchAll('SELECT m.*, u.name FROM push_messages m JOIN users u ON u.id = m.user_id ORDER BY m.id DESC LIMIT 8'),
        ];
    }

    private function post(string $endpoint, array $headers, string $body): int
    {
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => array_merge($headers, ['Content-Length: ' . strlen($body)]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $answer = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $this->lastAnswer = $status === 0 ? 'no connection: ' . curl_error($ch) : trim(mb_substr((string) $answer, 0, 200));
        curl_close($ch);
        return $status;
    }
}
