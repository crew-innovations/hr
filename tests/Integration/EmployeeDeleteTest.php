<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Services\EmployeeService;
use App\Services\PayrollService;
use App\Support\Period;

/** Permanently deleting an employee and all their records (v1.13.1). */
final class EmployeeDeleteTest extends DatabaseTestCase
{
    public function testDeleteForeverRemovesEverythingAndKeepsOtherPayroll(): void
    {
        $admin = $this->createAdmin();
        App::settings()->set('weekend_days', '7');
        $gone = $this->createEmployee('Delete Me', '60000', '2025-01-01');
        $keep = $this->createEmployee('Keep Me', '50000', '2025-01-01');

        // give the deleted employee a login, attendance, payroll, advance, document
        $role = (int) $this->db->fetchValue("SELECT id FROM roles WHERE slug = 'employee'");
        $uid = $this->db->insert('users', ['role_id' => $role, 'employee_id' => $gone, 'name' => 'Delete Me', 'email' => 'del@staff.example.com', 'password_hash' => 'x']);
        $this->db->insert('notifications', ['user_id' => $uid, 'title' => 'Hi']);
        $this->db->insert('salary_advances', ['employee_id' => $gone, 'amount' => '10000', 'advance_date' => '2026-03-01', 'settlement_start' => '2026-03', 'installment_amount' => '5000', 'status' => 'active']);
        $this->allPresent([$gone, $keep], '2026-03');
        App::get(PayrollService::class)->calculate(Period::fromString('2026-03'), $admin);
        $runId = (int) $this->db->fetchValue('SELECT id FROM payroll_runs ORDER BY id DESC LIMIT 1');
        $before = (int) $this->db->fetchValue('SELECT employee_count FROM payroll_runs WHERE id = :r', ['r' => $runId]);
        $this->assertSame(2, $before);

        App::get(EmployeeService::class)->deleteForever($gone, $admin);

        // the employee and all their rows are gone
        $this->assertNull($this->db->fetch('SELECT id FROM employees WHERE id = :e', ['e' => $gone]));
        foreach (['attendance_records', 'salary_structures', 'salary_advances', 'payroll_items', 'users'] as $table) {
            $this->assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM $table WHERE employee_id = :e", ['e' => $gone]), "$table cleared");
        }
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = :u', ['u' => $uid]), 'login notifications gone');
        // the other employee is untouched and the run total was refreshed to 1
        $this->assertNotNull($this->db->fetch('SELECT id FROM employees WHERE id = :e', ['e' => $keep]));
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT employee_count FROM payroll_runs WHERE id = :r', ['r' => $runId]), 'run total refreshed');
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'employee.deleted_forever'"));
    }

    public function testDeletePermissionExistsForSuperAdmin(): void
    {
        $this->createAdmin();
        $this->assertTrue(App::auth()->can('employees.delete'), 'super admin can delete');
    }
}
