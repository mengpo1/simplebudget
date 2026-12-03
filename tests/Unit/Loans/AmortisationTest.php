<?php

namespace Tests\Unit\Loans;

use App\Loans\Amortisation;
use Carbon\CarbonImmutable;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The repayment schedule of a loan at a fixed rate and constant instalments (REQ-20, AD-022).
 *
 * Every expected amount was worked out apart from the code under test, with exact fractions: the
 * instalment by the annuity formula rounded to the cent — the code searches it among whole numbers —,
 * the interest of each period rounded to the cent, half up. Amounts are cents; a rate is a number of
 * thousandths of a percent a year.
 */
class AmortisationTest extends TestCase
{
    /**
     * The reference loans: terms, then the instalment, the two parts of the first and of the second
     * instalment, the last one (its rank, what is left before it, its interest, its total), the
     * interest of the whole schedule, and what is left after some instalments.
     *
     * @return array<string, array{array{int, int, int, int}, int, array{int, int}, array{int, int}, array{int, int, int, int}, int, array<int, int>}>
     */
    public static function loans(): array
    {
        return [
            '100 000,00 at 3 % over 240 months' => [[10000000, 3000, 12, 240], 55460, [30460, 25000], [30536, 24924], [240, 55246, 138, 55384], 3310324, [12 => 9629412, 60 => 8030862, 120 => 5743478]],
            '10 000,00 at 5 % over 12 months' => [[1000000, 5000, 12, 12], 85607, [81440, 4167], [81780, 3827], [12, 85257, 355, 85612], 27289, []],
            '200 000,00 at 1,5 % over 300 months' => [[20000000, 1500, 12, 300], 79987, [54987, 25000], [55056, 24931], [300, 79985, 100, 80085], 3996198, [12 => 19335600, 60 => 16576131, 120 => 12885768]],
            '12 000,00 at 4 % over 8 quarters' => [[1200000, 4000, 4, 8], 156828, [144828, 12000], [146276, 10552], [8, 155278, 1553, 156831], 54627, []],
            '10 000,00 at 0 % over 12 months' => [[1000000, 0, 12, 12], 83333, [83333, 0], [83333, 0], [12, 83337, 0, 83337], 0, []],
            '1 000,00 at 0 % over 3 months' => [[100000, 0, 12, 3], 33333, [33333, 0], [33333, 0], [3, 33334, 0, 33334], 0, []],
            '15 000,00 at 3,45 % over 60 months' => [[1500000, 3450, 12, 60], 27254, [22941, 4313], [23007, 4247], [60, 27180, 78, 27258], 135244, [12 => 1220308]],
            '250 000,00 at 4,2 % over 20 years' => [[25000000, 4200, 1, 20], 1872269, [822269, 1050000], [856804, 1015465], [20, 1796800, 75466, 1872266], 12445377, [12 => 12502053]],
            // At the most that is entered: 100 000 000 000,00, up to 100 % a year and 600 instalments.
            'the limit at 100 % over 12 months' => [[10000000000000, 100000, 12, 12], 1349957698828, [516624365495, 833333333333], [559676395953, 790281302875], [12, 1246114798920, 103842899910, 1349957698830], 6199492385938, []],
            'the limit at 10 % over 600 months' => [[10000000000000, 10000, 12, 600], 83910554208, [577220875, 83333333333], [582031049, 83328523159], [600, 83217070543, 693475588, 83910546131], 40346332516723, []],
            'the limit at 100 % over 20 years' => [[10000000000000, 100000, 1, 20], 10000009536752, [9536752, 10000000000000], [19073504, 9999990463248], [20, 5000004904176, 5000004904176, 10000009808352], 190000191006640, []],
            'the limit at 0 % over 600 months' => [[10000000000000, 0, 12, 600], 16666666667, [16666666667, 0], [16666666667, 0], [600, 16666666467, 0, 16666666467], 0, []],
        ];
    }

    /**
     * @param  array{int, int, int, int}  $terms  principal, rate, instalments a year, number of instalments
     * @param  array{int, int}  $first  principal and interest
     * @param  array{int, int}  $second
     * @param  array{int, int, int, int}  $last  rank, left before it, interest, total
     * @param  array<int, int>  $leftAfter  by rank
     */
    #[DataProvider('loans')]
    public function test_a_reference_loan_is_worked_out_to_the_cent(array $terms, int $payment, array $first, array $second, array $last, int $interest, array $leftAfter): void
    {
        [$principal, $rate, $perYear, $count] = $terms;

        $this->assertSame($payment, Amortisation::payment($principal, $rate, $perYear, $count));
        $schedule = Amortisation::schedule($principal, $rate, $perYear, $payment, $count);

        $this->assertSame($first, [$schedule[0]['principal'], $schedule[0]['interest']]);
        $this->assertSame($second, [$schedule[1]['principal'], $schedule[1]['interest']]);
        // The last instalment repays what is left, whatever the constant instalment: it differs by a few cents.
        $final = $schedule[count($schedule) - 1];
        $before = $schedule[count($schedule) - 2]['balance'];
        $this->assertSame($last, [count($schedule), $before, $final['interest'], $final['principal'] + $final['interest']]);
        $this->assertSame([$before, 0], [$final['principal'], $final['balance']]);
        $this->assertSame($interest, array_sum(array_column($schedule, 'interest')));
        foreach ($leftAfter as $rank => $left) {
            $this->assertSame($left, $schedule[$rank - 1]['balance'], "Left to repay after instalment {$rank}.");
        }

        // Whatever the loan: the parts of principal add up to what was borrowed, every instalment but the last
        // is the constant one, what is left only gets smaller and never goes below zero.
        $this->assertSame($principal, array_sum(array_column($schedule, 'principal')));
        $left = $principal;
        foreach ($schedule as $at => $instalment) {
            $this->assertIsInt($instalment['principal']);
            $this->assertIsInt($instalment['interest']);
            $this->assertGreaterThan(0, $instalment['principal']);
            $this->assertSame($left - $instalment['principal'], $instalment['balance']);
            $this->assertGreaterThanOrEqual(0, $instalment['balance']);
            if ($at < count($schedule) - 1) {
                $this->assertSame($payment, $instalment['principal'] + $instalment['interest']);
            }
            $left = $instalment['balance'];
        }
    }

    public function test_the_interest_of_a_period_is_rounded_to_the_cent_half_up(): void
    {
        // 12 % a year is 1 % a month: 0,50 left gives half a cent, rounded up; 0,49 gives 0,49 of a cent, rounded down.
        $this->assertSame([1, 0, 0], [Amortisation::interest(50, 12000, 12), Amortisation::interest(49, 12000, 12), Amortisation::interest(0, 12000, 12)]);
        // 1 % a month on 1,50 is 1,5 cent: 2; on 2,50, 2,5 cents: 3 — half up, not to the even cent.
        $this->assertSame([2, 3], [Amortisation::interest(150, 12000, 12), Amortisation::interest(250, 12000, 12)]);
        // The rate of a period is the rate of the year divided by the instalments a year: 4 % on 12 000,00
        // is 480,00 a year, 240,00 a half-year, 120,00 a quarter and 40,00 a month.
        $this->assertSame([48000, 24000, 12000, 4000], array_map(fn (int $perYear) => Amortisation::interest(1200000, 4000, $perYear), [1, 2, 4, 12]));
        // 3,45 % a year on 15 000,00 for a month: 43,125, rounded up to 43,13.
        $this->assertSame(4313, Amortisation::interest(1500000, 3450, 12));
        // At the limit: 100 % a year on 100 000 000 000,00 is as much a year, and a twelfth a month (…333,33).
        $this->assertSame([10000000000000, 833333333333], [Amortisation::interest(10000000000000, 100000, 1), Amortisation::interest(10000000000000, 100000, 12)]);
    }

    public function test_the_instalment_given_by_the_lender_is_followed_instead_of_the_one_worked_out(): void
    {
        // 1 000,00 at 12 % over 3 months: worked out, 340,02 (annuity 340,0221).
        $this->assertSame(34002, Amortisation::payment(100000, 12000, 12, 3));
        // The lender says 340,00. Interest 10,00, then 1 % of 670,00 = 6,70, then 1 % of 336,70 = 3,367 → 3,37.
        // The third instalment repays the 336,70 left: 340,07 in all.
        $this->assertSame([
            ['principal' => 33000, 'interest' => 1000, 'balance' => 67000],
            ['principal' => 33330, 'interest' => 670, 'balance' => 33670],
            ['principal' => 33670, 'interest' => 337, 'balance' => 0],
        ], Amortisation::schedule(100000, 12000, 12, 34000, 3));

        // An instalment larger than needed repays sooner: 10 000,00 at 5 % with 900,00 a month leaves 359,15 before
        // the twelfth instalment, which is 359,15 + 1,50 of interest. Larger still, the schedule stops before the term.
        $larger = Amortisation::schedule(1000000, 5000, 12, 90000, 12);
        $this->assertSame([12, ['principal' => 35915, 'interest' => 150, 'balance' => 0], 26065], [count($larger), $larger[11], array_sum(array_column($larger, 'interest'))]);
        // 5 000,00 a month: 41,67 of interest and 4 958,33 repaid; 21,01 on the 5 041,67 left, and 4 978,99 repaid;
        // the third instalment repays the 62,68 left with 0,26 of interest, and nothing follows.
        $this->assertSame([
            ['principal' => 495833, 'interest' => 4167, 'balance' => 504167],
            ['principal' => 497899, 'interest' => 2101, 'balance' => 6268],
            ['principal' => 6268, 'interest' => 26, 'balance' => 0],
        ], Amortisation::schedule(1000000, 5000, 12, 500000, 12));
    }

    public function test_an_instalment_that_does_not_cover_the_first_interest_is_refused(): void
    {
        // 10 000,00 at 5 %: 41,67 of interest the first month. 41,67 repays nothing, 41,68 repays a cent.
        foreach ([1, 4166, 4167] as $tooLittle) {
            try {
                Amortisation::schedule(1000000, 5000, 12, $tooLittle, 12);
                $this->fail("An instalment of {$tooLittle} cents was accepted.");
            } catch (DomainException $refusal) {
                $this->assertSame(Amortisation::INSUFFICIENT, $refusal->getMessage());
            }
        }
        $barely = Amortisation::schedule(1000000, 5000, 12, 4168, 12);
        // A cent repaid each month while the interest stays 41,67; the twelfth instalment repays all the rest.
        $this->assertSame([12, 1, 999989, 1000000], [count($barely), $barely[0]['principal'], $barely[11]['principal'], array_sum(array_column($barely, 'principal'))]);
    }

    public function test_at_a_rate_of_zero_the_principal_is_divided_and_the_last_instalment_adjusted(): void
    {
        // 100,00 over 4 months: 25,00 each, nothing to adjust.
        $this->assertSame(2500, Amortisation::payment(10000, 0, 12, 4));
        $this->assertSame([2500, 2500, 2500, 2500], array_column(Amortisation::schedule(10000, 0, 12, 2500, 4), 'principal'));
        // 100,00 over 3 months: 33,33 leaves a cent to the last (33,34 would take two back).
        $this->assertSame(3333, Amortisation::payment(10000, 0, 12, 3));
        $this->assertSame([3333, 3333, 3334], array_column(Amortisation::schedule(10000, 0, 12, 3333, 3), 'principal'));
        // 100,02 over 3 months: 33,34 exactly. 1 000,06 over 7: 142,87 takes 3 cents off the last, 142,86 would add 4.
        $this->assertSame([3334, 14287], [Amortisation::payment(10002, 0, 12, 3), Amortisation::payment(100006, 0, 12, 7)]);
        $this->assertSame([14287, 14287, 14287, 14287, 14287, 14287, 14284], array_column(Amortisation::schedule(100006, 0, 12, 14287, 7), 'principal'));
        // As far either way — 0,05 over 2 — the larger: 0,03 then 0,02.
        $this->assertSame(3, Amortisation::payment(5, 0, 12, 2));
        // A cent over 600 months: a six-hundredth of a cent would round to nothing, which repays nothing. The
        // smallest instalment that repays is a cent: one instalment, and the schedule stops there.
        $this->assertSame(1, Amortisation::payment(1, 0, 12, 600));
        $this->assertSame([['principal' => 1, 'interest' => 0, 'balance' => 0]], Amortisation::schedule(1, 0, 12, 1, 600));
    }

    public function test_due_dates_are_counted_from_the_first_one(): void
    {
        $days = fn (string $first, int $perYear, int $count): array => array_map(
            fn (int $rank) => Amortisation::dueOn(CarbonImmutable::parse($first), $perYear, $rank)->toDateString(), range(0, $count - 1));

        // Due on the 31st: the last day of a shorter month, then the 31st again — never the 28th for good.
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31', '2027-06-30', '2027-07-31'], $days('2027-01-31', 12, 7));
        // A leap year: the 29th of February 2028.
        $this->assertSame(['2027-12-31', '2028-01-31', '2028-02-29', '2028-03-31'], $days('2027-12-31', 12, 4));
        $this->assertSame(['2026-02-05', '2026-03-05', '2026-04-05'], $days('2026-02-05', 12, 3));
        // Quarters, half-years and years from the 30th of November 2027.
        $this->assertSame(['2027-11-30', '2028-02-29', '2028-05-30', '2028-08-30', '2028-11-30', '2029-02-28'], $days('2027-11-30', 4, 6));
        $this->assertSame(['2027-08-31', '2028-02-29', '2028-08-31', '2029-02-28'], $days('2027-08-31', 2, 4));
        // Each year from the 29th of February: the 28th, until the next leap year.
        $this->assertSame(['2028-02-29', '2029-02-28', '2030-02-28', '2031-02-28', '2032-02-29'], $days('2028-02-29', 1, 5));
    }
}
