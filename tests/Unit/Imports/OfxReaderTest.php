<?php

namespace Tests\Unit\Imports;

use App\Imports\CsvReader;
use App\Imports\OfxReader;
use App\Imports\Statement;
use App\Imports\StatementLine;
use App\Imports\UnreadableStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * REQ-13, R-14: an OFX statement, SGML or XML, is read tag by tag without any XML library, so that
 * nothing outside the file can ever be reached; a date or an amount that cannot be read makes its
 * line invalid. Every file here is synthetic and every expected value is read by hand in the file.
 */
class OfxReaderTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../Fixtures/statements/';

    /**
     * A minimal OFX 1.x statement around the given operations.
     */
    private static function sgml(string $operations, string $after = ''): string
    {
        return "OFXHEADER:100\nDATA:OFXSGML\nVERSION:102\nENCODING:USASCII\nCHARSET:1252\n\n"
            ."<OFX>\n<BANKMSGSRSV1>\n<STMTTRNRS>\n<STMTRS>\n<CURDEF>EUR\n<BANKTRANLIST>\n"
            .$operations
            ."</BANKTRANLIST>\n".$after."</STMTRS>\n</STMTTRNRS>\n</BANKMSGSRSV1>\n</OFX>\n";
    }

    private static function operation(string $tags): string
    {
        return "<STMTTRN>\n".$tags."\n</STMTTRN>\n";
    }

    private static function unreadable(string $content): string
    {
        try {
            OfxReader::read($content);
        } catch (UnreadableStatement $exception) {
            return $exception->getMessage();
        }

        self::fail('The file should have been refused.');
    }

    /**
     * @return list<array{int, string|null, int|null, string, string|null, string|null}>
     */
    private static function summary(Statement $statement): array
    {
        return array_map(
            fn (StatementLine $line) => [$line->position, $line->bookedOn?->toDateString(), $line->amountCents, $line->label, $line->reference, $line->error],
            $statement->lines,
        );
    }

    // --- Fixtures -------------------------------------------------------------------------------

    public function test_it_reads_the_sgml_fixture(): void
    {
        // Kept in UTF-8 in the repository; a bank sends it in Windows-1252, as its header says.
        $statement = OfxReader::read(mb_convert_encoding((string) file_get_contents(self::FIXTURES.'statement-sgml.ofx'), 'Windows-1252', 'UTF-8'));

        $this->assertSame([
            [1, '2026-05-04', 245000, 'VIREMENT SALAIRE SOCIÉTÉ EXEMPLE MAI', 'SGML20260504001', null],
            [2, '2026-05-05', -78000, 'PRLV LOYER RÉSIDENCE DES TILLEULS', 'SGML20260505001', null],
            [3, '2026-05-06', -1840, 'CARTE PRIMEUR DU QUARTIER CARTE 05/05 VILLE FICTIVE', 'SGML20260506001', null],
            [4, '2026-05-11', -190, 'CARTE TRANSPORTS VILLE FICTIVE', 'SGML20260511001', null],
            [5, '2026-05-11', -190, 'CARTE TRANSPORTS VILLE FICTIVE', 'SGML20260511002', null],
            [6, '2026-05-13', -4127, 'PRLV EAU RÉGIE DÉMO & ASSOCIÉS', 'SGML20260513001', null],
            [7, '2026-05-15', 3000, 'VIR REÇU REMBOURSEMENT AMIE FICTIVE 20 €', 'SGML20260515001', null],
            [8, '2026-05-18', -6705, 'CARTE BRICOLAGE MAGASIN EXEMPLE', 'SGML20260518001', null],
            [9, '2026-05-20', -12000, 'CHÈQUE 0000789', 'SGML20260520001', null],
            [10, '2026-05-22', -1560, 'CARTE LIBRAIRIE DES ARCADES', 'SGML20260522001', null],
            [11, '2026-05-26', -4000, 'RETRAIT DAB AGENCE FICTIVE', 'SGML20260526001', null],
            [12, '2026-05-29', -20000, 'VIR ÉPARGNE VERS LIVRET DÉMO', 'SGML20260529001', null],
        ], self::summary($statement));
        // The ledger balance, not the available one.
        $this->assertSame(153421, $statement->balanceCents);
        $this->assertSame('2026-05-31', $statement->balanceOn?->toDateString());
        $this->assertSame([
            'TRNTYPE' => 'DEBIT', 'DTPOSTED' => '20260513120000.000[+2:CEST]', 'TRNAMT' => '-41.27',
            'FITID' => 'SGML20260513001', 'NAME' => 'PRLV EAU', 'MEMO' => 'RÉGIE DÉMO & ASSOCIÉS',
        ], $statement->lines[5]->raw);
        $this->assertSame('0000789', $statement->lines[8]->raw['CHECKNUM']);
        foreach ($statement->lines as $line) {
            $this->assertTrue($line->isValid());
        }
    }

    public function test_it_reads_the_xml_fixture(): void
    {
        $statement = OfxReader::read((string) file_get_contents(self::FIXTURES.'statement-xml.ofx'));

        $this->assertSame([
            [1, '2026-06-01', 245000, 'VIREMENT SALAIRE SOCIÉTÉ EXEMPLE JUIN', 'XML-2026-0001', null],
            [2, '2026-06-02', -78000, 'PRLV LOYER RÉSIDENCE DES TILLEULS', 'XML-2026-0002', null],
            [3, '2026-06-03', -1250, 'LIBRAIRIE PAGES & PLUMES CARTE 03/06 VILLE FICTIVE', 'XML-2026-0003', null],
            [4, '2026-06-05', -210, 'CARTE DISTRIBUTEUR GARE FICTIVE', 'XML-2026-0004', null],
            [5, '2026-06-05', -210, 'CARTE DISTRIBUTEUR GARE FICTIVE', 'XML-2026-0005', null],
            [6, '2026-06-08', -9532, 'CARTE SUPERMARCHÉ EXEMPLE', 'XML-2026-0006', null],
            [7, '2026-06-10', -15000, 'CHÈQUE 0000456', 'XML-2026-0007', null],
            [8, '2026-06-12', 2380, 'REMBOURSEMENT SANTÉ CAISSE FICTIVE <dossier 12>', 'XML-2026-0008', null],
            [9, '2026-06-16', -4999, 'PRLV ÉNERGIE FOURNISSEUR DÉMO "OFFRE VERTE"', 'XML-2026-0009', null],
            [10, '2026-06-19', -3100, 'CARTE RESTAURANT L\'EXEMPLE CARTE 18/06', 'XML-2026-0010', null],
            [11, '2026-06-23', -6000, 'RETRAIT DAB AGENCE FICTIVE', 'XML-2026-0011', null],
            [12, '2026-06-29', -30000, 'VIR ÉPARGNE VERS LIVRET DÉMO', 'XML-2026-0012', null],
        ], self::summary($statement));
        $this->assertSame(210346, $statement->balanceCents);
        $this->assertSame('2026-06-30', $statement->balanceOn?->toDateString());
        $this->assertSame([
            'TRNTYPE' => 'DEBIT', 'DTPOSTED' => '20260603', 'TRNAMT' => '-12.50', 'FITID' => 'XML-2026-0003',
            'NAME' => 'LIBRAIRIE PAGES & PLUMES', 'MEMO' => 'CARTE 03/06 VILLE FICTIVE',
        ], $statement->lines[2]->raw);
    }

    public function test_two_identical_operations_of_the_same_day_are_both_kept(): void
    {
        $operation = self::operation("<TRNTYPE>DEBIT\n<DTPOSTED>20260105\n<TRNAMT>-1.50\n<NAME>CAFE");
        $statement = OfxReader::read(self::sgml($operation.$operation.$operation));

        $this->assertSame([
            [1, '2026-01-05', -150, 'CAFE', null, null],
            [2, '2026-01-05', -150, 'CAFE', null, null],
            [3, '2026-01-05', -150, 'CAFE', null, null],
        ], self::summary($statement));
    }

    // --- Recognising the format -----------------------------------------------------------------

    public function test_multi_account_sections_keep_each_balance_and_reject_unassigned_operations(): void
    {
        $first = '<STMTRS><CURDEF>EUR<BANKACCTFROM><ACCTID>TEST1234<ACCTTYPE>CHECKING</BANKACCTFROM><BANKTRANLIST><STMTTRN><DTPOSTED>20260201<TRNAMT>-12.50<FITID>one<NAME>FIRST</STMTTRN></BANKTRANLIST><LEDGERBAL><BALAMT>987.50<DTASOF>20260201</LEDGERBAL></STMTRS>';
        $second = '<CCSTMTRS><CURDEF>EUR<CCACCTFROM><ACCTID>TEST5678</CCACCTFROM><BANKTRANLIST><STMTTRN><DTPOSTED>20260202<TRNAMT>-1.23<FITID>two<NAME>SECOND</STMTTRN></BANKTRANLIST><LEDGERBAL><BALAMT>-1.23<DTASOF>20260202</LEDGERBAL></CCSTMTRS>';
        $sections = OfxReader::sections('<OFX>'.$first.$second.'</OFX>');
        $this->assertCount(2, $sections);
        $this->assertSame(['Compte courant · •••• 1234', 'Carte · •••• 5678'], array_column($sections, 'label'));
        $this->assertSame([1, 1], array_column($sections, 'count'));
        $a = OfxReader::read($sections[0]['content']);
        $b = OfxReader::read($sections[1]['content']);
        $this->assertSame([-1250, 98750, -123, -123], [$a->lines[0]->amountCents, $a->balanceCents, $b->lines[0]->amountCents, $b->balanceCents]);
        $this->expectException(UnreadableStatement::class);
        OfxReader::sections('<OFX>'.$first.$second.'<STMTTRN><TRNAMT>-5.00</STMTTRN></OFX>');
    }

    public function test_it_recognises_an_ofx_file_by_its_root_tag(): void
    {
        $this->assertTrue(OfxReader::looksLikeOfx((string) file_get_contents(self::FIXTURES.'statement-sgml.ofx')));
        $this->assertTrue(OfxReader::looksLikeOfx((string) file_get_contents(self::FIXTURES.'statement-xml.ofx')));
        $this->assertTrue(OfxReader::looksLikeOfx("\xEF\xBB\xBF<?xml version=\"1.0\"?>\n<ofx>\n</ofx>"));
        $this->assertFalse(OfxReader::looksLikeOfx((string) file_get_contents(self::FIXTURES.'comma-iso.csv')));
        $this->assertFalse(OfxReader::looksLikeOfx("Date;Libellé\n05/01/2026;ACHAT OFX\n"));
        $this->assertFalse(OfxReader::looksLikeOfx(''));
        // Only the beginning of the file is looked at.
        $this->assertFalse(OfxReader::looksLikeOfx(str_repeat("05/01/2026;ACHAT;-1,00\n", 500).'<OFX>'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function filesThatAreNotOneStatement(): array
    {
        $operation = "<STMTTRN>\n<DTPOSTED>20260105\n<TRNAMT>-1.50\n<NAME>CAFE\n</STMTTRN>\n";
        $account = "<STMTRS>\n<BANKTRANLIST>\n{$operation}</BANKTRANLIST>\n</STMTRS>\n";
        $card = "<CCSTMTRS>\n<BANKTRANLIST>\n{$operation}</BANKTRANLIST>\n</CCSTMTRS>\n";

        return [
            'empty' => ['', 'Le fichier est vide.'],
            'blank' => [" \n\t\r\n", 'Le fichier est vide.'],
            'a CSV file' => ["Date;Libellé;Montant\n05/01/2026;ACHAT;-1,00\n", 'Ce fichier n’est pas un relevé OFX lisible.'],
            'an XML file of another kind' => ['<?xml version="1.0"?><Document><Stmt/></Document>', 'Ce fichier n’est pas un relevé OFX lisible.'],
            'a binary file' => ["\x89PNG\r\n\x1A\n\x00\x00\x00\rIHDR<OFX>\x00\x00", 'Ce fichier n’est pas un relevé OFX lisible.'],
            'no statement and no operation' => ["<OFX>\n<SIGNONMSGSRSV1>\n<SONRS>\n<DTSERVER>20260105\n</SONRS>\n</SIGNONMSGSRSV1>\n</OFX>", 'Ce fichier OFX ne contient aucun relevé de compte.'],
            'two bank accounts' => ["<OFX>\n<BANKMSGSRSV1>\n<STMTTRNRS>\n{$account}</STMTTRNRS>\n<STMTTRNRS>\n{$account}</STMTTRNRS>\n</BANKMSGSRSV1>\n</OFX>", 'Ce fichier contient plusieurs comptes : exportez un compte à la fois.'],
            'a bank account and a card' => ["<OFX>\n{$account}{$card}</OFX>", 'Ce fichier contient plusieurs comptes : exportez un compte à la fois.'],
            'two cards, lower case tags' => ['<ofx>'.strtolower($card.$card).'</ofx>', 'Ce fichier contient plusieurs comptes : exportez un compte à la fois.'],
        ];
    }

    #[DataProvider('filesThatAreNotOneStatement')]
    public function test_it_refuses_a_file_that_is_not_the_statement_of_one_account(string $content, string $expectedMessage): void
    {
        $this->assertSame($expectedMessage, self::unreadable($content));
    }

    public function test_it_accepts_a_card_statement_and_a_statement_without_operation(): void
    {
        $card = OfxReader::read(
            "<OFX>\n<CREDITCARDMSGSRSV1>\n<CCSTMTTRNRS>\n<CCSTMTRS>\n<CURDEF>EUR\n<BANKTRANLIST>\n"
            ."<STMTTRN>\n<TRNTYPE>DEBIT\n<DTPOSTED>20260105\n<TRNAMT>-19.99\n<FITID>CB-1\n<NAME>ABONNEMENT DEMO\n</STMTTRN>\n"
            ."</BANKTRANLIST>\n<LEDGERBAL>\n<BALAMT>-19.99\n<DTASOF>20260131\n</LEDGERBAL>\n</CCSTMTRS>\n</CCSTMTTRNRS>\n</CREDITCARDMSGSRSV1>\n</OFX>"
        );
        $this->assertSame([[1, '2026-01-05', -1999, 'ABONNEMENT DEMO', 'CB-1', null]], self::summary($card));
        $this->assertSame(-1999, $card->balanceCents);
        $this->assertSame('2026-01-31', $card->balanceOn?->toDateString());

        $quiet = OfxReader::read(self::sgml('', "<LEDGERBAL>\n<BALAMT>100.00\n<DTASOF>20260131\n</LEDGERBAL>\n"));
        $this->assertSame([], $quiet->lines);
        $this->assertSame(10000, $quiet->balanceCents);
    }

    public function test_it_accepts_the_maximum_number_of_operations_and_refuses_one_more(): void
    {
        $operation = "<STMTTRN><DTPOSTED>20260105<TRNAMT>-0.01<NAME>UN</STMTTRN>\n";

        $full = OfxReader::read(self::sgml(str_repeat($operation, 20000)));
        $this->assertCount(20000, $full->lines);
        $this->assertSame(20000, $full->lines[19999]->position);
        $this->assertSame(-1, $full->lines[19999]->amountCents);

        $this->assertSame(20000, CsvReader::MAX_LINES);
        $this->assertSame(
            'Le fichier contient plus de 20000 opérations : exportez une période plus courte.',
            self::unreadable(self::sgml(str_repeat($operation, 20001))),
        );
    }

    // --- Dates and amounts ----------------------------------------------------------------------

    /**
     * @return array<string, array{string, string|null, int|null, string|null}>
     */
    public static function operations(): array
    {
        return [
            'date only' => ["<DTPOSTED>20260213\n<TRNAMT>-12.50", '2026-02-13', -1250, null],
            'date and time' => ["<DTPOSTED>20260213235959\n<TRNAMT>-12.50", '2026-02-13', -1250, null],
            'date, time and zone' => ["<DTPOSTED>20260213000000.000[-5:EST]\n<TRNAMT>-12.50", '2026-02-13', -1250, null],
            'leap day' => ["<DTPOSTED>20240229\n<TRNAMT>-12.50", '2024-02-29', -1250, null],
            'thirty-first of February' => ["<DTPOSTED>20260231\n<TRNAMT>-12.50", null, -1250, 'Date illisible.'],
            'thirteenth month' => ["<DTPOSTED>20261302\n<TRNAMT>-12.50", null, -1250, 'Date illisible.'],
            'french date' => ["<DTPOSTED>13/02/2026\n<TRNAMT>-12.50", null, -1250, 'Date illisible.'],
            'iso date' => ["<DTPOSTED>2026-02-13\n<TRNAMT>-12.50", null, -1250, 'Date illisible.'],
            'six digits' => ["<DTPOSTED>260213\n<TRNAMT>-12.50", null, -1250, 'Date illisible.'],
            'year before 1900' => ["<DTPOSTED>18991231\n<TRNAMT>-12.50", null, -1250, 'Date illisible.'],
            'no date' => ['<TRNAMT>-12.50', null, -1250, 'Date absente.'],
            'empty date' => ["<DTPOSTED>\n<TRNAMT>-12.50", null, -1250, 'Date absente.'],
            'comma decimals' => ["<DTPOSTED>20260213\n<TRNAMT>-12,50", '2026-02-13', -1250, null],
            'explicit plus' => ["<DTPOSTED>20260213\n<TRNAMT>+12.50", '2026-02-13', 1250, null],
            'whole euros' => ["<DTPOSTED>20260213\n<TRNAMT>12", '2026-02-13', 1200, null],
            'one decimal' => ["<DTPOSTED>20260213\n<TRNAMT>-12.5", '2026-02-13', -1250, null],
            'zero' => ["<DTPOSTED>20260213\n<TRNAMT>0.00", '2026-02-13', 0, null],
            'three decimals' => ["<DTPOSTED>20260213\n<TRNAMT>-12.345", '2026-02-13', null, 'Montant illisible.'],
            'thousands separator' => ["<DTPOSTED>20260213\n<TRNAMT>1,234.56", '2026-02-13', null, 'Montant illisible.'],
            'space thousands' => ["<DTPOSTED>20260213\n<TRNAMT>1 234.56", '2026-02-13', null, 'Montant illisible.'],
            'words' => ["<DTPOSTED>20260213\n<TRNAMT>douze", '2026-02-13', null, 'Montant illisible.'],
            'no amount' => ['<DTPOSTED>20260213', '2026-02-13', null, 'Montant absent.'],
            'nothing readable' => ["<DTPOSTED>hier\n<TRNAMT>beaucoup", null, null, 'Date illisible. Montant illisible.'],
            'nothing at all' => ['<TRNTYPE>DEBIT', null, null, 'Date absente. Montant absent.'],
        ];
    }

    #[DataProvider('operations')]
    public function test_it_reads_the_date_and_the_amount_of_an_operation_or_declares_the_line_invalid(string $tags, ?string $expectedDay, ?int $expectedCents, ?string $expectedError): void
    {
        $before = self::operation("<DTPOSTED>20260101\n<TRNAMT>1.00\n<NAME>AVANT");
        $after = self::operation("<DTPOSTED>20260103\n<TRNAMT>3.00\n<NAME>APRES");

        foreach ([self::sgml($before.self::operation($tags."\n<NAME>ACHAT").$after), self::sgml($before.self::operation(self::closed($tags."\n<NAME>ACHAT")).$after)] as $content) {
            // The lines around an invalid one are read as usual.
            $this->assertSame([
                [1, '2026-01-01', 100, 'AVANT', null, null],
                [2, $expectedDay, $expectedCents, 'ACHAT', null, $expectedError],
                [3, '2026-01-03', 300, 'APRES', null, null],
            ], self::summary(OfxReader::read($content)));
        }
    }

    /**
     * The same tags written as XML elements: "<NAME>X" becomes "<NAME>X</NAME>".
     */
    private static function closed(string $tags): string
    {
        return (string) preg_replace('/^<([A-Z.]+)>(.*)$/m', '<$1>$2</$1>', $tags);
    }

    // --- Label, reference, raw tags -------------------------------------------------------------

    public function test_the_label_is_the_name_then_the_memo_when_it_differs(): void
    {
        $statement = OfxReader::read(self::sgml(
            self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<NAME>CARTE  BOULANGERIE \n<MEMO>  DU PONT\tFICTIF")
            .self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<NAME>MEME TEXTE\n<MEMO>MEME TEXTE")
            .self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<MEMO>MEMO SEUL")
            .self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<NAME>NOM SEUL")
            .self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00")
            .self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<NAME>".str_repeat('é', 200)."\n<MEMO>".str_repeat('è', 200))
        ));

        $this->assertSame([
            'CARTE BOULANGERIE DU PONT FICTIF',
            'MEME TEXTE',
            'MEMO SEUL',
            'NOM SEUL',
            '',
            str_repeat('é', 200).' '.str_repeat('è', 54),
        ], array_map(fn (StatementLine $line) => $line->label, $statement->lines));
        // An empty label does not make the line invalid.
        $this->assertTrue($statement->lines[4]->isValid());
    }

    public function test_a_name_that_is_the_beginning_of_the_memo_is_not_said_twice(): void
    {
        // Many banks cut NAME at 32 characters and give the whole text in MEMO.
        $statement = OfxReader::read(self::sgml(
            self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<NAME>CARTE 04/01 SUPERMARCHE FICTIF D\n<MEMO>CARTE 04/01 SUPERMARCHE FICTIF DU PONT PARIS")
            .self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<NAME>Carte 04/01 Café\n<MEMO>CARTE 04/01 CAFÉ DE LA GARE")
            .self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<NAME>PRLV SEPA ASSURANCE FICTIVE\n<MEMO>PRLV SEPA")
            .self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<NAME>VIR SEPA\n<MEMO>LOYER JANVIER")
        ));

        $this->assertSame([
            'CARTE 04/01 SUPERMARCHE FICTIF DU PONT PARIS',
            'CARTE 04/01 CAFÉ DE LA GARE',
            'PRLV SEPA ASSURANCE FICTIVE',
            'VIR SEPA LOYER JANVIER',
        ], array_map(fn (StatementLine $line) => $line->label, $statement->lines));
    }

    public function test_four_decimals_or_more_are_read_when_only_zeros_follow_the_second_and_three_never(): void
    {
        $amount = fn (string $text): array => [
            ($line = OfxReader::read(self::sgml(self::operation("<DTPOSTED>20260105\n<TRNAMT>{$text}\n<NAME>X")))->lines[0])->amountCents,
            $line->error,
        ];

        // Four decimals or more cannot be a group of thousands: zeros beyond the second change nothing.
        $this->assertSame([-3000, null], $amount('-30.0000'));
        $this->assertSame([1250, null], $amount('12,5000'));
        $this->assertSame([5, null], $amount('+0.05000'));
        $this->assertSame([null, 'Montant illisible.'], $amount('12,3450'));
        // Exactly three digits after the separator: 30,00 or 30 000? Never read on a guess.
        $this->assertSame([null, 'Montant illisible.'], $amount('-30.000'));
        $this->assertSame([null, 'Montant illisible.'], $amount('1,500'));
        $this->assertSame([null, 'Montant illisible.'], $amount('-30.001'));
        // A separator of thousands is refused too.
        $this->assertSame([null, 'Montant illisible.'], $amount('1,000.00'));
        $this->assertSame([null, 'Montant illisible.'], $amount('1 000.00'));
    }

    public function test_a_statement_or_an_operation_in_another_currency_is_not_read_as_euros(): void
    {
        $operation = self::operation("<DTPOSTED>20260105\n<TRNAMT>-45.90\n<NAME>ACHAT");
        $inDollars = str_replace('<CURDEF>EUR', '<CURDEF>USD', self::sgml($operation));
        $this->assertStringContainsString('euros', self::unreadable($inDollars));
        $this->assertSame('', OfxReader::read(str_replace('<CURDEF>EUR', '<CURDEF>eur', self::sgml($operation)))->lines[0]->error ?? '');

        // The amount of one operation given in another currency: that line only is refused.
        $statement = OfxReader::read(self::sgml(
            self::operation("<DTPOSTED>20260105\n<TRNAMT>-45.90\n<NAME>ACHAT A NEW YORK\n<CURRENCY><CURRATE>0.92<CURSYM>USD</CURRENCY>")
            .self::operation("<DTPOSTED>20260105\n<TRNAMT>-42.23\n<NAME>ACHAT A NEW YORK\n<ORIGCURRENCY><CURRATE>0.92<CURSYM>USD</ORIGCURRENCY>")
        ));
        $this->assertSame(['Montant dans une autre devise que l’euro.', null], array_map(fn (StatementLine $line) => $line->error, $statement->lines));
        $this->assertSame([false, true], array_map(fn (StatementLine $line) => $line->isValid(), $statement->lines));
    }

    public function test_the_reference_is_the_bank_identifier_of_the_operation(): void
    {
        $statement = OfxReader::read(self::sgml(
            self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<FITID>  AB 12-CD \n<NAME>UN")
            .self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<FITID>\n<NAME>DEUX")
            .self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<NAME>TROIS")
            .self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<FITID>".str_repeat('9', 300)."\n<NAME>QUATRE")
        ));

        $this->assertSame(['AB 12-CD', null, null, str_repeat('9', 255)], array_map(fn (StatementLine $line) => $line->reference, $statement->lines));
    }

    public function test_the_raw_values_are_the_simple_tags_of_the_operation(): void
    {
        $statement = OfxReader::read(self::sgml(self::operation(
            "<TRNTYPE>CHECK\n<DTPOSTED>20260105\n<DTUSER>20260104\n<TRNAMT>-45.00\n<FITID>F1\n<CHECKNUM>0000123\n<REFNUM>R9\n<NAME>CHEQUE\n<MEMO>\n<name>SECOND NOM"
        )));

        $this->assertSame([
            'TRNTYPE' => 'CHECK', 'DTPOSTED' => '20260105', 'DTUSER' => '20260104', 'TRNAMT' => '-45.00',
            'FITID' => 'F1', 'CHECKNUM' => '0000123', 'REFNUM' => 'R9', 'NAME' => 'CHEQUE',
        ], $statement->lines[0]->raw);
        $this->assertSame('CHEQUE', $statement->lines[0]->label);
    }

    public function test_tags_are_read_whatever_their_case_and_whether_operations_are_closed_or_not(): void
    {
        $statement = OfxReader::read(
            "<ofx><stmtrs><banktranlist>\n"
            ."<stmttrn><dtposted>20260105<trnamt>-1.00<fitid>a1<name>un\n"
            ."<StmtTrn><DtPosted>20260106</DtPosted><TrnAmt>-2.00</TrnAmt><FitId>a2</FitId><Name>deux</Name>\n"
            ."<STMTTRN><DTPOSTED>20260107<TRNAMT>-3.00<FITID>a3<NAME>trois\n"
            .'</banktranlist><ledgerbal><balamt>10.00<dtasof>20260131</ledgerbal></stmtrs></ofx>'
        );

        $this->assertSame([
            [1, '2026-01-05', -100, 'un', 'a1', null],
            [2, '2026-01-06', -200, 'deux', 'a2', null],
            [3, '2026-01-07', -300, 'trois', 'a3', null],
        ], self::summary($statement));
        // The balance that follows the list does not leak into the last operation, left open.
        $this->assertSame(['DTPOSTED' => '20260107', 'TRNAMT' => '-3.00', 'FITID' => 'a3', 'NAME' => 'trois'], $statement->lines[2]->raw);
        $this->assertSame(1000, $statement->balanceCents);
    }

    // --- Balance --------------------------------------------------------------------------------

    /**
     * @return array<string, array{string, int|null, string|null}>
     */
    public static function balances(): array
    {
        return [
            'ledger balance' => ["<LEDGERBAL>\n<BALAMT>1234.56\n<DTASOF>20260131\n</LEDGERBAL>\n", 123456, '2026-01-31'],
            'negative, with time' => ["<LEDGERBAL>\n<BALAMT>-0.05\n<DTASOF>20260131120000[+1:CET]\n</LEDGERBAL>\n", -5, '2026-01-31'],
            'ledger then available balance' => ["<LEDGERBAL>\n<BALAMT>10.00\n<DTASOF>20260131\n</LEDGERBAL>\n<AVAILBAL>\n<BALAMT>99.00\n<DTASOF>20260215\n</AVAILBAL>\n", 1000, '2026-01-31'],
            'available then ledger balance' => ["<AVAILBAL>\n<BALAMT>99.00\n<DTASOF>20260215\n</AVAILBAL>\n<LEDGERBAL>\n<BALAMT>10.00\n<DTASOF>20260131\n</LEDGERBAL>\n", 1000, '2026-01-31'],
            'no balance' => ['', null, null],
            'available balance only' => ["<AVAILBAL>\n<BALAMT>99.00\n<DTASOF>20260215\n</AVAILBAL>\n", null, null],
            'unreadable amount' => ["<LEDGERBAL>\n<BALAMT>1,234.56\n<DTASOF>20260131\n</LEDGERBAL>\n", null, null],
            'three decimals' => ["<LEDGERBAL>\n<BALAMT>10.005\n<DTASOF>20260131\n</LEDGERBAL>\n", null, null],
            'impossible day' => ["<LEDGERBAL>\n<BALAMT>10.00\n<DTASOF>20260231\n</LEDGERBAL>\n", null, null],
            'no day: the one of the available balance is not borrowed' => ["<LEDGERBAL>\n<BALAMT>10.00\n</LEDGERBAL>\n<AVAILBAL>\n<BALAMT>99.00\n<DTASOF>20260215\n</AVAILBAL>\n", null, null],
            'no amount, ledger left open' => ["<LEDGERBAL>\n<DTASOF>20260131\n<AVAILBAL>\n<BALAMT>99.00\n<DTASOF>20260215\n</AVAILBAL>\n", null, null],
        ];
    }

    #[DataProvider('balances')]
    public function test_the_balance_of_the_statement_is_given_with_its_day_or_not_at_all(string $balance, ?int $expectedCents, ?string $expectedDay): void
    {
        $statement = OfxReader::read(self::sgml(self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<NAME>UN"), $balance));

        $this->assertSame($expectedCents, $statement->balanceCents);
        $this->assertSame($expectedDay, $statement->balanceOn?->toDateString());
        // An unreadable balance is no reason to refuse the operations.
        $this->assertSame([[1, '2026-01-05', -100, 'UN', null, null]], self::summary($statement));
    }

    // --- Encodings and entities -----------------------------------------------------------------

    public function test_it_reads_utf8_with_or_without_mark_and_windows_1252_otherwise(): void
    {
        $utf8 = self::sgml(self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<NAME>CAFÉ 20 €"));
        // É is the byte C9 and the euro sign the byte 80 in Windows-1252.
        $windows = self::sgml(self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<NAME>CAF\xC9 20 \x80"));

        foreach ([$utf8, "\xEF\xBB\xBF".$utf8, $windows, str_replace("\n", "\r\n", $windows)] as $content) {
            $this->assertSame([[1, '2026-01-05', -100, 'CAFÉ 20 €', null, null]], self::summary(OfxReader::read($content)));
        }
    }

    public function test_it_decodes_the_predefined_entities_and_the_numeric_references_only(): void
    {
        $label = fn (string $name): string => OfxReader::read(self::sgml(self::operation("<DTPOSTED>20260105\n<TRNAMT>-1.00\n<NAME>".$name)))->lines[0]->label;

        $this->assertSame('PAGES & PLUMES', $label('PAGES &amp; PLUMES'));
        $this->assertSame('A < B > C', $label('A &lt; B &gt; C'));
        $this->assertSame('LE "BON" COIN D\'ICI', $label('LE &quot;BON&quot; COIN D&apos;ICI'));
        $this->assertSame('CAFÉ é € 😀', $label('CAF&#201; &#xE9; &#8364; &#x1F600;'));
        $this->assertSame('UPPER & CASE', $label('UPPER &AMP; CASE'));
        // Decoded once: the text "&lt;" written by the bank stays the text "&lt;".
        $this->assertSame('TEXTE &lt; LITTERAL', $label('TEXTE &amp;lt; LITTERAL'));
        // A lone ampersand, as SGML files often hold, is kept.
        $this->assertSame('DUPONT & FILS', $label('DUPONT & FILS'));
        // Any other entity is not known and stays as written; a control character is never produced.
        $this->assertSame('A &nbsp; B &eacute; C &xxe; D', $label('A &nbsp; B &eacute; C &xxe; D'));
        $this->assertSame('NUL &#0; BELL &#7; C1 &#x85; HORS &#x110000; SUR &#xD800;', $label('NUL &#0; BELL &#7; C1 &#x85; HORS &#x110000; SUR &#xD800;'));
        $this->assertSame('A B', $label('A&#9;&#10;&#13;B'));
    }

    public function test_cdata_sections_are_plain_text_and_comments_are_dropped(): void
    {
        $statement = OfxReader::read(
            '<?xml version="1.0" encoding="UTF-8"?><?OFX OFXHEADER="200" VERSION="211"?>'
            .'<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><BANKTRANLIST>'
            .'<!-- <STMTTRN><DTPOSTED>20260101</DTPOSTED><TRNAMT>-99.00</TRNAMT><NAME>COMMENTE</NAME></STMTTRN> -->'
            .'<STMTTRN><DTPOSTED>20260105</DTPOSTED><TRNAMT>-1.00</TRNAMT><NAME><![CDATA[A <B> & C &amp; D]]></NAME><MEMO>SUITE<!-- note --></MEMO></STMTTRN>'
            .'</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>'
        );

        $this->assertSame([[1, '2026-01-05', -100, 'A <B> & C &amp; D SUITE', null, null]], self::summary($statement));
    }

    public function test_a_doctype_and_its_entities_are_never_resolved(): void
    {
        $secret = tempnam(sys_get_temp_dir(), 'ofx');
        $this->assertIsString($secret);
        file_put_contents($secret, 'LOCAL-FILE-CONTENT-7391');

        try {
            $statement = OfxReader::read(
                '<?xml version="1.0" encoding="UTF-8"?>'."\n"
                .'<!DOCTYPE OFX ['."\n"
                .'  <!ENTITY xxe SYSTEM "file://'.$secret.'">'."\n"
                .'  <!ENTITY % remote SYSTEM "http://127.0.0.1:9/evil.dtd">'."\n"
                .'  %remote;'."\n"
                .'  <!ENTITY big "BOOM-BOOM-BOOM-BOOM">'."\n"
                .'  <!ENTITY huge "&big;&big;&big;&big;&big;&big;&big;&big;">'."\n"
                .']>'."\n"
                .'<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><BANKTRANLIST>'
                .'<STMTTRN><DTPOSTED>20260105</DTPOSTED><TRNAMT>-1.00</TRNAMT><FITID>&xxe;</FITID><NAME>VOL &xxe; FIN</NAME><MEMO>&huge;</MEMO></STMTTRN>'
                .'</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>'
            );
        } finally {
            unlink($secret);
        }

        // The entities stay the text they are: nothing was read on the disk, fetched or expanded.
        $this->assertSame([[1, '2026-01-05', -100, 'VOL &xxe; FIN &huge;', '&xxe;', null]], self::summary($statement));
        $everything = serialize($statement);
        $this->assertStringNotContainsString('LOCAL-FILE-CONTENT-7391', $everything);
        $this->assertStringNotContainsString('BOOM', $everything);
    }

    // --- Confidentiality of the messages --------------------------------------------------------

    public function test_no_error_message_quotes_the_content_of_the_file(): void
    {
        $messages = [];

        $statement = OfxReader::read(self::sgml(
            self::operation("<DTPOSTED>ZZDATE\n<TRNAMT>ZZAMOUNT\n<FITID>ZZREF\n<NAME>ZZNAME\n<MEMO>ZZMEMO")
            .self::operation("<TRNAMT>77.015\n<NAME>ZZNAME")
            .self::operation("<DTPOSTED>20261341\n<NAME>ZZNAME")
        ));
        foreach ($statement->lines as $line) {
            $this->assertNotNull($line->error);
            $messages[] = $line->error;
        }

        $account = '<STMTRS><BANKACCTFROM><ACCTID>ZZACCOUNT</BANKACCTFROM><BANKTRANLIST><STMTTRN><NAME>ZZNAME<TRNAMT>77.01</STMTTRN></BANKTRANLIST></STMTRS>';
        $messages[] = self::unreadable('<OFX>'.$account.$account.'</OFX>');
        $messages[] = self::unreadable('<OFX><SONRS><FI><ORG>ZZBANK</FI></SONRS></OFX>');
        $messages[] = self::unreadable("ZZDATE;ZZNAME;77,01\n");
        $messages[] = self::unreadable("<OFX>ZZNAME\x00\x01");
        $messages[] = self::unreadable(self::sgml(str_repeat("<STMTTRN><NAME>ZZNAME<TRNAMT>77.01</STMTTRN>\n", 20001)));

        $this->assertCount(8, $messages);
        foreach ($messages as $message) {
            $this->assertStringNotContainsString('ZZ', $message);
            $this->assertStringNotContainsString('77', $message);
            $this->assertStringNotContainsString('1341', $message);
        }
    }
}
