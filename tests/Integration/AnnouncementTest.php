<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Services\AnnouncementService;

/** Company announcements / notice board (v1.11). */
final class AnnouncementTest extends DatabaseTestCase
{
    private function employee(string $name, string $provider = 'web'): array
    {
        $id = $this->createEmployee($name, '40000', '2025-01-01', ['attendance_provider' => $provider]);
        $role = (int) $this->db->fetchValue("SELECT id FROM roles WHERE slug = 'employee'");
        $uid = $this->db->insert('users', ['role_id' => $role, 'employee_id' => $id, 'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)) . '@staff.example.com', 'password_hash' => 'x']);
        return ['employee_id' => $id, 'user_id' => $uid, 'attendance_provider' => $provider,
                'id' => $id, 'status' => 'active'];
    }

    public function testPostingNotifiesTheRightAudienceAndShowsOnTheBoard(): void
    {
        $this->createAdmin();
        $svc = App::get(AnnouncementService::class);
        $office = $this->employee('Office One', 'web');
        $remote = $this->employee('Remote One', 'remote');
        $notes = fn (int $uid) => (int) $this->db->fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = :u', ['u' => $uid]);

        $id = $svc->create(['title' => 'Eid holidays', 'body' => 'Office closed Mon–Wed.', 'audience' => 'all'], 1);
        $this->assertSame(1, $notes($office['user_id']));
        $this->assertSame(1, $notes($remote['user_id']));
        $this->assertSame('📢 Eid holidays', $this->db->fetchValue('SELECT title FROM notifications WHERE user_id = :u ORDER BY id DESC LIMIT 1', ['u' => $office['user_id']]));

        // office-only announcement reaches office staff only
        $svc->create(['title' => 'Office WiFi down', 'body' => 'Use mobile data.', 'audience' => 'office'], 1);
        $this->assertSame(2, $notes($office['user_id']));
        $this->assertSame(1, $notes($remote['user_id']));

        // remote worker sees the all + remote ones, not the office-only one
        $svc->create(['title' => 'Tracker tip', 'body' => 'Keep the tab open.', 'audience' => 'remote'], 1);
        $forRemote = array_column($svc->forEmployee($remote), 'title');
        $this->assertContains('Eid holidays', $forRemote);
        $this->assertContains('Tracker tip', $forRemote);
        $this->assertNotContains('Office WiFi down', $forRemote);

        // silent post: no notifications, still on the board
        $before = $notes($office['user_id']);
        $svc->create(['title' => 'Quiet note', 'body' => 'FYI only.', 'audience' => 'all', 'silent' => '1'], 1);
        $this->assertSame($before, $notes($office['user_id']));
        $this->assertContains('Quiet note', array_column($svc->forEmployee($office), 'title'));

        // pin sorts to the top; expired and deleted drop off
        $svc->togglePin($id, 1);
        $this->assertSame('Eid holidays', $svc->forEmployee($office)[0]['title']);
        $this->db->update('announcements', ['expires_at' => date('Y-m-d', strtotime('-1 day'))], ['id' => $id]);
        $this->assertNotContains('Eid holidays', array_column($svc->forEmployee($office), 'title'));
        $live = $svc->forEmployee($office);
        $svc->delete((int) $live[0]['id'], 1);
        $this->assertCount(count($live) - 1, $svc->forEmployee($office));
    }
}
