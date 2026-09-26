<?php

declare(strict_types=1);

namespace App\Attendance\Providers;

use App\Attendance\AttendanceEntry;
use App\Attendance\AttendanceProviderInterface;
use App\Services\BiometricService;

/**
 * Converts raw biometric punches (biometric_logs) into daily attendance.
 *
 * Punches arrive either by push (device/middleware POSTs to /api/biometric/logs)
 * or by pull (BiometricService::pullDevice for devices with an HTTP JSON API).
 * This provider is manufacturer-agnostic: it only reads biometric_logs.
 */
final class BiometricApiProvider implements AttendanceProviderInterface
{
    public function __construct(private BiometricService $service, private ?string $fromDate = null, private ?string $toDate = null)
    {
    }

    public function source(): string
    {
        return 'biometric';
    }

    public function fetch(): array
    {
        $entries = [];
        foreach ($this->service->dailySummaries($this->fromDate, $this->toDate) as $day) {
            $entries[] = new AttendanceEntry(
                (string) $day['employee_id'],
                $day['date'],
                $day['status'],
                null,
                $day['check_in'],
                $day['check_out'],
                'Biometric: ' . $day['punches'] . ' punch(es)',
                0,
                'employee_pk',
                $day['worked_minutes'],
                $day['late_minutes'],
            );
        }
        return ['entries' => $entries, 'errors' => []];
    }
}
