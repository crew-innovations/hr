<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Services\AttendanceService;

/** Audit entries must name the real actor, not whoever's web request happened to run the change. */
final class AuditAttributionTest extends DatabaseTestCase
{
    private function portalUser(int $employeeId, string $name, string $email): int
    {
        return (int) $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue("SELECT id FROM roles WHERE slug = 'super_admin'"),
            'name' => $name, 'email' => $email,
            'password_hash' => password_hash('Passw0rd123', PASSWORD_DEFAULT), 'employee_id' => $employeeId, 'status' => 'active',
        ]);
    }

    public function testSchedulerChangesAreAttributedToSystem(): void
    {
        $this->createAdmin();
        $emp = $this->createEmployee('Night Owl', '40000');
        $empUser = $this->portalUser($emp, 'Night Owl', 'owl@example.com');
        // the "poor man's cron" runs inside this logged-in employee's web request
        App::auth()->actingAs($empUser);

        App::audit()->asSystem(fn () => App::get(AttendanceService::class)->mark($emp, '2026-09-28', 'absent', null, ['remarks' => 'No sign-in'], 'auto', null));
        $row = $this->db->fetch("SELECT * FROM audit_logs WHERE action = 'attendance.created' ORDER BY id DESC LIMIT 1");
        $this->assertSame('system', $row['user_name'], 'the scheduler, not the employee, marked the absence');
        $this->assertNull($row['user_id']);

        // a real action by that employee is still attributed to them
        App::get(AttendanceService::class)->mark($emp, '2026-09-29', 'present', null, [], 'manual', null);
        $row = $this->db->fetch("SELECT * FROM audit_logs WHERE entity_type = 'attendance' ORDER BY id DESC LIMIT 1");
        $this->assertSame($empUser, (int) $row['user_id']);
    }

    public function testExplicitActorNameIsResolvedNotTheSessionUser(): void
    {
        $this->createAdmin(); // the logged-in session is the admin
        $emp = $this->createEmployee('Some Body', '40000');
        $hr = $this->portalUser($this->createEmployee('HR Person', '40000'), 'HR Manager', 'hr@example.com');

        // the admin's request performs a change on behalf of HR -> HR is credited, not the admin
        App::get(AttendanceService::class)->mark($emp, '2026-09-28', 'present', null, [], 'manual', $hr);
        $row = $this->db->fetch("SELECT * FROM audit_logs WHERE entity_type = 'attendance' AND entity_id = (SELECT id FROM attendance_records WHERE employee_id = :e AND attendance_date = '2026-09-28') ORDER BY id DESC LIMIT 1", ['e' => $emp]);
        $this->assertSame('HR Manager', $row['user_name']);
        $this->assertSame($hr, (int) $row['user_id']);
    }
}
