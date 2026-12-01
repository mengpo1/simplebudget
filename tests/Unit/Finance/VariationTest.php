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
        ];
    }

    #[DataProvider('changes')]
    public function test_the_change_between_two_amounts(int $first, int $second, ?int $tenths, string $text): void
    {
        $this->assertSame($tenths, Analysis::variation($first, $second));
        $this->assertSame($text, Analysis::percent(Analysis::variation($first, $second)));
    }
}
