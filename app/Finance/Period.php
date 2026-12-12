<?php

namespace App\Finance;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A period of calendar days, both ends included: a calendar month, a calendar year, or any two
 * days (docs/FINANCE.md R-21).
 */
final readonly class Period
{
    private function __construct(public CarbonImmutable $from, public CarbonImmutable $to) {}

    public static function month(int $year, int $month): self
    {
        $first = CarbonImmutable::create($year, $month, 1)->startOfDay();

        return new self($first, $first->endOfMonth()->startOfDay());
    }

    public static function year(int $year): self
    {
        return new self(CarbonImmutable::create($year, 1, 1)->startOfDay(), CarbonImmutable::create($year, 12, 31)->startOfDay());
    }

    /**
     * @param  string  $from  a day, as YYYY-MM-DD
     * @param  string  $to  a day not before the first
     */
    public static function between(string $from, string $to): self
    {
        foreach ([$from, $to] as $day) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}\z/', $day) !== 1 || ! checkdate((int) substr($day, 5, 2), (int) substr($day, 8, 2), (int) substr($day, 0, 4))) {
                throw new InvalidArgumentException('Une période va d’un jour à un autre, tous deux valides.');
            }
        }
        if ($to < $from) {
            throw new InvalidArgumentException('Une période finit le jour où elle commence, ou après.');
        }

        return new self(CarbonImmutable::parse($from)->startOfDay(), CarbonImmutable::parse($to)->startOfDay());
    }

    /**
     * The periods the screens offer by name, around the day given as today.
     */
    public static function named(string $name, CarbonImmutable $today): ?self
    {
        return match ($name) {
            'this-month' => self::month($today->year, $today->month),
            'last-month' => self::month($today->subMonthNoOverflow()->year, $today->subMonthNoOverflow()->month),
            'this-year' => self::year($today->year),
            'last-year' => self::year($today->year - 1),
            default => null,
        };
    }

    public function isMonth(): bool
    {
        return $this->from->day === 1 && $this->to->equalTo($this->from->endOfMonth()->startOfDay());
    }

    public function isYear(): bool
    {
        return $this->from->month === 1 && $this->from->day === 1 && $this->to->year === $this->from->year && $this->to->month === 12 && $this->to->day === 31;
    }

    /**
     * Not over yet: its last day is today or still to come.
     */
    public function isUnfinished(CarbonImmutable $today): bool
    {
        return $this->to->greaterThanOrEqualTo($today->startOfDay());
    }

    /**
     * The period just before: the month before a calendar month, the year before a calendar year,
     * as many days before otherwise.
     */
    public function before(): self
    {
        return match (true) {
            $this->isMonth() => self::month($this->from->subMonthNoOverflow()->year, $this->from->subMonthNoOverflow()->month),
            $this->isYear() => self::year($this->from->year - 1),
            default => new self($this->from->subDays($this->days()), $this->from->subDay()),
        };
    }

    /**
     * The same period one year earlier (the 29th of February becomes the 28th).
     */
    public function yearBefore(): self
    {
        return $this->isMonth()
            ? self::month($this->from->year - 1, $this->from->month)
            : new self($this->from->subYearNoOverflow(), $this->to->subYearNoOverflow());
    }

    /**
     * What is over of this period on a given day: from its first day to the day before — the day
     * in progress is left out, its lines are not all known (R-21). The period itself once it is
     * finished; nothing while none of its days is over.
     */
    public function elapsed(CarbonImmutable $today): ?self
    {
        $yesterday = $today->startOfDay()->subDay();
        if ($yesterday->lessThan($this->from)) {
            return null;
        }

        return $this->to->lessThanOrEqualTo($yesterday) ? $this : new self($this->from, $yesterday);
    }

    /**
     * The part of this period that answers the elapsed part of another one, to compare the two at
     * equal dates (R-21): for a year, up to the same day of the same month — the 29th of February
     * answers the 28th where there is none —; otherwise as many days from its first day. Never
     * beyond its own last day: a shorter month is then taken whole.
     */
    public function alike(self $elapsed): self
    {
        if ($this->isYear()) {
            $month = CarbonImmutable::create($this->from->year, $elapsed->to->month, 1)->startOfDay();
            $end = $month->addDays(min($elapsed->to->day, $month->daysInMonth) - 1);
        } else {
            $end = $this->from->addDays($elapsed->days() - 1);
        }

        return new self($this->from, $end->greaterThan($this->to) ? $this->to : $end);
    }

    public function days(): int
    {
        // DateInterval counts whole days as an integer.
        return (int) $this->from->diff($this->to)->days + 1;
    }

    public function label(): string
    {
        return match (true) {
            $this->isMonth() => $this->from->locale('fr')->translatedFormat('F Y'),
            $this->isYear() => (string) $this->from->year,
            default => 'du '.$this->from->format('d/m/Y').' au '.$this->to->format('d/m/Y'),
        };
    }
}
