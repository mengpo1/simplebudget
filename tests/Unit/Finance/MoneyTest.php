<?php

namespace Tests\Unit\Finance;

use App\Finance\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * INV-01, INV-02, INV-03: amounts are exact integer cents; text is converted without floating point
 * and never rounded silently. Expected values are worked out by hand.
 */
class MoneyTest extends TestCase
{
    /**
     * @return array<string, array{string, int}>
     */
    public static function validAmounts(): array
    {
        return [
            'zero' => ['0', 0],
            'whole euros' => ['12', 1200],
            'one decimal' => ['12,3', 1230],
            'dot as decimal mark' => ['12.34', 1234],
            'french grouping' => ['1 234,56', 123456],
            'no-break grouping' => ["1\u{00A0}234\u{202F}567,89", 123456789],
            'five cents' => ['0,05', 5],
            'negative cents' => ['-0,05', -5],
            'typographic minus' => ['−1 000', -100000],
            'explicit plus' => ['+7,00', 700],
            'surrounding spaces' => ['  42,10 ', 4210],
            'fifteen digits' => ['999999999999999,99', 99999999999999999],
        ];
    }

    #[DataProvider('validAmounts')]
    public function test_it_parses_text_into_exact_cents(string $text, int $expectedCents): void
    {
        $this->assertSame($expectedCents, Money::parse($text));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidAmounts(): array
    {
        return [
            'empty' => [''],
            'letters' => ['abc'],
            'three decimals are not rounded' => ['12,345'],
            'ambiguous english grouping' => ['1,234.56'],
            'ambiguous dotted grouping' => ['1.234,56'],
            'broken grouping' => ['1 23'],
            'dangling decimal mark' => ['12,'],
            'missing units' => [',5'],
            'scientific notation' => ['1e3'],
            'sixteen digits' => ['1234567890123456'],
            'two signs' => ['--5'],
        ];
    }

    #[DataProvider('invalidAmounts')]
    public function test_it_refuses_anything_it_would_have_to_guess_or_round(string $text): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::parse($text);
    }

    public function test_it_formats_cents_the_french_way(): void
    {
        $nnbsp = "\u{202F}";
        $nbsp = "\u{00A0}";

        $this->assertSame("0,00{$nbsp}€", Money::format(0));
        $this->assertSame("0,05{$nbsp}€", Money::format(5));
        $this->assertSame("-0,05{$nbsp}€", Money::format(-5));
        $this->assertSame("1{$nnbsp}234,56{$nbsp}€", Money::format(123456));
        $this->assertSame("-1{$nnbsp}000{$nnbsp}000,00{$nbsp}€", Money::format(-100000000));
    }

    public function test_large_amounts_keep_every_cent(): void
    {
        // 2^53 + 1 cents: a floating-point number cannot hold this value (it would end in ...92).
        $cents = 9007199254740993;

        $this->assertSame("90\u{202F}071\u{202F}992\u{202F}547\u{202F}409,93\u{00A0}€", Money::format($cents));
        $this->assertSame($cents, Money::parse('90 071 992 547 409,93'));
    }

    /**
     * What a file read by a spreadsheet holds (docs/EXPORTS.md): the sign, the digits, a comma and
     * two decimals — nothing between the thousands, no symbol, every cent.
     */
    public function test_it_writes_cents_without_grouping_for_a_spreadsheet(): void
    {
        $this->assertSame('0,00', Money::ungrouped(0));
        $this->assertSame('0,01', Money::ungrouped(1));
        $this->assertSame('-0,01', Money::ungrouped(-1));
        $this->assertSame('0,99', Money::ungrouped(99));
        $this->assertSame('1,00', Money::ungrouped(100));
        $this->assertSame('-12,50', Money::ungrouped(-1250));
        $this->assertSame('1234,56', Money::ungrouped(123456));
        $this->assertSame('-1000000,00', Money::ungrouped(-100000000));
        // 2^53 + 1 cents: a floating-point number cannot hold this value (it would end in ...92).
        $this->assertSame('90071992547409,93', Money::ungrouped(9007199254740993));
        $this->assertSame('-90071992547409,93', Money::ungrouped(-9007199254740993));
    }
}
