<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use DateTimeImmutable;

/**
 * Office hours of a given day. Saturdays can have their own start and end time
 * (Settings → Attendance); the sign-in button then opens the same number of
 * minutes before the Saturday start as it does on other days.
 */
final class WorkHours
{
    /** Whether the date uses the separate Saturday hours. */
    public static function isShortDay(string $date): bool
    {
        return App::settings()->bool('saturday_hours_enabled') && (int) date('N', strtotime($date)) === 6;
    }

    /** Work start time of the day, "H:i". */
    public static function start(string $date): string
    {
        return self::isShortDay($date)
            ? self::hm((string) App::settings()->get('saturday_start_time', '09:00'))
            : self::hm((string) App::settings()->get('work_start_time', '09:00'));
    }

    /** Work end time of the day, "H:i". */
    public static function end(string $date): string
    {
        return self::isShortDay($date)
            ? self::hm((string) App::settings()->get('saturday_end_time', '14:00'))
            : self::hm((string) App::settings()->get('work_end_time', '18:00'));
    }

    /** When the sign-in button opens, "H:i". */
    public static function opensAt(string $date): string
    {
        $opens = self::hm((string) App::settings()->get('sign_in_opens_at', '08:50'));
        if (!self::isShortDay($date)) {
            return $opens;
        }
        $before = max(0, self::minutes(self::hm((string) App::settings()->get('work_start_time', '09:00'))) - self::minutes($opens));
        return self::fromMinutes(max(0, self::minutes(self::start($date)) - $before));
    }

    /** One of the day's times as a date-time: 'start', 'end' or 'opens'. */
    public static function at(string $date, string $which): DateTimeImmutable
    {
        $time = match ($which) {
            'start' => self::start($date),
            'end' => self::end($date),
            default => self::opensAt($date),
        };
        return new DateTimeImmutable($date . ' ' . $time);
    }

    /** "09:00 AM – 02:00 PM" for Saturdays, or null when Saturdays follow the normal hours. */
    public static function saturdayLabel(): ?string
    {
        if (!App::settings()->bool('saturday_hours_enabled')) {
            return null;
        }
        $fmt = static fn (string $t) => date('h:i A', strtotime('2000-01-01 ' . $t));
        return $fmt(self::hm((string) App::settings()->get('saturday_start_time', '09:00'))) . ' – ' . $fmt(self::hm((string) App::settings()->get('saturday_end_time', '14:00')));
    }

    private static function hm(string $time): string
    {
        return substr(trim($time), 0, 5);
    }

    private static function minutes(string $hm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hm) + [0, 0]);
        return $h * 60 + $m;
    }

    private static function fromMinutes(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
