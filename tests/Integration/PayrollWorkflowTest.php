<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\PayrollLockedException;
use App\Services\AdvanceService;
use App\Services\EmailQueueService;
use App\Services\LeaveService;
use App\Services\PayrollService;
use App\Services\PayslipService;
use App\Services\SalaryService;
use App\Support\Period;

final class PayrollWorkflowTest extends DatabaseTestCase
{
    private function payroll(): PayrollService
    {
        return App::get(PayrollService::class);
    }

    private function finalize(string $period): array
    {
        $run = $this->payroll()->calculate(Period::fromString($period), 1)['run'];
        foreach (['reviewed', 'approved', 'finalized'] as $status) {
            $run = $this->payroll()->transition((int) $run['id'], $status, 1);
        }
        return $run;
    }

    private function item(string $period, int $employeeId): array
    {
        return $this->db->fetch(
            'SELECT i.* FROM payroll_items i JOIN payroll_runs r ON r.id = i.payroll_run_id WHERE r.period = :p AND i.employee_id = :e',
            ['p' => $period, 'e' => $employeeId]
        );
    }

    public function testReferencePayslipTwoPaidTwoUnpaidLeaves(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Usama Asghar');
        $this->allPresent([$id], '2026-08');
        foreach (['2026-08-10', '2026-08-11', '2026-08-12', '2026-08-13'] as $d) {
            $this->attendance()->mark($id, $d, 'leave');
        }
        $this->payroll()->calculate(Period::fromString('2026-08'), 1);
        $item = $this->item('2026-08', $id);
        $this->assertSame('2.0', $item['paid_leave_days']);
        $this->assertSame('2.0', $item['unpaid_leave_days']);
        $this->assertSame('3076.92', $item['unpaid_leave_deduction']);
        $this->assertSame('36923.08', $item['net_salary']);
        $this->assertSame('24.0', $item['days_paid']);
    }

    public function testInsufficientBalanceSplitsLeaveThroughAttendanceService(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Ali');
        $this->attendance()->mark($id, '2026-09-01', 'leave');           // 1.0 paid -> 1.0 left
        $this->attendance()->mark($id, '2026-09-02', 'half_day_leave');  // 0.5 paid -> 0.5 left
        $r = $this->attendance()->mark($id, '2026-09-03', 'leave');      // 0.5 paid + 0.5 unpaid
        $this->assertSame('0.5', $r['paid_leave_days']);
        $this->assertSame('0.5', $r['unpaid_days']);
        $summary = App::get(LeaveService::class)->summary($id, Period::fromString('2026-09'));
        $this->assertSame('0.0', $summary['remaining']);
    }

    public function testHalfDayAbsentAndHalfDayLeaveAreDifferent(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Sara');
        $hda = $this->attendance()->mark($id, '2026-09-01', 'half_day_absent');
        $hdl = $this->attendance()->mark($id, '2026-09-02', 'half_day_leave');
        $this->assertSame(['0.0', '0.5'], [$hda['paid_leave_days'], $hda['unpaid_days']]);
        $this->assertSame(['0.5', '0.0'], [$hdl['paid_leave_days'], $hdl['unpaid_days']]);
        $this->assertSame('1.5', App::get(LeaveService::class)->summary($id, Period::fromString('2026-09'))['remaining']);
    }

    public function testEditingEarlierLeaveRebalancesLaterRecords(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Omar');
        $this->attendance()->mark($id, '2026-09-10', 'leave');
        $this->attendance()->mark($id, '2026-09-11', 'leave');
        $third = $this->attendance()->mark($id, '2026-09-12', 'leave');
        $this->assertSame('1.0', $third['unpaid_days']);
        // removing the first leave frees balance for the third one
        $this->attendance()->clear($id, '2026-09-10');
        $third = $this->db->fetch("SELECT * FROM attendance_records WHERE employee_id = :e AND attendance_date = '2026-09-12'", ['e' => $id]);
        $this->assertSame('1.0', $third['paid_leave_days']);
        $this->assertSame('0.0', $third['unpaid_days']);
    }

    public function testSpec8AdvanceSettledInFullOnFinalize(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Bilal', '50000');
        $advanceId = App::get(AdvanceService::class)->create(['employee_id' => $id, 'amount' => '10000', 'advance_date' => '2026-08-20', 'settlement_start' => '2026-09'], 1);
        $this->allPresent([$id], '2026-09');
        $this->finalize('2026-09');
        $item = $this->item('2026-09', $id);
        $this->assertSame('50000.00', $item['gross_earnings']);
        $this->assertSame('10000.00', $item['advance_deduction']);
        $this->assertSame('40000.00', $item['net_salary']);
        $advance = App::get(AdvanceService::class)->find($advanceId);
        $this->assertSame('0.00', $advance['remaining']);
        $this->assertSame('settled', $advance['status']);
    }

    public function testSpec9AdvanceInstallments(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Hamza', '50000');
        $advanceId = App::get(AdvanceService::class)->create(['employee_id' => $id, 'amount' => '20000', 'advance_date' => '2026-07-20', 'settlement_start' => '2026-08', 'installment_amount' => '10000'], 1);
        $this->allPresent([$id], '2026-08');
        $this->finalize('2026-08');
        $this->assertSame('10000.00', App::get(AdvanceService::class)->find($advanceId)['remaining']);
        $this->allPresent([$id], '2026-09');
        $this->finalize('2026-09');
        $advance = App::get(AdvanceService::class)->find($advanceId);
        $this->assertSame('0.00', $advance['remaining']);
        $this->assertCount(2, App::get(AdvanceService::class)->settlements($advanceId));
    }

    public function testSpec10FinalizedPayrollCannotBeSilentlyModified(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Usama');
        $this->allPresent([$id], '2026-08');
        $run = $this->finalize('2026-08');
        $before = $this->item('2026-08', $id);

        try {
            $this->attendance()->mark($id, '2026-08-10', 'absent');
            $this->fail('Attendance change in a finalized month must be refused.');
        } catch (PayrollLockedException $e) {
            $this->assertStringContainsString('already been finalized', $e->getMessage());
        }
        $this->expectExceptionOnRecalculate();
        $after = $this->item('2026-08', $id);
        $this->assertSame($before['net_salary'], $after['net_salary']);
        $this->assertSame('present', $this->db->fetchValue("SELECT status FROM attendance_records WHERE employee_id = :e AND attendance_date = '2026-08-10'", ['e' => $id]));

        // Authorised reopen -> change -> recalculate
        $this->payroll()->reopen((int) $run['id'], 'Correct attendance', 1);
        $this->attendance()->mark($id, '2026-08-10', 'absent');
        $this->payroll()->calculate(Period::fromString('2026-08'), 1);
        $this->assertSame('38461.54', $this->item('2026-08', $id)['net_salary']);
        $this->assertGreaterThan(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'payroll.reopened'"));
    }

    private function expectExceptionOnRecalculate(): void
    {
        try {
            $this->payroll()->calculate(Period::fromString('2026-08'), 1);
            $this->fail('Recalculating a finalized payroll must be refused.');
        } catch (PayrollLockedException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testChangesAfterCalculationRequireRecalculation(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Ayesha');
        $this->allPresent([$id], '2026-08');
        $run = $this->payroll()->calculate(Period::fromString('2026-08'), 1)['run'];
        $this->attendance()->mark($id, '2026-08-10', 'absent');
        $this->assertSame(1, (int) $this->payroll()->runById((int) $run['id'])['needs_recalculation']);
        $this->expectException(BusinessRuleException::class);
        $this->payroll()->transition((int) $run['id'], 'reviewed', 1);
    }

    public function testSalaryHistoryPreservesOldPayslip(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Fatima', '40000');
        $this->allPresent([$id], '2026-08');
        $this->finalize('2026-08');
        App::get(SalaryService::class)->change($id, ['basic_salary' => '50000'], '2026-09-01', 'Increment', 1);
        $this->allPresent([$id], '2026-09');
        $this->payroll()->calculate(Period::fromString('2026-09'), 1);
        $this->assertSame('40000.00', $this->item('2026-08', $id)['basic_salary']);
        $this->assertSame('50000.00', $this->item('2026-09', $id)['basic_salary']);
        $this->assertCount(2, App::get(SalaryService::class)->history($id));
    }

    public function testFailedCalculationLeavesNoPartialPayroll(): void
    {
        $this->createAdmin();
        $ok = $this->createEmployee('Good');
        $bad = $this->createEmployee('Broken');
        $this->db->query("UPDATE salary_structures SET basic_salary = -1 WHERE employee_id = :e", ['e' => $bad]);
        try {
            $this->payroll()->calculate(Period::fromString('2026-08'), 1);
            $this->fail('Expected failure');
        } catch (\InvalidArgumentException) {
        }
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM payroll_runs'));
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM payroll_items'));
        unset($ok);
    }

    public function testMidMonthJoinerIsProrated(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('New Joiner', '26000', '2026-09-15');
        $this->allPresent([$id], '2026-09');
        $this->payroll()->calculate(Period::fromString('2026-09'), 1);
        $item = $this->item('2026-09', $id);
        // Sep 1-14 2026 has 12 working days (Sundays off) -> 12 x 1,000 deducted
        $this->assertSame('12.0', $item['not_employed_days']);
        $this->assertSame('14000.00', $item['net_salary']);
    }

    public function testPayslipGenerationAndEmailQueue(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Usama Asghar');
        $this->allPresent([$id], '2026-08');
        $run = $this->finalize('2026-08');
        $item = $this->item('2026-08', $id);
        $payslips = App::get(PayslipService::class);
        $path = $payslips->ensure((int) $item['id'], 1);
        $this->assertStringStartsWith('%PDF', (string) file_get_contents($path, false, null, 0, 4));
        $this->assertSame('Payslip_Usama_Asghar_August_2026.pdf', $payslips->fileName($payslips->item((int) $item['id'])));

        $queue = App::get(EmailQueueService::class);
        $batch = $queue->queuePayslips((int) $run['id'], [(int) $item['id']], 'Salary Slip - {{employee_name}} - {{payroll_month}}', 'Dear {{employee_name}}', 1);
        $result = $queue->process($batch['batch_id']);
        $this->assertSame(['sent' => 1, 'failed' => 0], $result);
        $log = $this->db->fetch('SELECT * FROM email_logs WHERE batch_id = :b', ['b' => $batch['batch_id']]);
        $this->assertSame('sent', $log['status']);
        $this->assertSame('Salary Slip - Usama Asghar - August 2026', $log['subject']);
        $this->assertSame('emailed', $this->payroll()->runById((int) $run['id'])['status']);
    }

    public function testEmailFailureIsRecordedNotMarkedSent(): void
    {
        $this->createAdmin();
        $id = $this->createEmployee('Usama Asghar');
        $this->allPresent([$id], '2026-08');
        $run = $this->finalize('2026-08');
        App::settings()->set('mail_driver', 'smtp');
        App::settings()->set('smtp_host', '');
        $queue = App::get(EmailQueueService::class);
        $batch = $queue->queuePayslips((int) $run['id'], [(int) $this->item('2026-08', $id)['id']], 'S', 'B', 1);
        $this->assertSame(['sent' => 0, 'failed' => 1], $queue->process($batch['batch_id']));
        $log = $this->db->fetch('SELECT * FROM email_logs WHERE batch_id = :b', ['b' => $batch['batch_id']]);
        $this->assertSame('failed', $log['status']);
        $this->assertNotEmpty($log['error_message']);
        $queue->retry((int) $log['id'], 1);
        $this->assertSame('pending', $this->db->fetchValue('SELECT status FROM email_logs WHERE id = :id', ['id' => $log['id']]));
    }
}
