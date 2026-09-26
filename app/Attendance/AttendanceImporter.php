<?php

declare(strict_types=1);

namespace App\Attendance;

use App\Core\App;
use App\Services\AttendanceService;

/**
 * Runs any AttendanceProviderInterface: resolves employee references and
 * leave types, writes through AttendanceService and records the import.
 */
final class AttendanceImporter
{
    public function __construct(private AttendanceService $attendance)
    {
    }

    /**
     * @return array{total:int,imported:int,skipped:int,errors:list<string>,import_id:int|null}
     */
    public function import(AttendanceProviderInterface $provider, ?int $userId, string $label, bool $respectManual = false, bool $record = true): array
    {
        $db = App::db();
        $result = $provider->fetch();
        $errors = $result['errors'];
        $rows = [];
        $employeeCache = [];
        $leaveTypes = [];
        foreach ($db->fetchAll('SELECT id, code, name FROM leave_types') as $lt) {
            $leaveTypes[strtolower($lt['code'])] = (int) $lt['id'];
            $leaveTypes[strtolower($lt['name'])] = (int) $lt['id'];
        }
        foreach ($result['entries'] as $entry) {
            $cacheKey = $entry->refType . ':' . $entry->employeeRef;
            if (!array_key_exists($cacheKey, $employeeCache)) {
                $employeeCache[$cacheKey] = match ($entry->refType) {
                    'employee_pk' => (int) $entry->employeeRef,
                    'biometric_id' => $db->fetchValue('SELECT id FROM employees WHERE biometric_id = :b AND deleted_at IS NULL LIMIT 1', ['b' => $entry->employeeRef]),
                    default => $db->fetchValue('SELECT id FROM employees WHERE employee_code = :c AND deleted_at IS NULL', ['c' => $entry->employeeRef]),
                };
            }
            $employeeId = $employeeCache[$cacheKey];
            if (!$employeeId) {
                $errors[] = ($entry->line ? "Row {$entry->line}: " : '') . "unknown employee \"{$entry->employeeRef}\".";
                continue;
            }
            $leaveTypeId = null;
            if ($entry->leaveType !== null) {
                $leaveTypeId = $leaveTypes[strtolower($entry->leaveType)] ?? null;
                if ($leaveTypeId === null) {
                    $errors[] = "Row {$entry->line}: unknown leave type \"{$entry->leaveType}\".";
                    continue;
                }
            }
            $rows[] = [
                'employee_id' => (int) $employeeId,
                'date' => $entry->date,
                'status' => $entry->status,
                'leave_type_id' => $leaveTypeId,
                'check_in' => $entry->checkIn,
                'check_out' => $entry->checkOut,
                'worked_minutes' => $entry->workedMinutes,
                'late_minutes' => $entry->lateMinutes,
                'remarks' => $entry->remarks,
                '_line' => $entry->line ?: null,
            ];
        }
        $written = $rows ? $this->attendance->importRows($rows, $provider->source(), $userId, $respectManual) : ['saved' => 0, 'errors' => []];
        $errors = array_merge($errors, $written['errors']);
        $total = count($result['entries']) + count($result['errors']);
        $importId = null;
        if ($record) {
            $importId = $db->insert('attendance_imports', [
                'original_name' => mb_substr($label, 0, 255),
                'provider' => $provider->source(),
                'total_rows' => $total,
                'imported_rows' => $written['saved'],
                'skipped_rows' => max(0, $total - $written['saved']),
                'errors' => $errors ? json_encode(array_slice($errors, 0, 200), JSON_UNESCAPED_UNICODE) : null,
                'created_by' => $userId,
            ]);
            App::audit()->log('attendance.imported', 'attendance_import', $importId, "Imported {$written['saved']} attendance record(s) from $label");
        }
        return ['total' => $total, 'imported' => $written['saved'], 'skipped' => max(0, $total - $written['saved']), 'errors' => $errors, 'import_id' => $importId];
    }
}
