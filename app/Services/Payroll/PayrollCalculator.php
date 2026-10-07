<?php

declare(strict_types=1);

namespace App\Services\Payroll;

use App\Support\Days;
use App\Support\Money;
use InvalidArgumentException;

/**
 * The payroll engine. Pure and deterministic: no database, no clock.
 *
 * Rules (see docs/BUSINESS_RULES.md):
 *  - Daily salary = deduction base / working days (base = basic salary by default).
 *  - Attendance deduction = base x unpaid days / working days, computed as ONE
 *    exact fraction and rounded once to the paisa. It is then split across
 *    categories (unpaid leave / absence / half-day / late / not employed) so the parts
 *    always add up to the total.
 *  - Unpaid days are capped at the working days (deduction never exceeds base).
 *  - Advances are deducted after all other deductions, oldest first, limited
 *    by the installment and by the remaining net pay (never makes net negative).
 *  - Optional net rounding (e.g. to the nearest rupee) is recorded separately.
 */
final class PayrollCalculator
{
    private const EARNING_TYPES = ['allowance', 'bonus', 'commission', 'overtime', 'other_earning'];
    private const DEDUCTION_TYPES = ['income_tax', 'loan', 'penalty', 'other_deduction'];

    public function calculate(PayrollInput $in): PayrollResult
    {
        if ($in->workingDaysHalves <= 0) {
            throw new InvalidArgumentException('Working days must be greater than zero.');
        }
        foreach ([$in->basic, $in->allowances, $in->bonus, $in->commission, $in->otherEarnings] as $amount) {
            if ($amount < 0) {
                throw new InvalidArgumentException('Salary components cannot be negative.');
            }
        }

        $r = new PayrollResult();
        $r->workingDaysHalves = $in->workingDaysHalves;

        // ---- Earnings -------------------------------------------------
        $r->basic = $in->basic;
        $r->allowances = $in->allowances;
        $r->bonus = $in->bonus;
        $r->commission = $in->commission;
        $r->otherEarnings = $in->otherEarnings;
        $this->line($r, 'earning', 'basic_salary', 'Basic Salary', $in->basic, 'salary');
        $this->line($r, 'earning', 'allowance', 'Allowances', $in->allowances, 'salary');
        $this->line($r, 'earning', 'bonus', 'Bonus', $in->bonus, 'salary');
        $this->line($r, 'earning', 'commission', 'Commission', $in->commission, 'salary');
        $this->line($r, 'earning', 'other_earning', 'Other Earnings', $in->otherEarnings, 'salary');

        $deductionAdjustments = [];
        foreach ($in->adjustments as $adj) {
            if ($adj['amount'] < 0) {
                throw new InvalidArgumentException('Adjustment amounts cannot be negative.');
            }
            if ($adj['kind'] === 'earning') {
                if (!in_array($adj['type'], self::EARNING_TYPES, true)) {
                    throw new InvalidArgumentException("Unknown earning type [{$adj['type']}].");
                }
                match ($adj['type']) {
                    'allowance' => $r->allowances += $adj['amount'],
                    'bonus' => $r->bonus += $adj['amount'],
                    'commission' => $r->commission += $adj['amount'],
                    'overtime' => $r->overtime += $adj['amount'],
                    default => $r->otherEarnings += $adj['amount'],
                };
                $this->line($r, 'earning', $adj['type'], $adj['label'], $adj['amount'], $adj['source'] ?? 'adjustment', $adj['id']);
            } else {
                if (!in_array($adj['type'], self::DEDUCTION_TYPES, true)) {
                    throw new InvalidArgumentException("Unknown deduction type [{$adj['type']}].");
                }
                $deductionAdjustments[] = $adj;
            }
        }
        $r->grossEarnings = $r->basic + $r->allowances + $r->bonus + $r->commission + $r->overtime + $r->otherEarnings;

        // ---- Attendance -----------------------------------------------
        $r->presentHalves = $in->presentHalves;
        $r->paidLeaveHalves = $in->paidLeaveHalves;
        $r->unpaidLeaveHalves = $in->unpaidLeaveHalves;
        $r->absentHalves = $in->absentHalves + ($in->unmarkedIsAbsent ? $in->unmarkedHalves : 0);
        $r->halfDayAbsentHalves = $in->halfDayAbsentHalves;
        $r->notEmployedHalves = $in->notEmployedHalves;
        $r->lateHalves = $in->lateHalves;
        $r->unmarkedHalves = $in->unmarkedHalves;
        if ($in->unmarkedHalves > 0) {
            $r->warnings[] = sprintf(
                '%s working day(s) have no attendance record and were treated as %s.',
                Days::format(Days::fromHalves($in->unmarkedHalves)),
                $in->unmarkedIsAbsent ? 'absent' : 'present'
            );
        }

        $categories = [
            'unpaid_leave' => $r->unpaidLeaveHalves,
            'absence' => $r->absentHalves,
            'half_day' => $r->halfDayAbsentHalves,
            'not_employed' => $r->notEmployedHalves,
            'late' => $r->lateHalves,
        ];
        $rawUnpaid = array_sum($categories);
        $r->totalUnpaidHalves = min($rawUnpaid, $in->workingDaysHalves);
        if ($rawUnpaid > $in->workingDaysHalves) {
            $r->warnings[] = 'Unpaid days exceed the working days; the deduction was capped at the full base salary.';
        }
        $r->daysPaidHalves = $in->workingDaysHalves - $r->totalUnpaidHalves;

        $base = match ($in->deductionBase) {
            'basic' => $in->basic,
            'basic_allowances' => $in->basic + $in->allowances + $in->fixedAllowances,
            default => throw new InvalidArgumentException("Unknown deduction base [{$in->deductionBase}]."),
        };
        $r->deductionBaseAmount = $base;
        // daily rate with 4 decimals of the major unit: base(minor) * 100 * 2 / halves
        $r->dailyRateScaled = Money::mulDiv($base * 100, 2, $in->workingDaysHalves);

        $r->attendanceDeduction = Money::mulDiv($base, $r->totalUnpaidHalves, $in->workingDaysHalves);
        $split = $this->splitProportionally($r->attendanceDeduction, $categories);
        $r->unpaidLeaveDeduction = $split['unpaid_leave'];
        $r->absenceDeduction = $split['absence'];
        $r->halfDayDeduction = $split['half_day'];
        $r->notEmployedDeduction = $split['not_employed'];
        $r->lateDeduction = $split['late'];
        // Absence and Unpaid Leave are the same to the employee (a full unpaid day off),
        // so they are shown as one combined line on the payslip and everywhere else.
        $absenceUnpaidHalves = $r->absentHalves + $r->unpaidLeaveHalves;
        $this->line($r, 'deduction', 'absence_unpaid', 'Absence & Unpaid Leave (' . Days::format(Days::fromHalves($absenceUnpaidHalves)) . ' ' . $this->dayWord($absenceUnpaidHalves) . ')', $r->unpaidLeaveDeduction + $r->absenceDeduction, 'attendance');
        $this->line($r, 'deduction', 'half_day', 'Half Day Absence (' . Days::format(Days::fromHalves($r->halfDayAbsentHalves)) . ' ' . $this->dayWord($r->halfDayAbsentHalves) . ')', $r->halfDayDeduction, 'attendance');
        $this->line($r, 'deduction', 'not_employed', 'Days Not Employed (' . Days::format(Days::fromHalves($r->notEmployedHalves)) . ' ' . $this->dayWord($r->notEmployedHalves) . ')', $r->notEmployedDeduction, 'attendance');
        $this->line($r, 'deduction', 'late', 'Late Arrivals (' . Days::format(Days::fromHalves($r->lateHalves)) . ' ' . $this->dayWord($r->lateHalves) . ')', $r->lateDeduction, 'attendance');

        // ---- Tax & other deductions -------------------------------------
        foreach ($deductionAdjustments as $adj) {
            if ($adj['type'] === 'income_tax') {
                $r->incomeTax += $adj['amount'];
            } else {
                $r->otherDeductions += $adj['amount'];
            }
            $this->line($r, 'deduction', $adj['type'], $adj['label'], $adj['amount'], 'adjustment', $adj['id']);
        }

        // ---- Automatic income tax (skipped if HR entered a manual income_tax line) ----
        $manualTax = false;
        foreach ($deductionAdjustments as $adj) {
            if ($adj['type'] === 'income_tax') {
                $manualTax = true;
                break;
            }
        }
        if ($in->taxEnabled && !$manualTax && $in->taxSlabs !== []) {
            $taxBaseMinor = $in->taxBase === 'basic'
                ? $in->basic + $in->fixedAllowances
                : $r->grossEarnings;
            // medical allowance is tax-free up to X% of basic; only the excess is taxable
            $exemptMedical = min($in->medicalAllowance, (int) round($in->basic * $in->medicalExemptPercent / 100));
            $taxBaseMinor = max(0, $taxBaseMinor - $exemptMedical);
            $annual = ($taxBaseMinor / 100) * 12;
            $monthlyTax = (int) round($this->annualTaxOnBands($annual, $in->taxSlabs) / 12 * 100);
            if ($monthlyTax > 0) {
                $r->incomeTax += $monthlyTax;
                $this->line($r, 'deduction', 'income_tax', 'Income Tax', $monthlyTax, 'auto');
            }
        }

        // ---- Advances (last, limited by what is left) ---------------------
        $available = max(0, $r->grossEarnings - $r->attendanceDeduction - $r->incomeTax - $r->otherDeductions);
        foreach ($in->advances as $advance) {
            $planned = $advance['installment'] !== null && $advance['installment'] > 0
                ? min($advance['installment'], $advance['remaining'])
                : $advance['remaining'];
            $take = min($planned, $available);
            if ($take < $planned) {
                $r->warnings[] = sprintf(
                    'Advance #%d: only %s of the planned %s could be deducted (insufficient net pay); the rest stays outstanding.',
                    $advance['id'],
                    Money::fromMinor($take),
                    Money::fromMinor($planned)
                );
            }
            if ($take <= 0) {
                continue;
            }
            $available -= $take;
            $r->advanceDeduction += $take;
            $r->advanceSettlements[] = ['advance_id' => $advance['id'], 'amount' => $take];
            $this->line($r, 'deduction', 'advance', $advance['label'] ?? 'Advance Settlement', $take, 'advance', $advance['id']);
        }

        // ---- Totals ------------------------------------------------------
        $r->totalDeductions = $r->attendanceDeduction + $r->incomeTax + $r->otherDeductions + $r->advanceDeduction;
        $net = $r->grossEarnings - $r->totalDeductions;
        $rounded = Money::roundTo($net, max(1, $in->roundNetToMinor));
        $r->roundingAdjustment = $rounded - $net;
        $r->netSalary = $rounded;
        if ($r->netSalary < 0) {
            $r->warnings[] = 'Net salary is negative. Review deductions before approving.';
        }
        return $r;
    }

    /**
     * Splits $total across weighted categories so the parts sum exactly to
     * $total (largest-remainder method).
     *
     * @param array<string,int> $weights
     * @return array<string,int>
     */
    private function splitProportionally(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        $result = array_fill_keys(array_keys($weights), 0);
        if ($sum === 0 || $total === 0) {
            return $result;
        }
        $remainders = [];
        $allocated = 0;
        foreach ($weights as $key => $weight) {
            $share = intdiv($total * $weight, $sum);
            $result[$key] = $share;
            $remainders[$key] = ($total * $weight) % $sum;
            $allocated += $share;
        }
        arsort($remainders);
        foreach (array_keys($remainders) as $key) {
            if ($allocated >= $total) {
                break;
            }
            if ($weights[$key] > 0) {
                $result[$key]++;
                $allocated++;
            }
        }
        return $result;
    }

    /** Progressive annual tax over marginal bands. @param list<array{upto:?float,rate:float}> $bands */
    private function annualTaxOnBands(float $annualIncome, array $bands): float
    {
        $tax = 0.0;
        $lower = 0.0;
        foreach ($bands as $band) {
            if ($annualIncome <= $lower) {
                break;
            }
            $top = $band['upto'] === null ? $annualIncome : min($annualIncome, $band['upto']);
            $tax += max(0.0, $top - $lower) * $band['rate'] / 100;
            if ($band['upto'] === null) { break; }
            $lower = $band['upto'];
        }
        return round($tax, 2);
    }

    private function dayWord(int $halves): string
    {
        return $halves > 2 ? 'days' : 'day';
    }

    private function line(PayrollResult $r, string $kind, string $type, string $label, int $amount, string $source, ?int $sourceId = null): void
    {
        if ($amount === 0) {
            return;
        }
        $r->lines[] = [
            'kind' => $kind,
            'type' => $type,
            'label' => $label,
            'amount' => $amount,
            'source_type' => $source,
            'source_id' => $sourceId,
        ];
    }
}
