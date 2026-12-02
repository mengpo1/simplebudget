<?php

namespace App\Enums;

/**
 * How often a recurring expense comes back (docs/FINANCE.md R-22).
 */
enum Frequency: string
{
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case HalfYearly = 'half_yearly';
    case Yearly = 'yearly';

    public function label(): string
    {
        return match ($this) {
            self::Weekly => 'hebdomadaire',
            self::Monthly => 'mensuelle',
            self::Quarterly => 'trimestrielle',
            self::HalfYearly => 'semestrielle',
            self::Yearly => 'annuelle',
        };
    }

    /**
     * How many days may separate two payments in a row: the length of the calendar period, and a
     * few days either way for week-ends, bank holidays and collection dates. The windows do not
     * overlap: a gap between two payments names one frequency at most.
     *
     * @return array{0: int, 1: int} fewest and most days
     */
    public function window(): array
    {
        return match ($this) {
            self::Weekly => [5, 9],
            self::Monthly => [25, 35],
            self::Quarterly => [83, 98],
            self::HalfYearly => [173, 192],
            self::Yearly => [350, 381],
        };
    }

    /**
     * How many payments in a row make it credible: chance repeats a weekly purchase more easily
     * than a yearly one, and two years are long to wait for a yearly payment.
     */
    public function fewestPayments(): int
    {
        return match ($this) {
            self::Weekly => 4,
            self::Yearly => 2,
            default => 3,
        };
    }

    public function perYear(): int
    {
        return match ($this) {
            self::Weekly => 52,
            self::Monthly => 12,
            self::Quarterly => 4,
            self::HalfYearly => 2,
            self::Yearly => 1,
        };
    }

    /**
     * What one payment of this amount comes to over a year at this frequency: an equivalent, not a payment.
     */
    public function yearlyEquivalent(int $cents): int
    {
        return $cents * $this->perYear();
    }

    /**
     * The same over a month: a twelfth of the year, rounded to the cent, half away from zero.
     */
    public function monthlyEquivalent(int $cents): int
    {
        $year = abs($this->yearlyEquivalent($cents));
        $month = intdiv($year * 2 + 12, 24);

        return $cents < 0 ? -$month : $month;
    }

    /**
     * The frequency that a gap of this many days between two payments names, if any.
     */
    public static function ofGap(int $days): ?self
    {
        foreach (self::cases() as $frequency) {
            if ($days >= $frequency->window()[0] && $days <= $frequency->window()[1]) {
                return $frequency;
            }
        }

        return null;
    }
}
