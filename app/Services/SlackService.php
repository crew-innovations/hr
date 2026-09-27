<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Logger;

/**
 * Slack notifications. Messages are queued in slack_messages and delivered by
 * the scheduler, so a slow or unreachable Slack never delays a sign-in.
 *  - channel: Incoming Webhook URL (HR channel)
 *  - dm:      Bot token (chat:write) + the employee's Slack member ID
 */
class SlackService
{
    public function channelConfigured(): bool
    {
        return (string) App::settings()->get('slack_webhook_url', '') !== '';
    }

    public function dmConfigured(): bool
    {
        return (string) App::settings()->get('slack_bot_token', '') !== '';
    }

    public function toChannel(string $text): void
    {
        if ($this->channelConfigured()) {
            App::db()->insert('slack_messages', ['target' => 'channel', 'text' => mb_substr($text, 0, 3000)]);
        }
    }

    public function toEmployee(int $employeeId, string $text): void
    {
        if (!$this->dmConfigured()) {
            return;
        }
        $member = App::db()->fetchValue('SELECT slack_user_id FROM employees WHERE id = :id', ['id' => $employeeId]);
        if ($member && preg_match('/^[UW][A-Z0-9]{5,}$/', (string) $member)) {
            App::db()->insert('slack_messages', ['target' => 'dm', 'recipient' => $member, 'text' => mb_substr($text, 0, 3000)]);
        }
    }

    /** @return array{sent:int,failed:int} */
    public function process(int $limit = 20): array
    {
        $db = App::db();
        $rows = $db->fetchAll("SELECT * FROM slack_messages WHERE status = 'pending' OR (status = 'failed' AND attempts < 3 AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)) ORDER BY id LIMIT " . max(1, $limit));
        $sent = $failed = 0;
        foreach ($rows as $row) {
            try {
                $this->deliver($row['target'], $row['recipient'], $row['text']);
                $db->query("UPDATE slack_messages SET status = 'sent', sent_at = NOW(), attempts = attempts + 1, error = NULL WHERE id = :id", ['id' => $row['id']]);
                $sent++;
            } catch (\Throwable $e) {
                $db->query("UPDATE slack_messages SET status = 'failed', attempts = attempts + 1, error = :e WHERE id = :id", ['e' => mb_substr($e->getMessage(), 0, 255), 'id' => $row['id']]);
                $failed++;
            }
        }
        return compact('sent', 'failed');
    }

    /** Sends immediately (used by the settings test button). */
    public function deliver(string $target, ?string $recipient, string $text): void
    {
        if ($target === 'channel') {
            $url = (string) App::settings()->get('slack_webhook_url', '');
            if (!preg_match('#^https://hooks\.slack\.com/#', $url)) {
                throw new \RuntimeException('The Slack webhook URL must start with https://hooks.slack.com/');
            }
            $this->post($url, ['text' => $text], []);
            return;
        }
        $token = (string) App::settings()->get('slack_bot_token', '');
        if ($token === '') {
            throw new \RuntimeException('Slack bot token is not configured.');
        }
        $response = $this->post('https://slack.com/api/chat.postMessage', ['channel' => $recipient, 'text' => $text], ['Authorization: Bearer ' . $token]);
        $json = json_decode($response, true);
        if (!is_array($json) || empty($json['ok'])) {
            throw new \RuntimeException('Slack: ' . ($json['error'] ?? 'unexpected response'));
        }
    }

    /** @param list<string> $headers */
    private function post(string $url, array $payload, array $headers): string
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('PHP curl extension is required for Slack.');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json; charset=utf-8'], $headers),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($body === false || $status >= 400) {
            throw new \RuntimeException($error ?: "HTTP $status " . mb_substr((string) $body, 0, 100));
        }
        return (string) $body;
    }

    /** Error alert, at most one every 10 minutes. */
    public function systemError(string $message): void
    {
        try {
            if (!$this->channelConfigured() || !App::settings()->bool('slack_error_alerts')) {
                return;
            }
            if (!RateLimiter::hit('slack-error-alert', 1, 600)) {
                return;
            }
            $this->toChannel(':warning: *HR system error* on ' . rtrim((string) \App\Core\Config::get('app.url'), '/') . "\n" . mb_substr($message, 0, 300) . "\nDetails are in storage/logs.");
        } catch (\Throwable $e) {
            Logger::warning('Slack error alert failed', ['error' => $e->getMessage()]);
        }
    }
}
