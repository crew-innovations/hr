<?php

declare(strict_types=1);

namespace App\Services\Payroll;

/**
 * Everything the payroll engine needs for one employee-month.
 * Money in minor units (paisa), days in half-day units.
 */
final class PayrollInput
{
    /**
     * @param list<array{id:int|null,kind:string,type:string,label:string,amount:int}> $adjustments one-off earnings/deductions
     * @param list<array{id:int,remaining:int,installment:int|null,label?:string}> $advances outstanding advances due this month, oldest first
     */
    public function __construct(
        public readonly int $basic,
        public readonly int $allowances = 0,
        public readonly int $bonus = 0,
        public readonly int $commission = 0,
        public readonly int $otherEarnings = 0,
        public readonly int $workingDaysHalves = 52,
        public readonly int $presentHalves = 0,
        public readonly int $paidLeaveHalves = 0,
        public readonly int $unpaidLeaveHalves = 0,
        public readonly int $absentHalves = 0,
        public readonly int $halfDayAbsentHalves = 0,
        public readonly int $notEmployedHalves = 0,
        public readonly int $lateHalves = 0,
        public readonly int $unmarkedHalves = 0,
        public readonly bool $unmarkedIsAbsent = false,
        public readonly array $adjustments = [],
        public readonly array $advances = [],
        public readonly string $deductionBase = 'basic',
        public readonly int $roundNetToMinor = 1,
        public readonly bool $taxEnabled = false,
        public readonly string $taxBase = 'gross',
        /** @var list<array{upto:float,rate:float}> progressive annual slabs */
        public readonly array $taxSlabs = [],
        public readonly int $medicalAllowance = 0,
        public readonly int $medicalExemptPercent = 10,
        /** fixed allowances of the salary record (paid as separate lines), counted in the 'basic_allowances' deduction base */
        public readonly int $fixedAllowances = 0,
    ) {
    }
}
