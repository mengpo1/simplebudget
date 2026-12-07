<?php

namespace Tests\Unit\Imports;

use App\Imports\CsvProfile;
use App\Imports\CsvReader;
use App\Imports\StatementLine;
use App\Imports\UnreadableStatement;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * REQ-13, R-14: a CSV statement is read exactly as its profile says, or its lines are declared
 * invalid; nothing is guessed, rounded or dropped. Every file here is synthetic and every expected
 * value is worked out by hand from the text of the file.
 */
class CsvReaderTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../Fixtures/statements/';

    /**
     * The repository holds text fixtures in UTF-8 only; the bytes a bank would send in
     * Windows-1252 are made here.
     */
    private static function inWindows1252(string $fixture): string
    {
        return mb_convert_encoding((string) file_get_contents(self::FIXTURES.$fixture), 'Windows-1252', 'UTF-8');
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private static function profile(array $settings = []): CsvProfile
    {
        return CsvProfile::fromArray($settings + [
            'delimiter' => ';', 'encoding' => 'UTF-8', 'has_header' => true, 'skip_lines' => 0,
            'date_format' => 'd/m/Y', 'decimal_separator' => ',', 'thousands_separator' => '',
            'date_column' => 'Date', 'label_columns' => ['Libellé'], 'amount_column' => 'Montant',
        ]);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<StatementLine>
     */
    private static function lines(string $content, array $settings = []): array
    {
        return CsvReader::read($content, self::profile($settings))->lines;
    }

    private static function unreadable(callable $read): string
    {
        try {
            $read();
        } catch (UnreadableStatement $exception) {
            return $exception->getMessage();
        }

        self::fail('The file should have been refused.');
    }

    /**
     * @param  list<StatementLine>  $lines
     * @return list<string|null>
     */
    private static function days(array $lines): array
    {
        return array_map(fn (StatementLine $line) => $line->bookedOn?->toDateString(), $lines);
    }

    /**
     * @param  list<StatementLine>  $lines
     * @return list<int|null>
     */
    private static function cents(array $lines): array
    {
        return array_map(fn (StatementLine $line) => $line->amountCents, $lines);
    }

    /**
     * @param  list<StatementLine>  $lines
     * @return list<string|null>
     */
    private static function errors(array $lines): array
    {
        return array_map(fn (StatementLine $line) => $line->error, $lines);
    }

    // --- Fixtures -------------------------------------------------------------------------------

    public function test_it_reads_the_semicolon_french_windows_1252_fixture(): void
    {
        $lines = self::lines(self::inWindows1252('semicolon-french.csv'), ['encoding' => 'Windows-1252']);

        $this->assertSame([
            '2026-02-02', '2026-02-03', '2026-02-04', '2026-02-04', '2026-02-05', '2026-02-06',
            '2026-02-09', '2026-02-10', '2026-02-12', '2026-02-13', '2026-02-16', '2026-02-27',
        ], self::days($lines));
        $this->assertSame([245000, -78000, -430, -430, -8617, -6490, 2000, -2350, -1999, -6000, -5208, -15000], self::cents($lines));
        $this->assertSame(range(1, 12), array_map(fn (StatementLine $line) => $line->position, $lines));
        $this->assertSame('VIREMENT SALAIRE SOCIÉTÉ EXEMPLE', $lines[0]->label);
        $this->assertSame('VIR REMBOURSEMENT 20 € AMIE FICTIVE', $lines[6]->label);
        $this->assertSame('CARTE RESTAURANT CHEZ L\'EXEMPLE; VILLE FICTIVE', $lines[7]->label);
        $this->assertSame(['Date' => '02/02/2026', 'Libellé' => 'VIREMENT SALAIRE SOCIÉTÉ EXEMPLE', 'Montant' => '2450,00'], $lines[0]->raw);
        foreach ($lines as $line) {
            $this->assertTrue($line->isValid());
            $this->assertNull($line->reference);
        }
    }

    public function test_two_strictly_identical_lines_of_a_file_are_both_kept(): void
    {
        $lines = self::lines(self::inWindows1252('semicolon-french.csv'), ['encoding' => 'Windows-1252']);

        $this->assertSame($lines[2]->raw, $lines[3]->raw);
        $this->assertSame('CARTE BOULANGERIE DU PONT FICTIF', $lines[2]->label);
        $this->assertSame('CARTE BOULANGERIE DU PONT FICTIF', $lines[3]->label);
        $this->assertSame([3, 4], [$lines[2]->position, $lines[3]->position]);

        $twice = self::lines("Date;Libellé;Montant\n05/01/2026;CAFE;-1,50\n05/01/2026;CAFE;-1,50\n05/01/2026;CAFE;-1,50\n");
        $this->assertSame([-150, -150, -150], self::cents($twice));
    }

    public function test_it_reads_the_comma_iso_fixture_with_its_references(): void
    {
        $lines = self::lines((string) file_get_contents(self::FIXTURES.'comma-iso.csv'), [
            'delimiter' => ',', 'date_format' => 'Y-m-d', 'decimal_separator' => '.',
            'date_column' => 'date', 'label_columns' => ['description'], 'amount_column' => 'amount', 'reference_column' => 'reference',
        ]);

        $this->assertSame([
            '2026-03-02', '2026-03-03', '2026-03-05', '2026-03-06', '2026-03-06', '2026-03-09',
            '2026-03-11', '2026-03-13', '2026-03-17', '2026-03-20', '2026-03-24', '2026-03-30',
        ], self::days($lines));
        $this->assertSame([245000, -78000, -3745, -320, -320, -2875, 1750, -2500, -3499, -1100, 4500, -250], self::cents($lines));
        $this->assertSame([
            'OP-2026-0001', 'OP-2026-0002', 'OP-2026-0003', null, null, 'OP-2026-0006',
            'OP-2026-0007', 'OP-2026-0008', 'OP-2026-0009', 'OP-2026-0010', 'OP-2026-0011', 'OP-2026-0012',
        ], array_map(fn (StatementLine $line) => $line->reference, $lines));
        $this->assertSame('CARTE MARCHÉ COUVERT, VILLE FICTIVE', $lines[2]->label);
        $this->assertSame(array_fill(0, 12, null), self::errors($lines));
    }

    public function test_it_reads_the_debit_credit_fixture_after_its_preamble(): void
    {
        $content = (string) file_get_contents(self::FIXTURES.'debit-credit-preamble.csv');
        $settings = [
            'skip_lines' => 4, 'thousands_separator' => ' ',
            'amount_column' => null, 'debit_column' => 'Débit', 'credit_column' => 'Crédit', 'debit_sign' => 'positive',
        ];
        $lines = self::lines($content, $settings);

        $this->assertSame([
            '2026-04-01', '2026-04-02', '2026-04-03', '2026-04-03', '2026-04-07', '2026-04-08',
            '2026-04-10', '2026-04-14', '2026-04-15', '2026-04-21', '2026-04-24', '2026-04-30',
        ], self::days($lines));
        $this->assertSame([245000, -78000, -430, -430, -11264, -5810, 3240, -120000, 105000, -38990, -8000, 87], self::cents($lines));
        $this->assertSame(['Date' => '14/04/2026', 'Libellé' => 'CHÈQUE 0000123', 'Débit' => '1 200,00', 'Crédit' => ''], $lines[7]->raw);
        $this->assertSame(array_fill(0, 12, null), self::errors($lines));

        // The fourth line of the preamble is empty: skipping three lines reads the same statement.
        $this->assertEquals($lines, self::lines($content, ['skip_lines' => 3] + $settings));
    }

    public function test_it_reads_the_tab_separated_fixture(): void
    {
        $lines = self::lines((string) file_get_contents(self::FIXTURES.'tab-separated.tsv'), ['delimiter' => "\t", 'date_column' => 'Date opération']);

        $this->assertSame([
            '2026-05-04', '2026-05-05', '2026-05-06', '2026-05-11', '2026-05-11', '2026-05-13',
            '2026-05-15', '2026-05-18', '2026-05-20', '2026-05-22', '2026-05-26', '2026-05-29',
        ], self::days($lines));
        $this->assertSame([245000, -78000, -1840, -190, -190, -4127, 3000, -6705, -2990, -1560, -4000, -20000], self::cents($lines));
        $this->assertSame('CARTE PRIMEUR DU QUARTIER FICTIF', $lines[2]->label);
        $this->assertSame('07/05/2026', $lines[2]->raw['Date valeur']);
        $this->assertSame(array_fill(0, 12, null), self::errors($lines));
    }

    // --- Amounts --------------------------------------------------------------------------------

    /**
     * @return array<string, array{string, string, string, int}>
     */
    public static function readableAmounts(): array
    {
        return [
            'comma decimals' => ['12,50', ',', '', 1250],
            'dot decimals' => ['12.50', '.', '', 1250],
            'whole euros' => ['12', ',', '', 1200],
            'one decimal' => ['12,5', ',', '', 1250],
            'five cents' => ['0,05', ',', '', 5],
            'zero' => ['0', ',', '', 0],
            'zero with decimals' => ['0,00', ',', '', 0],
            'negative zero' => ['-0,00', ',', '', 0],
            'leading minus' => ['-12,50', ',', '', -1250],
            'leading plus' => ['+12,50', ',', '', 1250],
            'typographic minus' => ['−12,50', ',', '', -1250],
            'trailing minus' => ['12,50-', ',', '', -1250],
            'trailing plus' => ['12,50+', ',', '', 1250],
            'minus then space' => ['- 12,50', ',', '', -1250],
            'euro sign behind' => ['12,50 €', ',', '', 1250],
            'euro sign in front' => ['€12,50', ',', '', 1250],
            'currency code behind' => ['12,50 EUR', ',', '', 1250],
            'currency code in front' => ['EUR 12,50', ',', '', 1250],
            'minus and euro sign' => ['-12,50 €', ',', '', -1250],
            'euro sign then minus' => ['€ -12,50', ',', '', -1250],
            'trailing minus and euro sign' => ['12,50- €', ',', '', -1250],
            'surrounding spaces' => ['  42,10 ', ',', '', 4210],
            'space thousands' => ['1 234,56', ',', ' ', 123456],
            'no-break space thousands' => ["1\u{00A0}234,56", ',', ' ', 123456],
            'narrow no-break space thousands' => ["1\u{202F}234\u{202F}567,89", ',', ' ', 123456789],
            'space thousands declared, none written' => ['1234,56', ',', ' ', 123456],
            'dot thousands' => ['1.234,56', ',', '.', 123456],
            'dot thousands, whole euros' => ['1.234', ',', '.', 123400],
            'dot thousands, two groups' => ['-1.234.567', ',', '.', -123456700],
            'comma thousands' => ['1,234.56', '.', ',', 123456],
            'apostrophe thousands' => ["1'234.56", '.', "'", 123456],
            'fifteen digits' => ['999999999999999,99', ',', '', 99999999999999999],
        ];
    }

    #[DataProvider('readableAmounts')]
    public function test_it_converts_an_amount_into_exact_cents(string $text, string $decimal, string $thousands, int $expectedCents): void
    {
        $this->assertSame($expectedCents, CsvReader::cents($text, $decimal, $thousands));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function unreadableAmounts(): array
    {
        return [
            'empty' => ['', ',', ''],
            'text' => ['abc', ',', ''],
            'three decimals' => ['12,345', ',', ''],
            'four decimals' => ['12,3456', ',', ''],
            'three decimals after a dot' => ['12.345', '.', ''],
            'dot when the comma is the decimal separator' => ['1.234', ',', ''],
            'comma when the dot is the decimal separator' => ['1,234', '.', ''],
            'dot decimals when the comma is declared' => ['12.50', ',', ''],
            'ill-formed thousands group' => ['12.34,56', ',', '.'],
            'short thousands group' => ['1.23,45', ',', '.'],
            'long first group' => ['1234.567,00', ',', '.'],
            'space thousands not declared' => ['1 234,56', ',', ''],
            'no-break space thousands not declared' => ["1\u{00A0}234,56", ',', '.'],
            'ill-formed space group' => ['1 23,45', ',', ' '],
            'two spaces in a group' => ['1  234,56', ',', ' '],
            'decimal separator without decimals' => ['12,', ',', ''],
            'decimals without units' => [',50', ',', ''],
            'two decimal separators' => ['12,5,0', ',', ''],
            'thousands after the decimals' => ['1,234,56', '.', ','],
            'two leading signs' => ['--12,50', ',', ''],
            'sign in front and behind' => ['-12,50-', ',', ''],
            'plus and minus' => ['+-12,50', ',', ''],
            'another currency' => ['12,50 USD', ',', ''],
            'dollar sign' => ['$12.50', '.', ''],
            'parentheses' => ['(12,50)', ',', ''],
            'exponent' => ['1e3', ',', ''],
            'hexadecimal' => ['0x1A', ',', ''],
            'sixteen digits' => ['1234567890123456', ',', ''],
            'sixteen digits in groups' => ['1.234.567.890.123.456', ',', '.'],
            'other digits than 0-9' => ['١٢', ',', ''],
            'sign alone' => ['-', ',', ''],
            'currency alone' => ['€', ',', ''],
        ];
    }

    #[DataProvider('unreadableAmounts')]
    public function test_it_refuses_an_amount_it_cannot_read_with_certainty(string $text, string $decimal, string $thousands): void
    {
        $this->assertNull(CsvReader::cents($text, $decimal, $thousands));
    }

    public function test_an_unreadable_amount_makes_its_line_invalid_without_stopping_the_reading(): void
    {
        $lines = self::lines(
            "Date;Libellé;Montant\n"
            ."05/01/2026;UN;-12,50\n"
            ."06/01/2026;DEUX;12,345\n"
            ."07/01/2026;TROIS;1.234\n"
            ."08/01/2026;QUATRE;\n"
            ."09/01/2026;CINQ;0,00\n"
            ."10/01/2026;SIX;7,10\n"
        );

        $this->assertSame([-1250, null, null, null, 0, 710], self::cents($lines));
        $this->assertSame([null, 'Montant illisible.', 'Montant illisible.', 'Montant absent.', null, null], self::errors($lines));
        $this->assertSame([true, false, false, false, true, true], array_map(fn (StatementLine $line) => $line->isValid(), $lines));
        // The date of an invalid line is still the one of the file.
        $this->assertSame(['2026-01-05', '2026-01-06', '2026-01-07', '2026-01-08', '2026-01-09', '2026-01-10'], self::days($lines));
    }

    public function test_debits_are_read_as_the_profile_says_the_bank_writes_them_never_as_the_file_suggests(): void
    {
        $columns = ['amount_column' => null, 'debit_column' => 'Débit', 'credit_column' => 'Crédit'];
        [$positive, $negative] = [$columns + ['debit_sign' => 'positive'], $columns + ['debit_sign' => 'negative']];
        $file = fn (string ...$debits) => "Date;Libellé;Débit;Crédit\n".implode('', array_map(fn (string $debit) => "05/01/2026;OPERATION;{$debit};\n", $debits))."05/01/2026;RECU;;7,00\n";

        // The convention stated in the profile is applied: money out, whichever way this bank writes it.
        $this->assertSame([-1200, -350, 700], self::cents(self::lines($file('12,00', '3,50'), $positive)));
        $this->assertSame([-1200, -350, 700], self::cents(self::lines($file('-12,00', '-3,50'), $negative)));

        // A debit written the other way may be a reversal: it is read neither as an expense nor as an income,
        // and said so. The most frequent sign of the file decides nothing: here two lines of three are refused.
        $mixed = self::lines($file('12,00', '-3,50', '-1,00'), $positive);
        $this->assertSame([-1200, null, null, 700], self::cents($mixed));
        $this->assertSame([null, CsvReader::DEBIT_SIGN_MISMATCH, CsvReader::DEBIT_SIGN_MISMATCH, null], self::errors($mixed));
        $this->assertSame([null, -350, -100, 700], self::cents(self::lines($file('12,00', '-3,50', '-1,00'), $negative)));

        // A file wholly against the stated convention: every debit is refused, which shows at once that the profile is wrong.
        $this->assertSame([null, null, 700], self::cents(self::lines($file('12,00', '3,50'), $negative)));
        $this->assertSame([null, null, 700], self::cents(self::lines($file('-12,00', '-3,50'), $positive)));
        // A debit of zero has no sign to contradict.
        $this->assertSame([0, 700], self::cents(self::lines($file('0,00'), $negative)));
        // However the sign is written — behind the number, or with the typographic minus — it is the sign that counts.
        $this->assertSame([null, null, -1200, 700], self::cents(self::lines($file('12,00-', "\u{2212}12,00", '+12,00'), $positive)));
        $this->assertSame([-1200, -1200, null, 700], self::cents(self::lines($file('12,00-', "\u{2212}12,00", '+12,00'), $negative)));
        // A stated sign means nothing without a debit column, and is not kept.
        $this->assertNull(self::profile(['debit_sign' => 'negative'])->debitSign);
    }

    public function test_a_profile_with_a_debit_column_states_how_debits_are_written(): void
    {
        $columns = ['amount_column' => null, 'debit_column' => 'Débit', 'credit_column' => 'Crédit'];

        foreach ([[], ['debit_sign' => ''], ['debit_sign' => 'both'], ['debit_sign' => null]] as $missing) {
            try {
                self::profile($columns + $missing);
                $this->fail('A profile without a stated sign for its debits was accepted.');
            } catch (InvalidArgumentException $refusal) {
                $this->assertStringContainsString('débits en positif ou en négatif', $refusal->getMessage());
            }
        }
        $this->assertSame('negative', self::profile($columns + ['debit_sign' => 'negative'])->debitSign);
        $this->assertSame('negative', self::profile($columns + ['debit_sign' => 'negative'])->toArray()['debit_sign']);
        // With a single signed column the question does not arise.
        $this->assertNull(self::profile()->debitSign);
    }

    public function test_a_file_too_wide_or_with_cells_too_long_is_not_a_statement(): void
    {
        $message = function (string $content): string {
            try {
                self::lines($content);
            } catch (UnreadableStatement $refusal) {
                return $refusal->getMessage();
            }

            return 'accepted';
        };

        $this->assertStringContainsString('trop de colonnes', $message("Date;Libellé;Montant\n05/01/2026;X;1,00".str_repeat(';', 60)."\n"));
        $this->assertStringContainsString('trop longue', $message("Date;Libellé;Montant\n05/01/2026;".str_repeat('X', 2001).";1,00\n"));
        $this->assertStringContainsString('nom de colonne', $message('Date;'.str_repeat('L', 81).";Montant\n05/01/2026;X;1,00\n"));
        $this->assertSame('accepted', $message("Date;Libellé;Montant\n05/01/2026;".str_repeat('X', 2000).";1,00\n"));
        // A line of a million separators is refused before it is parsed: no memory is spent on it.
        $before = memory_get_peak_usage();
        $this->assertStringContainsString('trop longue', $message("Date;Libellé;Montant\n05/01/2026;X;1,00".str_repeat(';', 1_000_000)."\n"));
        $this->assertLessThan(20 * 1024 * 1024, memory_get_peak_usage() - $before);
        // An amount or a date far too long is not matched at all: read at once as unreadable.
        $started = hrtime(true);
        $this->assertNull(CsvReader::cents('1'.str_repeat(' ', 100000).'x', ',', ' '));
        $this->assertLessThan(200_000_000, hrtime(true) - $started);
    }

    public function test_debit_and_credit_columns_give_a_signed_amount(): void
    {
        $lines = self::lines(
            "Date;Libellé;Débit;Crédit\n"
            ."05/01/2026;DEBIT POSITIF;12,00;\n"
            ."05/01/2026;DEBIT NEGATIF;-12,00;\n"
            ."05/01/2026;CREDIT;;12,00\n"
            ."05/01/2026;CREDIT AVEC PLUS;;+12,00\n"
            ."05/01/2026;DEBIT NUL ET CREDIT;0,00;12,00\n"
            ."05/01/2026;DEBIT ET CREDIT NUL;12,00;0\n"
            ."05/01/2026;LES DEUX;12,00;3,00\n"
            ."05/01/2026;AUCUN;;\n"
            ."05/01/2026;DEUX ZEROS;0,00;0,00\n"
            ."05/01/2026;DEBIT ILLISIBLE;douze;\n"
            ."05/01/2026;CREDIT ILLISIBLE;;1,234\n"
            ."05/01/2026;CREDIT NEGATIF;;-5,00\n"
            ."05/01/2026;UN SEUL ZERO;0,00;\n",
            ['amount_column' => null, 'debit_column' => 'Débit', 'credit_column' => 'Crédit', 'debit_sign' => 'positive']
        );

        // The profile says this bank writes its debits positive: the one written negative may be a reversal,
        // and is not read on a guess.
        $this->assertSame([-1200, null, 1200, 1200, 1200, -1200, null, null, 0, null, null, null, 0], self::cents($lines));
        $this->assertSame([
            null, CsvReader::DEBIT_SIGN_MISMATCH, null, null, null, null,
            'Débit et crédit renseignés tous les deux.',
            'Montant absent.',
            null,
            'Montant illisible.',
            'Montant illisible.',
            'Crédit négatif.',
            null,
        ], self::errors($lines));
    }

    public function test_the_sign_is_inverted_when_the_bank_writes_money_out_as_positive(): void
    {
        $lines = self::lines("Date;Libellé;Montant\n05/01/2026;DEPENSE;12,50\n06/01/2026;RECETTE;-3,00\n07/01/2026;NUL;0,00\n", ['invert_sign' => true]);

        $this->assertSame([-1250, 300, 0], self::cents($lines));
        $this->assertSame([null, null, null], self::errors($lines));
    }

    public function test_a_zero_amount_is_valid(): void
    {
        $lines = self::lines("Date;Libellé;Montant\n05/01/2026;INFORMATION;0\n");

        $this->assertSame(0, $lines[0]->amountCents);
        $this->assertTrue($lines[0]->isValid());
    }

    // --- Dates ----------------------------------------------------------------------------------

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function readableDates(): array
    {
        return [
            'french' => ['13/02/2026', 'd/m/Y', '2026-02-13'],
            'french, day first' => ['01/02/2026', 'd/m/Y', '2026-02-01'],
            'american, month first' => ['01/02/2026', 'm/d/Y', '2026-01-02'],
            'iso' => ['2026-02-13', 'Y-m-d', '2026-02-13'],
            'compact' => ['20260213', 'Ymd', '2026-02-13'],
            'two-digit year' => ['13/02/26', 'd/m/y', '2026-02-13'],
            'hyphens' => ['13-02-2026', 'd-m-Y', '2026-02-13'],
            'dots' => ['13.02.2026', 'd.m.Y', '2026-02-13'],
            'leap day' => ['29/02/2024', 'd/m/Y', '2024-02-29'],
            'first day accepted' => ['01/01/1900', 'd/m/Y', '1900-01-01'],
            'last day accepted' => ['31/12/2199', 'd/m/Y', '2199-12-31'],
        ];
    }

    #[DataProvider('readableDates')]
    public function test_it_reads_a_date_in_the_format_of_the_profile(string $text, string $format, string $expectedDay): void
    {
        $this->assertSame($expectedDay.' 00:00:00', CsvReader::date($text, $format)?->format('Y-m-d H:i:s'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unreadableDates(): array
    {
        return [
            'thirty-first of February' => ['31/02/2026', 'd/m/Y'],
            'leap day of a common year' => ['29/02/2026', 'd/m/Y'],
            'thirty-second day' => ['32/01/2026', 'd/m/Y'],
            'thirteenth month' => ['13/02/2026', 'm/d/Y'],
            'day and month without leading zero' => ['1/2/2026', 'd/m/Y'],
            'two-digit year in a four-digit format' => ['13/02/26', 'd/m/Y'],
            'four-digit year in a two-digit format' => ['13/02/2026', 'd/m/y'],
            'iso text in a french format' => ['2026-02-13', 'd/m/Y'],
            'french text in an iso format' => ['13/02/2026', 'Y-m-d'],
            'time after the date' => ['13/02/2026 10:00', 'd/m/Y'],
            'day zero' => ['00/00/0000', 'd/m/Y'],
            'before 1900' => ['31/12/1899', 'd/m/Y'],
            'after 2199' => ['01/01/2200', 'd/m/Y'],
            'words' => ['hier', 'd/m/Y'],
            'empty' => ['', 'd/m/Y'],
            'seven digits' => ['2026021', 'Ymd'],
        ];
    }

    #[DataProvider('unreadableDates')]
    public function test_it_refuses_a_date_that_is_not_written_in_the_format_of_the_profile(string $text, string $format): void
    {
        $this->assertNull(CsvReader::date($text, $format));
    }

    public function test_an_unreadable_date_makes_its_line_invalid_without_stopping_the_reading(): void
    {
        $lines = self::lines(
            "Date;Libellé;Montant\n"
            ."31/02/2026;IMPOSSIBLE;-1,00\n"
            ."2026-01-06;AUTRE FORMAT;-2,00\n"
            .";SANS DATE;-3,00\n"
            ."07/01/2026;BONNE;-4,00\n"
            ."demain;TOUT FAUX;beaucoup\n"
        );

        $this->assertSame([null, null, null, '2026-01-07', null], self::days($lines));
        $this->assertSame(['Date illisible.', 'Date illisible.', 'Date absente.', null, 'Date illisible. Montant illisible.'], self::errors($lines));
        // The amount of a line with an invalid date is still the one of the file.
        $this->assertSame([-100, -200, -300, -400, null], self::cents($lines));
        $this->assertSame([1, 2, 3, 4, 5], array_map(fn (StatementLine $line) => $line->position, $lines));
    }

    public function test_a_date_is_never_read_in_another_format_than_the_declared_one(): void
    {
        // 03/04/2026 is the 3rd of April for a French bank and the 4th of March for an American one.
        $content = "Date;Libellé;Montant\n03/04/2026;AMBIGU;-1,00\n";

        $this->assertSame(['2026-04-03'], self::days(self::lines($content)));
        $this->assertSame(['2026-03-04'], self::days(self::lines($content, ['date_format' => 'm/d/Y'])));
    }

    // --- Encodings, line ends, quoting ----------------------------------------------------------

    public function test_the_byte_order_mark_of_a_utf8_file_is_removed(): void
    {
        $lines = self::lines("\xEF\xBB\xBFDate;Libellé;Montant\n13/02/2026;CAFÉ 20 €;-12,50\n");

        $this->assertSame(['Date' => '13/02/2026', 'Libellé' => 'CAFÉ 20 €', 'Montant' => '-12,50'], $lines[0]->raw);
        $this->assertSame(-1250, $lines[0]->amountCents);
    }

    public function test_it_converts_windows_1252_and_iso_8859_1_to_utf8(): void
    {
        // In both encodings É is the byte C9 and é the byte E9; the euro sign (80) only exists in Windows-1252.
        $windows = self::lines("Date;Libell\xE9;Montant\n13/02/2026;CAF\xC9 20 \x80;-12,50\n", ['encoding' => 'Windows-1252']);
        $this->assertSame('CAFÉ 20 €', $windows[0]->label);
        $this->assertSame(['Date' => '13/02/2026', 'Libellé' => 'CAFÉ 20 €', 'Montant' => '-12,50'], $windows[0]->raw);

        $latin = self::lines("Date;Libell\xE9;Montant\n13/02/2026;CAF\xC9 DU MARCH\xC9;-12,50\n", ['encoding' => 'ISO-8859-1']);
        $this->assertSame('CAFÉ DU MARCHÉ', $latin[0]->label);
        $this->assertSame(-1250, $latin[0]->amountCents);
    }

    public function test_it_converts_utf16_in_both_byte_orders(): void
    {
        $wide = fn (string $ascii, string $before, string $after): string => implode('', array_map(fn (string $byte) => $before.$byte.$after, str_split($ascii)));

        // Little endian: é = E9 00, É = C9 00, € = AC 20.
        $littleEndian = "\xFF\xFE".$wide('Date;Libell', '', "\x00")."\xE9\x00".$wide(";Montant\r\n13/02/2026;CAF", '', "\x00")."\xC9\x00"
            .$wide(' 20 ', '', "\x00")."\xAC\x20".$wide(";-12,50\r\n", '', "\x00");
        // Big endian: the same characters with their two bytes swapped.
        $bigEndian = "\xFE\xFF".$wide('Date;Libell', "\x00", '')."\x00\xE9".$wide(";Montant\r\n13/02/2026;CAF", "\x00", '')."\x00\xC9"
            .$wide(' 20 ', "\x00", '')."\x20\xAC".$wide(";-12,50\r\n", "\x00", '');

        foreach ([$littleEndian, $bigEndian] as $content) {
            $lines = self::lines($content, ['encoding' => 'UTF-16']);
            $this->assertCount(1, $lines);
            $this->assertSame('CAFÉ 20 €', $lines[0]->label);
            $this->assertSame('2026-02-13', $lines[0]->bookedOn?->toDateString());
            $this->assertSame(-1250, $lines[0]->amountCents);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function contentsThatContradictTheirEncoding(): array
    {
        return [
            'Windows-1252 bytes declared UTF-8' => ["Date;Libell\xE9;Montant\n13/02/2026;CAF\xC9;-12,50\n", 'UTF-8'],
            'UTF-16 declared UTF-8' => ["\xFF\xFED\x00a\x00t\x00e\x00;\x00M\x00\n\x00", 'UTF-8'],
            'UTF-16 without byte order mark' => ["D\x00a\x00t\x00e\x00;\x00M\x00\n\x00", 'UTF-16'],
            'UTF-16 with an odd number of bytes' => ["\xFF\xFED\x00a\x00t", 'UTF-16'],
            'UTF-8 with its mark declared UTF-16' => ["\xEF\xBB\xBFDate;Montant\n13/02/2026;1,00\n", 'UTF-16'],
            'UTF-8 with its mark declared Windows-1252' => ["\xEF\xBB\xBFDate;Montant\n13/02/2026;1,00\n", 'Windows-1252'],
            'undefined Windows-1252 byte' => ["Date;Montant\n13/02/2026;1,00\x81\n", 'Windows-1252'],
            'Windows-1252 euro sign declared ISO-8859-1' => ["Date;Montant\n13/02/2026;1,00 \x80\n", 'ISO-8859-1'],
            'PNG image declared UTF-8' => ["\x89PNG\r\n\x1A\n\x00\x00\x00\rIHDR\x00\x00\x00\x10", 'UTF-8'],
            'PNG image declared Windows-1252' => ["\x89PNG\r\n\x1A\n\x00\x00\x00\rIHDR\x00\x00\x00\x10", 'Windows-1252'],
            'PNG image declared ISO-8859-1' => ["\x89PNG\r\n\x1A\n\x00\x00\x00\rIHDR\x00\x00\x00\x10", 'ISO-8859-1'],
            'PNG image declared UTF-16' => ["\x89PNG\r\n\x1A\n\x00\x00\x00\rIHDR\x00\x00\x00\x10", 'UTF-16'],
            'ZIP archive declared UTF-8' => ["PK\x03\x04\x14\x00\x06\x00\x08\x00\x00\x00!\x00", 'UTF-8'],
            'ZIP archive declared ISO-8859-1' => ["PK\x03\x04\x14\x00\x06\x00\x08\x00\x00\x00!\x00", 'ISO-8859-1'],
            'null byte in a text' => ["Date;Montant\n13/02/2026;1,00\x00\n", 'UTF-8'],
        ];
    }

    #[DataProvider('contentsThatContradictTheirEncoding')]
    public function test_it_refuses_a_content_that_is_not_text_in_the_declared_encoding(string $content, string $encoding): void
    {
        $settings = ['encoding' => $encoding, 'label_columns' => ['Date']];

        $this->assertSame(
            "Le fichier n’est pas un texte encodé en {$encoding} : choisissez un autre encodage ou vérifiez le fichier.",
            self::unreadable(fn () => self::lines($content, $settings)),
        );
        $this->assertSame(
            "Le fichier n’est pas un texte encodé en {$encoding} : choisissez un autre encodage ou vérifiez le fichier.",
            self::unreadable(fn () => CsvReader::sample($content, ';', $encoding, true, 0)),
        );
    }

    public function test_a_binary_file_is_refused_before_any_profile_is_chosen(): void
    {
        $this->assertSame(
            'Ce fichier n’est pas un fichier texte : exportez le relevé au format CSV ou OFX.',
            self::unreadable(fn () => CsvReader::assertText("\x89PNG\r\n\x1A\n\x00\x00\x00\rIHDR\x00\x00\x00\x10")),
        );
        $this->assertSame(
            'Ce fichier n’est pas un fichier texte : exportez le relevé au format CSV ou OFX.',
            self::unreadable(fn () => CsvReader::assertText("PK\x03\x04\x14\x00\x06\x00\x08\x00\x00\x00!\x00")),
        );

        // A text in any encoding a profile can declare passes.
        CsvReader::assertText("Date;Libellé;Montant\n13/02/2026;CAFÉ;-12,50\n");
        CsvReader::assertText("Date;Libell\xE9;Montant\n13/02/2026;CAF\xC9 \x80;-12,50\n");
        CsvReader::assertText("\xFF\xFED\x00a\x00t\x00e\x00\n\x00");
        $this->addToAssertionCount(3);
    }

    public function test_line_ends_of_every_kind_give_the_same_statement(): void
    {
        $unix = "Date;Libellé;Montant\n05/01/2026;UN;-1,00\n06/01/2026;DEUX;2,00\n";
        $expected = self::lines($unix);

        $this->assertSame([-100, 200], self::cents($expected));
        $this->assertEquals($expected, self::lines(str_replace("\n", "\r\n", $unix)));
        $this->assertEquals($expected, self::lines(str_replace("\n", "\r", $unix)));
        $this->assertEquals($expected, self::lines(rtrim($unix, "\n")));
    }

    public function test_a_quoted_field_may_hold_the_delimiter_a_line_break_and_quotes(): void
    {
        $lines = self::lines(
            "Date;Libellé;Montant\n"
            ."05/01/2026;\"ACHAT; BOUTIQUE\";-1,00\n"
            ."06/01/2026;\"PREMIERE LIGNE\nSECONDE LIGNE\";-2,00\n"
            ."07/01/2026;\"LE \"\"BON\"\" COIN\";-3,00\n"
            ."08/01/2026;\"CHEMIN C:\\\";-4,00\n"
            ."09/01/2026;SANS \"GUILLEMETS\" AUTOUR;-5,00\n"
        );

        $this->assertSame(
            ['ACHAT; BOUTIQUE', 'PREMIERE LIGNE SECONDE LIGNE', 'LE "BON" COIN', 'CHEMIN C:\\', 'SANS "GUILLEMETS" AUTOUR'],
            array_map(fn (StatementLine $line) => $line->label, $lines),
        );
        $this->assertSame("PREMIERE LIGNE\nSECONDE LIGNE", $lines[1]->raw['Libellé']);
        $this->assertSame([-100, -200, -300, -400, -500], self::cents($lines));
        $this->assertSame([1, 2, 3, 4, 5], array_map(fn (StatementLine $line) => $line->position, $lines));
    }

    #[DataProvider('delimiters')]
    public function test_it_reads_with_each_of_the_three_delimiters(string $delimiter): void
    {
        $content = str_replace('|', $delimiter, "Date|Libellé|Montant\n05/01/2026|UN|-1.25\n06/01/2026|\"DEUX|TROIS\"|2.00\n");
        $lines = self::lines($content, ['delimiter' => $delimiter, 'decimal_separator' => '.']);

        $this->assertSame([-125, 200], self::cents($lines));
        $this->assertSame(['UN', 'DEUX'.$delimiter.'TROIS'], array_map(fn (StatementLine $line) => $line->raw['Libellé'], $lines));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function delimiters(): array
    {
        return ['comma' => [','], 'semicolon' => [';'], 'tab' => ["\t"]];
    }

    // --- Structure of the file ------------------------------------------------------------------

    public function test_the_lines_of_the_preamble_are_skipped(): void
    {
        $content = "Compte de démonstration\nExport du 31/01/2026;;\nDate;Libellé;Montant\n05/01/2026;UN;-1,00\n";

        $lines = self::lines($content, ['skip_lines' => 2]);
        $this->assertSame([-100], self::cents($lines));
        $this->assertSame(1, $lines[0]->position);

        // Without skipping them, the first line is taken for the header and the columns are not found.
        $this->assertSame('La colonne de date indiquée par le profil est absente du fichier.', self::unreadable(fn () => self::lines($content)));
    }

    public function test_columns_are_named_by_their_rank_when_the_file_has_no_header(): void
    {
        $lines = self::lines("05/01/2026;UN;-1,00;REF-A\n06/01/2026;DEUX;2,00;\n", [
            'has_header' => false, 'date_column' => '1', 'label_columns' => ['2'], 'amount_column' => '3', 'reference_column' => '4',
        ]);

        $this->assertSame(['2026-01-05', '2026-01-06'], self::days($lines));
        $this->assertSame([-100, 200], self::cents($lines));
        $this->assertSame(['REF-A', null], array_map(fn (StatementLine $line) => $line->reference, $lines));
        $this->assertSame([1 => '05/01/2026', 2 => 'UN', 3 => '-1,00', 4 => 'REF-A'], $lines[0]->raw);
    }

    public function test_an_empty_or_repeated_header_name_is_replaced_by_the_rank_of_its_column(): void
    {
        $sample = CsvReader::sample("Date;;Montant;Montant\n05/01/2026;UN;-1,00;9,99\n", ';', 'UTF-8', true, 0);
        $this->assertSame(['Date', '2', 'Montant', '4'], $sample['columns']);

        $lines = self::lines("Date;;Montant;Montant\n05/01/2026;UN;-1,00;9,99\n", ['label_columns' => ['2']]);
        $this->assertSame('UN', $lines[0]->label);
        $this->assertSame(-100, $lines[0]->amountCents);
        $this->assertSame(['Date' => '05/01/2026', 2 => 'UN', 'Montant' => '-1,00', 4 => '9,99'], $lines[0]->raw);

        $this->assertSame(
            'Plusieurs colonnes du fichier portent le même nom.',
            self::unreadable(fn () => CsvReader::sample("2;2\n05/01/2026;UN\n", ';', 'UTF-8', true, 0)),
        );
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function profilesWithAColumnTheFileDoesNotHave(): array
    {
        return [
            'date' => [['date_column' => 'Jour'], 'La colonne de date indiquée par le profil est absente du fichier.'],
            'label' => [['label_columns' => ['Libellé', 'Détail']], 'La colonne de libellé indiquée par le profil est absente du fichier.'],
            'amount' => [['amount_column' => 'Somme'], 'La colonne de montant indiquée par le profil est absente du fichier.'],
            'debit' => [['amount_column' => null, 'debit_column' => 'Débit', 'credit_column' => 'Montant', 'debit_sign' => 'positive'], 'La colonne de débit indiquée par le profil est absente du fichier.'],
            'credit' => [['amount_column' => null, 'debit_column' => 'Montant', 'credit_column' => 'Crédit', 'debit_sign' => 'positive'], 'La colonne de crédit indiquée par le profil est absente du fichier.'],
            'reference' => [['reference_column' => 'Référence'], 'La colonne de référence indiquée par le profil est absente du fichier.'],
            'rank beyond the columns' => [['has_header' => false, 'date_column' => '1', 'label_columns' => ['2'], 'amount_column' => '4'], 'La colonne de montant indiquée par le profil est absente du fichier.'],
            'name instead of rank' => [['has_header' => false], 'La colonne de date indiquée par le profil est absente du fichier.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('profilesWithAColumnTheFileDoesNotHave')]
    public function test_it_refuses_a_file_without_a_column_of_the_profile(array $settings, string $expectedMessage): void
    {
        $this->assertSame($expectedMessage, self::unreadable(fn () => self::lines("Date;Libellé;Montant\n05/01/2026;UN;-1,00\n", $settings)));
    }

    public function test_it_refuses_an_empty_file_and_a_file_without_any_data_line(): void
    {
        foreach (['', "\n\n", "  \r\n\t\n", "\xEF\xBB\xBF"] as $empty) {
            $message = self::unreadable(fn () => self::lines($empty));
            $this->assertContains($message, ['Le fichier est vide.', 'Le fichier ne contient aucune opération.']);
        }
        $this->assertSame('Le fichier est vide.', self::unreadable(fn () => self::lines('')));
        $this->assertSame('Le fichier est vide.', self::unreadable(fn () => CsvReader::sample('', ';', 'UTF-8', true, 0)));
        $this->assertSame('Le fichier ne contient aucune opération.', self::unreadable(fn () => self::lines("Date;Libellé;Montant\n")));
        $this->assertSame('Le fichier ne contient aucune opération.', self::unreadable(fn () => self::lines("Date;Libellé;Montant\n;;\n\n")));
        $this->assertSame('Le fichier ne contient aucune opération.', self::unreadable(fn () => self::lines("Date;Libellé;Montant\n05/01/2026;UN;-1,00\n", ['skip_lines' => 5])));
    }

    public function test_empty_lines_are_ignored_and_not_counted(): void
    {
        $lines = self::lines("\n\nDate;Libellé;Montant\n\n05/01/2026;UN;-1,00\n;;\n \n  ; ;\n06/01/2026;DEUX;-2,00\n\n\n");

        $this->assertSame([-100, -200], self::cents($lines));
        $this->assertSame([1, 2], array_map(fn (StatementLine $line) => $line->position, $lines));
    }

    public function test_it_accepts_the_maximum_number_of_lines_and_refuses_one_more(): void
    {
        $this->assertSame(20000, CsvReader::MAX_LINES);
        $full = "Date;Libellé;Montant\n".str_repeat("05/01/2026;UN;-0,01\n", 20000);

        $lines = self::lines($full);
        $this->assertCount(20000, $lines);
        $this->assertSame(20000, $lines[19999]->position);
        $this->assertSame(-1, $lines[19999]->amountCents);

        $this->assertSame(
            'Le fichier contient plus de 20000 lignes : exportez une période plus courte.',
            self::unreadable(fn () => self::lines($full."05/01/2026;UN;-0,01\n")),
        );
        // Empty lines do not count.
        $this->assertCount(20000, self::lines($full."\n;;\n\n"));
    }

    public function test_a_line_with_a_value_beyond_the_columns_is_invalid(): void
    {
        $lines = self::lines(
            "Date;Libellé;Montant\n"
            ."05/01/2026;UN;-1,00;\n"
            ."06/01/2026;DEUX;MORCEAU;-2,00\n"
            ."07/01/2026;TROIS\n"
            ."08/01/2026;QUATRE;-4,00;;;\n"
        );

        $this->assertSame([null, 'Nombre de colonnes inattendu. Montant illisible.', 'Montant absent.', null], self::errors($lines));
        $this->assertSame([-100, null, null, -400], self::cents($lines));
        $this->assertSame(['Date' => '06/01/2026', 'Libellé' => 'DEUX', 'Montant' => 'MORCEAU', 4 => '-2,00'], $lines[1]->raw);
        $this->assertSame(['Date' => '07/01/2026', 'Libellé' => 'TROIS'], $lines[2]->raw);

        // The cells may be shifted: the line is invalid even when the amount column holds an amount.
        $shifted = self::lines("Date;Libellé;Montant\n06/01/2026;REMISE 1;200;-12,50\n");
        $this->assertSame(['Nombre de colonnes inattendu.'], self::errors($shifted));
        $this->assertFalse($shifted[0]->isValid());
    }

    // --- Label, reference, raw values -----------------------------------------------------------

    public function test_the_label_joins_its_columns_and_collapses_spaces(): void
    {
        $lines = self::lines(
            "Date;Type;Libellé;Détail;Montant\n"
            ."05/01/2026;CARTE;  BOULANGERIE   DU\tPONT ;\u{00A0}VILLE\u{202F}FICTIVE ;-1,00\n"
            ."06/01/2026;;;;-2,00\n"
            ."07/01/2026;VIR;;SALAIRE;3,00\n",
            ['label_columns' => ['Type', 'Libellé', 'Détail']]
        );

        $this->assertSame(['CARTE BOULANGERIE DU PONT VILLE FICTIVE', '', 'VIR SALAIRE'], array_map(fn (StatementLine $line) => $line->label, $lines));
        // An empty label does not make the line invalid.
        $this->assertSame([null, null, null], self::errors($lines));
        // The raw values are the ones of the file, untouched.
        $this->assertSame('  BOULANGERIE   DU'."\t".'PONT ', $lines[0]->raw['Libellé']);
        $this->assertSame("\u{00A0}VILLE\u{202F}FICTIVE ", $lines[0]->raw['Détail']);
    }

    public function test_the_label_and_the_reference_are_cut_at_255_characters(): void
    {
        $lines = self::lines(
            "Date;Libellé;Montant;Référence\n05/01/2026;".str_repeat('é', 300).';-1,00; '.str_repeat('ß', 256)." \n",
            ['reference_column' => 'Référence']
        );

        $this->assertSame(str_repeat('é', 255), $lines[0]->label);
        $this->assertSame(str_repeat('ß', 255), $lines[0]->reference);
        $this->assertSame(str_repeat('é', 300), $lines[0]->raw['Libellé']);
    }

    public function test_the_reference_is_trimmed_and_null_when_empty(): void
    {
        $lines = self::lines(
            "Date;Libellé;Montant;Référence\n05/01/2026;UN;-1,00;  AB 12  CD \n06/01/2026;DEUX;-2,00;   \n07/01/2026;TROIS;-3,00\n",
            ['reference_column' => 'Référence']
        );

        $this->assertSame(['AB 12  CD', null, null], array_map(fn (StatementLine $line) => $line->reference, $lines));
        // Without a reference column, no line has a reference.
        $this->assertNull(self::lines("Date;Libellé;Montant;Référence\n05/01/2026;UN;-1,00;AB12\n")[0]->reference);
    }

    public function test_spaces_around_a_date_or_an_amount_are_ignored_but_kept_in_the_raw_values(): void
    {
        $lines = self::lines("Date ; Libellé ;Montant\n 05/01/2026 ;UN;  -1,00\u{00A0}\n");

        $this->assertSame('2026-01-05', $lines[0]->bookedOn?->toDateString());
        $this->assertSame(-100, $lines[0]->amountCents);
        $this->assertSame(['Date' => ' 05/01/2026 ', 'Libellé' => 'UN', 'Montant' => "  -1,00\u{00A0}"], $lines[0]->raw);
    }

    // --- Sample ---------------------------------------------------------------------------------

    public function test_a_thin_space_between_thousands_is_the_space_a_profile_declares_and_nothing_else(): void
    {
        // The four spaces a bank writes: plain, no-break, narrow no-break, thin.
        $content = "Date;Libellé;Montant\n"
            ."13/02/2026;PLAIN;2 790,00\n13/02/2026;NO-BREAK;2\u{00A0}790,00\n13/02/2026;NARROW;2\u{202F}790,00\n13/02/2026;THIN;2\u{2009}790,00\n"
            ."14/02/2026;TWO GROUPS;-1\u{2009}234\u{2009}567,89\n15/02/2026;AROUND;\u{2009}-12,50\u{2009}€\n";

        $lines = self::lines($content, ['thousands_separator' => ' ']);
        $this->assertSame([279000, 279000, 279000, 279000, -123456789, -1250], array_map(fn (StatementLine $line) => $line->amountCents, $lines));
        $this->assertSame([null, null, null, null, null, null], array_map(fn (StatementLine $line) => $line->error, $lines));
        // What the file says is kept as it is.
        $this->assertSame("2\u{2009}790,00", $lines[3]->raw['Montant']);

        // Not declared, or another separator declared: the grouped amounts are refused, never read another way.
        foreach (['', '.', "'"] as $thousands) {
            $lines = self::lines($content, ['thousands_separator' => $thousands]);
            $this->assertSame([null, null, null, null, null, -1250], array_map(fn (StatementLine $line) => $line->amountCents, $lines), "séparateur « {$thousands} »");
            $this->assertSame(array_fill(0, 5, 'Montant illisible.'), array_map(fn (StatementLine $line) => $line->error, array_slice($lines, 0, 5)));
        }

        // In the debit and credit columns too.
        $two = "Date;Libellé;Débit;Crédit\n13/02/2026;LOYER;1\u{2009}900,00;\n27/02/2026;SALAIRE;;2\u{2009}790,00\n";
        $settings = ['amount_column' => null, 'debit_column' => 'Débit', 'credit_column' => 'Crédit', 'debit_sign' => 'positive'];
        $this->assertSame([-190000, 279000], array_map(fn (StatementLine $line) => $line->amountCents, self::lines($two, $settings + ['thousands_separator' => ' '])));
        $this->assertSame([null, null], array_map(fn (StatementLine $line) => $line->amountCents, self::lines($two, $settings)));
    }

    public function test_the_shared_amount_reader_is_as_it_was_for_the_thin_space(): void
    {
        // cents() also reads the schedule of a loan, which this lot leaves unchanged: the thin space is
        // turned into a plain one by the reader of statements, before cents() is called.
        $this->assertNull(CsvReader::cents("2\u{2009}790,00", ',', ' '));
        $this->assertSame(279000, CsvReader::cents(CsvReader::spaces("2\u{2009}790,00"), ',', ' '));
        $this->assertSame('2 790,00', CsvReader::spaces(" 2\u{00A0}790,00\u{202F}"));
    }

    public function test_the_sample_gives_the_columns_and_the_first_lines_as_they_are(): void
    {
        $content = "Préambule\nDate;Libellé;Montant\n\n05/01/2026; UN ;-1,00\n06/01/2026;DEUX;abc\n07/01/2026;TROIS;-3,00\n";

        $this->assertSame([
            'columns' => ['Date', 'Libellé', 'Montant'],
            'rows' => [['05/01/2026', ' UN ', '-1,00'], ['06/01/2026', 'DEUX', 'abc']],
        ], CsvReader::sample($content, ';', 'UTF-8', true, 1, 2));

        $this->assertSame([
            'columns' => ['1', '2', '3'],
            'rows' => [['Date', 'Libellé', 'Montant'], ['05/01/2026', ' UN ', '-1,00'], ['06/01/2026', 'DEUX', 'abc'], ['07/01/2026', 'TROIS', '-3,00']],
        ], CsvReader::sample($content, ';', 'UTF-8', false, 1));

        // Five lines by default.
        $this->assertCount(5, CsvReader::sample(str_repeat("05/01/2026;UN;-1,00\n", 9), ';', 'UTF-8', false, 0)['rows']);
        // Read with another delimiter, the same file has a single column.
        $this->assertSame(['1'], CsvReader::sample($content, ',', 'UTF-8', false, 1)['columns']);
    }

    public function test_the_sample_converts_the_declared_encoding(): void
    {
        $sample = CsvReader::sample("Date;Libell\xE9\n13/02/2026;CAF\xC9 \x80\n", ';', 'Windows-1252', true, 0);

        $this->assertSame(['columns' => ['Date', 'Libellé'], 'rows' => [['13/02/2026', 'CAFÉ €']]], $sample);
    }

    /**
     * @return array<string, array{string, string, int, int}>
     */
    public static function invalidSampleSettings(): array
    {
        return [
            'unknown delimiter' => ['|', 'UTF-8', 0, 5],
            'empty delimiter' => ['', 'UTF-8', 0, 5],
            'unknown encoding' => [';', 'UTF-7', 0, 5],
            'negative skip' => [';', 'UTF-8', -1, 5],
            'no line asked' => [';', 'UTF-8', 0, 0],
        ];
    }

    #[DataProvider('invalidSampleSettings')]
    public function test_the_sample_refuses_settings_no_profile_could_hold(string $delimiter, string $encoding, int $skipLines, int $rows): void
    {
        $this->assertSame(
            'Ces réglages ne permettent pas de lire le fichier.',
            self::unreadable(fn () => CsvReader::sample("Date;Montant\n05/01/2026;-1,00\n", $delimiter, $encoding, true, $skipLines, $rows)),
        );
    }

    // --- Confidentiality of the messages --------------------------------------------------------

    public function test_no_error_message_quotes_the_content_of_the_file(): void
    {
        $messages = [];

        $lines = self::lines(
            "Date;Libellé;Montant;Référence\n"
            ."ZZDATE;ZZLABEL;ZZAMOUNT;ZZREF\n"
            .";ZZLABEL;;ZZREF\n"
            ."05/01/2026;ZZLABEL;12,345;ZZREF;ZZEXTRA\n",
            ['reference_column' => 'Référence']
        );
        $this->assertCount(3, $lines);
        foreach ($lines as $line) {
            $this->assertNotNull($line->error);
            $messages[] = $line->error;
        }

        $debitCredit = self::lines(
            "Date;Libellé;Débit;Crédit\n05/01/2026;ZZLABEL;77,01;88,02\n05/01/2026;ZZLABEL;;-99,03\n",
            ['amount_column' => null, 'debit_column' => 'Débit', 'credit_column' => 'Crédit', 'debit_sign' => 'positive']
        );
        $messages[] = $debitCredit[0]->error;
        $messages[] = $debitCredit[1]->error;

        // Refusals of the whole file: unknown columns (named after cells of another file), wrong encoding, no data.
        $messages[] = self::unreadable(fn () => self::lines("ZZHEADER;ZZOTHER\nZZDATE;ZZAMOUNT\n", ['date_column' => 'ZZPROFILE']));
        $messages[] = self::unreadable(fn () => self::lines("Date;Libell\xE9;Montant\nZZDATE;ZZLABEL;ZZAMOUNT\n"));
        $messages[] = self::unreadable(fn () => self::lines("ZZHEADER;ZZOTHER\n"));
        $messages[] = self::unreadable(fn () => CsvReader::sample("ZZ;ZZ\n2;2\nZZDATE;ZZAMOUNT\n", ';', 'UTF-8', true, 1));
        $messages[] = self::unreadable(fn () => CsvReader::assertText("ZZBINARY\x00\x01"));

        $this->assertCount(10, $messages);
        foreach ($messages as $message) {
            $this->assertIsString($message);
            $this->assertStringNotContainsString('ZZ', $message);
            $this->assertDoesNotMatchRegularExpression('/[0-9]{2},[0-9]{2}/', $message);
        }
    }
}
