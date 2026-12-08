<?php

namespace Tests\Feature\Imports;

use App\Enums\RowMatch;
use App\Finance\Flows;
use App\Imports\CsvProfile;
use App\Imports\CsvReader;
use App\Imports\UnreadableStatement;
use App\Models\Account;
use App\Models\Household;
use App\Models\Import;
use App\Models\ImportProfile;
use App\Models\ImportRow;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

/**
 * The import engine (AD-015; docs/FINANCE.md R-14 to R-16) on PostgreSQL, with synthetic statements:
 * nothing before confirmation, no double counting, multiplicity kept, corrections kept, controlled
 * cancellation. Every expected amount and count is worked out by hand in the comments.
 */
class ImportEngineTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    private Account $courant;

    private Account $livret;

    private Account $joint;

    private Account $bobPrivate;

    /** How many histories the test of histories draws. */
    private const HISTORIES = 16;

    /** How many times whateverTheIdentifiers() ran: each run draws its identifiers in a range of its own. */
    private int $runs = 0;

    /** Nine operations of February 2026; the two coffees of the 5th are strictly identical. */
    private const FEBRUARY = [
        ['02/02/2026', 'PRLV LOYER FEVRIER', '-700,00'],
        ['03/02/2026', 'CB SUPERMARCHE DUPONT', '-45,90'],
        ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20'],
        ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20'],
        ['06/02/2026', 'VIR SALAIRE EXEMPLE SA', '2 500,00'],
        ['10/02/2026', 'CB LIBRAIRIE MARTIN', '-23,50'],
        ['12/02/2026', 'PRLV ELECTRICITE', '-61,37'],
        ['20/02/2026', 'REMBOURSEMENT TROP PERCU', '12,00'],
        ['27/02/2026', 'CB SUPERMARCHE DUPONT', '-88,03'],
    ];

    // -700,00 - 45,90 - 1,20 - 1,20 - 23,50 - 61,37 - 88,03 = -921,20 ; 2 500,00 + 12,00 = 2 512,00.
    private const FEBRUARY_EXPENSE = -92120;

    private const FEBRUARY_INCOME = 251200;

    protected function setUp(): void
    {
        parent::setUp();

        $household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($household)->create(['name' => 'Bob Martin']);
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create(['name' => 'Courant Alice']);
        $this->livret = Account::factory()->ownedBy($this->alice)->opening(0, '2026-01-01')->create(['name' => 'Livret Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2026-01-01')->create(['name' => 'Compte joint']);
        $this->bobPrivate = Account::factory()->ownedBy($this->bob)->opening(0, '2026-01-01')->create(['name' => 'Courant Bob']);
        $this->actingAs($this->alice);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3?: string}>  $operations  date, label, amount, bank reference
     */
    private function csv(array $operations): string
    {
        $lines = ['Date;Libellé;Montant;Référence'];
        foreach ($operations as $operation) {
            $lines[] = implode(';', [$operation[0], $operation[1], $operation[2], $operation[3] ?? '']);
        }

        return implode("\r\n", $lines)."\r\n";
    }

    /**
     * The profile of these tests. Its reference column is stated to hold an identifier unique to each
     * operation — what a bank export with real operation identifiers allows — unless said otherwise.
     */
    private function profile(bool $referenceIsUnique = true): CsvProfile
    {
        return new CsvProfile(
            delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ',
            dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant', referenceColumn: 'Référence', referenceIsUnique: $referenceIsUnique,
        );
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3?: string}>  $operations
     */
    private function preview(array $operations, ?Account $account = null, string $name = 'releve.csv', bool $referenceIsUnique = true): Import
    {
        $import = Import::start($account ?? $this->courant, $name, $this->csv($operations));
        $import->read($this->profile($referenceIsUnique));

        return $import;
    }

    /**
     * @return array<string, int> how many lines of each classification
     */
    private function classes(Import $import): array
    {
        return $import->rows()->get()->countBy(fn ($row) => $row->classification->value)->sortKeys()->all();
    }

    /**
     * @return array<string, int>
     */
    private function outcomes(Import $import): array
    {
        return $import->rows()->get()->countBy(fn ($row) => $row->outcome->value)->sortKeys()->all();
    }

    /**
     * @return list<array{0: string, 1: int, 2: string}> the live lines of the account
     */
    private function register(?Account $account = null): array
    {
        return DB::table('transactions')->where('account_id', ($account ?? $this->courant)->id)->whereNull('deleted_at')
            ->orderBy('booked_on')->orderBy('amount_cents')->orderBy('label')->get()
            ->map(fn (object $line) => [$line->booked_on, $line->amount_cents, $line->label])->all();
    }

    /**
     * @return array<string, int>
     */
    private function flows(?User $reader = null): array
    {
        $this->actingAs($reader ?? $this->alice);
        $flows = Flows::between(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31'));
        $this->actingAs($this->alice);

        return $flows;
    }

    private function balance(?Account $account = null): ?int
    {
        return ($account ?? $this->courant)->balanceOn(CarbonImmutable::parse('2026-12-31'));
    }

    private function manual(int $cents, string $on, string $label, ?Account $account = null): Transaction
    {
        return Transaction::factory()->on($account ?? $this->courant)->create(['amount_cents' => $cents, 'booked_on' => $on, 'label' => $label]);
    }

    public function test_nothing_is_written_before_confirmation_and_everything_at_once_after(): void
    {
        $import = $this->preview(self::FEBRUARY);

        $this->assertSame(['new' => 9], $this->classes($import));
        $this->assertSame(0, DB::table('transactions')->count(), 'A preview writes nothing in the register.');
        $this->assertSame(0, DB::table('transaction_versions')->count());
        $this->assertSame(100000, $this->balance());
        $this->assertNotNull(DB::table('imports')->value('source'), 'The file is kept while the import is a draft.');

        $import->confirm();

        $this->assertSame([
            ['2026-02-02', -70000, 'PRLV LOYER FEVRIER'],
            ['2026-02-03', -4590, 'CB SUPERMARCHE DUPONT'],
            ['2026-02-05', -120, 'CB CAFE DE LA GARE'],
            ['2026-02-05', -120, 'CB CAFE DE LA GARE'],
            ['2026-02-06', 250000, 'VIR SALAIRE EXEMPLE SA'],
            ['2026-02-10', -2350, 'CB LIBRAIRIE MARTIN'],
            ['2026-02-12', -6137, 'PRLV ELECTRICITE'],
            ['2026-02-20', 1200, 'REMBOURSEMENT TROP PERCU'],
            ['2026-02-27', -8803, 'CB SUPERMARCHE DUPONT'],
        ], $this->register());
        // 1 000,00 - 921,20 + 2 512,00 = 2 590,80.
        $this->assertSame(259080, $this->balance());
        $this->assertSame(['income' => self::FEBRUARY_INCOME, 'expense' => self::FEBRUARY_EXPENSE, 'funds_in' => 0, 'funds_out' => 0, 'adjustments' => 0], $this->flows());

        $stored = DB::table('imports')->first();
        $this->assertSame(['confirmed', null, $this->alice->id, 'releve.csv', 'csv'], [$stored->status, $stored->source, $stored->user_id, $stored->filename, $stored->format]);
        $this->assertSame(['created' => 9], $this->outcomes($import));
        // Every line created has its history, signed by the person who imported.
        $this->assertSame([['created', $this->alice->id, 9]], DB::table('transaction_versions')->groupBy('action', 'user_id')
            ->get(['action', 'user_id', DB::raw('count(*) as n')])->map(fn (object $v) => [$v->action, $v->user_id, $v->n])->all());
        // What the bank said stays as it was, line by line.
        $this->assertSame(['Date' => '06/02/2026', 'Libellé' => 'VIR SALAIRE EXEMPLE SA', 'Montant' => '2 500,00', 'Référence' => ''],
            json_decode(DB::table('import_rows')->where('position', 5)->value('raw'), true));
    }

    public function test_importing_the_same_statement_twice_doubles_nothing(): void
    {
        $this->preview(self::FEBRUARY)->confirm();
        $again = $this->preview(self::FEBRUARY, name: 'releve (1).csv');

        // No bank reference: an equal date, amount and label is a probable match, never a certain one.
        $this->assertSame(['probable' => 9], $this->classes($again));
        $this->assertTrue($again->repeatsAnEarlierFile());
        $again->confirm();

        $this->assertSame(['matched' => 9], $this->outcomes($again));
        $this->assertSame(9, DB::table('transactions')->count());
        $this->assertSame(259080, $this->balance());
        $this->assertSame([self::FEBRUARY_INCOME, self::FEBRUARY_EXPENSE], [$this->flows()['income'], $this->flows()['expense']]);
        // Each transaction is tied to one line of the second statement, and one only.
        $this->assertSame(9, DB::table('import_rows')->where('import_id', $again->id)->distinct()->count('transaction_id'));
    }

    public function test_strictly_identical_operations_keep_their_number(): void
    {
        $coffee = ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20'];

        // Three identical lines in a first statement: three transactions.
        $this->preview([$coffee, $coffee, $coffee])->confirm();
        $this->assertSame(3, DB::table('transactions')->count());

        // The same three again: three matches, nothing new, each transaction tied once.
        $same = $this->preview([$coffee, $coffee, $coffee]);
        $this->assertSame(['probable' => 3], $this->classes($same));
        $this->assertSame(3, $same->rows()->get()->map->target()->unique()->count());

        // Four of them in a longer statement: three exist, the fourth is a new operation.
        $four = $this->preview([$coffee, $coffee, $coffee, $coffee]);
        $this->assertSame(['new' => 1, 'probable' => 3], $this->classes($four));
        $four->confirm();
        $this->assertSame(4, DB::table('transactions')->count());
        // 1 000,00 - 4 × 1,20 = 995,20.
        $this->assertSame(99520, $this->balance());

        // Two only: both match, and nothing happens to the other two.
        $two = $this->preview([$coffee, $coffee]);
        $this->assertSame(['probable' => 2], $this->classes($two));
        $two->confirm();
        $this->assertSame(4, DB::table('transactions')->whereNull('deleted_at')->count());
    }

    public function test_the_order_of_the_lines_changes_nothing(): void
    {
        $firstHalf = array_slice(self::FEBRUARY, 0, 5);   // up to the salary, both coffees included
        $this->preview($firstHalf)->confirm();
        $this->manual(-2350, '2026-02-09', 'Livres');      // entered by hand the day before the bank dated it

        $inOrder = $this->preview(self::FEBRUARY);
        $reversed = $this->preview(array_reverse(self::FEBRUARY));
        $shuffled = $this->preview([self::FEBRUARY[3], self::FEBRUARY[8], self::FEBRUARY[0], self::FEBRUARY[5], self::FEBRUARY[2], self::FEBRUARY[7], self::FEBRUARY[4], self::FEBRUARY[1], self::FEBRUARY[6]]);

        // Five lines exist as imported, the bookshop corresponds to the manual entry, three are new.
        foreach ([$inOrder, $reversed, $shuffled] as $import) {
            $this->assertSame(['new' => 3, 'probable' => 6], $this->classes($import));
            // The same operations get the same answer wherever they stand in the file.
            $this->assertSame(
                ['CB CAFE DE LA GARE' => 'probable', 'CB LIBRAIRIE MARTIN' => 'probable', 'CB SUPERMARCHE DUPONT' => 'new,probable', 'PRLV ELECTRICITE' => 'new',
                    'PRLV LOYER FEVRIER' => 'probable', 'REMBOURSEMENT TROP PERCU' => 'new', 'VIR SALAIRE EXEMPLE SA' => 'probable'],
                $import->rows()->get()->groupBy('label')->map(fn ($rows) => $rows->map(fn ($row) => $row->classification->value)->unique()->sort()->implode(','))->sortKeys()->all(),
            );
        }

        $reversed->confirm();
        $this->assertSame(9, DB::table('transactions')->count());   // 5 + the manual one + 3 new
        // 1 000,00 - 921,20 + 2 512,00 = 2 590,80: exactly the month, once.
        $this->assertSame(259080, $this->balance());
    }

    public function test_statements_that_overlap_are_merged_without_double_counting(): void
    {
        $this->preview(array_slice(self::FEBRUARY, 0, 6))->confirm();       // 02/02 → 10/02
        $second = $this->preview(array_slice(self::FEBRUARY, 3));           // second coffee → 27/02

        // The second coffee, the salary and the bookshop are there already; three lines are new.
        $this->assertSame(['new' => 3, 'probable' => 3], $this->classes($second));
        $second->confirm();

        $this->assertSame(9, DB::table('transactions')->count());
        $this->assertSame(259080, $this->balance());
        $this->assertSame([self::FEBRUARY_INCOME, self::FEBRUARY_EXPENSE], [$this->flows()['income'], $this->flows()['expense']]);
        $this->assertSame(2, DB::table('transactions')->where('label', 'CB CAFE DE LA GARE')->count(), 'Both coffees, not one, not three.');
    }

    public function test_only_a_bank_reference_makes_a_duplicate_certain(): void
    {
        $withReferences = [
            ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'REF-0001'],
            ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'REF-0002'],   // same day, amount and label: another operation
            ['06/02/2026', 'VIR SALAIRE EXEMPLE SA', '2 500,00', 'REF-0003'],
        ];
        $first = $this->preview($withReferences);
        $this->assertSame(['new' => 3], $this->classes($first));
        $first->confirm();
        $this->assertSame(3, DB::table('transactions')->count());

        // Same references, in another order, with a label the bank rewrote and one more operation.
        $second = $this->preview([
            ['06/02/2026', 'VIREMENT RECU EXEMPLE SA', '2 500,00', 'REF-0003'],
            ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'REF-0002'],
            ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'REF-0001'],
            ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'REF-0004'],
        ]);
        $this->assertSame(['certain' => 3, 'new' => 1], $this->classes($second));
        // A certain duplicate is not negotiable; a probable one would be.
        $this->assertThrows(fn () => $second->decide(1, 'create'), DomainException::class);
        $second->confirm();
        $this->assertSame(['created' => 1, 'duplicate' => 3], $this->outcomes($second));
        $this->assertSame(4, DB::table('transactions')->count());
        // 1 000,00 - 3 × 1,20 + 2 500,00 = 3 496,40.
        $this->assertSame(349640, $this->balance());
        $this->assertSame('VIR SALAIRE EXEMPLE SA', DB::table('transactions')->where('amount_cents', 250000)->value('label'), 'The transaction is left as it was.');

        // Without a reference, the very same lines are never more than probable.
        $noReference = $this->preview(array_map(fn (array $line) => array_slice($line, 0, 3), $withReferences));
        $this->assertSame(['probable' => 3], $this->classes($noReference));
        $this->assertSame(0, DB::table('import_rows')->whereNull('reference')->where('classification', 'certain')->count());
    }

    public function test_a_reference_that_repeats_never_drops_another_operation(): void
    {
        // A column taken for a bank reference may hold a mandate: the same text every month.
        $january = ['05/01/2026', 'PRLV ABONNEMENT EXEMPLE', '-9,99', 'MANDAT-0042'];
        $february = ['05/02/2026', 'PRLV ABONNEMENT EXEMPLE', '-9,99', 'MANDAT-0042'];
        $this->preview([$january])->confirm();

        // Same reference and amount, another day: not the same operation.
        $next = $this->preview([$february]);
        $this->assertSame(['new' => 1], $this->classes($next), 'Certain only when reference, day and amount all agree.');
        // Same reference and day, another amount: not the same operation either.
        $this->assertSame(['new' => 1], $this->classes($this->preview([['05/01/2026', 'PRLV ABONNEMENT EXEMPLE', '-19,98', 'MANDAT-0042']])));
        $next->confirm();

        // From now on two transactions carry this reference: it names no operation, and proves nothing.
        // The same lines again are found by their content, as lines without reference would be.
        // (Each line alone: the reference is seen once in the statement, but two transactions carry it.)
        $this->assertSame(['probable' => 1], $this->classes($this->preview([$january])));
        $this->assertSame(['probable' => 1], $this->classes($this->preview([$february])));
        $again = $this->preview([$february, $january]);
        $this->assertSame(['probable' => 2], $this->classes($again));
        $again->confirm();
        // 1 000,00 - 9,99 - 9,99 = 980,02: two operations, none dropped, none doubled.
        $this->assertSame([2, 98002], [DB::table('transactions')->count(), $this->balance()]);
    }

    public function test_a_column_that_repeats_within_a_statement_is_not_a_reference(): void
    {
        // The user took the card number for a reference: every card payment carries it.
        $card = 'CARTE-1234';
        $this->preview([
            ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', $card],
            ['05/02/2026', 'CB SUPERMARCHE DUPONT', '-45,90', $card],
            ['06/02/2026', 'CB LIBRAIRIE MARTIN', '-23,50', $card],
        ])->confirm();

        // A later statement holds a second coffee of the same day, and the bookshop again.
        $later = $this->preview([
            ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', $card],
            ['06/02/2026', 'CB LIBRAIRIE MARTIN', '-23,50', $card],
            ['07/02/2026', 'CB FLEURISTE', '-15,00', $card],
        ]);
        // Nothing is certain: the user sees "already there" on the coffee and may say it is another one.
        $this->assertSame(['probable', 'probable', 'new'], $later->rows()->get()->map(fn ($row) => $row->classification->value)->all());
        $later->decide(1, 'create');
        $later->confirm();
        // 1 000,00 - 1,20 - 45,90 - 23,50 - 1,20 - 15,00 = 913,20.
        $this->assertSame([5, 91320], [DB::table('transactions')->count(), $this->balance()]);
    }

    public function test_a_reference_column_not_stated_as_unique_never_makes_a_duplicate_certain(): void
    {
        $lines = [
            ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'REF-0001'],
            ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'REF-0002'],
            ['06/02/2026', 'VIR SALAIRE EXEMPLE SA', '2 500,00', 'REF-0003'],
        ];
        // Read with a reference column whose nature nobody stated: a reference of some kind, no more.
        $this->preview($lines, referenceIsUnique: false)->confirm();
        $this->assertSame(['REF-0001', 'REF-0002', 'REF-0003'], DB::table('import_rows')->orderBy('position')->pluck('reference')->all(), 'Kept with each line, as the bank gave it.');

        // The same statement again: found by its content, proposed, and left to the user. Never certain.
        $again = $this->preview($lines, referenceIsUnique: false);
        $this->assertSame(['probable' => 3], $this->classes($again));
        $again->decide(1, 'create');   // allowed: a certain duplicate would forbid it
        $again->decide(1, null);
        // A reference of unknown nature does not make two lines different either: no question is asked for it.
        $this->assertSame(['probable' => 1], $this->classes($this->preview([['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'AUTRE-REF']], referenceIsUnique: false)));
        $again->confirm();
        $this->assertSame(3, DB::table('transactions')->count());
        // Each line found its own transaction, not the twin of the same day and amount: one transaction per text.
        $this->assertSame([1, 1, 1], DB::table('import_rows')->whereNotNull('transaction_id')->groupBy('reference')->orderBy('reference')
            ->get([DB::raw('count(distinct transaction_id) as n')])->pluck('n')->all());

        // Stating it later does not make the earlier lines identified: they were read without that statement.
        $stated = $this->preview($lines);
        $this->assertSame(['probable' => 3], $this->classes($stated));
        $stated->confirm();
        // From then on the statement read with identifiers is certain; read without, it stays probable.
        $this->assertSame(['certain' => 3], $this->classes($this->preview($lines)));
        $this->assertSame(['probable' => 3], $this->classes($this->preview($lines, referenceIsUnique: false)));
        // And with identifiers, another identifier on the same content is another operation for the bank: the user decides.
        $this->assertSame(['ambiguous' => 1], $this->classes($this->preview([['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'AUTRE-REF']])));
        $this->assertSame([3, 349760], [DB::table('transactions')->count(), $this->balance()]);   // 1 000,00 - 2 × 1,20 + 2 500,00
    }

    public function test_a_reference_that_repeated_before_being_called_an_identifier_still_repeats(): void
    {
        // Read as a reference of some kind: the same mandate on two monthly debits.
        $this->preview([['05/01/2026', 'PRLV ABO', '-9,99', 'MANDAT'], ['05/02/2026', 'PRLV ABO', '-9,99', 'MANDAT']], referenceIsUnique: false)->confirm();

        // The column is then stated to hold unique identifiers — wrongly. Two transactions carry that text already.
        $march = $this->preview([['05/03/2026', 'PRLV ABO A', '-9,99', 'MANDAT']]);
        $this->assertSame(['new' => 1], $this->classes($march));
        $march->confirm();

        // Another operation of the same day and amount under the same text: it is not a certain duplicate,
        // whatever the profile says now. It is offered as a match, and the user may say it is another one.
        $other = $this->preview([['05/03/2026', 'PRLV ABO B', '-9,99', 'MANDAT']]);
        $this->assertSame(['probable' => 1], $this->classes($other));
        $other->decide(1, 'create');
        $other->confirm();
        // 1 000,00 - 4 × 9,99 = 960,04.
        $this->assertSame([4, 96004], [DB::table('transactions')->count(), $this->balance()]);
    }

    public function test_a_reference_repeats_even_on_lines_that_were_only_matched(): void
    {
        // Two monthly debits entered by hand, then found by a statement read without any stated nature:
        // its two lines are matched with them, and create nothing.
        $this->manual(-999, '2026-01-05', 'Abonnement janvier');
        $this->manual(-999, '2026-02-05', 'Abonnement février');
        $statement = $this->preview([['05/01/2026', 'PRLV ABO', '-9,99', 'MANDAT'], ['05/02/2026', 'PRLV ABO', '-9,99', 'MANDAT']], referenceIsUnique: false);
        $this->assertSame(['probable' => 2], $this->classes($statement));
        $statement->confirm();
        $this->assertSame(['matched' => 2], $this->outcomes($statement));

        // The column is then stated unique, wrongly. Another operation of the same day and amount as the one
        // just imported is not a certain duplicate: that text is on three transactions.
        $this->preview([['05/03/2026', 'PRLV ABO A', '-9,99', 'MANDAT']])->confirm();
        $other = $this->preview([['05/03/2026', 'PRLV ABO B', '-9,99', 'MANDAT']]);
        $this->assertSame(['probable' => 1], $this->classes($other));
        $other->decide(1, 'create');
        $other->confirm();
        // 1 000,00 - 4 × 9,99 = 960,04.
        $this->assertSame([4, 96004], [DB::table('transactions')->count(), $this->balance()]);
    }

    public function test_references_of_unknown_nature_and_identifiers_of_an_ofx_statement_do_not_mix(): void
    {
        $operations = [['20260205', '-1.20', 'OP-1', 'CB CAFE DE LA GARE'], ['20260206', '2500.00', 'OP-2', 'VIR SALAIRE EXEMPLE SA']];
        $ofx = "OFXHEADER:100\n\n<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>EUR<BANKTRANLIST>\n"
            .implode('', array_map(fn (array $o) => "<STMTTRN><TRNTYPE>OTHER<DTPOSTED>{$o[0]}<TRNAMT>{$o[1]}<FITID>{$o[2]}<NAME>{$o[3]}</STMTTRN>\n", $operations))
            ."</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>\n";
        $csv = [['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'OP-1'], ['06/02/2026', 'VIR SALAIRE EXEMPLE SA', '2 500,00', 'OP-2']];

        // CSV of unknown nature first, then the OFX of the same operations: found by content, never certain,
        // although the texts are the same. Settings written before the nature of a reference existed count as unknown.
        $this->preview($csv, referenceIsUnique: false)->confirm();
        DB::table('imports')->update(['settings' => json_encode(array_diff_key($this->profile(false)->toArray(), ['reference_is_unique' => 0]))]);
        $fromOfx = Import::start($this->courant, 'releve.ofx', $ofx);
        $this->assertSame(['probable' => 2], $this->classes($fromOfx));
        $fromOfx->confirm();

        // The other way round, on another account: the OFX first, then the CSV of unknown nature.
        Import::start($this->livret, 'releve.ofx', $ofx)->confirm();
        $this->assertSame(['probable' => 2], $this->classes($this->preview($csv, $this->livret, referenceIsUnique: false)));
        // Identifiers against identifiers, the same statement is certain: the OFX again, or the CSV once stated unique.
        $this->assertSame(['certain' => 2], $this->classes(Import::start($this->livret, 'releve.ofx', $ofx)));
        $this->assertSame(['certain' => 2], $this->classes($this->preview($csv, $this->livret)));
        $this->assertSame(4, DB::table('transactions')->count());

        // Two identical lines of unknown nature for one known coffee: one is found, one is new, whatever their
        // order; and the one found is the line that carries the text the coffee was imported with.
        $coffee = fn (string $reference) => ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', $reference];
        foreach ([[$coffee('ZZ'), $coffee('OP-1')], [$coffee('OP-1'), $coffee('ZZ')]] as $order) {
            $answers = $this->preview($order, referenceIsUnique: false)->rows()->get()->mapWithKeys(fn ($row) => [$row->reference => $row->classification->value])->sortKeys()->all();
            $this->assertSame(['OP-1' => 'probable', 'ZZ' => 'new'], $answers);
        }
    }

    public function test_labels_are_compared_whatever_their_spacing(): void
    {
        // Two pairs of identical manual entries: doubled spaces inside for one pair, spaces around for the other.
        foreach (['Parking  couvert', 'Parking  couvert', ' Station service ', ' Station service '] as $index => $label) {
            $this->manual($index < 2 ? -4000 : -5500, '2026-04-10', $label);
        }
        $import = $this->preview([
            ['10/04/2026', 'PARKING COUVERT', '-40,00'], ['10/04/2026', 'parking   couvert', '-40,00'],
            ['10/04/2026', 'STATION SERVICE', '-55,00'], ['10/04/2026', 'station service', '-55,00'],
        ]);

        // Found by their content, two by two: without it each line would have two candidates of the same amount, and be left to the user.
        $this->assertSame(['probable' => 4], $this->classes($import));
        $this->assertSame(4, $import->rows()->get()->map->target()->unique()->count());
        $import->confirm();
        $this->assertSame([4, 100000 - 8000 - 11000], [DB::table('transactions')->count(), $this->balance()]);
    }

    public function test_a_reference_seen_once_before_and_twice_in_a_statement_is_not_trusted_either(): void
    {
        // One card payment imported with the card number taken for a reference: nothing tells yet that it repeats.
        $this->preview([['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'CARTE-1234']])->confirm();

        // The next statement shows it: two lines carry it. The coffee is found by its content, not by that text.
        $next = $this->preview([['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'CARTE-1234'], ['07/02/2026', 'CB FLEURISTE', '-15,00', 'CARTE-1234']]);
        $this->assertSame(['probable', 'new'], $next->rows()->get()->map(fn ($row) => $row->classification->value)->all());
        $next->decide(1, 'create');   // it was a second coffee: the user may say so, which a certain duplicate would forbid
        $next->confirm();
        $this->assertSame(3, DB::table('transactions')->count());
    }

    public function test_what_a_cancelled_import_had_only_matched_is_free_again(): void
    {
        // A manual entry matched by a statement, then that import is cancelled: the entry stays, untied.
        $manual = $this->manual(-5500, '2026-03-30', 'Plein');
        $first = $this->preview([['23/03/2026', 'CB STATION SERVICE', '-55,00', 'REF-77']]);
        $this->assertSame([$manual->id], $first->rows()->first()->candidates);
        $first->confirm();
        $first->cancel();
        $this->assertSame(1, DB::table('transactions')->whereNull('deleted_at')->count());

        // The next statement finds it as the manual entry it is again: a probable match, not a new line.
        $next = $this->preview([['02/04/2026', 'CB STATION SERVICE', '-55,00']]);
        $this->assertSame([['probable', [$manual->id]]], $next->rows()->get()->map(fn ($row) => [$row->classification->value, $row->candidates])->all());
        $next->abandon();
        // And the same file again is no certain duplicate of a cancelled import: the user keeps the choice.
        $again = $this->preview([['23/03/2026', 'CB STATION SERVICE', '-55,00', 'REF-77']]);
        $this->assertSame(['probable' => 1], $this->classes($again));
        $again->decide(1, 'create');
        $again->confirm();
        // 1 000,00 - 55,00 - 55,00 = 890,00.
        $this->assertSame([2, 89000], [DB::table('transactions')->whereNull('deleted_at')->count(), $this->balance()]);
    }

    public function test_a_cancelled_import_still_proves_that_a_reference_repeats(): void
    {
        // The mandate of a subscription, in a column taken for identifiers: debited in February, then in March.
        $this->preview([['05/02/2026', 'PRLV ABO A', '-30,00', 'MANDAT-7']])->confirm();
        $march = $this->preview([['05/03/2026', 'PRLV ABO A', '-30,00', 'MANDAT-7']]);
        $this->assertSame(['new' => 1], $this->classes($march));
        $march->confirm();

        // Another debit of the 5th of February under the same mandate is another operation: the mandate is
        // known to come back, so it does not make this line a certain duplicate. It is shown as probably
        // the debit of that day, for the user to accept or not.
        $other = [['05/02/2026', 'PRLV ABO B', '-30,00', 'MANDAT-7']];
        $while = $this->preview($other);
        $this->assertSame(['probable' => 1], $this->classes($while));
        $while->abandon();

        // March is cancelled: its line no longer counts and its transaction is removed. But the mandate did
        // come back, and cancelling does not make it an identifier again.
        $march->cancel();
        $this->assertSame(['MANDAT-7'], $march->refresh()->repeated_references);
        $after = $this->preview($other);
        $this->assertSame(['probable' => 1], $this->classes($after));
        $after->abandon();

        // Only what did repeat is remembered: a reference seen on one transaction stays an identifier when
        // its import is cancelled and its statement imported again.
        $once = [['10/02/2026', 'CB LIBRAIRIE', '-23,50', 'REF-1']];
        $first = $this->preview($once);
        $first->confirm();
        $first->cancel();
        $this->assertNull($first->refresh()->repeated_references);
        $second = $this->preview($once);
        $this->assertSame(['new' => 1], $this->classes($second));
        $second->confirm();
        $this->assertSame(['certain' => 1], $this->classes($this->preview($once)));
        // 1 000,00 - 30,00 (February) - 23,50 (bookshop, once) = 946,50: March was removed with its import.
        $this->assertSame(94650, $this->balance());

        // And only on the account that saw it: elsewhere, for the same user or for another, the same text is
        // judged on what that account knows.
        $same = [['05/02/2026', 'PRLV ABO A', '-30,00', 'MANDAT-7']];
        $this->preview($same, $this->livret)->confirm();
        $this->assertSame(['certain' => 1], $this->classes($this->preview($same, $this->livret)));
        $this->actingAs($this->bob);
        $this->preview($same, $this->bobPrivate)->confirm();
        $this->assertSame(['certain' => 1], $this->classes($this->preview($same, $this->bobPrivate)));
    }

    public function test_a_repetition_seen_through_a_kept_transaction_outlives_its_removal(): void
    {
        // February is imported, its debit corrected by hand, and the import cancelled: the corrected
        // transaction stays, and is still what that line became.
        $february = $this->preview([['05/02/2026', 'PRLV ABO A', '-30,00', 'MANDAT-7']]);
        $february->confirm();
        $kept = Transaction::query()->sole();
        $kept->update(['label' => 'Abonnement annuel']);
        $february->cancel();
        $this->assertNull($february->refresh()->repeated_references);
        $this->assertSame(1, DB::table('transactions')->whereNull('deleted_at')->count());

        // March comes under the same mandate: two transactions carry it, and March remembers.
        $march = $this->preview([['05/03/2026', 'PRLV ABO A', '-30,00', 'MANDAT-7']]);
        $this->assertSame(['new' => 1], $this->classes($march));
        $march->confirm();
        $this->assertSame(['MANDAT-7'], $march->refresh()->repeated_references);
        $other = [['05/03/2026', 'PRLV ABO B', '-30,00', 'MANDAT-7']];
        $while = $this->preview($other);
        $this->assertSame(['probable' => 1], $this->classes($while));
        $while->abandon();
        // An import remembers its own references only, not all those of the account.
        $unrelated = $this->preview([['10/03/2026', 'CB LIBRAIRIE', '-23,50', 'REF-9']]);
        $unrelated->confirm();
        $this->assertNull($unrelated->refresh()->repeated_references);

        // The debit of February is removed: the cancelled import ties nothing any more, and only one
        // transaction carries the mandate. It did repeat: another debit of the 5th of March under it
        // is still no certain duplicate.
        $kept->delete();
        $this->assertSame(['probable' => 1], $this->classes($this->preview($other)));
        // 1 000,00 - 30,00 (March) - 23,50 (bookshop) = 946,50: February is among the removed operations.
        $this->assertSame(94650, $this->balance());
    }

    public function test_a_repetition_seen_on_lines_only_matched_outlives_the_cancellation_too(): void
    {
        // Two subscriptions entered by hand, found by a statement whose reference column had no stated
        // nature: both lines carry the same mandate. That import is cancelled: the entries stay, untied.
        $first = $this->manual(-3000, '2026-02-05', 'Abonnement A');
        $this->manual(-1500, '2026-02-12', 'Abonnement B');
        $statement = $this->preview([['05/02/2026', 'PRLV ABO A', '-30,00', 'MANDAT-7'], ['12/02/2026', 'PRLV ABO B', '-15,00', 'MANDAT-7']], referenceIsUnique: false);
        $this->assertSame(['probable' => 2], $this->classes($statement));
        $statement->confirm();
        $statement->cancel();
        $this->assertSame(['MANDAT-7'], $statement->refresh()->repeated_references);
        $this->assertSame(2, DB::table('transactions')->whereNull('deleted_at')->count());

        // The column is then said to hold identifiers, and the first debit is imported under that nature.
        $stated = $this->preview([['05/02/2026', 'PRLV ABO A', '-30,00', 'MANDAT-7']]);
        $this->assertSame([['probable', [$first->id]]], $stated->rows()->get()->map(fn ($row) => [$row->classification->value, $row->candidates])->all());
        $stated->confirm();
        // Another debit of that day under that mandate would now be a certain duplicate — same "identifier",
        // same day, same amount — and be dropped unseen, had the cancelled statement not shown the mandate twice.
        $other = $this->preview([['05/02/2026', 'PRLV ABO C', '-30,00', 'MANDAT-7']]);
        $this->assertSame(['probable' => 1], $this->classes($other));
        // Left as it is, nothing was created: 1 000,00 - 30,00 - 15,00 = 955,00.
        $this->assertSame([2, 95500], [DB::table('transactions')->whereNull('deleted_at')->count(), $this->balance()]);
    }

    public function test_a_transaction_already_tied_to_a_statement_is_not_taken_for_a_manual_entry(): void
    {
        // Entered by hand at the end of January, then found in the statement of January, a week earlier.
        $manual = $this->manual(-4000, '2026-01-30', 'Courses');
        $january = $this->preview([['05/01/2026', 'PRLV LOYER', '-700,00'], ['23/01/2026', 'CB EPICERIE DU COIN', '-40,00']]);
        $this->assertSame([$manual->id], $january->rows()->where('position', 2)->first()->candidates);
        $january->confirm();

        // February holds another purchase of 40,00, three days after the manual entry: a new operation,
        // since that entry already has its line in the statement of January.
        $february = $this->preview([['02/02/2026', 'CB EPICERIE DU COIN', '-40,00'], ['10/02/2026', 'CB LIBRAIRIE', '-23,50']]);
        $this->assertSame(['new' => 2], $this->classes($february));
        $february->confirm();
        // 1 000,00 - 700,00 - 40,00 - 40,00 - 23,50 = 196,50.
        $this->assertSame([4, 19650], [DB::table('transactions')->count(), $this->balance()]);
    }

    public function test_a_tied_transaction_stays_tied_when_its_date_was_corrected_or_statements_come_backwards(): void
    {
        // Imported the 20th, then dated the 28th by the user.
        $this->preview([['20/01/2026', 'CB EPICERIE DU COIN', '-40,00']])->confirm();
        Transaction::query()->firstOrFail()->update(['booked_on' => '2026-01-28']);
        $february = $this->preview([['02/02/2026', 'CB EPICERIE DU COIN', '-40,00']]);
        $this->assertSame(['new' => 1], $this->classes($february), 'The transaction of the 28th is the line of the 20th, not a manual entry.');
        $february->confirm();

        // Statements imported backwards: a manual entry of the 30th of March found by April first.
        $manual = $this->manual(-5500, '2026-03-30', 'Plein');
        $april = $this->preview([['02/04/2026', 'CB STATION SERVICE', '-55,00']]);
        $this->assertSame([$manual->id], $april->rows()->first()->candidates);
        $april->confirm();
        $march = $this->preview([['25/03/2026', 'CB STATION SERVICE', '-55,00']]);
        $this->assertSame(['new' => 1], $this->classes($march), 'The entry of the 30th belongs to the line of April already.');
        $march->confirm();

        // 1 000,00 - 40,00 - 40,00 - 55,00 - 55,00 = 810,00.
        $this->assertSame([4, 81000], [DB::table('transactions')->count(), $this->balance()]);
    }

    public function test_a_removed_transaction_given_again_under_another_label_is_not_recreated_unasked(): void
    {
        $this->preview([['05/02/2026', 'CB CAFE DE LA GARE', '-1,20'], ['06/02/2026', 'VIR SALAIRE EXEMPLE SA', '2 500,00'], ['10/02/2026', 'CB LIBRAIRIE MARTIN', '-23,50']])->confirm();
        Transaction::query()->where('amount_cents', -2350)->firstOrFail()->delete();
        // 1 000,00 - 1,20 + 2 500,00 = 3 498,80.
        $this->assertSame(349880, $this->balance());

        // The same days exported in another format: the bookshop comes back under another label.
        $otherFormat = $this->preview([['05/02/2026', 'CARTE 04/02 CAFE GARE', '-1,20'], ['06/02/2026', 'VIREMENT RECU SALAIRE', '2 500,00'], ['10/02/2026', 'CARTE 09/02 LIBRAIRIE MARTIN', '-23,50']]);
        $this->assertSame(['probable', 'probable', 'deleted'], $otherFormat->rows()->get()->map(fn ($row) => $row->classification->value)->all());
        $otherFormat->confirm();
        $this->assertSame([2, 349880], [DB::table('transactions')->whereNull('deleted_at')->count(), $this->balance()]);
    }

    public function test_a_transaction_moved_to_another_account_is_not_imported_again(): void
    {
        $lines = [['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'REF-1'], ['06/02/2026', 'VIR SALAIRE EXEMPLE SA', '2 500,00', 'REF-2']];
        $this->preview($lines)->confirm();
        // The salary was paid on the savings account after all: the user moves the line there.
        $salary = Transaction::query()->where('amount_cents', 250000)->firstOrFail();
        $salary->account_id = $this->livret->id;
        $salary->save();

        // With its reference, and without: the line is the one already imported, wherever it is now.
        $this->assertSame(['certain' => 2], $this->classes($this->preview($lines)));
        $again = $this->preview(array_map(fn (array $line) => array_slice($line, 0, 3), $lines));
        $this->assertSame(['probable' => 2], $this->classes($again));
        $again->confirm();

        $this->assertSame(2, DB::table('transactions')->count());
        // 1 000,00 - 1,20 on one side, 2 500,00 on the other: 3 498,80 in all, the salary once.
        $this->assertSame([99880, 250000], [$this->balance(), $this->balance($this->livret)]);
    }

    public function test_the_order_of_the_lines_changes_nothing_when_some_have_a_reference(): void
    {
        $coffee = fn (?string $reference) => ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', ...($reference === null ? [] : [$reference])];
        // Two coffees are known: one imported without reference, one with the reference R2.
        $this->preview([$coffee(null)])->confirm();
        $this->preview([$coffee('R2')])->decide(1, 'create');
        Import::query()->where('status', 'draft')->firstOrFail()->confirm();
        $this->assertSame(2, DB::table('transactions')->count());

        // Three more lines of the same content: two named otherwise by the bank, one without name.
        $orders = [[$coffee('R1'), $coffee('R3'), $coffee(null)], [$coffee(null), $coffee('R3'), $coffee('R1')], [$coffee('R3'), $coffee(null), $coffee('R1')]];
        $answers = [];
        foreach ($orders as $order) {
            $answers[] = $this->preview($order)->rows()->get()
                ->mapWithKeys(fn ($row) => [$row->reference ?? 'none' => $row->classification->value])->sortKeys()->all();
        }
        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame($answers[0], $answers[2]);
        // Three lines for two transactions: one is new for sure, and nothing says which. The transaction named R2
        // is neither R1 nor R3; the other may be any of the three lines. Giving it to one of them would be
        // choosing what is created: all three are left to the user, each with the transactions it may be.
        $this->assertSame(['R1' => 'ambiguous', 'R3' => 'ambiguous', 'none' => 'ambiguous'], $answers[0]);
        $candidates = Import::query()->where('status', 'draft')->latest('id')->firstOrFail()->rows()->get()
            ->mapWithKeys(fn ($row) => [$row->reference ?? 'none' => count($row->candidates)])->sortKeys()->all();
        $this->assertSame(['R1' => 1, 'R3' => 1, 'none' => 2], $candidates);
    }

    public function test_a_transaction_known_under_two_contents_is_not_given_to_one_of_two_lines_by_chance(): void
    {
        // The bank gave one coffee under two labels: in a first statement, then when it exported the same
        // days again. The transaction stands under both.
        $this->preview([['05/02/2026', 'CB CAFE DE LA GARE', '-1,20']])->confirm();
        $again = $this->preview([['05/02/2026', 'CARTE 04/02 CAFE GARE', '-1,20']]);
        $this->assertSame(['probable' => 1], $this->classes($again));
        $again->confirm();
        $coffee = Transaction::query()->sole();

        // A statement that holds both lines says they are two operations: one is that coffee, the other is new,
        // and nothing tells which. Neither line takes it; the user decides, and the coffee is tied once.
        foreach ([['CB CAFE DE LA GARE', 'CARTE 04/02 CAFE GARE'], ['CARTE 04/02 CAFE GARE', 'CB CAFE DE LA GARE']] as $labels) {
            $both = $this->preview(array_map(fn (string $label) => ['05/02/2026', $label, '-1,20'], $labels));
            $this->assertSame(['ambiguous' => 2], $this->classes($both));
            $this->assertSame([[$coffee->id], [$coffee->id]], $both->rows()->get()->map(fn ($row) => $row->candidates)->all());
            $this->assertSame(DomainException::class, $this->refusal(fn () => $both->confirm()), 'Nothing is decided in the place of the user.');
            $both->abandon();
        }

        $both = $this->preview([['05/02/2026', 'CB CAFE DE LA GARE', '-1,20'], ['05/02/2026', 'CARTE 04/02 CAFE GARE', '-1,20']]);
        $both->decide(1, 'match', $coffee->id);
        $this->assertSame(DomainException::class, $this->refusal(fn () => $both->decide(2, 'match', $coffee->id)), 'One transaction, one line.');
        $both->decide(2, 'create');
        $both->confirm();

        $this->assertSame(['created' => 1, 'matched' => 1], $this->outcomes($both));
        $this->assertSame(2, DB::table('transactions')->count());
        // 1 000,00 - 1,20 - 1,20 = 997,60.
        $this->assertSame(99760, $this->balance());
    }

    /**
     * Plays $history twice, each time on a new account: with the identifiers of everything it
     * creates drawn in ascending order and the lines of its statements as given, then with the
     * identifiers in descending order — two transactions created one after the other sort one way,
     * then the other — and the lines reversed. What the history tells must be the same.
     *
     * @param  callable(Account, callable): mixed  $history  given the account, and what puts the lines of a statement in the order of this run
     */
    private function whateverTheIdentifiers(callable $history): mixed
    {
        $told = [];
        foreach ([1, -1] as $step) {
            $next = ($step === 1 ? 0x10000000 : 0xEFFFFFFF) + $step * 0x10000 * $this->runs;
            Str::createUuidsUsing(function () use (&$next, $step) {
                $next += $step;

                return Uuid::fromString(sprintf('%08x-0000-4000-8000-000000000000', $next));
            });
            try {
                $account = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create();
                $told[] = $history($account, fn (array $lines) => $step === 1 ? $lines : array_reverse($lines));
            } finally {
                Str::createUuidsNormally();
            }
        }
        $this->runs++;
        $this->assertSame($told[0], $told[1], 'The same history told something else under other identifiers and line orders.');

        return $told[0];
    }

    public function test_twins_found_and_created_by_a_statement_are_not_drawn_for_when_it_is_cancelled(): void
    {
        $told = $this->whateverTheIdentifiers(function (Account $account, callable $inOrder) {
            $coffee = ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20'];
            // A coffee entered by hand; a statement with two such coffees finds it and creates the other.
            $this->manual(-120, '2026-02-05', 'CB CAFE DE LA GARE', $account);
            $two = $this->preview($inOrder([$coffee, $coffee]), $account);
            $told = [$this->classes($two)];
            $two->confirm();
            // A statement with one: it is one of the two, which the comparison cannot tell apart.
            $one = $this->preview([$coffee], $account);
            $told[] = $this->classes($one);
            $one->confirm();
            // The first statement is cancelled, then the two coffees come again.
            $told[] = count($two->cancel()['remove']);
            $told[] = $this->balance($account);
            $again = $this->preview($inOrder([$coffee, $coffee]), $account);
            $told[] = $this->classes($again);
            $again->confirm();
            $told[] = $this->balance($account);

            return $told;
        });

        // The line of the second statement is given the coffee tied first — the one entered by hand —
        // not one of the two at random. So the cancellation removes the coffee the first statement
        // had created, which nothing else speaks for: 1 000,00 - 1,20 = 998,80. The two coffees
        // again: the one that is there is found, the other is created: 1 000,00 - 2,40 = 997,60.
        $this->assertSame([['new' => 1, 'probable' => 1], ['probable' => 1], 1, 99880, ['new' => 1, 'probable' => 1], 99760], $told);
    }

    public function test_what_a_cancellation_leaves_does_not_depend_on_how_references_are_spelt(): void
    {
        $coffee = fn (?string $reference) => ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', ...($reference === null ? [] : [$reference])];
        $told = [];
        foreach ([[null, null], ['AAA', 'BBB'], ['BBB', 'AAA']] as [$first, $second]) {
            $told[] = $this->whateverTheIdentifiers(function (Account $account, callable $inOrder) use ($coffee, $first, $second) {
                // A statement with one coffee; a second with that coffee and another; a third with one
                // coffee, without reference. None of the reference columns is said to hold identifiers.
                $this->preview([$coffee($first)], $account, 'a.csv', false)->confirm();
                $two = $this->preview($inOrder([$coffee($first), $coffee($second)]), $account, 'b.csv', false);
                $two->confirm();
                $one = $this->preview([$coffee(null)], $account, 'c.csv', false);
                $classes = $this->classes($one);
                $one->confirm();

                // The second statement is cancelled.
                return [$classes, count($two->cancel()['remove']), $this->balance($account)];
            });
        }

        // The coffee of the third statement is the one of the oldest statement, however the references
        // are spelt: the second statement leaves with the coffee it had created, as if the third had
        // come without it. One coffee remains: 1 000,00 - 1,20 = 998,80.
        $this->assertSame(array_fill(0, 3, [['probable' => 1], 1, 99880]), $told);

        // A statement with two coffees; a second that gives one of them again; a third with one coffee,
        // without reference; and the first is cancelled. The coffee of the third is the one the second
        // had already found, however the references are spelt: the first statement leaves with the
        // other, as it would have had the third not come. 1 000,00 - 1,20 = 998,80.
        $told = [];
        foreach ([[null, null], ['AAA', 'BBB'], ['BBB', 'AAA']] as [$first, $second]) {
            $told[] = $this->whateverTheIdentifiers(function (Account $account, callable $inOrder) use ($coffee, $first, $second) {
                $two = $this->preview($inOrder([$coffee($first), $coffee($second)]), $account, 'a.csv', false);
                $two->confirm();
                $this->preview([$coffee($second)], $account, 'b.csv', false)->confirm();
                $this->preview([$coffee(null)], $account, 'c.csv', false)->confirm();

                return [count($two->cancel()['remove']), $this->balance($account)];
            });
        }
        $this->assertSame(array_fill(0, 3, [1, 99880]), $told);

        // Two coffees created by one statement, one coffee again without reference, and that statement
        // cancelled: the coffee that stays is the same in whatever order the lines of the statement came.
        $stays = $this->whateverTheIdentifiers(function (Account $account, callable $inOrder) use ($coffee) {
            $two = $this->preview($inOrder([$coffee('BBB'), $coffee('AAA')]), $account, 'b.csv', false);
            $two->confirm();
            $this->preview([$coffee(null)], $account, 'c.csv', false)->confirm();
            $two->cancel();

            return $two->rows()->whereIn('transaction_id', Transaction::query()->where('account_id', $account->id)->select('id'))->pluck('reference')->all();
        });
        $this->assertCount(1, $stays);
    }

    public function test_of_one_statement_what_it_found_is_taken_before_what_it_created(): void
    {
        $told = $this->whateverTheIdentifiers(function (Account $account, callable $inOrder) {
            $coffee = fn (?string $reference) => ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', ...($reference === null ? [] : [$reference])];
            // A coffee entered by hand under another label; a statement with two coffees: either may be it.
            $byHand = $this->manual(-120, '2026-02-05', 'Café', $account);
            $two = $this->preview($inOrder([$coffee('AAA'), $coffee('BBB')]), $account, 'b.csv', false);
            $told = [$this->classes($two)];
            // The user says: the second is the one I entered, the first is another. Then gives the entry the label of the bank.
            foreach ($two->rows()->get() as $row) {
                $two->decide($row->position, $row->reference === 'BBB' ? 'match' : 'create', $row->reference === 'BBB' ? $byHand->id : null);
            }
            $two->confirm();
            $byHand->update(['label' => 'CB CAFE DE LA GARE']);
            // One coffee again, without reference; then the statement of the two is cancelled.
            $one = $this->preview([$coffee(null)], $account, 'c.csv', false);
            $told[] = $this->classes($one);
            $one->confirm();
            $told[] = count($two->cancel()['remove']);
            $told[] = $this->balance($account);

            return $told;
        });

        // The coffee of the last statement is the one the statement of the two had found — however its
        // references are spelt, "AAA" being on the one it created — so that statement leaves with the
        // coffee it created: 1 000,00 - 1,20 = 998,80.
        $this->assertSame([['ambiguous' => 2], ['probable' => 1], 1, 99880], $told);
    }

    public function test_histories_with_cancellations_tell_the_same_whatever_the_identifiers(): void
    {
        // Histories drawn at random — the same ones at every run: entries made by hand, statements of
        // a few lines with or without references, stated as identifiers or not, and cancellations.
        // Everything is confirmed with its defaults; what is left to the user is created.
        $random = new Randomizer(new Mt19937(20261201));
        $pick = fn (array $among) => $among[$random->getInt(0, count($among) - 1)];
        $contents = [[5, 'CB CAFE DE LA GARE'], [5, 'CB CAFE DE LA GARE'], [6, 'PRLV ABO EXEMPLE']];
        for ($drawn = 0; $drawn < self::HISTORIES; $drawn++) {
            $steps = [];
            for ($count = $random->getInt(4, 6); $count > 0; $count--) {
                $steps[] = match ($random->getInt(1, 10)) {
                    1, 2 => ['manual', $pick($contents)],
                    3, 4, 5 => ['cancel', $random->getInt(0, 9)],
                    default => ['import', array_map(fn () => [...$pick($contents), $pick(['', '', 'R1', 'R2', 'R3'])], range(1, $random->getInt(1, 3))), $random->getInt(0, 1) === 1],
                };
            }

            $this->whateverTheIdentifiers(function (Account $account, callable $inOrder) use ($steps) {
                $told = $confirmed = [];
                foreach ($steps as $step) {
                    if ($step[0] === 'manual') {
                        $this->manual(-120, sprintf('2026-02-%02d', $step[1][0]), $step[1][1], $account);
                    } elseif ($step[0] === 'import') {
                        $lines = array_map(fn (array $line) => [sprintf('%02d/02/2026', $line[0]), $line[1], '-1,20', $line[2]], $step[1]);
                        $import = $this->preview($inOrder($lines), $account, 'releve.csv', $step[2]);
                        $told[] = $this->classes($import);
                        foreach ($import->rows()->where('classification', RowMatch::Ambiguous->value)->pluck('position') as $position) {
                            $import->decide($position, 'create');
                        }
                        $import->confirm();
                        $confirmed[] = $import;
                    } elseif ($confirmed !== []) {
                        $fate = array_splice($confirmed, $step[1] % count($confirmed), 1)[0]->cancel();
                        $told[] = [count($fate['remove']), count($fate['shared']), $fate['already_removed'], $fate['untouched']];
                    }
                    $told[] = $this->balance($account);
                }

                return $told;
            });
        }
    }

    public function test_the_limits_of_a_match_by_amount_and_by_content(): void
    {
        // Seven days apart is a match, eight is not.
        $week = $this->manual(-1000, '2026-03-10', 'Sept jours');
        $this->manual(-2000, '2026-03-10', 'Huit jours');
        $near = $this->preview([['03/03/2026', 'CB AVANT', '-10,00'], ['02/03/2026', 'CB TROP TOT', '-20,00']]);
        $this->assertSame([['probable', [$week->id]], ['new', []]], $near->rows()->get()->map(fn ($row) => [$row->classification->value, $row->candidates])->all());
        $near->abandon();

        // One line, two manual entries: ambiguous. Two lines, two identical entries of the same content: both found.
        $this->manual(-3000, '2026-04-02', 'Un');
        $this->manual(-3000, '2026-04-04', 'Deux');
        $this->manual(-4000, '2026-04-10', 'Parking  couvert');
        $this->manual(-4000, '2026-04-10', 'PARKING couvert ');
        $apart = $this->preview([['03/04/2026', 'CB MAGASIN', '-30,00'], ['10/04/2026', 'parking couvert', '-40,00'], ['10/04/2026', '  PARKING   COUVERT ', '-40,00']]);
        // Labels are compared without regard to case or spacing.
        $this->assertSame(['ambiguous', 'probable', 'probable'], $apart->rows()->get()->map(fn ($row) => $row->classification->value)->all());
        $this->assertSame(2, $apart->rows()->where('classification', 'probable')->get()->map->target()->unique()->count());
    }

    public function test_cancelling_keeps_every_kind_of_correction_and_a_new_import_finds_what_was_kept(): void
    {
        $first = $this->preview([
            ['02/02/2026', 'RESTAURANT', '-10,00'], ['03/02/2026', 'CINEMA', '-8,00'], ['04/02/2026', 'TAXI', '-15,00'], ['05/02/2026', 'JOURNAL', '-2,00'],
        ]);
        $first->confirm();
        $line = fn (string $label) => Transaction::query()->where('label', $label)->firstOrFail();
        $line('RESTAURANT')->update(['amount_cents' => -1200]);          // the tip was missing
        $line('CINEMA')->update(['booked_on' => '2026-02-01']);
        $taxi = $line('TAXI');
        $taxi->account_id = $this->livret->id;
        $taxi->save();

        $fate = $first->cancellation();
        $this->assertSame([1, 3], [count($fate['remove']), count($fate['corrected'])], 'Amount, date or account: each is a correction made by hand.');
        $first->cancel();
        $this->assertSame(['CINEMA', 'RESTAURANT', 'TAXI'], DB::table('transactions')->whereNull('deleted_at')->orderBy('label')->pluck('label')->all());

        // The same statement again: what the cancellation kept is still what its line became; the newspaper is new again.
        $again = $this->preview([
            ['02/02/2026', 'RESTAURANT', '-10,00'], ['03/02/2026', 'CINEMA', '-8,00'], ['04/02/2026', 'TAXI', '-15,00'], ['05/02/2026', 'JOURNAL', '-2,00'],
        ]);
        $this->assertSame(['probable', 'probable', 'probable', 'new'], $again->rows()->get()->map(fn ($row) => $row->classification->value)->all());
        $again->confirm();
        $this->assertSame(4, DB::table('transactions')->whereNull('deleted_at')->count());
        // 1 000,00 - 12,00 - 8,00 - 2,00 on the current account; the taxi on the savings account.
        $this->assertSame([97800, -1500], [$this->balance(), $this->balance($this->livret)]);
    }

    public function test_a_rival_line_on_either_side_prevents_a_transfer_from_being_suspected(): void
    {
        $this->manual(30000, '2026-02-06', 'Reçu', $this->livret);
        // Two debits of 300,00 in the statement could each be the other half: none is proposed.
        $this->preview([['05/02/2026', 'VIR VERS LIVRET', '-300,00'], ['06/02/2026', 'CHEQUE 0001', '-300,00']])->confirm();
        $this->assertSame(0, DB::table('transfers')->count());

        // An older line of the same account is a rival too, and so is one of a third account.
        $this->manual(-50000, '2026-03-04', 'Chèque ancien');
        $this->manual(50000, '2026-03-05', 'Reçu', $this->livret);
        $this->preview([['05/03/2026', 'VIR VERS LIVRET', '-500,00']])->confirm();
        $this->manual(-70000, '2026-04-05', 'Sortie du compte joint', $this->joint);
        $this->manual(70000, '2026-04-05', 'Reçu', $this->livret);
        $this->preview([['06/04/2026', 'VIR VERS LIVRET', '-700,00']])->confirm();
        $this->assertSame(0, DB::table('transfers')->count());

        // Alone on both sides, and five days apart at most: suspected. Six days: not.
        $this->manual(90000, '2026-05-10', 'Reçu', $this->livret);
        $this->manual(11000, '2026-05-11', 'Reçu', $this->livret);
        $this->preview([['05/05/2026', 'VIR VERS LIVRET', '-900,00'], ['05/05/2026', 'VIR VERS LIVRET', '-110,00']])->confirm();
        $this->assertSame([-90000, 90000], DB::table('transactions')->whereNotNull('transfer_id')->orderBy('amount_cents')->pluck('amount_cents')->all());
        $this->assertSame([null], DB::table('transfers')->pluck('confirmed_at')->all());
    }

    public function test_an_automatic_proposal_never_takes_a_line_of_a_joint_account_held_by_a_guess_or_not(): void
    {
        // Bob guessed that a line of the joint account is the other half of a line of his private account.
        $jointLine = $this->manual(80000, '2026-02-06', 'VIR RECU', $this->joint);
        $control = $this->manual(45000, '2026-02-06', 'VIR RECU', $this->joint);
        $this->actingAs($this->bob);
        Transfer::link($jointLine, $this->manual(-80000, '2026-02-05', 'Vers le joint', $this->bobPrivate), confirmed: false);
        $this->actingAs($this->alice);

        // Alice imports the statement of her own account. No line of a joint account is ever taken by an
        // automatic proposal, held or not: she learns nothing from what is proposed, and the guess of Bob
        // is not displaced without anybody deciding it.
        $this->preview([['05/02/2026', 'VIR VERS JOINT', '-800,00'], ['05/02/2026', 'VIR VERS JOINT', '-450,00']])->confirm();
        $this->assertSame(0, DB::table('transfers')->where('created_by', $this->alice->id)->count());
        $this->assertSame([[$this->bob->id, $jointLine->id]], DB::table('transfers')->join('transactions', 'transactions.transfer_id', '=', 'transfers.id')
            ->where('transactions.account_id', $this->joint->id)->get(['created_by', 'transactions.id'])->map(fn (object $t) => [$t->created_by, $t->id])->all());
        $this->assertNull(DB::table('transactions')->where('id', $control->id)->value('transfer_id'));

        // The other way round is proposed: a statement of the joint account against a line of her own private account.
        $own = $this->manual(-12000, '2026-03-05', 'Vers le joint');
        $this->preview([['06/03/2026', 'VIR RECU', '120,00']], $this->joint)->confirm();
        $hers = DB::table('transfers')->where('created_by', $this->alice->id)->pluck('id');
        $this->assertCount(1, $hers);
        $this->assertContains($own->id, DB::table('transactions')->where('transfer_id', $hers[0])->pluck('id')->all());
    }

    public function test_two_lines_for_one_manual_entry_are_both_left_to_the_user(): void
    {
        $manual = $this->manual(-4000, '2026-02-04', 'Courses');
        $import = $this->preview([['03/02/2026', 'CB EPICERIE DU COIN', '-40,00'], ['05/02/2026', 'CB PRIMEUR', '-40,00']]);

        // Each line has one candidate, but that candidate has two lines: nobody can tell which.
        $this->assertSame(['ambiguous' => 2], $this->classes($import));
        $import->decide(1, 'match', $manual->id);
        $import->decide(2, 'create');
        $import->confirm();
        // 1 000,00 - 40,00 - 40,00 = 920,00.
        $this->assertSame([2, 92000], [DB::table('transactions')->count(), $this->balance()]);
    }

    public function test_the_same_operations_under_other_labels_or_dates_are_not_new_in_silence(): void
    {
        $this->preview(array_slice(self::FEBRUARY, 0, 6))->confirm();   // 02/02 → 10/02, six lines
        // 1 000,00 - 700,00 - 45,90 - 1,20 - 1,20 + 2 500,00 - 23,50 = 2 728,20.
        $this->assertSame(272820, $this->balance());

        // The same days exported again by the bank in another format: other labels, one date moved by a day,
        // and one operation more.
        $otherFormat = $this->preview([
            ['02/02/2026', 'PRELEVEMENT SEPA LOYER', '-700,00'],
            ['04/02/2026', 'CARTE 03/02 SUPERMARCHE DUPONT PARIS', '-45,90'],   // dated the 3rd the first time
            ['05/02/2026', 'CARTE 04/02 CAFE GARE', '-1,20'],
            ['05/02/2026', 'CARTE 04/02 CAFE GARE', '-1,20'],
            ['06/02/2026', 'VIREMENT RECU SALAIRE', '2 500,00'],
            ['10/02/2026', 'CARTE 09/02 LIBRAIRIE MARTIN', '-23,50'],
            ['10/02/2026', 'CARTE 09/02 FLEURISTE', '-15,00'],
        ]);

        // Rent, groceries, salary and bookshop: one transaction each could be it. The two coffees: two each,
        // nobody can tell which. Only the florist is new.
        $this->assertSame(
            ['probable', 'probable', 'ambiguous', 'ambiguous', 'probable', 'probable', 'new'],
            $otherFormat->rows()->get()->map(fn ($row) => $row->classification->value)->all(),
        );
        $coffees = Transaction::query()->where('amount_cents', -120)->orderBy('id')->pluck('id')->all();
        $otherFormat->decide(3, 'match', $coffees[0]);
        $otherFormat->decide(4, 'match', $coffees[1]);
        $otherFormat->confirm();

        $this->assertSame(['created' => 1, 'matched' => 6], $this->outcomes($otherFormat));
        $this->assertSame(7, DB::table('transactions')->count());
        // 2 728,20 - 15,00 = 2 713,20.
        $this->assertSame(271320, $this->balance());
        $this->assertSame('CB SUPERMARCHE DUPONT', DB::table('transactions')->where('amount_cents', -4590)->value('label'), 'The transaction stays as it was.');
    }

    public function test_the_next_statement_is_not_questioned_about_last_week(): void
    {
        // One coffee a day at the same price: the usual case, which must stay without questions.
        $this->preview([['02/02/2026', 'CB CAFE DE LA GARE', '-1,20'], ['04/02/2026', 'CB CAFE DE LA GARE', '-1,20'], ['06/02/2026', 'CB CAFE DE LA GARE', '-1,20']])->confirm();

        $nextWeek = $this->preview([['09/02/2026', 'CB CAFE DE LA GARE', '-1,20'], ['10/02/2026', 'CB CAFE DU PORT', '-1,20'], ['11/02/2026', 'CB CAFE DE LA GARE', '-1,20']]);

        // Same amount, a few days apart, but the earlier statement stops before this one starts: new operations.
        $this->assertSame(['new' => 3], $this->classes($nextWeek));
        $nextWeek->confirm();
        $this->assertSame([6, 99280], [DB::table('transactions')->count(), $this->balance()]);   // 1 000,00 - 6 × 1,20
    }

    public function test_two_different_bank_references_are_never_merged_by_default(): void
    {
        // Two coffees the same day; the bank names them A and B. The first download holds A only.
        $this->preview([['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'REF-A']])->confirm();
        $second = $this->preview([['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'REF-B']]);

        // Same day, amount and label, but the bank says it is another operation: the user decides.
        $this->assertSame(['ambiguous' => 1], $this->classes($second));
        $this->assertSame(DomainException::class, $this->refusal(fn () => $second->confirm()));
        $second->decide(1, 'create');
        $second->confirm();
        $this->assertSame([2, 99760], [DB::table('transactions')->count(), $this->balance()]);

        // Both are known now: each reference finds its own transaction, with certainty.
        $both = $this->preview([['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'REF-B'], ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20', 'REF-A']]);
        $this->assertSame(['certain' => 2], $this->classes($both));
        $this->assertSame(2, $both->rows()->get()->map->target()->unique()->count());
    }

    public function test_a_transaction_entered_by_hand_is_matched_and_left_as_the_user_wrote_it(): void
    {
        $rent = $this->manual(-70000, '2026-02-01', 'Loyer');   // the bank dates it the 2nd
        $import = $this->preview(self::FEBRUARY);

        $this->assertSame(['new' => 8, 'probable' => 1], $this->classes($import));
        $this->assertSame([$rent->id], $import->rows()->where('position', 1)->first()->candidates);
        $import->confirm();

        $this->assertSame(9, DB::table('transactions')->count());
        $this->assertSame(['2026-02-01', -70000, 'Loyer'], $this->register()[0], 'Date and label of the user are kept.');
        $row = DB::table('import_rows')->where('position', 1)->first();
        $this->assertSame(['matched', $rent->id, 'PRLV LOYER FEVRIER', '2026-02-02'], [$row->outcome, $row->transaction_id, $row->label, $row->booked_on]);
        $this->assertSame(259080, $this->balance());
        $this->assertSame(1, DB::table('transaction_versions')->where('transaction_id', $rent->id)->count(), 'Matching changes nothing on the transaction.');
    }

    public function test_the_user_may_overrule_a_probable_match(): void
    {
        $this->manual(-70000, '2026-02-01', 'Loyer du garage');   // same amount, another operation
        $import = $this->preview(self::FEBRUARY);
        $this->assertSame(RowMatch::Probable, $import->rows()->where('position', 1)->first()->classification);

        $import->decide(1, 'create');
        $import->decide(9, 'skip');
        $import->confirm();

        $this->assertSame(['created' => 8, 'skipped' => 1], $this->outcomes($import));
        $this->assertSame(9, DB::table('transactions')->count());   // the manual one + 8 created
        // 1 000,00 - 700,00 (garage) - 921,20 + 88,03 (skipped) + 2 512,00 = 1 978,83.
        $this->assertSame(197883, $this->balance());
    }

    public function test_an_ambiguous_match_waits_for_the_user_and_ties_a_transaction_once(): void
    {
        $monday = $this->manual(-4000, '2026-02-02', 'Courses lundi');
        $friday = $this->manual(-4000, '2026-02-06', 'Courses vendredi');
        $import = $this->preview([
            ['04/02/2026', 'CB EPICERIE DU COIN', '-40,00'],
            ['05/02/2026', 'CB EPICERIE DU COIN', '-40,00'],
            ['05/02/2026', 'CB PHARMACIE', '-40,00'],
        ]);

        // Three lines for two possible transactions: nobody can tell which is which.
        $this->assertSame(['ambiguous' => 3], $this->classes($import));
        $this->assertEqualsCanonicalizing([$monday->id, $friday->id], $import->rows()->where('position', 1)->first()->candidates);
        $this->assertSame(DomainException::class, $this->refusal(fn () => $import->confirm()), 'Nothing is decided in the place of the user.');
        $this->assertSame(2, DB::table('transactions')->count());

        $import->decide(1, 'match', $monday->id);
        $this->assertSame(DomainException::class, $this->refusal(fn () => $import->decide(2, 'match', $monday->id)), 'One transaction, one line.');
        $this->assertSame(DomainException::class, $this->refusal(fn () => $import->decide(2, 'match', $this->manual(-4000, '2026-06-01', 'Ailleurs')->id)), 'Only a proposed transaction.');
        $import->decide(2, 'match', $friday->id);
        $this->assertSame(DomainException::class, $this->refusal(fn () => $import->confirm()), 'The third line still waits.');
        $import->decide(3, 'create');
        $import->confirm();

        $this->assertSame(['created' => 1, 'matched' => 2], $this->outcomes($import));
        $this->assertSame(4, DB::table('transactions')->count());   // two manual, one elsewhere in June, one created
        // 1 000,00 - 40,00 - 40,00 - 40,00 (June) - 40,00 (pharmacy) = 840,00.
        $this->assertSame(84000, $this->balance());
    }

    public function test_a_removed_transaction_is_not_recreated_silently(): void
    {
        $this->preview(self::FEBRUARY)->confirm();
        Transaction::query()->where('label', 'REMBOURSEMENT TROP PERCU')->firstOrFail()->delete();
        $this->assertSame(257880, $this->balance());   // 2 590,80 - 12,00

        $again = $this->preview(self::FEBRUARY);
        $this->assertSame(['deleted' => 1, 'probable' => 8], $this->classes($again));
        $again->confirm();
        $this->assertSame(['matched' => 8, 'skipped' => 1], $this->outcomes($again));
        $this->assertSame(8, DB::table('transactions')->whereNull('deleted_at')->count());
        $this->assertSame(257880, $this->balance());

        // Recreated only when the user asks for it.
        $third = $this->preview(self::FEBRUARY);
        $third->decide(8, 'create');
        $third->confirm();
        $this->assertSame(9, DB::table('transactions')->whereNull('deleted_at')->count());
        $this->assertSame(259080, $this->balance());
        // And from then on the statement finds its nine operations again.
        $this->assertSame(['probable' => 9], $this->classes($this->preview(self::FEBRUARY)));
    }

    public function test_corrections_made_by_the_user_survive_a_new_import(): void
    {
        $this->preview(self::FEBRUARY)->confirm();
        $groceries = Transaction::query()->where('amount_cents', -4590)->firstOrFail();
        $groceries->update(['label' => 'Courses de la semaine', 'booked_on' => '2026-02-04']);

        $again = $this->preview(self::FEBRUARY);
        // Recognised by what the bank said the first time, although the transaction no longer says it.
        $this->assertSame(['probable' => 9], $this->classes($again));
        $again->confirm();

        $this->assertSame(9, DB::table('transactions')->count());
        $this->assertSame(['2026-02-04', 'Courses de la semaine'], [$groceries->refresh()->booked_on->toDateString(), $groceries->label]);
        $this->assertSame(['CB SUPERMARCHE DUPONT', 'CB SUPERMARCHE DUPONT'], DB::table('import_rows')->where('transaction_id', $groceries->id)->pluck('label')->all(), 'Both imports keep the label of the bank.');
        $this->assertSame(259080, $this->balance());
    }

    public function test_invalid_lines_are_reported_and_left_out(): void
    {
        $import = $this->preview([
            ['02/02/2026', 'PRLV LOYER FEVRIER', '-700,00'],
            ['31/02/2026', 'DATE IMPOSSIBLE', '-10,00'],
            ['03/02/2026', 'MONTANT ILLISIBLE', '12,345'],
            ['04/02/2026', 'MONTANT NUL', '0,00'],
        ]);

        $this->assertSame(['invalid' => 2, 'new' => 2], $this->classes($import));
        $this->assertSame([2, 3], DB::table('import_rows')->whereNotNull('error')->orderBy('position')->pluck('position')->all());
        $this->assertSame(0, DB::table('import_rows')->whereNotNull('error')->where(fn ($row) => $row->whereNotNull('amount_cents')->orWhereNotNull('booked_on'))->count(), 'No half-read value is kept.');
        $this->assertThrows(fn () => $import->decide(2, 'create'), DomainException::class);
        // Importing without them is a choice the user states (IMPORT-01): until then nothing is written.
        $this->assertSame(DomainException::class, $this->refusal(fn () => $import->confirm()));
        $this->assertSame(0, DB::table('transactions')->count());
        $import->confirm($import->state(), withoutInvalid: true);

        $this->assertSame(['created' => 2, 'invalid' => 2], $this->outcomes($import));
        $this->assertSame([['2026-02-02', -70000, 'PRLV LOYER FEVRIER'], ['2026-02-04', 0, 'MONTANT NUL']], $this->register());
        $this->assertSame(30000, $this->balance());
    }

    public function test_a_statement_with_invalid_lines_is_confirmed_only_when_importing_without_them_is_accepted_on_its_preview(): void
    {
        // The third amount has three decimals: it cannot be read, and is never rounded.
        $import = $this->preview([
            ['02/02/2026', 'PRLV LOYER FEVRIER', '-700,00'],
            ['06/02/2026', 'VIR SALAIRE EXEMPLE SA', '2 500,00'],
            ['10/02/2026', 'CB LIBRAIRIE MARTIN', '-23,505'],
        ]);
        $this->assertSame(['invalid' => 1, 'new' => 2], $this->classes($import));
        $written = fn (): array => [$import->fresh()->status, DB::table('transactions')->count(), $import->fresh()->source !== null];

        // Not accepted, with or without the mark of the preview: nothing is written.
        $this->assertSame(DomainException::class, $this->refusal(fn () => $import->confirm()));
        $this->assertSame(DomainException::class, $this->refusal(fn () => $import->confirm($import->state())));
        // Accepted without saying on which preview: a mistake of the caller, not a way round.
        $this->assertSame(\LogicException::class, $this->refusal(fn () => $import->confirm(null, true)));
        // Accepted on a preview that is not the one of the draft: refused like any stale confirmation.
        $this->assertSame(DomainException::class, $this->refusal(fn () => $import->confirm(md5('une autre prévisualisation'), true)));
        $this->assertSame(['draft', 0, true], $written());

        // Accepted on an earlier preview, the draft having changed since: refused too.
        $earlier = $import->state();
        $import->decide(1, 'skip');
        $this->assertSame(DomainException::class, $this->refusal(fn () => $import->confirm($earlier, true)));
        $this->assertSame(['draft', 0, true], $written());
        $import->decide(1, null);

        // Accepted, then the file read again elsewhere — with the very same settings, to the very same lines: another
        // reading is another preview, and what was accepted on the earlier one does not hold for it.
        $earlier = $import->state();
        $import->read($this->profile());
        $this->assertSame(['invalid' => 1, 'new' => 2], $this->classes($import));
        $this->assertNotSame($earlier, $import->state());
        $this->assertStringContainsString('a changé depuis l’affichage de cette page', (string) $this->refusalMessage(fn () => $import->confirm($earlier, true)));
        $this->assertSame(['draft', 0, true], $written());

        // Accepted, then the register changes what a line is compared with: nothing is written, the preview is to be seen again.
        $earlier = $import->state();
        $this->manual(-70000, '2026-02-02', 'PRLV LOYER FEVRIER');
        $this->assertStringContainsString('le registre de ce compte a changé', (string) $this->refusalMessage(fn () => $import->confirm($earlier, true)));
        $this->assertSame(['draft', 1, true], $written());
        $this->assertSame(['invalid' => 1, 'new' => 1, 'probable' => 1], $this->classes($import));
        // The earlier acceptance is not one for the preview as it is now.
        $this->assertSame(DomainException::class, $this->refusal(fn () => $import->confirm($earlier, true)));

        // Accepted on the preview as it is: the valid lines are written, at once; the invalid one is kept as what it is.
        $import->confirm($import->state(), true);
        // The rent, entered by hand meanwhile, is found again and not created twice; the salary is created.
        $this->assertSame(['created' => 1, 'invalid' => 1, 'matched' => 1], $this->outcomes($import));
        $this->assertSame([['2026-02-02', -70000, 'PRLV LOYER FEVRIER'], ['2026-02-06', 250000, 'VIR SALAIRE EXEMPLE SA']], $this->register());
        // 1 000,00 - 700,00 + 2 500,00 = 2 800,00.
        $this->assertSame(280000, $this->balance());
        $unread = DB::table('import_rows')->where('position', 3)->first();
        $this->assertSame([null, null, 'Montant illisible.'], [$unread->amount_cents, $unread->transaction_id, $unread->error]);

        // Cancelling it is as before: the operation it created goes, the invalid line never was one; the line entered by hand stays.
        $import->fresh()->cancel();
        // 1 000,00 - 700,00 = 300,00.
        $this->assertSame([[['2026-02-02', -70000, 'PRLV LOYER FEVRIER']], 30000], [$this->register(), $this->balance()]);
    }

    /**
     * An OFX statement of the account in euros: its operations, then what follows their list.
     */
    private static function ofx(string $operations, string $balance): string
    {
        return "OFXHEADER:100\n\n<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>EUR<BANKTRANLIST>\n".$operations."</BANKTRANLIST>\n"
            .$balance."</STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>\n";
    }

    public function test_a_statement_without_any_line_is_confirmed_as_before_when_it_gives_a_dated_balance(): void
    {
        // An OFX file that gives a balance and no operation: nothing is invalid in it, nothing is asked.
        $import = Import::start($this->courant, 'releve-vide.ofx', self::ofx('', '<LEDGERBAL><BALAMT>1000.00<DTASOF>20260228</LEDGERBAL>'));
        $this->assertSame([], $this->classes($import));

        $import->confirm($import->state());
        $stored = DB::table('imports')->first();
        $this->assertSame(['confirmed', 100000, '2026-02-28'], [$stored->status, $stored->statement_balance_cents, $stored->statement_balance_on]);
        $this->assertSame([[], 100000], [$this->register(), $this->balance()]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function balancesThatCannotBeUsed(): array
    {
        return [
            'no balance' => [''],
            'an amount that cannot be read' => ['<LEDGERBAL><BALAMT>1,000.00<DTASOF>20260228</LEDGERBAL>'],
            'three decimals' => ['<LEDGERBAL><BALAMT>1000.005<DTASOF>20260228</LEDGERBAL>'],
            'no amount' => ['<LEDGERBAL><DTASOF>20260228</LEDGERBAL>'],
            'no day' => ['<LEDGERBAL><BALAMT>1000.00</LEDGERBAL>'],
            'a day that does not exist' => ['<LEDGERBAL><BALAMT>1000.00<DTASOF>20260231</LEDGERBAL>'],
            'the available balance only' => ['<AVAILBAL><BALAMT>1000.00<DTASOF>20260228</AVAILBAL>'],
        ];
    }

    #[DataProvider('balancesThatCannotBeUsed')]
    public function test_a_statement_with_neither_a_line_nor_a_dated_balance_is_refused(string $balance): void
    {
        // Nothing to import and nothing to compare: refused when read, as a whole. No draft is kept, so nothing can be confirmed.
        $attempt = fn () => Import::start($this->courant, 'releve-sans-rien.ofx', self::ofx('', $balance));
        $this->assertSame(
            [UnreadableStatement::class, 'Ce relevé ne contient ni opération ni solde daté : il n’y a rien à importer.'],
            [$this->refusal($attempt), $this->refusalMessage($attempt)],
        );
        $this->assertSame([0, 0, 0], [DB::table('imports')->count(), DB::table('import_rows')->count(), DB::table('transactions')->count()]);

        // The same balance is no reason to refuse a statement that has an operation: read and confirmed as before, without a balance.
        $import = Import::start($this->courant, 'releve.ofx', self::ofx("<STMTTRN><DTPOSTED>20260210<TRNAMT>-12.00<FITID>OP-1<NAME>CB LIBRAIRIE MARTIN</STMTTRN>\n", $balance));
        $this->assertSame(['new' => 1], $this->classes($import));
        $import->confirm($import->state());
        $stored = DB::table('imports')->first();
        $this->assertSame(['confirmed', null, null], [$stored->status, $stored->statement_balance_cents, $stored->statement_balance_on]);
        // 1 000,00 - 12,00 = 988,00.
        $this->assertSame([[['2026-02-10', -1200, 'CB LIBRAIRIE MARTIN']], 98800], [$this->register(), $this->balance()]);
    }

    public function test_a_dated_balance_does_not_make_a_statement_without_any_valid_line_confirmable(): void
    {
        // One operation, whose amount cannot be read, and a balance with its day: every line is invalid, and the balance changes nothing to it.
        $import = Import::start($this->courant, 'releve-illisible.ofx', self::ofx(
            "<STMTTRN><DTPOSTED>20260210<TRNAMT>-12.005<FITID>OP-1<NAME>CB LIBRAIRIE MARTIN</STMTTRN>\n",
            '<LEDGERBAL><BALAMT>1000.00<DTASOF>20260228</LEDGERBAL>',
        ));
        $this->assertSame(['invalid' => 1], $this->classes($import));
        $this->assertSame(100000, $import->statement_balance_cents);

        foreach ([fn () => $import->confirm(), fn () => $import->confirm($import->state()), fn () => $import->confirm($import->state(), true)] as $attempt) {
            $this->assertSame('Aucune ligne de ce relevé ne peut être importée : il n’y a rien à confirmer.', $this->refusalMessage($attempt));
        }
        $this->assertSame(['draft', 0, 100000], [$import->fresh()->status, DB::table('transactions')->count(), $this->balance()]);
    }

    public function test_a_statement_without_any_valid_line_is_never_confirmed(): void
    {
        // A dot where the profile says a comma, and a day that does not exist.
        $import = $this->preview([['02/02/2026', 'PRLV LOYER FEVRIER', '-700.00'], ['31/02/2026', 'JOUR INEXISTANT', '-1,00']]);
        $this->assertSame(['invalid' => 2], $this->classes($import));

        $this->assertSame(DomainException::class, $this->refusal(fn () => $import->confirm()));
        $this->assertSame(DomainException::class, $this->refusal(fn () => $import->confirm($import->state(), true)));
        // Still a draft, with its file: it can be read otherwise, or abandoned.
        $this->assertSame(['draft', 0], [$import->fresh()->status, DB::table('transactions')->count()]);
        $this->assertNotNull($import->fresh()->source);
        $this->assertSame(100000, $this->balance());
    }

    public function test_accepting_to_import_without_invalid_lines_changes_nothing_for_a_statement_that_has_none(): void
    {
        $import = $this->preview(self::FEBRUARY);
        $import->confirm($import->state(), true);

        $this->assertSame(['created' => 9], $this->outcomes($import));
        // 1 000,00 + 2 512,00 - 921,20 = 2 590,80.
        $this->assertSame(100000 + self::FEBRUARY_INCOME + self::FEBRUARY_EXPENSE, $this->balance());
        $this->assertSame(259080, $this->balance());
    }

    public function test_a_preview_that_is_no_longer_true_is_not_confirmed(): void
    {
        // Two previews of the same statement, made before either is confirmed: both say "nine new lines".
        $first = $this->preview(self::FEBRUARY);
        $second = $this->preview(self::FEBRUARY);
        $this->assertSame(['new' => 9], $this->classes($second));

        $first->confirm();
        $this->assertSame(DomainException::class, $this->refusal(fn () => $second->confirm()));
        $this->assertSame(9, DB::table('transactions')->count(), 'The second confirmation wrote nothing.');
        $this->assertSame('draft', DB::table('imports')->where('id', $second->id)->value('status'));
        // The refusal refreshed the preview: the user sees nine matches, and may confirm that.
        $this->assertSame(['probable' => 9], $this->classes($second));
        $second->confirm();
        $this->assertSame(9, DB::table('transactions')->count());

        // Confirming twice, or coming back to a confirmed import, does nothing.
        foreach ([fn () => $first->confirm(), fn () => $second->confirm(), fn () => $first->read($this->profile()), fn () => $first->decide(1, 'skip'), fn () => $first->abandon()] as $attempt) {
            $this->assertSame(DomainException::class, $this->refusal($attempt));
        }
        $this->assertSame(9, DB::table('transactions')->count());
        $this->assertSame(259080, $this->balance());
    }

    public function test_a_failure_during_confirmation_leaves_nothing(): void
    {
        $import = $this->preview(self::FEBRUARY);
        // The database refuses the history of one line, after the lines themselves were written: the whole
        // import is given up, and can be confirmed later. (The trigger lives in the transaction of this test.)
        DB::unprepared(<<<'SQL'
            create function fail_on_the_salary() returns trigger as $$
            begin
                if new.amount_cents = 250000 then raise exception 'simulated failure'; end if;
                return new;
            end $$ language plpgsql;
            create trigger fail_on_the_salary before insert on transaction_versions for each row execute function fail_on_the_salary();
            SQL);

        $this->assertSame(QueryException::class, $this->refusal(fn () => $import->confirm()));
        $this->assertSame(0, DB::table('transactions')->count());
        $this->assertSame(0, DB::table('transaction_versions')->count());
        $this->assertSame(['draft', 0], [DB::table('imports')->value('status'), DB::table('import_rows')->whereNotNull('outcome')->count()]);
        $this->assertNotNull(DB::table('imports')->value('source'));

        DB::unprepared('drop trigger fail_on_the_salary on transaction_versions');
        $import->confirm();
        $this->assertSame([9, 9], [DB::table('transactions')->count(), DB::table('transaction_versions')->count()]);
    }

    public function test_a_statement_of_the_largest_size_accepted_is_confirmed_and_cancelled(): void
    {
        // 20 000 lines, the limit: line n is an expense of n cents, the n-th day counted from 2020-01-01 modulo 2 000.
        $lines = ['Date;Libellé;Montant'];
        $day = CarbonImmutable::parse('2020-01-01');
        for ($n = 1; $n <= CsvReader::MAX_LINES; $n++) {
            $lines[] = $day->addDays($n % 2000)->format('d/m/Y').';OPERATION '.$n.';-'.intdiv($n, 100).','.str_pad((string) ($n % 100), 2, '0', STR_PAD_LEFT);
        }
        $this->courant->forceFill(['opening_balance_on' => '2019-12-31'])->save();

        $import = Import::start($this->courant, 'vingt-mille.csv', implode("\n", $lines)."\n");
        $import->read(new CsvProfile(
            delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: '',
            dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant',
        ));
        $this->assertSame(['new' => 20000], $this->classes($import));
        $import->confirm();

        // 1 + 2 + … + 20 000 = 20 000 × 20 001 / 2 = 200 010 000 cents.
        $this->assertSame([20000, 20000, 100000 - 200010000], [DB::table('transactions')->count(), DB::table('transaction_versions')->count(), $this->balance()]);
        $this->assertSame(20000, DB::table('import_rows')->where('outcome', 'created')->distinct()->count('transaction_id'));

        // The same statement again finds every line, and cancelling the first import removes none of them
        // (the second one justifies them); cancelling both empties the register.
        $again = $this->preview([['02/01/2020', 'OPERATION 1', '-0,01']]);
        $this->assertSame(['probable' => 1], $this->classes($again));
        $again->abandon();
        $import->cancel();
        $this->assertSame([0, 100000, 40000], [DB::table('transactions')->whereNull('deleted_at')->count(), $this->balance(), DB::table('transaction_versions')->count()]);
    }

    public function test_lines_written_in_bulk_are_stored_exactly_like_lines_saved_one_by_one(): void
    {
        $one = new Transaction(['amount_cents' => -4590, 'booked_on' => '2026-02-03', 'label' => 'CB SUPERMARCHE DUPONT']);
        $one->account_id = $this->courant->id;
        $one->save();
        [$many] = Transaction::recordMany($this->courant, [['amount_cents' => -4590, 'booked_on' => '2026-02-03', 'label' => 'CB SUPERMARCHE DUPONT']]);

        $stored = fn (string $table, string $key, string $id) => collect((array) DB::table($table)->where($key, $id)->first())
            ->except(['id', 'transaction_id', 'created_at', 'updated_at'])->all();
        $this->assertSame($stored('transactions', 'id', $one->id), $stored('transactions', 'id', $many));
        $this->assertSame($stored('transaction_versions', 'transaction_id', $one->id), $stored('transaction_versions', 'transaction_id', $many));
        $this->assertSame(['created', $this->alice->id], [DB::table('transaction_versions')->where('transaction_id', $many)->value('action'), DB::table('transaction_versions')->where('transaction_id', $many)->value('user_id')]);

        // Removed in bulk like one by one: a version each, by the same author, and a hypothesis that held one is dropped.
        $other = $this->manual(4590, '2026-02-03', 'Remboursement', $this->livret);
        Transfer::link(Transaction::query()->findOrFail($many), $other, confirmed: false);
        $one->delete();
        Transaction::removeMany([$many]);
        $this->assertSame(collect($stored('transactions', 'id', $one->id))->except('deleted_at')->all(), collect($stored('transactions', 'id', $many))->except('deleted_at')->all());
        $this->assertNotNull(DB::table('transactions')->where('id', $many)->value('deleted_at'));
        $this->assertSame(['created', 'deleted'], DB::table('transaction_versions')->where('transaction_id', $many)->orderBy('id')->pluck('action')->all());
        $this->assertSame(0, DB::table('transfers')->count(), 'The hypothesis is gone, as when a line is deleted.');
        // An archived account takes no line in bulk either, and a confirmed transfer keeps its lines.
        $kept = Transaction::recordMany($this->courant, [['amount_cents' => -100, 'booked_on' => '2026-02-04', 'label' => 'X']])[0];
        Transfer::link(Transaction::query()->findOrFail($kept), $this->manual(100, '2026-02-04', 'Y', $this->livret), confirmed: true);
        $this->assertSame(DomainException::class, $this->refusal(fn () => Transaction::removeMany([$kept])));
        $this->courant->forceFill(['archived_at' => now()])->save();
        $this->assertSame(DomainException::class, $this->refusal(fn () => Transaction::recordMany($this->courant, [['amount_cents' => -100, 'booked_on' => '2026-02-04', 'label' => 'X']])));
    }

    public function test_cancelling_an_import_removes_only_what_it_created_and_nobody_touched(): void
    {
        $rent = $this->manual(-70000, '2026-02-01', 'Loyer');
        $first = $this->preview(self::FEBRUARY);
        $first->confirm();   // matches the rent, creates eight lines
        $ids = fn (string $label) => DB::table('transactions')->where('label', $label)->orderBy('id')->pluck('id')->all();

        // Corrected by hand afterwards.
        Transaction::query()->findOrFail($ids('CB LIBRAIRIE MARTIN')[0])->update(['label' => 'Livres pour l’école']);
        // Half of a confirmed transfer.
        $sent = $this->manual(-250000, '2026-02-06', 'Envoyé vers le compte courant', $this->livret);
        Transfer::link(Transaction::query()->findOrFail($ids('VIR SALAIRE EXEMPLE SA')[0]), $sent, confirmed: true);
        // Removed by the user since.
        Transaction::query()->findOrFail($ids('PRLV ELECTRICITE')[0])->delete();
        // Found again by a later statement.
        $later = $this->preview([['20/02/2026', 'REMBOURSEMENT TROP PERCU', '12,00']]);
        $later->confirm();

        $fate = $first->cancellation();
        $this->assertSame(
            ['remove' => 4, 'corrected' => 1, 'transfer' => 1, 'shared' => 1, 'already_removed' => 1, 'untouched' => 1],
            array_map(fn (array|int $part) => is_array($part) ? count($part) : $part, $fate),
        );
        // Nine in the current account less the electricity, and the line of the savings account.
        $this->assertSame(9, DB::table('transactions')->whereNull('deleted_at')->count(), 'Looking at the consequences changes nothing.');

        $first->cancel();

        // Left: the manual rent, the corrected books, the transfer line, the refund the later import found.
        $this->assertSame(
            [['2026-02-01', -70000, 'Loyer'], ['2026-02-06', 250000, 'VIR SALAIRE EXEMPLE SA'], ['2026-02-10', -2350, 'Livres pour l’école'], ['2026-02-20', 1200, 'REMBOURSEMENT TROP PERCU']],
            $this->register(),
        );
        $this->assertSame($rent->id, DB::table('transactions')->where('label', 'Loyer')->value('id'));
        $stored = DB::table('imports')->where('id', $first->id)->first();
        $this->assertSame(['cancelled', $this->alice->id], [$stored->status, $stored->cancelled_by]);
        // The four removed lines are in the removed operations, each with its history, and can come back.
        $this->assertSame(4, DB::table('transaction_versions')->where('action', 'deleted')->where('user_id', $this->alice->id)->whereIn('transaction_id', $fate['remove'])->count());
        Transaction::onlyTrashed()->findOrFail($fate['remove'][0])->restore();
        $this->assertSame(5, DB::table('transactions')->where('account_id', $this->courant->id)->whereNull('deleted_at')->count());

        // Cancelled once: a second cancellation is refused and removes nothing more.
        $this->assertSame(DomainException::class, $this->refusal(fn () => $first->cancel()));
        $this->assertSame(5, DB::table('transactions')->where('account_id', $this->courant->id)->whereNull('deleted_at')->count());
    }

    public function test_a_cancelled_import_no_longer_counts_and_its_statement_can_be_imported_again(): void
    {
        $first = $this->preview(self::FEBRUARY);
        $first->confirm();
        $first->cancel();
        $this->assertSame([], $this->register());
        $this->assertSame(100000, $this->balance());

        $again = $this->preview(self::FEBRUARY);
        $this->assertSame(['new' => 9], $this->classes($again), 'Neither a duplicate nor a removed line: the import was cancelled as a whole.');
        $again->confirm();
        $this->assertSame(9, DB::table('transactions')->whereNull('deleted_at')->count());
        $this->assertSame(259080, $this->balance());
    }

    public function test_imports_drafts_and_profiles_stay_within_the_reach_of_their_account(): void
    {
        $private = $this->preview(self::FEBRUARY);
        $private->confirm();
        $draftOnJoint = $this->preview([['02/02/2026', 'PRLV ASSURANCE HABITATION', '-30,00']], $this->joint);
        $confirmedOnJoint = $this->preview([['03/02/2026', 'CB BOULANGERIE', '-4,20']], $this->joint);
        $confirmedOnJoint->confirm();
        DB::table('import_profiles')->insert(['user_id' => $this->alice->id, 'name' => 'Ma banque', 'settings' => json_encode($this->profile()->toArray()), 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->bob);
        // Bob sees the confirmed import of the joint account, and nothing else: neither the import of
        // Alice's private account, nor her draft, nor her profiles, nor any of their lines.
        $this->assertSame([$confirmedOnJoint->id], Import::query()->pluck('id')->all());
        $this->assertSame([$confirmedOnJoint->id], ImportRow::query()->pluck('import_id')->all());
        $this->assertSame(0, ImportProfile::query()->count());
        foreach ([$private, $draftOnJoint] as $hidden) {
            $this->assertNull(Import::query()->find($hidden->id));
        }
        // Whatever he tries on what he does not see is refused the same way, and changes nothing.
        $attempts = [
            fn () => $draftOnJoint->confirm(), fn () => $draftOnJoint->decide(1, 'skip'), fn () => $draftOnJoint->abandon(),
            fn () => $draftOnJoint->read($this->profile()), fn () => $private->cancel(),
        ];
        foreach ($attempts as $attempt) {
            $this->assertSame(DomainException::class, $this->refusal($attempt));
        }
        $this->assertSame(AuthorizationException::class, $this->refusal(fn () => Import::start($this->courant, 'x.csv', $this->csv(self::FEBRUARY))));
        $this->assertSame(['draft', 'confirmed'], [DB::table('imports')->where('id', $draftOnJoint->id)->value('status'), DB::table('imports')->where('id', $private->id)->value('status')]);
        $this->assertSame(10, DB::table('transactions')->whereNull('deleted_at')->count());

        // His own statement of the joint account is compared with the lines of the joint account only.
        $his = Import::start($this->joint, 'joint.csv', $this->csv([['03/02/2026', 'CB BOULANGERIE', '-4,20'], ['02/02/2026', 'PRLV LOYER FEVRIER', '-700,00']]));
        $his->read($this->profile());
        $this->assertSame(['new' => 1, 'probable' => 1], $this->classes($his));
        // He may cancel an import of the joint account, made by Alice: it is part of the history of the account.
        $confirmedOnJoint->cancel();
        $this->assertSame([$this->bob->id, 0], [DB::table('imports')->where('id', $confirmedOnJoint->id)->value('cancelled_by'), DB::table('transactions')->where('account_id', $this->joint->id)->whereNull('deleted_at')->count()]);
    }

    public function test_an_archived_account_takes_no_import(): void
    {
        $draft = $this->preview(self::FEBRUARY);
        $this->courant->forceFill(['archived_at' => now()])->save();

        $this->assertSame(DomainException::class, $this->refusal(fn () => $draft->confirm()));
        $this->assertSame(DomainException::class, $this->refusal(fn () => Import::start($this->courant->refresh(), 'x.csv', $this->csv(self::FEBRUARY))));
        $this->assertSame(0, DB::table('transactions')->count());
    }

    public function test_files_that_are_not_statements_are_refused(): void
    {
        $this->assertSame(UnreadableStatement::class, $this->refusal(fn () => Import::start($this->courant, 'vide.csv', '')));
        $this->assertSame(UnreadableStatement::class, $this->refusal(fn () => Import::start($this->courant, 'gros.csv', str_repeat("01/01/2026;x;1,00\n", 300000))));
        $this->assertSame(UnreadableStatement::class, $this->refusal(fn () => Import::start($this->courant, 'image.csv', "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00")));
        $this->assertSame(UnreadableStatement::class, $this->refusal(fn () => Import::start($this->courant, 'releve.ofx', "OFXHEADER:100\n<OFX><BANKMSGSRSV1></BANKMSGSRSV1></OFX>")));
        $this->assertSame(0, DB::table('imports')->count(), 'A refused file leaves no draft behind.');

        // A name coming from the browser is kept as a name, nothing more.
        $import = Import::start($this->courant, '..\\..\\C:\\Mes relevés/février "2026".csv', $this->csv(self::FEBRUARY));
        $this->assertSame('février "2026".csv', $import->filename);
    }

    public function test_an_ofx_statement_is_read_at_once_with_its_references_and_its_balance(): void
    {
        $ofx = <<<'OFX'
            OFXHEADER:100
            DATA:OFXSGML
            VERSION:102
            CHARSET:1252

            <OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>EUR
            <BANKTRANLIST>
            <STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20260203<TRNAMT>-45.90<FITID>2026020300001<NAME>CB SUPERMARCHE DUPONT</STMTTRN>
            <STMTTRN><TRNTYPE>CREDIT<DTPOSTED>20260206120000<TRNAMT>2500.00<FITID>2026020600001<NAME>VIR SALAIRE EXEMPLE SA</STMTTRN>
            <STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20260205<TRNAMT>-1.20<FITID>2026020500001<NAME>CB CAFE DE LA GARE</STMTTRN>
            <STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20260205<TRNAMT>-1.20<FITID>2026020500002<NAME>CB CAFE DE LA GARE</STMTTRN>
            </BANKTRANLIST>
            <LEDGERBAL><BALAMT>3451.70<DTASOF>20260206</LEDGERBAL>
            </STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>
            OFX;

        $import = Import::start($this->courant, 'releve.ofx', $ofx);
        $this->assertSame(['ofx', ['new' => 4]], [$import->format, $this->classes($import)]);
        $import->confirm();
        // 1 000,00 - 45,90 + 2 500,00 - 1,20 - 1,20 = 3 451,70: what the statement says too.
        $this->assertSame(345170, $this->courant->balanceOn(CarbonImmutable::parse('2026-02-06')));
        $stored = DB::table('imports')->first();
        $this->assertSame([345170, '2026-02-06'], [$stored->statement_balance_cents, $stored->statement_balance_on]);

        // The same file again: four certain duplicates, by reference.
        $again = Import::start($this->courant, 'releve.ofx', $ofx);
        $this->assertSame(['certain' => 4], $this->classes($again));
        $again->confirm();
        $this->assertSame(4, DB::table('transactions')->count());

        // A balance read in a statement is only ever compared: no adjustment, and the opening balance stays.
        $this->assertSame(0, DB::table('transactions')->where('kind', 'adjustment')->count());
        $this->assertSame([100000, '2026-01-01'], [$this->courant->refresh()->opening_balance_cents, $this->courant->opening_balance_on->toDateString()]);
    }

    public function test_two_lines_that_may_be_one_transfer_become_a_suspected_transfer_and_nothing_more(): void
    {
        $received = $this->manual(30000, '2026-02-07', 'Versement reçu', $this->livret);        // two days after the bank debits it
        $this->manual(4590, '2026-02-03', 'Remboursement courses', $this->livret);              // the opposite of the groceries…
        $this->manual(4590, '2026-02-04', 'Autre remboursement', $this->joint);                 // …twice: nobody can tell
        $this->actingAs($this->bob);
        $this->manual(70000, '2026-02-02', 'Loyer reçu', $this->bobPrivate);                    // the opposite of the rent, where Alice sees nothing
        $this->actingAs($this->alice);

        $import = $this->preview([...self::FEBRUARY, ['05/02/2026', 'VIR VERS LIVRET', '-300,00']]);
        $import->confirm();

        // One suspected transfer, of Alice, between her two lines of 300,00: not the groceries, not the rent.
        $transfers = DB::table('transfers')->get();
        $this->assertSame([[$this->alice->id, null]], $transfers->map(fn (object $t) => [$t->created_by, $t->confirmed_at])->all());
        $sent = DB::table('transactions')->where('label', 'VIR VERS LIVRET')->value('id');
        $this->assertEqualsCanonicalizing([$sent, $received->id], DB::table('transactions')->where('transfer_id', $transfers[0]->id)->pluck('id')->all());
        // Suspected only: both lines still count as an expense and an income (R-06).
        // Expense: -921,20 - 300,00 ; income: 2 512,00 + 300,00 + 45,90 + 45,90.
        $this->assertSame(['income' => 251200 + 30000 + 9180, 'expense' => -92120 - 30000, 'funds_in' => 0, 'funds_out' => 0, 'adjustments' => 0], $this->flows());
        $this->assertSame(70000 + 4590, $this->flows($this->bob)['income'], 'Bob sees his own line and the joint one, as before.');

        // Alice confirms: the two lines stop counting. She could as well have said it is not a transfer.
        Transfer::query()->findOrFail($transfers[0]->id)->confirm();
        $this->assertSame(['income' => 251200 + 9180, 'expense' => -92120, 'funds_in' => 0, 'funds_out' => 0, 'adjustments' => 0], $this->flows());
    }

    /**
     * @return string|null the message of what the attempt threw
     */
    private function refusalMessage(callable $attempt): ?string
    {
        try {
            $attempt();
        } catch (\Throwable $refusal) {
            return $refusal->getMessage();
        }

        return null;
    }

    /**
     * @return class-string|null the class of what the attempt threw
     */
    private function refusal(callable $attempt): ?string
    {
        try {
            $attempt();
        } catch (\Throwable $refusal) {
            return $refusal::class;
        }

        return null;
    }
}
