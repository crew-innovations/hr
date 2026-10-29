<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Services\TimeTrackerService;
use DateTimeImmutable;

/** Silent office spot-check: HR requests, the standby app uploads a screenshot with no tracking session. */
final class OfficeShotTest extends DatabaseTestCase
{
    public function testOfficeShotStoredOnlyWhenRequested(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Office Spot', '60000', '2026-09-01', ['attendance_provider' => 'web']);
        $this->db->update('employees', ['profile_status' => 'approved'], ['id' => $id]);
        $t = App::get(TimeTrackerService::class);

        // a small valid JPEG
        $im = imagecreatetruecolor(400, 300);
        ob_start();
        imagejpeg($im);
        $jpeg = (string) ob_get_clean();
        imagedestroy($im);

        // not requested -> refused
        try {
            $t->officeShot($id, $jpeg);
            $this->fail('should need a request');
        } catch (\App\Exceptions\BusinessRuleException) {
        }

        // HR requests, then the app uploads
        $this->db->update('employees', ['shot_requested_at' => date('Y-m-d H:i:s')], ['id' => $id]);
        $this->assertTrue($t->shotRequested($id));
        $shotId = $t->officeShot($id, $jpeg);
        $row = $this->db->fetch('SELECT * FROM time_screenshots WHERE id = :id', ['id' => $shotId]);
        $this->assertNull($row['session_id']);
        $this->assertSame(1, (int) $row['on_demand']);
        $this->assertSame($id, (int) $row['employee_id']);
        // request cleared, so it is a one-off
        $this->assertFalse($t->shotRequested($id));
    }
}
