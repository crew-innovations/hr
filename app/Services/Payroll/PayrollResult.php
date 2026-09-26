<?php

declare(strict_types=1);

namespace App\Services\Payroll;

use App\Support\Days;
use App\Support\Money;

/**
 * Output of PayrollCalculator. Money in minor units, days in half-days.
 */
final class PayrollResult
{
    /** @var list<array{kind:string,type:string,label:string,amount:int,source_type:string,source_id:int|null}> */
    public array $lines = [];
    /** @var list<array{advance_id:int,amount:int}> */
    public array $advanceSettlements = [];
    /** @var list<string> */
    public array $warnings = [];

    public int $basic = 0;
    public int $allowances = 0;
    public int $bonus = 0;
    public int $commission = 0;
    public int $overtime = 0;
    public int $otherEarnings = 0;
    public int $grossEarnings = 0;

    public int $workingDaysHalves = 0;
    public int $presentHalves = 0;
    public int $paidLeaveHalves = 0;
    public int $unpaidLeaveHalves = 0;
    public int $absentHalves = 0;
    public int $halfDayAbsentHalves = 0;
    public int $notEmployedHalves = 0;
    public int $lateHalves = 0;
    public int $unmarkedHalves = 0;
    public int $totalUnpaidHalves = 0;
    public int $daysPaidHalves = 0;

    /** daily rate x 10,000 minor units (informational only) */
    public int $dailyRateScaled = 0;
    public int $deductionBaseAmount = 0;

    public int $unpaidLeaveDeduction = 0;
    public int $absenceDeduction = 0;
    public int $halfDayDeduction = 0;
    public int $notEmployedDeduction = 0;
    public int $lateDeduction = 0;
    public int $attendanceDeduction = 0;
    public int $incomeTax = 0;
    public int $advanceDeduction = 0;
    public int $otherDeductions = 0;
    public int $totalDeductions = 0;
    public int $roundingAdjustment = 0;
    public int $netSalary = 0;

    /** Daily rate as a DECIMAL(12,4) string. */
    public function dailyRate(): string
    {
        $scaled = $this->dailyRateScaled; // minor * 100 => 4 decimals of major unit
        $sign = $scaled < 0 ? '-' : '';
        $abs = abs($scaled);
        return $sign . intdiv($abs, 10000) . '.' . str_pad((string) ($abs % 10000), 4, '0', STR_PAD_LEFT);
    }

    /** @return array<string,string> DB-ready decimal columns for payroll_items */
    public function toColumns(): array
    {
        return [
            'basic_salary' => Money::fromMinor($this->basic),
            'allowances' => Money::fromMinor($this->allowances),
            'bonus' => Money::fromMinor($this->bonus),
            'commission' => Money::fromMinor($this->commission),
            'overtime' => Money::fromMinor($this->overtime),
            'other_earnings' => Money::fromMinor($this->otherEarnings),
            'gross_earnings' => Money::fromMinor($this->grossEarnings),
            'working_days' => Days::fromHalves($this->workingDaysHalves),
            'present_days' => Days::fromHalves($this->presentHalves),
            'paid_leave_days' => Days::fromHalves($this->paidLeaveHalves),
            'unpaid_leave_days' => Days::fromHalves($this->unpaidLeaveHalves),
            'absent_days' => Days::fromHalves($this->absentHalves),
            'half_day_absent_days' => Days::fromHalves($this->halfDayAbsentHalves),
            'not_employed_days' => Days::fromHalves($this->notEmployedHalves),
            'late_days' => Days::fromHalves($this->lateHalves),
            'unmarked_days' => Days::fromHalves($this->unmarkedHalves),
            'total_unpaid_days' => Days::fromHalves($this->totalUnpaidHalves),
            'days_paid' => Days::fromHalves($this->daysPaidHalves),
            'daily_rate' => $this->dailyRate(),
            'unpaid_leave_deduction' => Money::fromMinor($this->unpaidLeaveDeduction),
            'absence_deduction' => Money::fromMinor($this->absenceDeduction),
            'half_day_deduction' => Money::fromMinor($this->halfDayDeduction),
            'not_employed_deduction' => Money::fromMinor($this->notEmployedDeduction),
            'late_deduction' => Money::fromMinor($this->lateDeduction),
            'attendance_deduction' => Money::fromMinor($this->attendanceDeduction),
            'income_tax' => Money::fromMinor($this->incomeTax),
            'advance_deduction' => Money::fromMinor($this->advanceDeduction),
            'other_deductions' => Money::fromMinor($this->otherDeductions),
            'total_deductions' => Money::fromMinor($this->totalDeductions),
            'rounding_adjustment' => Money::fromMinor($this->roundingAdjustment),
            'net_salary' => Money::fromMinor($this->netSalary),
        ];
    }
}
