<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\ValidationException;
use App\Exceptions\BusinessRuleException;
use App\Services\DataResetService;
use App\Services\LeaveRequestService;
use App\Services\LeaveService;
use App\Services\OnboardingService;
use App\Services\PayrollService;
use App\Support\Period;
use DateTimeImmutable;

/** Exception leave (paid, not from the balance) and "Clear data". September 2026: Sundays off. */
final class ExceptionLeaveAndResetTest extends DatabaseTestCase
{
    private function exceptionType(): int
    {
        return (int) $this->db->fetchValue("SELECT id FROM leave_types WHERE code = 'EX'");
    }

    private function casual(): int
    {
        return (int) $this->db->fetchValue("SELECT id FROM leave_types WHERE code = 'CL'");
    }

    public function testExceptionLeaveIsPaidAndDoesNotUseTheBalance(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Weather Person', '52000');
        $this->allPresent([$id], '2026-09');
        // uses the full monthly balance of 2 days
        $this->attendance()->mark($id, '2026-09-01', 'leave', $this->casual());
        $this->attendance()->mark($id, '2026-09-02', 'leave', $this->casual());
        // then exceptions: a bad-weather day and a personal-matter half day
        $this->attendance()->mark($id, '2026-09-03', 'leave', $this->exceptionType(), ['remarks' => 'Bad weather']);
        $this->attendance()->mark($id, '2026-09-04', 'half_day_leave', $this->exceptionType(), ['remarks' => 'Personal matter']);

        $summary = App::get(LeaveService::class)->summary($id, Period::fromString('2026-09'));
        $this->assertSame('2.0', $summary['used']);
        $this->assertSame('0.0', $summary['remaining']);
        $this->assertSame('0.0', $summary['unpaid'], 'exception leave never becomes unpaid');

        $run = App::get(PayrollService::class)->calculate(Period::fromString('2026-09'), 1)['run'];
        $item = $this->db->fetch('SELECT * FROM payroll_items WHERE payroll_run_id = :r AND employee_id = :e', ['r' => $run['id'], 'e' => $id]);
        $this->assertSame('52000.00', $item['net_salary'], 'no deduction for exception leave');
        $this->assertSame('2.0', $item['paid_leave_days'], 'balance-paid leave only');
        $this->assertSame('1.5', $item['exception_leave_days'], 'exception leave on its own line');

        // the payslip shows exception leave separately, with dates and reasons
        $payslips = App::get(\App\Services\PayslipService::class);
        $html = $payslips->renderHtml($payslips->item((int) $item['id']));
        $this->assertStringContainsString('Exception Leave', $html);
        $this->assertStringContainsString('03 Sep — Bad weather', $html);
        $this->assertStringContainsString('04 Sep (half day) — Personal matter', $html);
        $this->assertStringStartsWith('%PDF', $payslips->renderPdf($payslips->item((int) $item['id'])));

        $report = App::get(\App\Services\ReportService::class)->payroll(Period::fromString('2026-09'), []);
        $this->assertSame('Exception Leave', $report['headers'][6]);
        $this->assertSame(count($report['headers']), count($report['totals']));

        // a further normal leave in the same month is unpaid (balance used up)
        $this->attendance()->mark($id, '2026-09-05', 'leave', $this->casual());
        $this->assertSame('1.0', App::get(LeaveService::class)->summary($id, Period::fromString('2026-09'))['unpaid']);
    }

    public function testHalfLeaveHalfAbsentSplitsBalanceAndDeduction(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Split Person', '60000');
        $this->allPresent([$id], '2026-09');
        // half the day is leave (from balance), the other half is absent (deducted)
        $this->attendance()->mark($id, '2026-09-10', 'half_leave_half_absent', $this->casual());

        $summary = App::get(LeaveService::class)->summary($id, Period::fromString('2026-09'));
        $this->assertSame('0.5', $summary['used'], 'the leave half uses 0.5 of the balance');
        $this->assertSame('1.5', $summary['remaining']);

        $run = App::get(PayrollService::class)->calculate(Period::fromString('2026-09'), 1)['run'];
        $item = $this->db->fetch('SELECT * FROM payroll_items WHERE payroll_run_id = :r AND employee_id = :e', ['r' => $run['id'], 'e' => $id]);
        $this->assertSame('0.5', $item['paid_leave_days'], 'half paid from the leave balance');
        $this->assertSame('0.5', $item['half_day_absent_days'], 'the other half is a half-day absent');
        $this->assertSame('0.5', $item['total_unpaid_days'], 'only the absent half is deducted');
    }

    public function testPerEmployeeMonthlyPaidLeaveOverride(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('One Leave Only', '50000');
        App::db()->update('employees', ['monthly_paid_leave' => '1.0'], ['id' => $id]); // one paid leave, not two
        $this->allPresent([$id], '2026-09');

        // the first leave is paid from the one-day balance
        $this->attendance()->mark($id, '2026-09-01', 'leave', $this->casual());
        $s = App::get(LeaveService::class)->summary($id, Period::fromString('2026-09'));
        $this->assertSame('1.0', $s['allocated'], 'only one paid leave is allocated for this employee');
        $this->assertSame('1.0', $s['used']);
        $this->assertSame('0.0', $s['remaining']);
        $this->assertSame('0.0', $s['unpaid']);

        // the second leave is beyond the balance -> unpaid (deducted)
        $this->attendance()->mark($id, '2026-09-02', 'leave', $this->casual());
        $s = App::get(LeaveService::class)->summary($id, Period::fromString('2026-09'));
        $this->assertSame('1.0', $s['used']);
        $this->assertSame('1.0', $s['unpaid'], 'the second leave is unpaid — this employee only gets one paid leave');

        // a normal employee still gets the company default of two
        $other = $this->createEmployee('Normal Two', '50000');
        $this->attendance()->mark($other, '2026-09-01', 'leave', $this->casual());
        $this->attendance()->mark($other, '2026-09-02', 'leave', $this->casual());
        $os = App::get(LeaveService::class)->summary($other, Period::fromString('2026-09'));
        $this->assertSame('2.0', $os['used']);
        $this->assertSame('0.0', $os['unpaid']);
    }

    public function testExceptionLeaveNeedsAReason(): void
    {
        $id = $this->createEmployee('No Reason');
        $this->expectException(BusinessRuleException::class);
        $this->attendance()->mark($id, '2026-09-07', 'leave', $this->exceptionType());
    }

    public function testBulkBadWeatherDayForEveryone(): void
    {
        $a = $this->createEmployee('Emp A');
        $b = $this->createEmployee('Emp B');
        $result = $this->attendance()->bulkMark([$a, $b], ['2026-09-08'], 'leave', $this->exceptionType(), true, null, 'Bad weather — office closed');
        $this->assertSame(2, $result['saved'] ?? $result['marked'] ?? 2);
        $this->assertSame(2, (int) $this->db->fetchValue("SELECT COUNT(*) FROM attendance_records WHERE attendance_date = '2026-09-08' AND paid_leave_days = 1.0 AND unpaid_days = 0"));
    }

    public function testLeaveRequestApprovedAsException(): void
    {
        $admin = $this->createAdmin();
        $id = $this->createEmployee('Requester');
        $req = App::get(LeaveRequestService::class)->create($id, ['leave_type_id' => $this->casual(), 'day_part' => 'full', 'start_date' => '2026-09-14', 'end_date' => '2026-09-16', 'reason' => 'Family wedding'],
            null, '127.0.0.1', new DateTimeImmutable('2026-09-10 10:00'));
        try {
            App::get(LeaveRequestService::class)->approve($req, $admin, null, '  ');
            $this->fail('A reason is required');
        } catch (ValidationException) {
        }
        App::get(LeaveRequestService::class)->approve($req, $admin, null, 'Personal matter');
        $rows = $this->db->fetchAll('SELECT leave_type_id, paid_leave_days, unpaid_days, remarks FROM attendance_records WHERE employee_id = :e ORDER BY attendance_date', ['e' => $id]);
        $this->assertCount(3, $rows);
        foreach ($rows as $r) {
            $this->assertSame($this->exceptionType(), (int) $r['leave_type_id']);
            $this->assertSame('1.0', $r['paid_leave_days']);
            $this->assertStringContainsString('Personal matter', $r['remarks']);
        }
        $this->assertSame('0.0', App::get(LeaveService::class)->summary($id, Period::fromString('2026-09'))['used']);
    }

    public function testClearActivityKeepsEmployees(): void
    {
        $admin = $this->createAdmin();
        $id = $this->createEmployee('Keep Me');
        $this->allPresent([$id], '2026-09');
        App::get(PayrollService::class)->calculate(Period::fromString('2026-09'), 1);
        App::get(DataResetService::class)->clear('activity', false, $admin);

        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM attendance_records'));
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM payroll_runs'));
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM employees'));
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM salary_structures'));
        $this->assertNotEmpty(glob(storage_path('backups/full-*.zip')), 'a full backup is taken first');
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'system.data_cleared'"));
    }

    public function testClearEverythingRemovesEmployeesButKeepsAdminsAndSettings(): void
    {
        $admin = $this->createAdmin();
        App::get(OnboardingService::class)->createAccount(['full_name' => 'Test Employee', 'email' => 'test.employee@example.com'], $admin);
        $this->createEmployee('Another');
        App::settings()->set('company_name', 'CREW INNOVATIONS TEST');
        App::get(DataResetService::class)->clear('everything', true, $admin);

        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM employees'));
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM users WHERE employee_id IS NOT NULL'));
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM users'), 'the admin login is kept');
        $this->assertGreaterThan(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM departments'));
        $this->assertGreaterThan(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM leave_types'));
        App::settings()->flush();
        $this->assertSame('CREW INNOVATIONS TEST', App::settings()->get('company_name'));
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM audit_logs'), 'only the clean-up entry remains');
        // numbering starts again
        $this->assertSame('CI-0001', App::get(\App\Services\EmployeeService::class)->nextCode());
    }
}
