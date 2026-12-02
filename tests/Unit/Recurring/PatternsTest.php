<?php

namespace Tests\Unit\Recurring;

use App\Enums\Frequency;
use App\Recurring\Patterns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a few payments tell (docs/FINANCE.md R-22, R-24): frequency, changes of an established
 * price, a payment or a month out of the ordinary. Every expected answer is read on a calendar or
 * worked out by hand from the thresholds written in the rules.
 */
class PatternsTest extends TestCase
{
    public function test_amounts_at_the_limit_of_what_is_entered_stay_whole_numbers(): void
    {
        $limit = 99999999999999999;   // 999 999 999 999 999,99
        $this->assertTrue(Patterns::about(-$limit, -$limit));
        $this->assertFalse(Patterns::about(-699, -$limit));
        $this->assertFalse(Patterns::about(-$limit, -699));
        // 7,5 % of the limit is 74 999 999 999 999,9999…: a gap of 74 999 999 999 999,99 is within, one cent more is not.
        $this->assertTrue(Patterns::about(-$limit + 7499999999999999, -$limit));
        $this->assertFalse(Patterns::about(-$limit + 7500000000000000, -$limit));
        // 52 payments a year, and a twelfth of the year a month: exact, without any rounding left to chance.
        $this->assertSame(5199999999999999948, Frequency::Weekly->yearlyEquivalent($limit));
        $this->assertSame(433333333333333329, Frequency::Weekly->monthlyEquivalent($limit));
        $this->assertSame(-433333333333333329, Frequency::Weekly->monthlyEquivalent(-$limit));
        // The rounding of a twelfth, half away from zero: 0,05 a year is nothing a month (0,0042), 0,06 is a cent (0,005).
        $this->assertSame([0, 1, -1, 108], [Frequency::Yearly->monthlyEquivalent(5), Frequency::Yearly->monthlyEquivalent(6), Frequency::Yearly->monthlyEquivalent(-6), Frequency::Quarterly->monthlyEquivalent(325)]);
    }

    /**
     * @return array<string, array{list<string>, ?array{0: Frequency, 1: int}}>
     */
    public static function payments(): array
    {
        return [
            // The 5th of each month; April's falls on a Sunday and is taken on Monday the 6th: gaps of 31, 28, 32, 29.
            'monthly, moved by a week-end' => [['2026-01-05', '2026-02-05', '2026-03-05', '2026-04-06', '2026-05-05'], [Frequency::Monthly, 5]],
            'monthly, the fewest: three payments' => [['2026-01-31', '2026-02-28', '2026-03-31'], [Frequency::Monthly, 3]],
            'two payments a month apart say nothing yet' => [['2026-01-05', '2026-02-05'], null],
            // Card payments of a monthly subscription, posted one to three days late: gaps of 33, 26, 32.
            'monthly, posted late' => [['2026-01-01', '2026-02-03', '2026-03-01', '2026-04-02'], [Frequency::Monthly, 4]],
            // Gaps of 36 and 24 days are outside the 25 to 35 of a month.
            'a gap too long for a month' => [['2026-01-01', '2026-02-06', '2026-03-06'], null],
            'a gap too short for a month' => [['2026-01-01', '2026-02-01', '2026-02-25'], null],
            // Earlier payments in disorder do not matter: the last four follow.
            'regular lately, irregular before' => [['2025-06-01', '2025-06-20', '2025-11-02', '2025-12-01', '2026-01-02', '2026-02-01'], [Frequency::Monthly, 4]],
            // Every Saturday: four payments at least.
            'weekly' => [['2026-03-07', '2026-03-14', '2026-03-21', '2026-03-28'], [Frequency::Weekly, 4]],
            'weekly, three payments are too few' => [['2026-03-07', '2026-03-14', '2026-03-21'], null],
            // Shopping every two or three days is no rhythm: gaps of 2, 3, 2.
            'purchases every few days' => [['2026-03-02', '2026-03-04', '2026-03-07', '2026-03-09'], null],
            // Gaps of 14 days fit no frequency.
            'every two weeks' => [['2026-03-02', '2026-03-16', '2026-03-30', '2026-04-13'], null],
            // Quarter days: 15 January, April, July: 90 and 91 days.
            'quarterly' => [['2026-01-15', '2026-04-15', '2026-07-15'], [Frequency::Quarterly, 3]],
            // 181 and 184 days.
            'half-yearly' => [['2025-01-10', '2025-07-10', '2026-01-10'], [Frequency::HalfYearly, 3]],
            // Two payments a year apart are enough to ask: 372 days.
            'yearly, from two payments' => [['2025-03-02', '2026-03-09'], [Frequency::Yearly, 2]],
            'yearly, a leap year between' => [['2023-09-01', '2024-09-02', '2025-09-01'], [Frequency::Yearly, 3]],
            // The latest gap decides: a month after a year of quarters is no quarter any more, and two payments are no month.
            'a rhythm that just broke' => [['2025-07-15', '2025-10-15', '2026-01-15', '2026-02-15'], null],
            // Two payments the same day break the run: the label carries two things, to be told apart by their amount.
            'two payments the same day' => [['2026-01-05', '2026-02-05', '2026-03-05', '2026-03-05'], null],
            'one payment' => [['2026-01-05'], null],
            'none' => [[], null],
        ];
    }

    /**
     * @param  list<string>  $days
     * @param  array{0: Frequency, 1: int}|null  $expected
     */
    #[DataProvider('payments')]
    public function test_the_frequency_the_latest_payments_follow(array $days, ?array $expected): void
    {
        $this->assertSame($expected, Patterns::frequency($days));
    }

    public function test_the_windows_of_the_frequencies_do_not_overlap_and_name_one_frequency_at_most(): void
    {
        $named = [];
        for ($days = 0; $days <= 400; $days++) {
            $named[$days] = Frequency::ofGap($days)?->value;
        }
        // Read on the rule: 5 to 9 days, 25 to 35, 83 to 98, 173 to 192, 350 to 381.
        $this->assertSame([null, 'weekly', 'weekly', null], [$named[4], $named[5], $named[9], $named[10]]);
        $this->assertSame([null, 'monthly', 'monthly', null], [$named[24], $named[25], $named[35], $named[36]]);
        $this->assertSame([null, 'quarterly', 'quarterly', null], [$named[82], $named[83], $named[98], $named[99]]);
        $this->assertSame([null, 'half_yearly', 'half_yearly', null], [$named[172], $named[173], $named[192], $named[193]]);
        $this->assertSame([null, 'yearly', 'yearly', null], [$named[349], $named[350], $named[381], $named[382]]);
        $this->assertSame(5 + 11 + 16 + 20 + 32, count(array_filter($named)));

        $this->assertSame(31, Patterns::gap('2026-01-05', '2026-02-05'));
        $this->assertSame(366, Patterns::gap('2024-02-01', '2025-02-01'));   // across the 29th of February
        $this->assertSame(0, Patterns::gap('2026-03-29', '2026-03-29'));     // the day clocks change
    }

    public function test_what_a_payment_comes_to_over_a_month_and_a_year(): void
    {
        // 13,49 a month: 161,88 a year. 120,00 a year: 10,00 a month. 100,00 a year: 8,33 a month (8,333…).
        $this->assertSame([1349, 16188], [Frequency::Monthly->monthlyEquivalent(1349), Frequency::Monthly->yearlyEquivalent(1349)]);
        $this->assertSame([1000, 12000], [Frequency::Yearly->monthlyEquivalent(12000), Frequency::Yearly->yearlyEquivalent(12000)]);
        $this->assertSame(833, Frequency::Yearly->monthlyEquivalent(10000));
        // 50,00 a quarter: 200,00 a year, 16,67 a month (16,666…). 99,00 every six months: 198,00 and 16,50.
        $this->assertSame([1667, 20000], [Frequency::Quarterly->monthlyEquivalent(5000), Frequency::Quarterly->yearlyEquivalent(5000)]);
        $this->assertSame([1650, 19800], [Frequency::HalfYearly->monthlyEquivalent(9900), Frequency::HalfYearly->yearlyEquivalent(9900)]);
        // 30,00 a week: 1 560,00 a year, 130,00 a month. 0,05 a year: 0,00 a month (0,4 cent); 0,06: 0,01 (half a cent, away from zero).
        $this->assertSame([13000, 156000], [Frequency::Weekly->monthlyEquivalent(3000), Frequency::Weekly->yearlyEquivalent(3000)]);
        $this->assertSame([0, 1], [Frequency::Yearly->monthlyEquivalent(5), Frequency::Yearly->monthlyEquivalent(6)]);
        // Signed like the register: a payment is negative, and so are its equivalents.
        $this->assertSame([-1667, -20000], [Frequency::Quarterly->monthlyEquivalent(-5000), Frequency::Quarterly->yearlyEquivalent(-5000)]);
    }

    public function test_amounts_about_the_same_and_their_median(): void
    {
        // 7,5 % of 100,00 is 7,50: 107,50 is about 100,00, 107,51 is not; signs do not matter.
        $this->assertTrue(Patterns::about(10750, 10000));
        $this->assertFalse(Patterns::about(10751, 10000));
        $this->assertTrue(Patterns::about(-9250, -10000));
        $this->assertFalse(Patterns::about(-9249, -10000));
        $this->assertTrue(Patterns::about(0, 0));
        $this->assertFalse(Patterns::about(1, 0));

        $this->assertSame(70, Patterns::median([120, 35, 70, 60, 150, 45, 80]));
        $this->assertSame(65, Patterns::median([60, 70, 35, 150]));    // (60 + 70) / 2
        $this->assertSame(66, Patterns::median([60, 71]));             // 65,5, half away from zero
        $this->assertSame(-66, Patterns::median([-60, -71]));
        $this->assertSame(7, Patterns::median([7]));

        // 13,49 three times and 13,99 once: all within 7,5 % of 13,49. With 14,99, one is 11 % away.
        $this->assertTrue(Patterns::steady([-1349, -1349, -1399, -1349]));
        $this->assertFalse(Patterns::steady([-6137, -8420, -5510, -7090]));
        // A price that went up by 11 % once: eight payments, of which six repeat the one before — it still has a price.
        $this->assertTrue(Patterns::steady([-1349, -1349, -1349, -1349, -1349, -1499, -1499, -1499]));
        $this->assertTrue(Patterns::steady([-1349, -1349, -1349, -1499]));    // two repeats of three
        // One repeat of two is not most of them; and amounts 30 % apart that never repeat have no price.
        $this->assertFalse(Patterns::steady([-1349, -1349, -1499]));
        $this->assertFalse(Patterns::steady([-1000, -1300, -1000, -1300]));
        $this->assertTrue(Patterns::steady([-999]));
    }

    public function test_changes_of_an_established_price(): void
    {
        $payments = fn (int ...$cents) => array_map(fn (int $amount, int $at) => [sprintf('2026-%02d-05', $at + 1), $amount, 'line-'.($at + 1)], $cents, array_keys($cents));
        $changes = fn (int ...$cents) => array_map(fn (array $change) => [$change['on'], $change['from'], $change['to'], $change['lasting']], Patterns::priceChanges($payments(...$cents)));

        // 13,49 until April, 14,99 from May on: one change, which lasted.
        $this->assertSame([['2026-05-05', -1349, -1499, true]], $changes(-1349, -1349, -1349, -1349, -1499, -1499));
        // The new price was paid once so far: nobody knows yet whether it lasts.
        $this->assertSame([['2026-04-05', -1349, -1499, null]], $changes(-1349, -1349, -1349, -1499));
        $this->assertSame('line-4', Patterns::priceChanges($payments(-1349, -1349, -1349, -1499))[0]['id']);
        // A double payment in March, back to the price in April: a one-off, and going back is no change.
        $this->assertSame([['2026-03-05', -999, -1998, false]], $changes(-999, -999, -1998, -999, -999));
        // Two prices in a row: each change is seen from a price paid twice.
        $this->assertSame([['2026-03-05', -999, -1099, true], ['2026-05-05', -1099, -1199, null]], $changes(-999, -999, -1099, -1099, -1199));
        // A price that went down is a change too.
        $this->assertSame([['2026-03-05', -2999, -1999, true]], $changes(-2999, -2999, -1999, -1999));
        // A charge that varies every time has no established price: nothing to report.
        $this->assertSame([], $changes(-6137, -8420, -5510, -7090, -6630));
        // The second payment already differs: the first price was paid once, it is not established.
        $this->assertSame([], $changes(-999, -1099, -1099));
        $this->assertSame([], $changes(-999, -999));
        $this->assertSame([], $changes());
    }

    public function test_a_payment_unusually_high_beside_the_earlier_ones(): void
    {
        $earlier = [3500, 6000, 8000, 12000, 4500, 15000, 7000];   // median 70,00, highest 150,00

        // 160,00: above every earlier payment, more than twice the median, 90,00 above it.
        $this->assertSame(['median' => 7000, 'highest' => 15000, 'count' => 7], Patterns::unusual(16000, $earlier));
        // 150,00 was already paid once; 145,00 is below it.
        $this->assertNull(Patterns::unusual(15000, $earlier));
        $this->assertNull(Patterns::unusual(14500, $earlier));
        // Above every earlier payment but less than twice the median: 50,00, 52,00, 55,00, 60,00, 61,00 then 99,00 (median 55,00).
        $this->assertNull(Patterns::unusual(10999, [5000, 5200, 5500, 6000, 6100]));
        $this->assertSame(['median' => 5500, 'highest' => 6100, 'count' => 5], Patterns::unusual(11000, [5000, 5200, 5500, 6000, 6100]));
        // Small change: 1,20 five times then 4,00 is more than three times the median, and only 2,80 above it.
        $this->assertNull(Patterns::unusual(400, [120, 120, 120, 120, 120]));
        // Exactly 20,00 above the median counts: 5,00 five times, then 25,00.
        $this->assertSame(['median' => 500, 'highest' => 500, 'count' => 5], Patterns::unusual(2500, [500, 500, 500, 500, 500]));
        $this->assertNull(Patterns::unusual(2499, [500, 500, 500, 500, 500]));
        // Four earlier payments are no history, whatever the amount.
        $this->assertNull(Patterns::unusual(100000, [500, 500, 500, 500]));
        $this->assertNull(Patterns::unusual(100000, []));
    }

    public function test_a_month_well_above_the_months_before(): void
    {
        // Median of 300,00, 320,00, 280,00, 310,00, 270,00, 290,00: (290 + 300) / 2 = 295,00.
        $earlier = [30000, 32000, 28000, 31000, 27000, 29000];
        // One and a half times 295,00 is 442,50.
        $this->assertSame(29500, Patterns::increase(44250, $earlier));
        $this->assertNull(Patterns::increase(44249, $earlier));
        // 60,00 after months of 20,00: three times the median, but only 40,00 above it.
        $this->assertNull(Patterns::increase(6000, [2000, 2000, 2000]));
        // 70,00 after months of 20,00: exactly 50,00 above.
        $this->assertSame(2000, Patterns::increase(7000, [2000, 2000, 2000]));
        // Two earlier months are no reference; neither are months of nothing.
        $this->assertNull(Patterns::increase(90000, [2000, 2000]));
        $this->assertNull(Patterns::increase(90000, [0, 0, 0, 5000]));
        $this->assertNull(Patterns::increase(0, [2000, 2000, 2000]));
    }
}
