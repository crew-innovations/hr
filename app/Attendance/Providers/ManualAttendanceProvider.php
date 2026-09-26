<?php

declare(strict_types=1);

namespace App\Attendance\Providers;

use App\Attendance\AttendanceEntry;
use App\Attendance\AttendanceProviderInterface;

/**
 * Wraps entries typed in by HR (attendance grid / API JSON payloads).
 */
final class ManualAttendanceProvider implements AttendanceProviderInterface
{
    /** @param list<AttendanceEntry> $entries */
    public function __construct(private array $entries, private string $source = 'manual')
    {
    }

    public function source(): string
    {
        return $this->source;
    }

    public function fetch(): array
    {
        return ['entries' => $this->entries, 'errors' => []];
    }
}
