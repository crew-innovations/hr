<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Validator;
use App\Exceptions\BusinessRuleException;
use DateTimeImmutable;

/**
 * Named work shifts. A shift sets its own hours, weekly-off days and (for remote/tracked
 * shifts) the active hours needed for a full day. Shifts may run overnight (end time earlier
 * than start time, e.g. 6:00 PM → 4:00 AM); an overnight shift is attributed to the day it STARTS.
 * Employees without a shift follow the company settings exactly as before.
 */
final class ShiftService
{
    /** The shift assigned to an employee, or null to use company defaults. */
    public function forEmployee(array $employee): ?array
    {
        $id = $employee['shift_id'] ?? null;
        return $id ? $this->find((int) $id) : null;
    }

    public function find(int $id): ?array
    {
        return App::db()->fetch('SELECT * FROM shifts WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
    }

    /** @return list<array<string,mixed>> */
    public function all(bool $activeOnly = false): array
    {
        return App::db()->fetchAll('SELECT * FROM shifts WHERE deleted_at IS NULL' . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY name');
    }

    public function isOvernight(array $shift): bool
    {
        return substr((string) $shift['end_time'], 0, 5) <= substr((string) $shift['start_time'], 0, 5);
    }

    public function isTracked(array $shift): bool
    {
        return $shift['mode'] === 'remote';
    }

    /** ISO weekday numbers (1=Mon … 7=Sun) that are off for this shift. @return list<int> */
    public function weeklyOff(array $shift): array
    {
        return array_values(array_filter(array_map('intval', preg_split('/\D+/', (string) $shift['weekly_off']) ?: []), fn ($n) => $n >= 1 && $n <= 7));
    }

    public function isWorkingDate(array $shift, string $date): bool
    {
        if (in_array((int) date('N', strtotime($date)), $this->weeklyOff($shift), true)) {
            return false;
        }
        return !App::get(CalendarService::class)->isHoliday($date);
    }

    /** The shift's window for a work-date: [start, end], end on the next day for an overnight shift. @return array{0:DateTimeImmutable,1:DateTimeImmutable} */
    public function window(array $shift, string $workDate): array
    {
        $start = new DateTimeImmutable($workDate . ' ' . substr((string) $shift['start_time'], 0, 5));
        $endDate = $this->isOvernight($shift) ? (new DateTimeImmutable($workDate))->modify('+1 day')->format('Y-m-d') : $workDate;
        $end = new DateTimeImmutable($endDate . ' ' . substr((string) $shift['end_time'], 0, 5));
        return [$start, $end];
    }

    /** When the sign-in button opens (office shifts). */
    public function opensAt(array $shift, string $workDate): DateTimeImmutable
    {
        $before = $shift['opens_before_min'] !== null
            ? (int) $shift['opens_before_min']
            : max(0, $this->minutes(substr((string) App::settings()->get('work_start_time', '09:00'), 0, 5)) - $this->minutes(substr((string) App::settings()->get('sign_in_opens_at', '08:50'), 0, 5)));
        return $this->window($shift, $workDate)[0]->modify("-$before minutes");
    }

    /** The work-date a moment belongs to for this shift, or null if outside the shift window. */
    public function workDateFor(array $shift, DateTimeImmutable $now): ?string
    {
        // check today and yesterday as possible start days (covers overnight shifts past midnight)
        foreach ([$now->format('Y-m-d'), $now->modify('-1 day')->format('Y-m-d')] as $d) {
            [$start, $end] = $this->window($shift, $d);
            if ($now >= $this->opensAt($shift, $d) && $now < $end) {
                return $d;
            }
            if ($now >= $start && $now < $end) {
                return $d;
            }
        }
        return null;
    }

    /** Active minutes needed for a full day on this shift (0 = window length minus a fixed break). */
    public function fullDayMinutes(array $shift, string $workDate): int
    {
        if ((int) $shift['full_day_minutes'] > 0) {
            return (int) $shift['full_day_minutes'];
        }
        [$start, $end] = $this->window($shift, $workDate);
        $mins = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
        if (!$shift['break_flexible'] && $shift['break_start'] && $shift['break_end']) {
            $mins -= max(0, $this->minutes(substr((string) $shift['break_end'], 0, 5)) - $this->minutes(substr((string) $shift['break_start'], 0, 5)));
        }
        return max(30, $mins);
    }

    /** The fixed break window inside a shift day, or null for a flexible break. @return array{0:DateTimeImmutable,1:DateTimeImmutable}|null */
    public function breakWindow(array $shift, string $workDate): ?array
    {
        if ($shift['break_flexible'] || !$shift['break_start'] || !$shift['break_end']) {
            return null;
        }
        [$start] = $this->window($shift, $workDate);
        $bs = new DateTimeImmutable($workDate . ' ' . substr((string) $shift['break_start'], 0, 5));
        $be = new DateTimeImmutable($workDate . ' ' . substr((string) $shift['break_end'], 0, 5));
        // for an overnight shift a break time earlier than the start is on the next day
        if ($this->isOvernight($shift)) {
            if ($bs < $start) { $bs = $bs->modify('+1 day'); }
            if ($be < $start) { $be = $be->modify('+1 day'); }
        }
        return $be > $bs ? [$bs, $be] : null;
    }

    public function save(array $input, ?int $id, ?int $userId): int
    {
        $data = Validator::validate($input, [
            'name' => 'required|max:80',
            'mode' => 'required|in:office,remote',
            'start_time' => 'required|time',
            'end_time' => 'required|time',
            'full_day_minutes' => 'nullable|int',
        ]);
        $row = [
            'name' => $data['name'],
            'mode' => $data['mode'],
            'start_time' => substr($data['start_time'], 0, 5) . ':00',
            'end_time' => substr($data['end_time'], 0, 5) . ':00',
            'weekly_off' => implode(',', array_values(array_filter(array_map('intval', (array) ($input['weekly_off'] ?? [])), fn ($n) => $n >= 1 && $n <= 7))),
            'grace_minutes' => ($input['grace_minutes'] ?? '') === '' ? null : max(0, (int) $input['grace_minutes']),
            'opens_before_min' => ($input['opens_before_min'] ?? '') === '' ? null : max(0, (int) $input['opens_before_min']),
            'full_day_minutes' => isset($input['full_day_minutes_h']) && $input['full_day_minutes_h'] !== ''
                ? max(0, (int) round((float) $input['full_day_minutes_h'] * 60))
                : max(0, (int) ($input['full_day_minutes'] ?? 0)),
            'break_flexible' => !empty($input['break_flexible']) ? 1 : 0,
            'break_start' => !empty($input['break_start']) ? substr((string) $input['break_start'], 0, 5) . ':00' : null,
            'break_end' => !empty($input['break_end']) ? substr((string) $input['break_end'], 0, 5) . ':00' : null,
            'is_active' => isset($input['is_active']) ? (!empty($input['is_active']) ? 1 : 0) : 1,
        ];
        if ($id) {
            App::db()->update('shifts', $row, ['id' => $id]);
            App::audit()->log('shift.updated', 'shift', $id, $data['name'], null, $row, $userId);
            return $id;
        }
        $id = App::db()->insert('shifts', $row);
        App::audit()->log('shift.created', 'shift', $id, $data['name'], null, $row, $userId);
        return (int) $id;
    }

    public function delete(int $id, ?int $userId): void
    {
        $shift = $this->find($id) ?? throw new BusinessRuleException('Shift not found.');
        App::db()->update('shifts', ['deleted_at' => date('Y-m-d H:i:s')], ['id' => $id]);
        App::db()->query('UPDATE employees SET shift_id = NULL WHERE shift_id = :id', ['id' => $id]);
        App::audit()->log('shift.deleted', 'shift', $id, $shift['name'], null, null, $userId);
    }

    public function label(array $shift): string
    {
        $fmt = static fn (string $t) => date('h:i A', strtotime('2000-01-01 ' . substr($t, 0, 5)));
        return $fmt($shift['start_time']) . ' – ' . $fmt($shift['end_time']) . ($this->isOvernight($shift) ? ' (next day)' : '');
    }

    private function minutes(string $hm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hm) + [0, 0]);
        return $h * 60 + $m;
    }
}
