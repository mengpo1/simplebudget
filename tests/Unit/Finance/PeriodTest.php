<?php

namespace Tests\Unit\Finance;

use App\Finance\Period;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Periods of calendar days (docs/FINANCE.md R-21). Expected days are read on a calendar.
 */
class PeriodTest extends TestCase
{
    private function days(Period $period): string
    {
        return $period->from->toDateString().' '.$period->to->toDateString();
    }

    public function test_a_month_and_a_year_are_whole_calendar_ones(): void
    {
        $this->assertSame('2026-02-01 2026-02-28', $this->days(Period::month(2026, 2)));
        $this->assertSame('2028-02-01 2028-02-29', $this->days(Period::month(2028, 2)));   // a leap year
        $this->assertSame('2026-12-01 2026-12-31', $this->days(Period::month(2026, 12)));
        $this->assertSame('2026-01-01 2026-12-31', $this->days(Period::year(2026)));

        $this->assertTrue(Period::month(2026, 2)->isMonth());
        $this->assertFalse(Period::month(2026, 2)->isYear());
        $this->assertTrue(Period::year(2026)->isYear());
        $this->assertFalse(Period::year(2026)->isMonth());
        $this->assertTrue(Period::between('2026-04-01', '2026-04-30')->isMonth());
        $this->assertFalse(Period::between('2026-04-01', '2026-04-29')->isMonth());
        $this->assertFalse(Period::between('2026-01-01', '2027-12-31')->isYear());
    }

    public function test_the_periods_offered_by_name_are_taken_around_today(): void
    {
        $today = CarbonImmutable::parse('2026-03-31 23:30');

        $this->assertSame('2026-03-01 2026-03-31', $this->days(Period::named('this-month', $today)));
        // The month before the 31st of March is February, not the 3rd of March.
        $this->assertSame('2026-02-01 2026-02-28', $this->days(Period::named('last-month', $today)));
        $this->assertSame('2026-01-01 2026-12-31', $this->days(Period::named('this-year', $today)));
        $this->assertSame('2025-01-01 2025-12-31', $this->days(Period::named('last-year', $today)));
        $this->assertSame('2025-12-01 2025-12-31', $this->days(Period::named('last-month', CarbonImmutable::parse('2026-01-15'))));
        $this->assertNull(Period::named('next-month', $today));
    }

    public function test_the_period_before_and_the_same_one_a_year_earlier(): void
    {
        $this->assertSame('2025-12-01 2025-12-31', $this->days(Period::month(2026, 1)->before()));
        $this->assertSame('2026-02-01 2026-02-28', $this->days(Period::month(2026, 3)->before()));
        $this->assertSame('2025-01-01 2025-12-31', $this->days(Period::year(2026)->before()));
        // Ten days, from the 11th to the 20th: the ten days before are the 1st to the 10th.
        $this->assertSame('2026-05-01 2026-05-10', $this->days(Period::between('2026-05-11', '2026-05-20')->before()));
        $this->assertSame(10, Period::between('2026-05-11', '2026-05-20')->days());
        $this->assertSame(1, Period::between('2026-05-11', '2026-05-11')->days());

        $this->assertSame('2025-03-01 2025-03-31', $this->days(Period::month(2026, 3)->yearBefore()));
        // February of a leap year, a year earlier: the whole of a shorter February.
        $this->assertSame('2027-02-01 2027-02-28', $this->days(Period::month(2028, 2)->yearBefore()));
        $this->assertSame('2025-01-01 2025-12-31', $this->days(Period::year(2026)->yearBefore()));
        $this->assertSame('2027-02-10 2027-02-28', $this->days(Period::between('2028-02-10', '2028-02-29')->yearBefore()));
    }

    public function test_a_period_is_unfinished_until_its_last_day_is_over(): void
    {
        $march = Period::month(2026, 3);

        $this->assertTrue($march->isUnfinished(CarbonImmutable::parse('2026-03-15')));
        $this->assertTrue($march->isUnfinished(CarbonImmutable::parse('2026-03-31 23:59')));   // its last day is not over
        $this->assertFalse($march->isUnfinished(CarbonImmutable::parse('2026-04-01 00:00')));
        $this->assertTrue($march->isUnfinished(CarbonImmutable::parse('2026-02-01')));         // still to come
    }

    public function test_what_is_over_of_a_period_and_the_same_dates_of_another(): void
    {
        $november = Period::month(2026, 11);

        // On the 16th, fifteen days are over: the day in progress is left out.
        $this->assertSame('2026-11-01 2026-11-15', $this->days($november->elapsed(CarbonImmutable::parse('2026-11-16 08:00'))));
        $this->assertSame('2026-11-01 2026-11-01', $this->days($november->elapsed(CarbonImmutable::parse('2026-11-02'))));
        // On the 1st no day is over; before the month, none either.
        $this->assertNull($november->elapsed(CarbonImmutable::parse('2026-11-01 23:59')));
        $this->assertNull($november->elapsed(CarbonImmutable::parse('2026-10-20')));
        // On the last day, the month still lacks a day; the day after, it is whole, and later too.
        $this->assertSame('2026-11-01 2026-11-29', $this->days($november->elapsed(CarbonImmutable::parse('2026-11-30'))));
        $this->assertSame('2026-11-01 2026-11-30', $this->days($november->elapsed(CarbonImmutable::parse('2026-12-01'))));
        $this->assertSame($november, $november->elapsed(CarbonImmutable::parse('2027-03-10')));

        // The first fifteen days of November beside those of October, and beside those of November a year earlier.
        $fifteen = Period::between('2026-11-01', '2026-11-15');
        $this->assertSame('2026-10-01 2026-10-15', $this->days($november->before()->alike($fifteen)));
        $this->assertSame('2025-11-01 2025-11-15', $this->days($november->yearBefore()->alike($fifteen)));
        // Thirty days of March beside February, which has twenty-eight: February whole. In a leap year, twenty-nine.
        $this->assertSame('2026-02-01 2026-02-28', $this->days(Period::month(2026, 2)->alike(Period::between('2026-03-01', '2026-03-30'))));
        $this->assertSame('2028-02-01 2028-02-29', $this->days(Period::month(2028, 2)->alike(Period::between('2028-03-01', '2028-03-30'))));
        // Thirty days of April beside March, which has thirty-one: the first thirty.
        $this->assertSame('2026-03-01 2026-03-30', $this->days(Period::month(2026, 3)->alike(Period::between('2026-04-01', '2026-04-30'))));

        // A year up to a day beside the year before up to the same day — not as many days: a leap day would shift it.
        $this->assertSame('2026-01-01 2026-11-15', $this->days(Period::year(2026)->alike(Period::between('2027-01-01', '2027-11-15'))));
        $this->assertSame('2028-01-01 2028-03-01', $this->days(Period::year(2028)->alike(Period::between('2029-01-01', '2029-03-01'))));
        $this->assertSame('2027-01-01 2027-03-01', $this->days(Period::year(2027)->alike(Period::between('2028-01-01', '2028-03-01'))));
        // The 29th of February answers the 28th of a year that has none.
        $this->assertSame('2027-01-01 2027-02-28', $this->days(Period::year(2027)->alike(Period::between('2028-01-01', '2028-02-29'))));
        $this->assertSame('2028-01-01 2028-02-28', $this->days(Period::year(2028)->alike(Period::between('2029-01-01', '2029-02-28'))));
        $this->assertSame('2025-01-01 2025-12-31', $this->days(Period::year(2025)->alike(Period::year(2026))));

        // Any two days: as many days from the first day of the other period, within it.
        $this->assertSame('2026-05-01 2026-05-10', $this->days(Period::between('2026-05-01', '2026-05-20')->alike(Period::between('2026-06-01', '2026-06-10'))));
        $this->assertSame('2026-05-01 2026-05-05', $this->days(Period::between('2026-05-01', '2026-05-05')->alike(Period::between('2026-06-01', '2026-06-10'))));
    }

    public function test_a_period_names_itself_in_french(): void
    {
        $this->assertSame('mars 2026', Period::month(2026, 3)->label());
        $this->assertSame('août 2026', Period::month(2026, 8)->label());
        $this->assertSame('2026', Period::year(2026)->label());
        $this->assertSame('du 11/05/2026 au 20/05/2026', Period::between('2026-05-11', '2026-05-20')->label());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function daysThatMakeNoPeriod(): array
    {
        return [
            'not a day' => ['hier', '2026-01-31'],
            'a day that does not exist' => ['2026-02-30', '2026-03-01'],
            'another format' => ['01/02/2026', '2026-03-01'],
            'an instant' => ['2026-01-01 10:00', '2026-01-31'],
            'ends before it starts' => ['2026-02-01', '2026-01-31'],
            'empty' => ['', ''],
            'a day followed by a line break' => ["2026-01-01\n", '2026-01-31'],
        ];
    }

    #[DataProvider('daysThatMakeNoPeriod')]
    public function test_two_days_that_make_no_period_are_refused(string $from, string $to): void
    {
        $this->expectException(InvalidArgumentException::class);

        Period::between($from, $to);
    }
}
