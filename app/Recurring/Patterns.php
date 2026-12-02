<?php

namespace App\Recurring;

use App\Enums\Frequency;
use DateTimeImmutable;

/**
 * What can be read in a few payments, with whole numbers and fixed thresholds (docs/FINANCE.md
 * R-22, R-24): the frequency at which they come back, the changes of an established price, a
 * payment or a month out of the ordinary. Nothing here reads the database; every answer can be
 * worked out by hand from the figures given, and each is a proposal for a person to check.
 *
 * The tolerance on amounts and the idea of asking for payments in a row come from the schedule
 * finder of Actual Budget (MIT); see THIRD_PARTY_NOTICES.md.
 */
final class Patterns
{
    /** Two amounts within 7,5 % of each other are "about the same": what tells a price from a bill that varies. */
    public const TOLERANCE_PER_THOUSAND = 75;

    /** An unusual payment is not named from fewer earlier payments of the same label than this. */
    public const UNUSUAL_FEWEST = 5;

    /** …and is at least this many euro cents above their median, so that small change is never an alert. */
    public const UNUSUAL_FLOOR_CENTS = 2000;

    /** A month of a category is compared with the six months before it, of which this many at least must be known. */
    public const CATEGORY_MONTHS = 6;

    public const CATEGORY_FEWEST_MONTHS = 3;

    public const CATEGORY_FLOOR_CENTS = 5000;

    /**
     * The frequency the latest payments follow, counted back from the last one for as long as
     * each gap fits the same frequency; none when the latest gap fits no frequency or too few
     * payments follow it (Frequency::fewestPayments()).
     *
     * @param  list<string>  $days  the days of the payments as YYYY-MM-DD, oldest first
     * @return array{0: Frequency, 1: int}|null the frequency, and how many of the latest payments follow it
     */
    public static function frequency(array $days): ?array
    {
        $count = count($days);
        if ($count < 2) {
            return null;
        }
        $frequency = Frequency::ofGap(self::gap($days[$count - 2], $days[$count - 1]));
        if ($frequency === null) {
            return null;
        }
        $following = 2;
        for ($at = $count - 2; $at >= 1 && Frequency::ofGap(self::gap($days[$at - 1], $days[$at])) === $frequency; $at--) {
            $following++;
        }

        return $following >= $frequency->fewestPayments() ? [$frequency, $following] : null;
    }

    /**
     * Whole days from one calendar day to a later one.
     */
    public static function gap(string $from, string $to): int
    {
        return (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days;
    }

    /**
     * Whether an amount is about another: within the tolerance of that other one. The gap is never
     * multiplied: an amount at the limit of what is entered stays a whole number.
     */
    public static function about(int $amount, int $reference): bool
    {
        return abs($amount - $reference) <= intdiv(abs($reference) * self::TOLERANCE_PER_THOUSAND, 1000);
    }

    /**
     * The middle amount; of an even number, the mean of the two middle ones, rounded half away from zero.
     *
     * @param  non-empty-list<int>  $amounts
     */
    public static function median(array $amounts): int
    {
        sort($amounts);
        $middle = intdiv(count($amounts), 2);
        if (count($amounts) % 2 === 1) {
            return $amounts[$middle];
        }
        $sum = $amounts[$middle - 1] + $amounts[$middle];

        return $sum < 0 ? -intdiv(-$sum + 1, 2) : intdiv($sum + 1, 2);
    }

    /**
     * Whether payments have a price: they are all about the same amount — each within the
     * tolerance of their median —, or most of them repeat, to the cent, the payment before them. A
     * subscription whose price went up once still has a price; a charge that differs every time
     * has none.
     *
     * @param  non-empty-list<int>  $amounts  in the order they were paid
     */
    public static function steady(array $amounts): bool
    {
        $median = self::median($amounts);
        $close = true;
        $repeats = 0;
        foreach ($amounts as $at => $amount) {
            $close = $close && self::about($amount, $median);
            $repeats += $at > 0 && $amount === $amounts[$at - 1] ? 1 : 0;
        }

        return $close || 2 * $repeats > count($amounts) - 1;
    }

    /**
     * The changes of an established price along payments: a payment whose amount differs from the
     * one before it, when the two before it were equal to the cent. A charge whose amount varies
     * every time has no established price, hence no change. Each change says whether it lasted:
     * yes when the next payment repeats the new amount, no when it goes back to the old one — a
     * one-off: a double payment, an adjustment —, unknown otherwise.
     *
     * @param  list<array{0: string, 1: int, 2: string}>  $payments  day, amount in cents and identifier, oldest first
     * @return list<array{on: string, id: string, from: int, to: int, lasting: ?bool}>
     */
    public static function priceChanges(array $payments): array
    {
        $changes = [];
        for ($at = 2; $at < count($payments); $at++) {
            [$before, $old, $new] = [$payments[$at - 2][1], $payments[$at - 1][1], $payments[$at][1]];
            if ($before !== $old || $new === $old) {
                continue;
            }
            $next = $payments[$at + 1][1] ?? null;
            $changes[] = [
                'on' => $payments[$at][0], 'id' => $payments[$at][2], 'from' => $old, 'to' => $new,
                'lasting' => match (true) {
                    $next === $new => true,
                    $next === $old => false,
                    default => null,
                },
            ];
        }

        return $changes;
    }

    /**
     * Whether a payment is unusually high beside the earlier ones of the same label: more than
     * every one of them, at least twice their median, and at least 20,00 above it. Never said
     * from fewer than five earlier payments: a habit needs a history.
     *
     * @param  int  $amount  what was paid, as a positive number of cents
     * @param  list<int>  $earlier  what was paid before, positive too
     * @return array{median: int, highest: int, count: int}|null what it was compared with, when it is unusual
     */
    public static function unusual(int $amount, array $earlier): ?array
    {
        if (count($earlier) < self::UNUSUAL_FEWEST) {
            return null;
        }
        [$median, $highest] = [self::median($earlier), max($earlier)];

        return $amount > $highest && $amount >= 2 * $median && $amount - $median >= self::UNUSUAL_FLOOR_CENTS
            ? ['median' => $median, 'highest' => $highest, 'count' => count($earlier)]
            : null;
    }

    /**
     * Whether a month of spending is well above earlier months: at least one and a half times
     * their median and 50,00 above it. Never said from fewer than three earlier months, nor when
     * their median is nothing.
     *
     * @param  int  $month  what was spent, as a positive number of cents
     * @param  list<int>  $earlier  what was spent in each earlier month taken as a reference
     * @return int|null the median it was compared with, when the month stands out
     */
    public static function increase(int $month, array $earlier): ?int
    {
        if (count($earlier) < self::CATEGORY_FEWEST_MONTHS) {
            return null;
        }
        $median = self::median($earlier);

        return $median > 0 && 2 * $month >= 3 * $median && $month - $median >= self::CATEGORY_FLOOR_CENTS ? $median : null;
    }
}
