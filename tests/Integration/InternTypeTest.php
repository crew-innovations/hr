<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Services\EmployeeService;

/** Paid / unpaid interns: only unpaid interns lose the salary-slip module. */
final class InternTypeTest extends DatabaseTestCase
{
    public function testUnpaidInternIsDetectedAndOthersUnaffected(): void
    {
        $this->createAdmin();
        $paid = $this->createEmployee('Paid Intern', '20000', '2026-09-01', ['employment_type' => 'intern']);
        $unpaid = $this->createEmployee('Unpaid Intern', '15000', '2026-09-01');
        $staff = $this->createEmployee('Staff', '60000', '2026-09-01');
        $row = $this->db->fetch('SELECT * FROM employees WHERE id = :id', ['id' => $unpaid]);
        $before = (int) $this->db->fetchValue('SELECT COUNT(*) FROM notifications');
        App::get(EmployeeService::class)->update($unpaid, ['employment_type' => 'intern_unpaid'] + $row, null);

        $this->assertSame('intern_unpaid', $this->db->fetchValue('SELECT employment_type FROM employees WHERE id = :id', ['id' => $unpaid]));
        $this->assertTrue(is_unpaid_intern($unpaid));
        $this->assertFalse(is_unpaid_intern($paid));
        $this->assertFalse(is_unpaid_intern($staff));
        $this->assertSame($before, (int) $this->db->fetchValue('SELECT COUNT(*) FROM notifications'), 'changing intern type sends no notification');
        $this->assertSame('Unpaid Intern', human_label('intern_unpaid'));
        $this->assertSame('Paid Intern', human_label('intern'));
    }
}
