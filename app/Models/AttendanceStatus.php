<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Attendance status catalogue. Quantities are in half-days (see App\Support\Days).
 *
 *  - unpaidHalves: always unpaid, never touches leave balance
 *  - leaveHalves:  leave requested; paid from the monthly balance while it lasts
 *                  (if the leave type uses balance), the remainder becomes unpaid
 *  - workedHalves: portion of the day actually worked
 */
final class AttendanceStatus
{
    public const PRESENT = 'present';
    public const ABSENT = 'absent';
    public const LEAVE = 'leave';
    public const UNPAID_LEAVE = 'unpaid_leave';
    public const HALF_DAY_ABSENT = 'half_day_absent';
    public const HALF_DAY_LEAVE = 'half_day_leave';
    public const HALF_LEAVE_HALF_ABSENT = 'half_leave_half_absent';
    public const HOLIDAY = 'holiday';
    public const WEEKLY_OFF = 'weekly_off';

    /** @var array<string,array{code:string,label:string,short:string,unpaidHalves:int,leaveHalves:int,workedHalves:int,tone:string}> */
    public const ALL = [
        self::PRESENT => ['code' => 'P', 'label' => 'Present', 'short' => 'Present', 'unpaidHalves' => 0, 'leaveHalves' => 0, 'workedHalves' => 2, 'tone' => 'green'],
        self::ABSENT => ['code' => 'A', 'label' => 'Absent', 'short' => 'Absent', 'unpaidHalves' => 2, 'leaveHalves' => 0, 'workedHalves' => 0, 'tone' => 'red'],
        self::LEAVE => ['code' => 'L', 'label' => 'Leave (full day)', 'short' => 'Leave', 'unpaidHalves' => 0, 'leaveHalves' => 2, 'workedHalves' => 0, 'tone' => 'blue'],
        self::UNPAID_LEAVE => ['code' => 'UL', 'label' => 'Unpaid Leave', 'short' => 'Unpaid Leave', 'unpaidHalves' => 2, 'leaveHalves' => 0, 'workedHalves' => 0, 'tone' => 'orange'],
        self::HALF_DAY_ABSENT => ['code' => 'HDA', 'label' => 'Half Day Absent', 'short' => 'Half Day Absent', 'unpaidHalves' => 1, 'leaveHalves' => 0, 'workedHalves' => 1, 'tone' => 'amber'],
        self::HALF_DAY_LEAVE => ['code' => 'HDL', 'label' => 'Half Day Leave', 'short' => 'Half Day Leave', 'unpaidHalves' => 0, 'leaveHalves' => 1, 'workedHalves' => 1, 'tone' => 'teal'],
        self::HALF_LEAVE_HALF_ABSENT => ['code' => 'HLA', 'label' => 'Half Leave + Half Absent', 'short' => 'Half Leave/Absent', 'unpaidHalves' => 1, 'leaveHalves' => 1, 'workedHalves' => 0, 'tone' => 'orange'],
        self::HOLIDAY => ['code' => 'H', 'label' => 'Public Holiday', 'short' => 'Holiday', 'unpaidHalves' => 0, 'leaveHalves' => 0, 'workedHalves' => 0, 'tone' => 'purple'],
        self::WEEKLY_OFF => ['code' => 'WO', 'label' => 'Weekly Off', 'short' => 'Weekly Off', 'unpaidHalves' => 0, 'leaveHalves' => 0, 'workedHalves' => 0, 'tone' => 'gray'],
    ];

    /** Plain-language explanation shown to HR when choosing a status. */
    public const HINTS = [
        self::PRESENT => 'Worked the full day.',
        self::ABSENT => 'Did not work and no leave taken: 1 day salary deducted. Does not use leave balance.',
        self::LEAVE => 'Full-day leave: uses 1 day of paid leave balance. Any part not covered by the balance is unpaid.',
        self::UNPAID_LEAVE => 'Approved leave without pay: 1 day salary deducted. Does not use leave balance.',
        self::HALF_DAY_ABSENT => 'Worked only half the day (absent for the other half): 0.5 day salary deducted. Does NOT use leave balance.',
        self::HALF_DAY_LEAVE => 'Half-day leave: uses 0.5 day of paid leave balance — no deduction while balance remains; unpaid only if the balance is exhausted.',
        self::HALF_LEAVE_HALF_ABSENT => 'Half the day is leave (uses 0.5 day of paid leave balance) and the other half is absent (0.5 day deducted). Did not work either half — e.g. came late AND left early, or on half-day leave and absent for the rest.',
        self::HOLIDAY => 'Public holiday (paid).',
        self::WEEKLY_OFF => 'Weekly off day (paid).',
    ];

    public static function isValid(?string $status): bool
    {
        return is_string($status) && isset(self::ALL[$status]);
    }

    /** @return array{code:string,label:string,short:string,unpaidHalves:int,leaveHalves:int,workedHalves:int,tone:string} */
    public static function meta(string $status): array
    {
        return self::ALL[$status] ?? throw new \InvalidArgumentException("Unknown attendance status [$status].");
    }

    public static function isLeave(string $status): bool
    {
        return self::meta($status)['leaveHalves'] > 0;
    }

    public static function requiresLeaveType(string $status): bool
    {
        return self::isLeave($status);
    }

    public static function fromCode(string $code): ?string
    {
        $code = strtoupper(trim($code));
        $aliases = ['HD' => self::HALF_DAY_ABSENT, 'PL' => self::LEAVE, 'CL' => self::LEAVE, 'SL' => self::LEAVE, 'OFF' => self::WEEKLY_OFF, 'PH' => self::HOLIDAY];
        foreach (self::ALL as $status => $meta) {
            if ($meta['code'] === $code || strtoupper($status) === $code) {
                return $status;
            }
        }
        return $aliases[$code] ?? null;
    }

    /** @return array<string,string> status => label */
    public static function options(): array
    {
        return array_map(fn ($m) => $m['label'], self::ALL);
    }
}
