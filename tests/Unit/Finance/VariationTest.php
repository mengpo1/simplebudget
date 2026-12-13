<?php

namespace Tests\Unit\Finance;

use App\Finance\Analysis;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The change between two amounts, in tenths of a percent (docs/FINANCE.md R-21; INV-01, INV-03).
 * Expected values are worked out by hand, as exact fractions.
 */
class VariationTest extends TestCase
{
    /**
     * @return array<string, array{int, int, ?int, string}> first amount, second amount, tenths of a percent, text
     */
    public static function changes(): array
    {
        return [
            'a quarter more' => [10000, 12500, 250, "+25,0\u{00A0}%"],
            'a quarter less' => [10000, 7500, -250, "-25,0\u{00A0}%"],
            'unchanged' => [4200, 4200, 0, "0,0\u{00A0}%"],
            'doubled' => [1, 2, 1000, "+100,0\u{00A0}%"],
            'down to nothing' => [8000, 0, -1000, "-100,0\u{00A0}%"],
            // 1/300 = 0,333… %: three tenths of a percent is 0,3.
            'a third of a percent' => [300, 301, 3, "+0,3\u{00A0}%"],
            // 1/2000 = 0,05 %: exactly half a tenth, rounded away from zero.
            'half a tenth, upwards' => [2000, 2001, 1, "+0,1\u{00A0}%"],
            'half a tenth, downwards' => [2000, 1999, -1, "-0,1\u{00A0}%"],
            // 7/2000 = 0,35 %.
            'three tenths and a half' => [2000, 2007, 4, "+0,4\u{00A0}%"],
            // 1/2001 is just under half a tenth of a percent.
            'just under half a tenth' => [2001, 2002, 0, "0,0\u{00A0}%"],
            // Signed amounts: from -100,00 to -125,00 the amount went down by a quarter of its size.
            'a negative amount growing' => [-10000, -12500, -250, "-25,0\u{00A0}%"],
            'a negative amount shrinking' => [-10000, -7500, 250, "+25,0\u{00A0}%"],
            'from a loss to a gain' => [-5000, 5000, 2000, "+200,0\u{00A0}%"],
            // No reference, no percentage: nothing is made up.
            'from nothing' => [0, 500, null, '—'],
            'from nothing to nothing' => [0, 0, null, '—'],
            // 12 345,67 → 13 000,00: 654,33 / 12 345,67 = 5,3000…%.
            'ordinary amounts' => [1234567, 1300000, 53, "+5,3\u{00A0}%"],
            'large amounts stay exact' => [900000000000, 900000000001, 0, "0,0\u{00A0}%"],
            // A gap of 46 000 billions of euros is still exact. Beyond what whole numbers hold exactly: no figure rather than a wrong one.
            'the largest gap computed' => [1, 4611686018427388, 4611686018427387000, "+461168601842738700,0\u{00A0}%"],
            'a gap too large to be exact' => [1, 10000000000000000, null, '—'],
            'amounts at the limit of what is entered' => [-99999999999999999, 99999999999999999, null, '—'],
            'huge amounts, small gap' => [99999999999999999, 99999999999999998, 0, "0,0\u{00A0}%"],
            // A gap beyond the range of integers (PHP would make it a float): neither a gap nor a variation.
            'a gap beyond the integers' => [-4700000000000000000, 4700000000000000000, null, '—'],
            'the smallest integer as reference' => [PHP_INT_MIN, -1, null, '—'],
        ];
    }

    #[DataProvider('changes')]
    public function test_the_change_between_two_amounts(int $first, int $second, ?int $tenths, string $text): void
    {
        $this->assertSame($tenths, Analysis::variation($first, $second));
        $this->assertSame($text, Analysis::percent(Analysis::variation($first, $second)));
    }

    public function test_the_gap_between_two_amounts_is_exact_or_not_given(): void
    {
        // The second minus the first, in cents.
        $this->assertSame([2500, -2500, 0, 760, 9999999999999999], [Analysis::gap(10000, 12500), Analysis::gap(10000, 7500), Analysis::gap(4200, 4200), Analysis::gap(-3000, -2240), Analysis::gap(1, 10000000000000000)]);
        // At the edges of the integers: the exact gap when it is one, nothing otherwise.
        $this->assertSame(PHP_INT_MAX, Analysis::gap(0, PHP_INT_MAX));
        $this->assertSame(PHP_INT_MIN, Analysis::gap(1, PHP_INT_MIN + 1));
        $this->assertNull(Analysis::gap(-1, PHP_INT_MAX));
        $this->assertSame(PHP_INT_MAX, Analysis::gap(PHP_INT_MIN, -1));
        $this->assertNull(Analysis::gap(PHP_INT_MIN, 0));
        $this->assertNull(Analysis::gap(1, PHP_INT_MIN));
        $this->assertNull(Analysis::gap(-4700000000000000000, 4700000000000000000));
        $this->assertNull(Analysis::gap(4700000000000000000, -4700000000000000000));
    }

    public function test_the_share_of_a_whole_and_the_length_of_a_bar(): void
    {
        // 1/3 = 33,3 %; 2/3 = 66,7 %; 1/2000 = 0,05 %, half a tenth, rounded up; the whole is 100,0 %.
        $this->assertSame([333, 667, 1, 1000, 0], [Analysis::share(1, 3), Analysis::share(2, 3), Analysis::share(1, 2000), Analysis::share(7, 7), Analysis::share(0, 7)]);
        // More than the whole is said as it is: 150,0 %.
        $this->assertSame(1500, Analysis::share(3, 2));
        // No whole, a whole or a part below zero: no share.
        $this->assertSame([null, null, null], [Analysis::share(5, 0), Analysis::share(5, -10), Analysis::share(-1, 10)]);
        // Too large to be exact: no share, rather than a wrong one or an error.
        $this->assertNull(Analysis::share(50000000000000000, 99999999999999999));
        $this->assertNull(Analysis::share(PHP_INT_MAX, PHP_INT_MAX));
        // A whole above half the integers is never doubled (UX-05): 1 500 000 000 000 000 of 6 000 000 000 000 000 000
        // is 0,25 tenth of a percent, rounded down to 0; nothing of the largest integer is 0; 1 of it can no longer be exact.
        $this->assertSame([0, 0, 0], [Analysis::share(1500000000000000, 6000000000000000000), Analysis::share(0, PHP_INT_MAX), Analysis::length(5000, 4699999999999999953)]);
        $this->assertNull(Analysis::share(1, PHP_INT_MAX));
        // Ordinary shares are those of the rule: tenths of a percent, half up, worked out here by another way —
        // ten thousand times the part, over the whole, plus five, in tenths of tenths.
        for ($whole = 1; $whole <= 60; $whole++) {
            for ($part = 0; $part <= 2 * $whole; $part++) {
                $this->assertSame(intdiv(intdiv($part * 10000, $whole) + 5, 10), Analysis::share($part, $whole), "{$part} / {$whole}");
            }
        }

        // A bar is a drawing: thousandths of the longest, nothing below zero, never longer than the longest.
        $this->assertSame([1000, 500, 333, 0, 0, 1000], [Analysis::length(10, 10), Analysis::length(5, 10), Analysis::length(1, 3), Analysis::length(0, 10), Analysis::length(-5, 10), Analysis::length(30, 10)]);
        $this->assertSame([500, 1000, 0], [Analysis::length(50000000000000000, 99999999999999999), Analysis::length(PHP_INT_MAX, PHP_INT_MAX), Analysis::length(5, 0)]);
    }
}
