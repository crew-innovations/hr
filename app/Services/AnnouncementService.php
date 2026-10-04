<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Validator;
use App\Exceptions\BusinessRuleException;

/**
 * Company announcements (notice board). HR posts a message; every active
 * employee (optionally only office or only remote staff) gets a phone push and
 * an in-app notification, and sees it on the portal home and the Notices page.
 */
final class AnnouncementService
{
    /** HR posts an announcement and notifies the chosen employees. @return int new announcement id */
    public function create(array $input, ?int $userId): int
    {
        $data = Validator::validate($input, [
            'title' => 'required|max:190',
            'body' => 'required|max:5000',
            'audience' => 'required|in:all,office,remote',
            'expires_at' => 'nullable|date',
        ]);
        $pinned = !empty($input['pinned']) ? 1 : 0;
        $notify = empty($input['silent']);
        $id = App::db()->insert('announcements', [
            'title' => $data['title'],
            'body' => $data['body'],
            'audience' => $data['audience'],
            'pinned' => $pinned,
            'published_at' => date('Y-m-d H:i:s'),
            'expires_at' => $data['expires_at'] ?: null,
            'created_by' => $userId,
        ]);
        App::audit()->log('announcement.posted', 'announcement', $id, $data['title'], null, $data + ['pinned' => $pinned], $userId);
        if ($notify) {
            $this->notify((int) $id, $data['title'], $data['body'], $data['audience']);
        }
        return (int) $id;
    }

    private function notify(int $id, string $title, string $body, string $audience): void
    {
        $where = match ($audience) {
            'office' => "AND e.attendance_provider <> 'remote'",
            'remote' => "AND e.attendance_provider = 'remote'",
            default => '',
        };
        $ids = App::db()->fetchColumn(
            "SELECT u.id FROM users u JOIN employees e ON e.id = u.employee_id
             WHERE u.status = 'active' AND u.deleted_at IS NULL AND e.deleted_at IS NULL AND e.status = 'active' $where"
        );
        $notify = App::get(NotifyService::class);
        $preview = mb_substr(trim(preg_replace('/\s+/', ' ', $body)), 0, 180);
        foreach ($ids as $uid) {
            $notify->toUser((int) $uid, '📢 ' . $title, $preview, '/portal/notices', false);
        }
    }

    /** Announcements live now for an employee (not deleted, published, not expired, right audience). @return list<array<string,mixed>> */
    public function forEmployee(array $employee, bool $pinnedOnly = false): array
    {
        $aud = ($employee['attendance_provider'] ?? '') === 'remote' ? 'remote' : 'office';
        $sql = "SELECT * FROM announcements WHERE deleted_at IS NULL AND published_at <= NOW()
                AND (expires_at IS NULL OR expires_at >= CURDATE()) AND audience IN ('all', :aud)"
            . ($pinnedOnly ? ' AND pinned = 1' : '')
            . ' ORDER BY pinned DESC, published_at DESC LIMIT 50';
        return App::db()->fetchAll($sql, ['aud' => $aud]);
    }

    /** @return list<array<string,mixed>> all announcements for the HR list */
    public function all(): array
    {
        return App::db()->fetchAll(
            "SELECT a.*, u.name AS author FROM announcements a LEFT JOIN users u ON u.id = a.created_by
             WHERE a.deleted_at IS NULL ORDER BY a.pinned DESC, a.published_at DESC LIMIT 200"
        );
    }

    public function find(int $id): array
    {
        return App::db()->fetch('SELECT * FROM announcements WHERE id = :id AND deleted_at IS NULL', ['id' => $id])
            ?? throw new BusinessRuleException('Announcement not found.');
    }

    public function delete(int $id, ?int $userId): void
    {
        $a = $this->find($id);
        App::db()->update('announcements', ['deleted_at' => date('Y-m-d H:i:s')], ['id' => $id]);
        App::audit()->log('announcement.deleted', 'announcement', $id, $a['title'], null, null, $userId);
    }

    public function togglePin(int $id, ?int $userId): bool
    {
        $a = $this->find($id);
        $pinned = $a['pinned'] ? 0 : 1;
        App::db()->update('announcements', ['pinned' => $pinned], ['id' => $id]);
        App::audit()->log('announcement.pin', 'announcement', $id, $a['title'] . ($pinned ? ' pinned' : ' unpinned'), null, null, $userId);
        return (bool) $pinned;
    }
}
