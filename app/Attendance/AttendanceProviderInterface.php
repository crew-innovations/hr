<?php

declare(strict_types=1);

namespace App\Attendance;

/**
 * Source of attendance data. Implementations translate their own format into
 * AttendanceEntry objects; AttendanceImporter matches employees and writes them
 * through AttendanceService (locks, leave rebalancing, audit).
 *
 * To support a specific biometric machine later, implement this interface (or
 * extend BiometricApiProvider) and register it in AttendanceProviderFactory.
 */
interface AttendanceProviderInterface
{
    /** Machine name, stored as attendance_records.source (manual|csv|biometric|api). */
    public function source(): string;

    /**
     * @return array{entries:list<AttendanceEntry>,errors:list<string>}
     */
    public function fetch(): array;
}
