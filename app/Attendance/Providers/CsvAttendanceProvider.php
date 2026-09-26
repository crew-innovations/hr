<?php

declare(strict_types=1);

namespace App\Attendance\Providers;

use App\Attendance\AttendanceEntry;
use App\Attendance\AttendanceProviderInterface;
use App\Models\AttendanceStatus;
use App\Support\SpreadsheetReader;

/**
 * Imports attendance from CSV or XLSX. Two layouts are accepted:
 *
 * 1. Row per day (recommended)
 *    employee_id, date, status, leave_type, check_in, check_out, remarks
 *    CI-0001, 2026-09-01, P, , 09:02, 18:05,
 *
 * 2. Monthly sheet: employee_id, then one column per day "1".."31" with
 *    status codes, plus a "month" column (YYYY-MM) or a month passed in.
 *
 * Status accepts codes (P, A, L, UL, HDA, HDL, H, WO) or full names.
 */
final class CsvAttendanceProvider implements AttendanceProviderInterface
{
    public function __construct(private string $path, private string $originalName, private ?string $month = null)
    {
    }

    public function source(): string
    {
        return 'csv';
    }

    public function fetch(): array
    {
        $rows = SpreadsheetReader::read($this->path, $this->originalName);
        $errors = [];
        $entries = [];
        if (count($rows) < 2) {
            return ['entries' => [], 'errors' => ['The file is empty or has no data rows.']];
        }
        $header = array_map(fn ($h) => strtolower(trim(preg_replace('/[^A-Za-z0-9_ ]/', '', (string) $h))), $rows[0]);
        $header = array_map(fn ($h) => str_replace(' ', '_', $h), $header);
        $col = fn (array $names) => $this->findColumn($header, $names);

        $empCol = $col(['employee_id', 'employee_code', 'emp_id', 'code', 'employee']);
        $bioCol = $col(['biometric_id', 'device_user_id', 'user_id']);
        if ($empCol === null && $bioCol === null) {
            return ['entries' => [], 'errors' => ['Missing "employee_id" (or "biometric_id") column.']];
        }
        $dateCol = $col(['date', 'attendance_date']);
        $dayColumns = [];
        foreach ($header as $i => $h) {
            if (preg_match('/^(\d{1,2})$/', $h, $m) && (int) $m[1] >= 1 && (int) $m[1] <= 31) {
                $dayColumns[$i] = (int) $m[1];
            }
        }

        foreach (array_slice($rows, 1) as $index => $row) {
            $line = $index + 2;
            if (!array_filter($row, fn ($v) => trim((string) $v) !== '')) {
                continue;
            }
            $ref = trim((string) ($empCol !== null ? ($row[$empCol] ?? '') : ''));
            $refType = 'employee_code';
            if ($ref === '' && $bioCol !== null) {
                $ref = trim((string) ($row[$bioCol] ?? ''));
                $refType = 'biometric_id';
            }
            if ($ref === '') {
                $errors[] = "Row $line: employee ID is empty.";
                continue;
            }

            if ($dateCol !== null) {
                $date = $this->normaliseDate((string) ($row[$dateCol] ?? ''));
                $statusRaw = $this->cell($row, $col(['status', 'attendance'])) ?? '';
                $status = AttendanceStatus::fromCode($statusRaw) ?? $this->statusFromName($statusRaw);
                if ($date === null) {
                    $errors[] = "Row $line: invalid date.";
                    continue;
                }
                if ($status === null) {
                    $errors[] = "Row $line: unknown status.";
                    continue;
                }
                $entries[] = new AttendanceEntry(
                    $ref, $date, $status,
                    $this->cell($row, $col(['leave_type', 'leave'])),
                    $this->time($this->cell($row, $col(['check_in', 'in', 'time_in']))),
                    $this->time($this->cell($row, $col(['check_out', 'out', 'time_out']))),
                    $this->cell($row, $col(['remarks', 'notes', 'comment'])),
                    $line, $refType
                );
            } elseif ($dayColumns) {
                $month = $this->cell($row, $col(['month', 'period'])) ?? $this->month;
                if ($month === null || !preg_match('/^\d{4}-\d{2}$/', $month)) {
                    $errors[] = "Row $line: month (YYYY-MM) is required for a monthly sheet.";
                    continue;
                }
                foreach ($dayColumns as $i => $day) {
                    $code = trim((string) ($row[$i] ?? ''));
                    if ($code === '') {
                        continue;
                    }
                    if (!checkdate((int) substr($month, 5, 2), $day, (int) substr($month, 0, 4))) {
                        continue;
                    }
                    $status = AttendanceStatus::fromCode($code);
                    if ($status === null) {
                        $errors[] = "Row $line, day $day: unknown status \"$code\".";
                        continue;
                    }
                    $entries[] = new AttendanceEntry($ref, sprintf('%s-%02d', $month, $day), $status, null, null, null, null, $line, $refType);
                }
            } else {
                return ['entries' => [], 'errors' => ['Missing "date" column (or day columns 1..31 for a monthly sheet).']];
            }
        }
        return ['entries' => $entries, 'errors' => $errors];
    }

    /** @param list<string> $header @param list<string> $names */
    private function findColumn(array $header, array $names): ?int
    {
        foreach ($names as $name) {
            $i = array_search($name, $header, true);
            if ($i !== false) {
                return (int) $i;
            }
        }
        return null;
    }

    private function cell(array $row, ?int $col): ?string
    {
        if ($col === null) {
            return null;
        }
        $v = trim((string) ($row[$col] ?? ''));
        return $v === '' ? null : $v;
    }

    private function statusFromName(string $value): ?string
    {
        $v = strtolower(trim($value));
        foreach (AttendanceStatus::ALL as $status => $meta) {
            if ($v === strtolower($meta['label']) || $v === strtolower($meta['short']) || $v === str_replace('_', ' ', $status)) {
                return $status;
            }
        }
        return match ($v) {
            'paid leave', 'casual leave', 'sick leave' => AttendanceStatus::LEAVE,
            'half day', 'halfday' => AttendanceStatus::HALF_DAY_ABSENT,
            default => null,
        };
    }

    private function normaliseDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (is_numeric($value) && (float) $value > 20000 && (float) $value < 80000) {
            // Excel serial date
            return gmdate('Y-m-d', (int) round(((float) $value - 25569) * 86400));
        }
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'Y/m/d', 'd M Y', 'j M Y', 'M d, Y'] as $format) {
            $d = \DateTimeImmutable::createFromFormat('!' . $format, $value);
            if ($d && $d->format($format) === $value) {
                return $d->format('Y-m-d');
            }
        }
        return null;
    }

    private function time(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_numeric($value) && (float) $value < 1) {
            $minutes = (int) round((float) $value * 1440);
            return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
        }
        return preg_match('/^(\d{1,2}):(\d{2})/', $value, $m) ? sprintf('%02d:%02d', (int) $m[1], (int) $m[2]) : null;
    }
}
