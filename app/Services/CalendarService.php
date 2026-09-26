<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Support\Period;

/**
 * Weekends and public holidays.
 */
class CalendarService
{
    /** @var array<string,array<string,string>> period => [date => name] */
    private array $holidayCache = [];

    /** @return array<string,string> date => holiday name */
    public function holidays(Period $period): array
    {
        $key = $period->key();
        if (!isset($this->holidayCache[$key])) {
            $rows = App::db()->fetchAll(
                'SELECT holiday_date, name FROM holidays WHERE holiday_date BETWEEN :s AND :e',
                ['s' => $period->start()->format('Y-m-d'), 'e' => $period->end()->format('Y-m-d')]
            );
            $this->holidayCache[$key] = array_column($rows, 'name', 'holiday_date');
        }
        return $this->holidayCache[$key];
    }

    public function flush(): void
    {
        $this->holidayCache = [];
    }

    public function isWeekend(string $date): bool
    {
        return in_array((int) date('N', strtotime($date)), App::settings()->weekendDays(), true);
    }

    public function isHoliday(string $date): bool
    {
        return isset($this->holidays(Period::fromDate($date))[$date]);
    }

    /** Working date = not weekend and not a public holiday. */
    public function isWorkingDate(string $date): bool
    {
        return !$this->isWeekend($date) && !$this->isHoliday($date);
    }

    /** @return list<string> */
    public function workingDates(Period $period): array
    {
        return array_values(array_filter($period->dates(), fn ($d) => $this->isWorkingDate($d)));
    }

    /**
     * Working days (in half-days) used as the payroll divisor, according to
     * the configured salary calculation method.
     */
    public function payrollWorkingDaysHalves(Period $period): int
    {
        $method = (string) App::settings()->get('salary_calculation_method', 'fixed_days');
        return match ($method) {
            'calendar_days' => $period->daysInMonth() * 2,
            'actual_working_days' => max(1, count($this->workingDates($period))) * 2,
            default => max(1, \App\Support\Days::toHalves((string) App::settings()->get('working_days', '26'))),
        };
    }
}
