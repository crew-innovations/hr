<?php

declare(strict_types=1);

namespace App\Attendance;

/**
 * A normalised daily attendance entry produced by any provider, before it is
 * matched to an employee and written by AttendanceService.
 */
final class AttendanceEntry
{
    public function __construct(
        public readonly string $employeeRef,       // employee code or biometric id
        public readonly string $date,              // Y-m-d
        public readonly string $status,            // AttendanceStatus::*
        public readonly ?string $leaveType = null, // leave type code or name
        public readonly ?string $checkIn = null,   // H:i[:s]
        public readonly ?string $checkOut = null,
        public readonly ?string $remarks = null,
        public readonly int $line = 0,
        public readonly string $refType = 'employee_code', // employee_code | biometric_id
        public readonly ?int $workedMinutes = null,
        public readonly ?int $lateMinutes = null,
    ) {
    }
}
