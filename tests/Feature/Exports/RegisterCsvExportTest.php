<?php

namespace Tests\Feature\Exports;

use App\Enums\CategoryKind;
use App\Models\Account;
use App\Models\Category;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The CSV file of the register (REQ-24, DF-033, docs/EXPORTS.md), byte for byte: byte order mark,
 * header, ";" and CRLF, quotes, accents, line breaks and control characters kept as they are,
 * amounts written from integer cents, and the apostrophe that keeps a spreadsheet from reading a
 * text as a formula — on cells of text only.
 *
 * Every expected file is written by hand, from the format alone: a cell is quoted when it holds a
 * ";", a quote, a line break, a tab or a space, and a quote inside it is doubled.
 */
class RegisterCsvExportTest extends TestCase
{
    use ReadsExports, RefreshDatabase;

    private const BOM = "\xEF\xBB\xBF";

    private const HEADER = "identifiant;date;compte;libelle;libelle_original;montant;devise;categorie;sous_categorie;nature;charge_fixe;exceptionnelle;supprimee;datee_dans_le_futur\r\n";

    private const ACCOUNT = 'acc00000-0000-4000-8000-000000000001';

    private User $zoe;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));

        // A person without household: her categories are her own copy of the initial nomenclature.
        $this->zoe = User::factory()->create(['name' => 'Zoé Test']);
        $this->actingAs($this->zoe);
        $this->account = Account::factory()->ownedBy($this->zoe)->create(['id' => self::ACCOUNT, 'name' => 'Compte chèques']);
    }

    /** The identifier of the line number n of a test: written here, so that a whole file can be. */
    private function id(int $n): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $n);
    }

    private function line(int $n, string $on, int $cents, string $label, ?Account $account = null): Transaction
    {
        return Transaction::factory()->on($account ?? $this->account)->create(['id' => $this->id($n), 'booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
    }

    /** A category of the person, by its code in the initial nomenclature. */
    private function own(string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('user_id', $this->zoe->id)->where('code', $code)->sole();
    }

    private function category(string $name): Category
    {
        $category = new Category(['name' => $name]);
        $category->forceFill(['user_id' => $this->zoe->id, 'kind' => CategoryKind::Expense])->save();

        return $category;
    }

    public function test_the_file_is_written_byte_for_byte_as_documented(): void
    {
        $this->line(1, '2026-01-02', -1250, 'Café crème « Élan »');
        $this->line(2, '2026-01-03', -1, 'Dit "bonjour" a/b');
        $this->line(3, '2026-01-04', 0, 'Avant;après');
        $this->line(4, '2026-01-05', 123456789012, "Ligne une\nligne deux");
        $this->line(5, '2026-01-06', 1, "Cloche\x07fin");
        // The label the bank gave, then the one a person wrote instead.
        $this->line(6, '2026-01-07', -70000, 'Libellé banque')->update(['label' => 'Bail corrigé']);
        // An expense in a sub-category, said to be a fixed charge and exceptional.
        $marked = $this->line(7, '2026-01-08', -4210, 'Panier du samedi');
        $marked->categorise($this->own('food.groceries'));
        $marked->markFixed(true);
        $marked->forceFill(['exceptional' => true])->save();
        // Money back in a category of expenses: a refund, which lowers them.
        $this->line(8, '2026-01-09', 1500, 'Avoir magasin')->categorise($this->own('food.groceries'));
        // Removed: in no list but that of the removed lines.
        $this->line(10, '2026-01-10', -900, 'Ligne retirée')->delete();
        // Dated after today: written while that day had come, read before it.
        $this->travelTo(CarbonImmutable::parse('2026-07-01 12:00'));
        $this->line(9, '2026-06-20', -300, 'Datée plus tard');
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));

        $expected = self::BOM.self::HEADER
            ."00000000-0000-4000-8000-000000000001;2026-01-02;\"Compte chèques\";\"Café crème « Élan »\";\"Café crème « Élan »\";-12,50;EUR;;;Dépense;non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000002;2026-01-03;\"Compte chèques\";\"Dit \"\"bonjour\"\" a/b\";\"Dit \"\"bonjour\"\" a/b\";-0,01;EUR;;;Dépense;non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000003;2026-01-04;\"Compte chèques\";\"Avant;après\";\"Avant;après\";0,00;EUR;;;\"Montant nul\";non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000004;2026-01-05;\"Compte chèques\";\"Ligne une\nligne deux\";\"Ligne une\nligne deux\";1234567890,12;EUR;;;Revenu;non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000005;2026-01-06;\"Compte chèques\";Cloche\x07fin;Cloche\x07fin;0,01;EUR;;;Revenu;non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000006;2026-01-07;\"Compte chèques\";\"Bail corrigé\";\"Libellé banque\";-700,00;EUR;;;Dépense;non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000007;2026-01-08;\"Compte chèques\";\"Panier du samedi\";\"Panier du samedi\";-42,10;EUR;Alimentation;Courses;Dépense;oui;oui;non;non\r\n"
            ."00000000-0000-4000-8000-000000000008;2026-01-09;\"Compte chèques\";\"Avoir magasin\";\"Avoir magasin\";15,00;EUR;Alimentation;Courses;Remboursement;non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000009;2026-06-20;\"Compte chèques\";\"Datée plus tard\";\"Datée plus tard\";-3,00;EUR;;;Dépense;non;non;non;oui\r\n";

        $this->assertSame($expected, $this->csvFile($this->zoe, ['tri' => 'date', 'sens' => 'asc']));

        // The removed line, and nothing else, under the filter that lists removed lines.
        $this->assertSame(
            self::BOM.self::HEADER."00000000-0000-4000-8000-000000000010;2026-01-10;\"Compte chèques\";\"Ligne retirée\";\"Ligne retirée\";-9,00;EUR;;;Dépense;non;non;oui;non\r\n",
            $this->csvFile($this->zoe, ['type' => 'deleted']),
        );
        // The line dated after today, alone, under the filter that lists those.
        $this->assertSame(
            self::BOM.self::HEADER."00000000-0000-4000-8000-000000000009;2026-06-20;\"Compte chèques\";\"Datée plus tard\";\"Datée plus tard\";-3,00;EUR;;;Dépense;non;non;non;oui\r\n",
            $this->csvFile($this->zoe, ['futur' => '1']),
        );
    }

    public function test_a_file_without_any_line_is_its_header(): void
    {
        $this->assertSame(self::BOM.self::HEADER, $this->csvFile($this->zoe));
    }

    /**
     * OWASP "CSV injection": a text that starts with =, +, -, @, a tab or a carriage return would be
     * read as a formula. In a label, in the name of an account and in the name of a category, each
     * of the six starts with an apostrophe in the file — and with one more when it already did.
     */
    public function test_a_text_a_spreadsheet_would_read_as_a_formula_starts_with_an_apostrophe(): void
    {
        $starts = [1 => '=', 2 => '+', 3 => '-', 4 => '@', 5 => "\t", 6 => "\r"];
        foreach ($starts as $n => $start) {
            $account = Account::factory()->ownedBy($this->zoe)->create(['id' => sprintf('acc00000-0000-4000-8000-0000000001%02d', $n), 'name' => $start.'Compte']);
            $this->line($n, '2026-02-0'.$n, -1000, $start.'SOMME(A1:A9)', $account)->categorise($this->category($start.'Cat'));
        }
        $this->line(7, '2026-02-07', -1000, "'déjà une apostrophe");

        $expected = self::BOM.self::HEADER
            ."00000000-0000-4000-8000-000000000001;2026-02-01;'=Compte;'=SOMME(A1:A9);'=SOMME(A1:A9);-10,00;EUR;'=Cat;;Dépense;non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000002;2026-02-02;'+Compte;'+SOMME(A1:A9);'+SOMME(A1:A9);-10,00;EUR;'+Cat;;Dépense;non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000003;2026-02-03;'-Compte;'-SOMME(A1:A9);'-SOMME(A1:A9);-10,00;EUR;'-Cat;;Dépense;non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000004;2026-02-04;'@Compte;'@SOMME(A1:A9);'@SOMME(A1:A9);-10,00;EUR;'@Cat;;Dépense;non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000005;2026-02-05;\"'\tCompte\";\"'\tSOMME(A1:A9)\";\"'\tSOMME(A1:A9)\";-10,00;EUR;\"'\tCat\";;Dépense;non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000006;2026-02-06;\"'\rCompte\";\"'\rSOMME(A1:A9)\";\"'\rSOMME(A1:A9)\";-10,00;EUR;\"'\rCat\";;Dépense;non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000007;2026-02-07;\"Compte chèques\";\"''déjà une apostrophe\";\"''déjà une apostrophe\";-10,00;EUR;;;Dépense;non;non;non;non\r\n";

        $csv = $this->csvFile($this->zoe, ['tri' => 'date', 'sens' => 'asc']);

        $this->assertSame($expected, $csv);
        // An amount this application writes is a number, negative or not: never an apostrophe before it.
        $this->assertSame(7, substr_count($csv, ';-10,00;'));
        $this->assertStringNotContainsString("'-10,00", $csv);

        // Nothing is changed in the database, and the JSON file holds each text exactly.
        $this->assertSame('=SOMME(A1:A9)', Transaction::query()->findOrFail($this->id(1))->label);
        $lines = json_decode($this->jsonFile($this->zoe, ['tri' => 'date', 'sens' => 'asc']), true, flags: JSON_THROW_ON_ERROR)['transactions'];
        $this->assertSame(
            ['=SOMME(A1:A9)', '+SOMME(A1:A9)', '-SOMME(A1:A9)', '@SOMME(A1:A9)', "\tSOMME(A1:A9)", "\rSOMME(A1:A9)", "'déjà une apostrophe"],
            array_column($lines, 'label'),
        );
        $this->assertSame(['=Compte', '=Cat'], [$lines[0]['account']['name'], $lines[0]['category']['name']]);
    }

    /**
     * A sub-category whose category the reader does not see is told alone; a line that has no
     * category for the reader, or that counts none, leaves both cells empty.
     */
    public function test_the_cells_of_the_category_say_what_the_register_says(): void
    {
        $this->line(1, '2026-03-01', -2000, 'Sans catégorie');
        $this->line(2, '2026-03-02', -3000, 'Dans une catégorie')->categorise($this->own('food'));
        $this->line(3, '2026-03-03', -4000, 'Dans une sous-catégorie')->categorise($this->own('food.restaurants'));

        $this->assertSame(
            self::BOM.self::HEADER
            ."00000000-0000-4000-8000-000000000001;2026-03-01;\"Compte chèques\";\"Sans catégorie\";\"Sans catégorie\";-20,00;EUR;;;Dépense;non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000002;2026-03-02;\"Compte chèques\";\"Dans une catégorie\";\"Dans une catégorie\";-30,00;EUR;Alimentation;;Dépense;non;non;non;non\r\n"
            ."00000000-0000-4000-8000-000000000003;2026-03-03;\"Compte chèques\";\"Dans une sous-catégorie\";\"Dans une sous-catégorie\";-40,00;EUR;Alimentation;\"Restaurants et cafés\";Dépense;non;non;non;non\r\n",
            $this->csvFile($this->zoe, ['tri' => 'date', 'sens' => 'asc']),
        );
    }
}
