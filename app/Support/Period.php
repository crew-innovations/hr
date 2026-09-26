<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A payroll month "YYYY-MM".
 */
final class Period
{
    private function __construct(public readonly int $year, public readonly int $month)
    {
    }

    public static function fromString(string $period): self
    {
        if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $m)) {
            throw new InvalidArgumentException("Invalid payroll period [$period].");
        }
        return new self((int) $m[1], (int) $m[2]);
    }

    public static function fromDate(string|DateTimeImmutable $date): self
    {
        $d = $date instanceof DateTimeImmutable ? $date : new DateTimeImmutable($date);
        return new self((int) $d->format('Y'), (int) $d->format('n'));
    }

    public static function current(): self
    {
        return self::fromDate(new DateTimeImmutable('today'));
    }

    public static function isValid(?string $period): bool
    {
        return is_string($period) && (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period);
    }

    public function __toString(): string
    {
        return sprintf('%04d-%02d', $this->year, $this->month);
    }

    public function key(): string
    {
        return (string) $this;
    }

    public function start(): DateTimeImmutable
    {
        return new DateTimeImmutable(sprintf('%04d-%02d-01', $this->year, $this->month));
    }

    public function end(): DateTimeImmutable
    {
        return $this->start()->modify('last day of this month');
    }

    public function daysInMonth(): int
    {
        return (int) $this->start()->format('t');
    }

    public function previous(): self
    {
        return self::fromDate($this->start()->modify('-1 month'));
    }

    public function next(): self
    {
        return self::fromDate($this->start()->modify('+1 month'));
    }

    public function label(): string
    {
        return $this->start()->format('F Y');
    }

    /** @return list<string> Y-m-d dates of the month */
    public function dates(): array
    {
        $dates = [];
        for ($d = 1, $n = $this->daysInMonth(); $d <= $n; $d++) {
            $dates[] = sprintf('%04d-%02d-%02d', $this->year, $this->month, $d);
        }
        return $dates;
    }

    public function contains(string $date): bool
    {
        return str_starts_with($date, $this->key() . '-');
    }

    public function compare(self $other): int
    {
        return strcmp($this->key(), $other->key());
    }
}
