<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Exceptions\BusinessRuleException;
use App\Services\LeaveRequestService;
use App\Support\Period;
use DateTimeImmutable;

/** Two-level approval: team lead first, then HR. Gated by the team_approval_enabled setting. */
final class TeamApprovalTest extends DatabaseTestCase
{
    private function casual(): int
    {
        return (int) $this->db->fetchValue("SELECT id FROM leave_types WHERE code = 'CL'");
    }

    private function lead(string $name = 'Team Lead'): int
    {
        $id = $this->createEmployee($name, '70000', '2025-01-01');
        $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue("SELECT id FROM roles WHERE slug = 'super_admin'"),
            'name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)) . '@example.com',
            'password_hash' => password_hash('Passw0rd123', PASSWORD_DEFAULT), 'employee_id' => $id, 'status' => 'active',
        ]);
        return $id;
    }

    private function requestLeave(int $employeeId): int
    {
        return App::get(LeaveRequestService::class)->create(
            $employeeId,
            ['leave_type_id' => $this->casual(), 'day_part' => 'full', 'start_date' => '2026-09-14', 'end_date' => '2026-09-14', 'reason' => 'Family'],
            null, '127.0.0.1', new DateTimeImmutable('2026-09-10 09:00')
        );
    }

    private function reqRow(int $reqId): array
    {
        return $this->db->fetch('SELECT status, manager_status FROM leave_requests WHERE id = :id', ['id' => $reqId]);
    }

    public function testFeatureOffGoesStraightToHr(): void
    {
        $this->createAdmin();
        $emp = $this->createEmployee('Dev One', '50000');
        $this->db->update('employees', ['manager_id' => $this->lead()], ['id' => $emp]);
        // setting is off by default
        $req = $this->requestLeave($emp);
        $this->assertNull($this->reqRow($req)['manager_status'], 'no team-lead stage while the feature is off');
        App::get(LeaveRequestService::class)->approve($req, 1); // HR can act directly
        $this->assertSame('approved', $this->reqRow($req)['status']);
    }

    public function testTwoStepApproval(): void
    {
        $this->createAdmin();
        App::settings()->set('team_approval_enabled', '1');
        $lead = $this->lead('Dev Lead');
        $emp = $this->createEmployee('Dev Two', '50000', '2025-01-01', ['manager_id' => $lead]);
        $svc = App::get(LeaveRequestService::class);

        $req = $this->requestLeave($emp);
        $this->assertSame('pending', $this->reqRow($req)['manager_status'], 'waits on the team lead first');
        $this->assertTrue($svc->isManager($lead));

        // HR cannot act until the lead approves
        try {
            $svc->approve($req, 1);
            $this->fail('HR must wait for the team lead');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('team lead', $e->getMessage());
        }

        // a different employee cannot approve it
        $other = $this->lead('Not The Lead');
        try {
            $svc->managerApprove($req, $other);
            $this->fail('only the real team lead may approve');
        } catch (BusinessRuleException) {
        }

        // the lead approves -> now HR can finalise
        $svc->managerApprove($req, $lead);
        $this->assertSame('approved', $this->reqRow($req)['manager_status']);
        $this->assertSame('pending', $this->reqRow($req)['status'], 'the employee still sees only Pending');
        $svc->approve($req, 1);
        $this->assertSame('approved', $this->reqRow($req)['status']);
    }

    public function testManagerRejectIsFinal(): void
    {
        $this->createAdmin();
        App::settings()->set('team_approval_enabled', '1');
        $lead = $this->lead('Reject Lead');
        $emp = $this->createEmployee('Dev Three', '50000', '2025-01-01', ['manager_id' => $lead]);
        $svc = App::get(LeaveRequestService::class);

        $req = $this->requestLeave($emp);
        $svc->managerReject($req, $lead, 'Too busy that week');
        $row = $this->reqRow($req);
        $this->assertSame('rejected', $row['manager_status']);
        $this->assertSame('rejected', $row['status'], 'a team-lead rejection is final');
    }

    public function testHrCanRejectAfterManagerApproves(): void
    {
        $this->createAdmin();
        App::settings()->set('team_approval_enabled', '1');
        $lead = $this->lead('Approve Lead');
        $emp = $this->createEmployee('Dev Four', '50000', '2025-01-01', ['manager_id' => $lead]);
        $svc = App::get(LeaveRequestService::class);

        $req = $this->requestLeave($emp);
        $svc->managerApprove($req, $lead);
        $svc->reject($req, 1, 'Not enough cover');
        $this->assertSame('rejected', $this->reqRow($req)['status']);
    }

    public function testEmployeeWithoutManagerGoesToHr(): void
    {
        $this->createAdmin();
        App::settings()->set('team_approval_enabled', '1');
        $emp = $this->createEmployee('No Lead', '50000'); // manager_id NULL
        $req = $this->requestLeave($emp);
        $this->assertNull($this->reqRow($req)['manager_status']);
        App::get(LeaveRequestService::class)->approve($req, 1);
        $this->assertSame('approved', $this->reqRow($req)['status']);
    }
}
