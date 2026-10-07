<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Payroll\PayrollCalculator;
use App\Services\Payroll\PayrollInput;
use App\Support\Money;
use PHPUnit\Framework\TestCase;

/**
 * Specification tests 1-4, 8, 9 plus edge cases for the payroll engine.
 */
final class PayrollCalculatorTest extends TestCase
{
    private PayrollCalculator $calc;

    protected function setUp(): void
    {
        $this->calc = new PayrollCalculator();
    }

    private function run40k(int $unpaidLeaveHalves = 0, array $extra = []): \App\Services\Payroll\PayrollResult
    {
        return $this->calc->calculate(new PayrollInput(...array_merge([
            'basic' => Money::toMinor('40000'),
            'workingDaysHalves' => 52,
            'unpaidLeaveHalves' => $unpaidLeaveHalves,
        ], $extra)));
    }

    public function testSpec1FullAttendancePaysFullSalary(): void
    {
        $r = $this->run40k(0);
        $this->assertSame('40000.00', Money::fromMinor($r->netSalary));
        $this->assertSame(0, $r->totalDeductions);
        $this->assertSame('26.0', $r->toColumns()['days_paid']);
    }

    public function testSpec2OneUnpaidDay(): void
    {
        $r = $this->run40k(2);
        $this->assertSame('1538.46', Money::fromMinor($r->unpaidLeaveDeduction));
        $this->assertSame('38461.54', Money::fromMinor($r->netSalary));
    }

    public function testSpec3TwoUnpaidDaysMatchesReferencePayslip(): void
    {
        $r = $this->run40k(4, ['paidLeaveHalves' => 4]);
        $this->assertSame('3076.92', Money::fromMinor($r->unpaidLeaveDeduction));
        $this->assertSame('36923.08', Money::fromMinor($r->netSalary));
        $this->assertSame('1538.4615', $r->dailyRate());
        $this->assertSame('24.0', $r->toColumns()['days_paid']);
    }

    public function testSpec4HalfDayUnpaid(): void
    {
        $r = $this->run40k(0, ['halfDayAbsentHalves' => 1]);
        $this->assertSame('769.23', Money::fromMinor($r->halfDayDeduction));
        $this->assertSame('39230.77', Money::fromMinor($r->netSalary));
    }

    public function testDeductionIsRoundedOnceNotPerCategory(): void
    {
        // 1 absent + 1 half day + 0.5 unpaid leave = 2 days => exactly the 2-day figure
        $r = $this->run40k(1, ['absentHalves' => 2, 'halfDayAbsentHalves' => 1]);
        $this->assertSame('3076.92', Money::fromMinor($r->attendanceDeduction));
        $this->assertSame(
            $r->attendanceDeduction,
            $r->unpaidLeaveDeduction + $r->absenceDeduction + $r->halfDayDeduction
        );
    }

    public function testAbsenceAndUnpaidLeaveAreShownAsOneCombinedLine(): void
    {
        // 1 absent day + 0.5 unpaid-leave day are the same to the employee, so they
        // appear as a single "Absence & Unpaid Leave (1.5 days)" deduction line.
        $r = $this->run40k(1, ['absentHalves' => 2]);
        $combined = array_values(array_filter($r->lines, fn ($l) => $l['type'] === 'absence_unpaid'));
        $this->assertCount(1, $combined);
        $this->assertStringContainsString('Absence & Unpaid Leave', $combined[0]['label']);
        $this->assertStringContainsString('1.5', $combined[0]['label']);
        $this->assertSame($r->unpaidLeaveDeduction + $r->absenceDeduction, $combined[0]['amount']);
        // the old separate line types are gone
        $this->assertSame([], array_filter($r->lines, fn ($l) => in_array($l['type'], ['absence', 'unpaid_leave'], true)));
    }

    public function testSpec8AdvanceFullySettled(): void
    {
        $r = $this->calc->calculate(new PayrollInput(
            basic: Money::toMinor('50000'),
            advances: [['id' => 7, 'remaining' => Money::toMinor('10000'), 'installment' => null]],
        ));
        $this->assertSame('50000.00', Money::fromMinor($r->grossEarnings));
        $this->assertSame('10000.00', Money::fromMinor($r->advanceDeduction));
        $this->assertSame('40000.00', Money::fromMinor($r->netSalary));
        $this->assertSame([['advance_id' => 7, 'amount' => 1000000]], $r->advanceSettlements);
    }

    public function testSpec9AdvanceInstallment(): void
    {
        $r = $this->calc->calculate(new PayrollInput(
            basic: Money::toMinor('50000'),
            advances: [['id' => 3, 'remaining' => Money::toMinor('20000'), 'installment' => Money::toMinor('10000')]],
        ));
        $this->assertSame('10000.00', Money::fromMinor($r->advanceDeduction));
        $this->assertSame('40000.00', Money::fromMinor($r->netSalary));
    }

    public function testAdvanceNeverMakesNetNegative(): void
    {
        $r = $this->calc->calculate(new PayrollInput(
            basic: Money::toMinor('10000'),
            advances: [['id' => 1, 'remaining' => Money::toMinor('25000'), 'installment' => null]],
        ));
        $this->assertSame('10000.00', Money::fromMinor($r->advanceDeduction));
        $this->assertSame(0, $r->netSalary);
        $this->assertNotEmpty($r->warnings);
    }

    public function testEarningsAndDeductionAdjustments(): void
    {
        $r = $this->calc->calculate(new PayrollInput(
            basic: Money::toMinor('40000'),
            allowances: Money::toMinor('5000'),
            adjustments: [
                ['id' => 1, 'kind' => 'earning', 'type' => 'overtime', 'label' => 'Overtime', 'amount' => Money::toMinor('2500')],
                ['id' => 2, 'kind' => 'deduction', 'type' => 'income_tax', 'label' => 'Income Tax', 'amount' => Money::toMinor('1200')],
                ['id' => 3, 'kind' => 'deduction', 'type' => 'penalty', 'label' => 'Late penalty', 'amount' => Money::toMinor('300')],
            ],
        ));
        $this->assertSame('47500.00', Money::fromMinor($r->grossEarnings));
        $this->assertSame('1200.00', Money::fromMinor($r->incomeTax));
        $this->assertSame('300.00', Money::fromMinor($r->otherDeductions));
        $this->assertSame('46000.00', Money::fromMinor($r->netSalary));
    }

    public function testUnpaidDaysAreCappedAtWorkingDays(): void
    {
        $r = $this->run40k(60);
        $this->assertSame('40000.00', Money::fromMinor($r->attendanceDeduction));
        $this->assertSame(0, $r->netSalary);
        $this->assertSame(0, $r->daysPaidHalves);
    }

    public function testRoundNetToNearestRupee(): void
    {
        $r = $this->run40k(4, ['roundNetToMinor' => 100]);
        $this->assertSame('36923.00', Money::fromMinor($r->netSalary));
        $this->assertSame('-0.08', Money::fromMinor($r->roundingAdjustment));
    }

    public function testDeductionBaseCanIncludeAllowances(): void
    {
        $r = $this->calc->calculate(new PayrollInput(
            basic: Money::toMinor('40000'),
            allowances: Money::toMinor('12000'),
            unpaidLeaveHalves: 2,
            deductionBase: 'basic_allowances',
        ));
        $this->assertSame('2000.00', Money::fromMinor($r->unpaidLeaveDeduction));
    }

    public function testUnmarkedDaysPolicy(): void
    {
        $asPresent = $this->run40k(0, ['unmarkedHalves' => 2]);
        $this->assertSame('40000.00', Money::fromMinor($asPresent->netSalary));
        $this->assertNotEmpty($asPresent->warnings);

        $asAbsent = $this->run40k(0, ['unmarkedHalves' => 2, 'unmarkedIsAbsent' => true]);
        $this->assertSame('38461.54', Money::fromMinor($asAbsent->netSalary));
    }

    public function testLateArrivalsDeductAsHalfDays(): void
    {
        $r = $this->run40k(0, ['lateHalves' => 1]);
        $this->assertSame('769.23', Money::fromMinor($r->lateDeduction));
        $this->assertSame('25.5', $r->toColumns()['days_paid']);
    }
}
