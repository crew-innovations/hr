<?php

declare(strict_types=1);

namespace App\Services\Leave;

use App\Models\AttendanceStatus;

/**
 * Pure paid/unpaid split for one employee-month.
 *
 * Records are consumed in date order: each leave request draws from the
 * available paid balance first and any shortfall becomes unpaid. Examples
 * (balance 2.0): half-day leave -> paid 0.5, balance 1.5. Balance 0.5 and a
 * full-day leave -> paid 0.5 + unpaid 0.5.
 */
final class LeaveBalanceResolver
{
    /**
     * @param int $availableHalves paid leave available for the month (allocation + carry + adjustment)
     * @param list<array{id:int|string,date:string,status:string,uses_balance?:bool|int|null,always_paid?:bool|int|null}> $records
     *        always_paid = exception leave: paid in full and not counted against the balance
     * @return array{records:array<int|string,array{paid:int,unpaid:int}>,used:int,remaining:int,unpaid:int}
     */
    public static function resolve(int $availableHalves, array $records): array
    {
        usort($records, fn ($a, $b) => [$a['date'], (string) $a['id']] <=> [$b['date'], (string) $b['id']]);
        $remaining = max(0, $availableHalves);
        $out = [];
        $used = 0;
        $unpaidTotal = 0;
        foreach ($records as $record) {
            $meta = AttendanceStatus::meta($record['status']);
            $paid = 0;
            $unpaid = $meta['unpaidHalves'];
            if ($meta['leaveHalves'] > 0 && !empty($record['always_paid'])) {
                // exception leave: fully paid, never touches the monthly balance
                $out[$record['id']] = ['paid' => $meta['leaveHalves'], 'unpaid' => $unpaid];
                $unpaidTotal += $unpaid;
                continue;
            }
            if ($meta['leaveHalves'] > 0) {
                $usesBalance = !array_key_exists('uses_balance', $record) || $record['uses_balance'] === null || (bool) $record['uses_balance'];
                if ($usesBalance) {
                    $paid = min($meta['leaveHalves'], $remaining);
                    $remaining -= $paid;
                    $used += $paid;
                }
                $unpaid += $meta['leaveHalves'] - $paid;
            }
            $unpaidTotal += $unpaid;
            $out[$record['id']] = ['paid' => $paid, 'unpaid' => $unpaid];
        }
        return ['records' => $out, 'used' => $used, 'remaining' => $remaining, 'unpaid' => $unpaidTotal];
    }

    /**
     * Opening balance for a month given carry-forward rules.
     *
     * @param int $monthlyHalves      configured monthly allocation
     * @param int|null $previousRemainingHalves unused balance of the previous month (null = no history)
     * @param bool $carryForward
     * @param int $maxCarryHalves     cap on carried amount (0 = unlimited)
     * @return array{allocated:int,carried:int}
     */
    public static function opening(int $monthlyHalves, ?int $previousRemainingHalves, bool $carryForward, int $maxCarryHalves): array
    {
        $carried = 0;
        if ($carryForward && $previousRemainingHalves !== null && $previousRemainingHalves > 0) {
            $carried = $maxCarryHalves > 0 ? min($previousRemainingHalves, $maxCarryHalves) : $previousRemainingHalves;
        }
        return ['allocated' => $monthlyHalves, 'carried' => $carried];
    }
}
