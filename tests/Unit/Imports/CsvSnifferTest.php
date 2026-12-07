<?php

namespace Tests\Unit\Imports;

use App\Imports\CsvProfile;
use App\Imports\CsvReader;
use App\Imports\CsvSniffer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * REQ-13: the settings of a CSV file are suggested when they can be deduced without ambiguity and
 * left out otherwise; a suggestion is never a guess. Expected values are read by hand in each file.
 */
class CsvSnifferTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../Fixtures/statements/';

    public function test_it_suggests_the_settings_of_the_semicolon_french_fixture(): void
    {
        $this->assertEquals([
            'encoding' => 'Windows-1252', 'delimiter' => ';', 'has_header' => true, 'skip_lines' => 0,
            'date_column' => 'Date', 'date_format' => 'd/m/Y', 'label_columns' => ['Libellé'],
            'amount_column' => 'Montant', 'decimal_separator' => ',',
        ], CsvSniffer::suggest(mb_convert_encoding((string) file_get_contents(self::FIXTURES.'semicolon-french.csv'), 'Windows-1252', 'UTF-8')));
    }

    public function test_it_suggests_the_settings_of_the_comma_iso_fixture(): void
    {
        $this->assertEquals([
            'encoding' => 'UTF-8', 'delimiter' => ',', 'has_header' => true, 'skip_lines' => 0,
            'date_column' => 'date', 'date_format' => 'Y-m-d', 'label_columns' => ['description'],
            'amount_column' => 'amount', 'decimal_separator' => '.', 'reference_column' => 'reference',
        ], CsvSniffer::suggest((string) file_get_contents(self::FIXTURES.'comma-iso.csv')));
    }

    public function test_it_suggests_the_settings_of_the_debit_credit_fixture_and_its_preamble(): void
    {
        $this->assertEquals([
            'encoding' => 'UTF-8', 'delimiter' => ';', 'has_header' => true, 'skip_lines' => 3,
            'date_column' => 'Date', 'date_format' => 'd/m/Y', 'label_columns' => ['Libellé'],
            'debit_column' => 'Débit', 'credit_column' => 'Crédit', 'decimal_separator' => ',',
        ], CsvSniffer::suggest((string) file_get_contents(self::FIXTURES.'debit-credit-preamble.csv')));
    }

    public function test_it_suggests_the_settings_of_the_tab_separated_fixture(): void
    {
        // "Date valeur" is not the date of the operation: only "Date opération" is a candidate.
        $this->assertEquals([
            'encoding' => 'UTF-8', 'delimiter' => "\t", 'has_header' => true, 'skip_lines' => 0,
            'date_column' => 'Date opération', 'date_format' => 'd/m/Y', 'label_columns' => ['Libellé'],
            'amount_column' => 'Montant', 'decimal_separator' => ',',
        ], CsvSniffer::suggest((string) file_get_contents(self::FIXTURES.'tab-separated.tsv')));
    }

    public function test_the_suggestions_of_a_fixture_make_a_profile_that_reads_it(): void
    {
        $content = (string) file_get_contents(self::FIXTURES.'comma-iso.csv');
        $statement = CsvReader::read($content, CsvProfile::fromArray(CsvSniffer::suggest($content) + ['thousands_separator' => '']));

        $this->assertCount(12, $statement->lines);
        $this->assertSame(245000, $statement->lines[0]->amountCents);
        $this->assertSame('2026-03-30', $statement->lines[11]->bookedOn?->toDateString());
    }

    // --- Dates ----------------------------------------------------------------------------------

    /**
     * @return array<string, array{list<string>, string|null}>
     */
    public static function dateColumns(): array
    {
        return [
            'day and month cannot be told apart' => [['01/02/2026', '03/04/2026', '12/12/2026'], null],
            'a day after the 12th settles it' => [['01/02/2026', '13/02/2026', '03/04/2026'], 'd/m/Y'],
            'a month after the 12th settles it' => [['01/02/2026', '02/13/2026'], 'm/d/Y'],
            'neither reading fits every line' => [['13/02/2026', '02/13/2026'], null],
            'iso' => [['2026-02-01', '2026-02-03'], 'Y-m-d'],
            'compact' => [['20260201', '20260203'], 'Ymd'],
            'two-digit year' => [['01/02/26', '03/02/26'], 'd/m/y'],
            'hyphens' => [['01-02-2026', '03-02-2026'], 'd-m-Y'],
            'dots' => [['01.02.2026', '03.02.2026'], 'd.m.Y'],
            'impossible day' => [['31/02/2026', '13/02/2026'], null],
            'no known format' => [['1 février 2026', '3 février 2026'], null],
        ];
    }

    /**
     * @param  list<string>  $dates
     */
    #[DataProvider('dateColumns')]
    public function test_a_date_format_is_suggested_only_when_a_single_one_reads_every_date(array $dates, ?string $expectedFormat): void
    {
        $content = "Date;Libellé;Montant\n".implode('', array_map(fn (string $date) => "{$date};ACHAT;-1,00\n", $dates));
        $suggested = CsvSniffer::suggest($content);

        $this->assertSame('Date', $suggested['date_column'] ?? null);
        $this->assertSame($expectedFormat, $suggested['date_format'] ?? null);
    }

    // --- Decimal separator ----------------------------------------------------------------------

    /**
     * @return array<string, array{list<string>, string|null}>
     */
    public static function amountColumns(): array
    {
        return [
            'comma decimals' => [['-12,50', '3,20'], ','],
            'dot decimals' => [['-12.50', '3.20'], '.'],
            'whole euros only' => [['-12', '3'], null],
            'comma decimals among whole euros' => [['-12', '3,5', '1000'], ','],
            'space thousands and comma decimals' => [['1 234,56', '-7,00'], ','],
            'dot thousands and comma decimals' => [['1.234,56', '-7,00'], ','],
            'comma thousands and dot decimals' => [['1,234.56', '-7.00'], '.'],
            'a dot and three digits: thousands or decimals' => [['1.234', '5.678'], null],
            'a comma and three digits: thousands or decimals' => [['1,234', '5,678'], null],
            'both separators as decimals' => [['12,50', '3.20'], null],
            'not amounts' => [['douze', 'trois'], null],
            'euro signs' => [['-12,50 €', '3,20 €'], ','],
        ];
    }

    /**
     * @param  list<string>  $amounts
     */
    #[DataProvider('amountColumns')]
    public function test_a_decimal_separator_is_suggested_only_when_a_single_one_reads_every_amount(array $amounts, ?string $expectedSeparator): void
    {
        $content = "Date\tLibellé\tMontant\n".implode('', array_map(fn (string $amount) => "13/02/2026\tACHAT\t{$amount}\n", $amounts));
        $suggested = CsvSniffer::suggest($content);

        $this->assertSame("\t", $suggested['delimiter'] ?? null);
        $this->assertSame('Montant', $suggested['amount_column'] ?? null);
        $this->assertSame($expectedSeparator, $suggested['decimal_separator'] ?? null);
    }

    public function test_the_decimal_separator_is_deduced_from_the_debit_and_credit_columns_together(): void
    {
        $suggested = CsvSniffer::suggest("Date;Libellé;Débit;Crédit\n13/02/2026;UN;12;\n14/02/2026;DEUX;;3,50\n");

        $this->assertSame(['Débit', 'Crédit', ','], [$suggested['debit_column'], $suggested['credit_column'], $suggested['decimal_separator']]);
        $this->assertArrayNotHasKey('amount_column', $suggested);
    }

    // --- Encoding, delimiter, header ------------------------------------------------------------

    public function test_the_encoding_comes_from_the_byte_order_mark_then_from_the_validity_as_utf8(): void
    {
        $this->assertSame('UTF-8', CsvSniffer::suggest("\xEF\xBB\xBFDate;Libellé\n13/02/2026;CAFÉ\n")['encoding']);
        $this->assertSame('UTF-8', CsvSniffer::suggest("Date;Libellé\n13/02/2026;CAFÉ\n")['encoding']);
        $this->assertSame('UTF-8', CsvSniffer::suggest("Date;Label\n13/02/2026;CAFE\n")['encoding']);
        $this->assertSame('Windows-1252', CsvSniffer::suggest("Date;Libell\xE9\n13/02/2026;CAF\xC9\n")['encoding']);
        $this->assertSame('UTF-16', CsvSniffer::suggest("\xFF\xFED\x00a\x00t\x00e\x00")['encoding']);
        $this->assertSame('UTF-16', CsvSniffer::suggest("\xFE\xFF\x00D\x00a\x00t\x00e")['encoding']);
    }

    public function test_it_reads_a_utf16_file_to_suggest_its_settings(): void
    {
        // "Date;Montant", "13/02/2026;-12,50" and "14/02/2026;3,00" in UTF-16 little endian.
        $wide = fn (string $ascii): string => implode('', array_map(fn (string $byte) => $byte."\x00", str_split($ascii)));
        $suggested = CsvSniffer::suggest("\xFF\xFE".$wide("Date;Montant\r\n13/02/2026;-12,50\r\n14/02/2026;3,00\r\n"));

        $this->assertEquals([
            'encoding' => 'UTF-16', 'delimiter' => ';', 'has_header' => true, 'skip_lines' => 0,
            'date_column' => 'Date', 'date_format' => 'd/m/Y', 'amount_column' => 'Montant', 'decimal_separator' => ',',
        ], $suggested);
    }

    public function test_no_delimiter_is_suggested_when_several_fit_or_none_does(): void
    {
        // Two columns with a semicolon, two columns with a comma.
        $several = CsvSniffer::suggest("13/02/2026;-12,50\n14/02/2026;3,00\n");
        $this->assertArrayNotHasKey('delimiter', $several);
        $this->assertArrayNotHasKey('has_header', $several);

        $none = CsvSniffer::suggest("Une seule colonne\nSans séparateur\n");
        $this->assertSame(['encoding' => 'UTF-8', 'skip_lines' => 0], $none);

        // The lines do not have the same number of columns.
        $uneven = CsvSniffer::suggest("a;b;c\n1;2\n3;4;5;6\n7\n8;9;10;11;12\n1;2\n1;2;3\n1\n1;2;3;4;5;6\n1;2;3;4;5;6;7\n1\n1;2\n1;2;3\n");
        $this->assertArrayNotHasKey('delimiter', $uneven);
    }

    public function test_a_file_whose_first_line_is_data_has_no_header_and_no_column_is_suggested(): void
    {
        $suggested = CsvSniffer::suggest("13/02/2026;ACHAT;-12,50\n14/02/2026;ACHAT;3\n");

        $this->assertEquals(['encoding' => 'UTF-8', 'delimiter' => ';', 'has_header' => false, 'skip_lines' => 0], $suggested);
    }

    public function test_the_header_is_not_decided_when_the_lines_do_not_look_like_data(): void
    {
        $suggested = CsvSniffer::suggest("Date;Libellé;Montant\nhier;ACHAT;peu\ndemain;ACHAT;beaucoup\n");

        $this->assertEquals(['encoding' => 'UTF-8', 'delimiter' => ';', 'skip_lines' => 0], $suggested);
    }

    // --- Columns --------------------------------------------------------------------------------

    public function test_it_recognises_the_usual_english_and_french_header_names(): void
    {
        $english = CsvSniffer::suggest("Transaction ID,Date,Description,Amount,Reference\n77,2026-02-13,PURCHASE,-12.50,AB12\n78,2026-02-14,PURCHASE,3.00,AB13\n");
        $this->assertSame(
            ['Date', ['Description'], 'Amount', 'Reference'],
            [$english['date_column'], $english['label_columns'], $english['amount_column'], $english['reference_column']],
        );

        $french = CsvSniffer::suggest("Date de comptabilisation;Intitulé de l’opération;Débit euros;Crédit euros;Réf.\n13/02/2026;ACHAT;12,50;;AB12\n14/02/2026;ACHAT;;3,00;AB13\n");
        $this->assertSame(
            ['Date de comptabilisation', ['Intitulé de l’opération'], 'Débit euros', 'Crédit euros', 'Réf.'],
            [$french['date_column'], $french['label_columns'], $french['debit_column'], $french['credit_column'], $french['reference_column']],
        );
    }

    public function test_a_column_is_not_suggested_when_several_could_hold_the_role(): void
    {
        $suggested = CsvSniffer::suggest(
            "Date;Date comptable;Libellé;Libellé complémentaire;Montant;Débit;Crédit;Référence;Référence interne\n"
            ."13/02/2026;13/02/2026;ACHAT;DETAIL;-12,50;12,50;;AB12;CD34\n"
            ."14/02/2026;15/02/2026;ACHAT;DETAIL;3,00;;3,00;AB13;CD35\n"
        );

        $this->assertEquals(['encoding' => 'UTF-8', 'delimiter' => ';', 'has_header' => true, 'skip_lines' => 0], $suggested);
    }

    public function test_a_single_debit_or_credit_column_is_not_suggested_alone(): void
    {
        $suggested = CsvSniffer::suggest("Date;Libellé;Débit\n13/02/2026;ACHAT;12,50\n14/02/2026;ACHAT;3,00\n");

        $this->assertArrayNotHasKey('debit_column', $suggested);
        $this->assertArrayNotHasKey('credit_column', $suggested);
        $this->assertArrayNotHasKey('amount_column', $suggested);
        $this->assertArrayNotHasKey('decimal_separator', $suggested);
    }

    // --- Separators of the amounts, over the whole file (IMPORT-01) ------------------------------

    /**
     * @return array<string, array{list<string>, array{string, string}|null}> amounts, then decimal and thousands separators
     */
    public static function amountSeparators(): array
    {
        return [
            'plain space thousands' => [['1 234,56', '-7,00'], [',', ' ']],
            'no-break space thousands' => [["1\u{00A0}234,56", '-7,00'], [',', ' ']],
            'narrow no-break space thousands' => [["1\u{202F}234,56", '-7,00'], [',', ' ']],
            'thin space thousands' => [["1\u{2009}234,56", '-7,00'], [',', ' ']],
            'two groups of thousands' => [['1 234 567,89', '5,00'], [',', ' ']],
            'dot thousands' => [['1.234,56', '-7,00'], [',', '.']],
            'dot thousands on whole euros, comma decimals elsewhere' => [['1.234', '5,5'], [',', '.']],
            'comma thousands' => [['1,234.56', '-7.00'], ['.', ',']],
            'apostrophe thousands' => [["1'234.56", '-7.00'], ['.', "'"]],
            'thousands written without a separator' => [['1234,56', '-7,00'], [',', '']],
            'no amount reaches a thousand' => [['-12,50', '3,20'], [',', '']],
            'a sign written after the amount' => [['1 234,56-', '7,00'], [',', ' ']],
            'a typographic minus sign' => [["\u{2212}1 234,56", '7,00'], [',', ' ']],
            'a plus sign' => [['+1 234,56', '-7,00'], [',', ' ']],
            'amounts followed by the euro sign' => [['1 234,56 €', '-7,00 €'], [',', ' ']],
            'a cell that says zero without decimals' => [['0', '1 234,56'], [',', ' ']],
            'a dot and three digits: thousands or decimals' => [['1.234', '5.678'], null],
            'a comma and three digits: thousands or decimals' => [['1,234', '5,678'], null],
            'whole euros only: no decimal separator is written' => [['1 234', '50'], null],
            'two thousands separators in one file' => [['1 234,56', '1.234,56'], null],
            'both separators as decimals' => [['12,50', '3.20'], null],
            'a group that is not of three digits' => [['12 34,56', '7,00'], null],
            'not amounts' => [['douze', 'trois'], null],
        ];
    }

    /**
     * @param  list<string>  $amounts
     * @param  array{string, string}|null  $expected
     */
    #[DataProvider('amountSeparators')]
    public function test_the_separators_of_the_amounts_are_suggested_only_when_a_single_pair_reads_every_amount(array $amounts, ?array $expected): void
    {
        $content = "Date\tLibellé\tMontant\n".implode('', array_map(fn (string $amount) => "13/02/2026\tACHAT\t{$amount}\n", $amounts));
        $suggested = CsvSniffer::suggest($content);
        $this->assertSame('Montant', $suggested['amount_column'] ?? null);

        $this->assertSame(
            $expected === null ? [] : ['decimal_separator' => $expected[0], 'thousands_separator' => $expected[1]],
            CsvSniffer::separators($content, $suggested),
        );
    }

    public function test_a_thousands_separator_written_after_the_first_lines_is_found_in_the_whole_file(): void
    {
        // Sixty amounts under a thousand, then one written with a space: the first lines alone would say "none".
        $content = "Date;Libellé;Montant\n".str_repeat("13/02/2026;ACHAT;-12,50\n", 60)."27/02/2026;SALAIRE;2 790,00\n";

        $this->assertSame(['decimal_separator' => ',', 'thousands_separator' => ' '], CsvSniffer::separators($content, CsvSniffer::suggest($content)));
        // And an amount that no single pair reads, wherever it is, leaves the question to the user.
        $this->assertSame([], CsvSniffer::separators($content."28/02/2026;ACHAT;1.234,56\n", CsvSniffer::suggest($content)));
    }

    public function test_the_separators_are_read_in_the_debit_and_credit_columns_of_the_forty_line_fixture(): void
    {
        $content = (string) file_get_contents(self::FIXTURES.'debit-credit-space-thousands.csv');
        $suggested = CsvSniffer::suggest($content);
        $this->assertSame(['Débit', 'Crédit'], [$suggested['debit_column'] ?? null, $suggested['credit_column'] ?? null]);

        // Read by hand in the file: comma decimals everywhere; a space in line 5 (debit 1 900,00) and in line 38 (credit 2 790,00).
        $this->assertSame(['decimal_separator' => ',', 'thousands_separator' => ' '], CsvSniffer::separators($content, $suggested));
    }

    public function test_the_comma_between_thousands_of_a_comma_delimited_file_is_read_inside_its_quotes(): void
    {
        // An English export: columns delimited by commas, the amount with its own comma kept between quotes.
        $content = "Date,Label,Amount\n13/02/2026,PURCHASE,\"1,234.56\"\n14/02/2026,PURCHASE,-7.00\n";
        $suggested = CsvSniffer::suggest($content);
        $this->assertSame([',', 'Amount'], [$suggested['delimiter'] ?? null, $suggested['amount_column'] ?? null]);

        $this->assertSame(['decimal_separator' => '.', 'thousands_separator' => ','], CsvSniffer::separators($content, $suggested));
    }

    public function test_the_no_break_space_of_a_windows_1252_file_is_the_space_between_thousands(): void
    {
        // In Windows-1252 the byte A0 is the no-break space and E9 is "é": this content is not valid UTF-8.
        $content = "Date;Libell\xE9;Montant\r\n13/02/2026;SALAIRE;2\xA0790,00\r\n14/02/2026;ACHAT;-7,00\r\n";
        $suggested = CsvSniffer::suggest($content);
        $this->assertSame(['Windows-1252', 'Montant'], [$suggested['encoding'], $suggested['amount_column'] ?? null]);

        $this->assertSame(['decimal_separator' => ',', 'thousands_separator' => ' '], CsvSniffer::separators($content, $suggested));
    }

    public function test_no_separator_is_suggested_when_the_columns_of_amounts_are_not_known(): void
    {
        // No header line: the columns have no name to recognise.
        $headerless = "13/02/2026;ACHAT;1 234,56\n14/02/2026;ACHAT;-7,00\n";
        $this->assertSame([], CsvSniffer::separators($headerless, CsvSniffer::suggest($headerless)));
        // A content that cannot be cut into columns at all.
        $this->assertSame([], CsvSniffer::separators('', CsvSniffer::suggest('')));
        // Two columns bear the name of an amount: none is chosen, so nothing is deduced from them.
        $twice = "Date;Libellé;Montant;Montant net\n13/02/2026;ACHAT;1 234,56;1 234,56\n14/02/2026;ACHAT;-7,00;-7,00\n";
        $this->assertSame([], CsvSniffer::separators($twice, CsvSniffer::suggest($twice)));
    }

    public function test_the_first_suggestion_says_nothing_of_the_thousands_separator(): void
    {
        // suggest() is also what the schedule of a loan is laid out with: it is as it was.
        $content = "Date;Libellé;Montant\n13/02/2026;SALAIRE;2 790,00\n14/02/2026;ACHAT;-7,00\n";

        $this->assertSame(',', CsvSniffer::suggest($content)['decimal_separator'] ?? null);
        $this->assertArrayNotHasKey('thousands_separator', CsvSniffer::suggest($content));
    }

    // --- Unreadable contents --------------------------------------------------------------------

    public function test_it_suggests_nothing_more_than_an_encoding_for_a_content_it_cannot_read(): void
    {
        $this->assertSame(['encoding' => 'UTF-8', 'skip_lines' => 0], CsvSniffer::suggest(''));
        $this->assertSame(['encoding' => 'Windows-1252', 'skip_lines' => 0], CsvSniffer::suggest("\x89PNG\r\n\x1A\n\x00\x00\x00\rIHDR\x00\x00\x00\x10"));
        $this->assertSame(['encoding' => 'UTF-8', 'skip_lines' => 0], CsvSniffer::suggest("PK\x03\x04\x14\x00\x06\x00\x08\x00\x00\x00!\x00"));
        $this->assertSame(['encoding' => 'UTF-8', 'skip_lines' => 0], CsvSniffer::suggest("Date;Montant\n"));
    }
}
