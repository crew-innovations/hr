<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Database;

/**
 * In-app notifications (header bell), pushed to the user's phone when push is turned
 * on, with an optional email copy. Emails are
 * queued in email_logs and delivered by the email queue (cron / web scheduler),
 * so a slow or failing SMTP server never blocks the user's request.
 */
class NotifyService
{
    public function toUser(int $userId, string $title, ?string $body = null, ?string $url = null, bool $email = false): void
    {
        App::db()->insert('notifications', [
            'user_id' => $userId,
            'title' => mb_substr($title, 0, 190),
            'body' => $body === null ? null : mb_substr($body, 0, 500),
            'url' => $url,
        ]);
        App::get(PushService::class)->queue($userId, $title, $body, $url); // phone / browser push, if turned on
        if ($email) {
            $user = App::db()->fetch("SELECT name, email FROM users WHERE id = :id AND status = 'active'", ['id' => $userId]);
            if ($user !== null) {
                $this->queueEmail($user['email'], $user['name'], $title, trim(($body ?? '') . ($url ? "\n\nOpen: " . $this->absoluteUrl($url) : '')));
            }
        }
    }

    /** Notifies the portal login linked to an employee (if any). */
    public function toEmployee(int $employeeId, string $title, ?string $body = null, ?string $url = null, bool $email = true): void
    {
        $userId = App::db()->fetchValue("SELECT id FROM users WHERE employee_id = :e AND status = 'active' AND deleted_at IS NULL", ['e' => $employeeId]);
        if ($userId) {
            $this->toUser((int) $userId, $title, $body, $url, $email);
        }
    }

    /** Notifies every active user holding a permission (Super Admins included). */
    public function toPermission(string $permission, string $title, ?string $body = null, ?string $url = null, bool $email = false): void
    {
        $ids = App::db()->fetchColumn(
            "SELECT DISTINCT u.id FROM users u JOIN roles r ON r.id = u.role_id
             LEFT JOIN role_permissions rp ON rp.role_id = r.id LEFT JOIN permissions p ON p.id = rp.permission_id
             WHERE u.status = 'active' AND u.deleted_at IS NULL AND (r.slug = 'super_admin' OR p.slug = :p)",
            ['p' => $permission]
        );
        foreach ($ids as $id) {
            $this->toUser((int) $id, $title, $body, $url, $email);
        }
    }

    public function queueEmail(string $to, ?string $name, string $subject, string $body): void
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        App::db()->insert('email_logs', [
            'to_email' => $to,
            'to_name' => $name,
            'subject' => mb_substr($subject, 0, 255),
            'body' => $body,
            'status' => 'pending',
        ]);
    }

    /** @return list<array<string,mixed>> */
    public function latest(int $userId, int $limit = 10): array
    {
        return App::db()->fetchAll('SELECT * FROM notifications WHERE user_id = :u ORDER BY id DESC LIMIT ' . max(1, $limit), ['u' => $userId]);
    }

    public function unreadCount(int $userId): int
    {
        return (int) App::db()->fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = :u AND read_at IS NULL', ['u' => $userId]);
    }

    public function markRead(int $userId, ?int $id = null): void
    {
        $sql = 'UPDATE notifications SET read_at = NOW() WHERE user_id = :u AND read_at IS NULL';
        $params = ['u' => $userId];
        if ($id !== null) {
            $sql .= ' AND id = :id';
            $params['id'] = $id;
        }
        App::db()->query($sql, $params);
    }

    public function absoluteUrl(string $path): string
    {
        return rtrim((string) \App\Core\Config::get('app.url'), '/') . '/' . ltrim($path, '/');
    }
}
