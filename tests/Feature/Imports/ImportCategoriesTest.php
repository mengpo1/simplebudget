<?php

namespace Tests\Feature\Imports;

use App\Imports\CsvProfile;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Import;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Categories and imported statements together (docs/FINANCE.md R-15, R-18): what an import creates
 * is categorised by the rules, what a person chose is never overwritten — not by importing the same
 * statement again —, and later statements follow these choices. Synthetic statements only.
 */
class ImportCategoriesTest extends TestCase
{
    use RefreshDatabase;

    private Household $household;

    private User $alice;

    private User $bob;

    private Account $courant;

    private Account $joint;

    /** Seven operations of February 2026; the two coffees of the 5th are strictly identical. */
    private const FEBRUARY = [
        ['03/02/2026', 'CB SUPERMARCHE DUPONT', '-45,90'],
        ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20'],
        ['05/02/2026', 'CB CAFE DE LA GARE', '-1,20'],
        ['06/02/2026', 'VIR SALAIRE EXEMPLE SA', '2 500,00'],
        ['12/02/2026', 'PRLV ELECTRICITE', '-61,37'],
        ['20/02/2026', 'REMBOURSEMENT TROP PERCU', '12,00'],
        ['27/02/2026', 'CB SUPERMARCHE DUPONT', '-88,03'],
    ];

    private const MARCH = [
        ['03/03/2026', 'CB SUPERMARCHE DUPONT', '-52,10'],
        ['04/03/2026', 'CB CAFE DE LA GARE', '-1,30'],
        ['12/03/2026', 'PRLV ELECTRICITE', '-58,00'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create();
        $this->bob = User::factory()->inHousehold($this->household)->create();
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create();
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2026-01-01')->create();
        $this->actingAs($this->alice);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $operations  date, label, amount
     */
    private function import(array $operations, ?Account $account = null, string $name = 'releve.csv'): Import
    {
        $lines = ['Date;Libellé;Montant'];
        foreach ($operations as $operation) {
            $lines[] = implode(';', $operation);
        }
        $import = Import::start($account ?? $this->courant, $name, implode("\r\n", $lines)."\r\n");
        $import->read(new CsvProfile(
            delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ',
            dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant', referenceColumn: null, referenceIsUnique: false,
        ));
        $import->confirm();

        return $import;
    }

    private function common(string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', $code)->sole();
    }

    /**
     * @return list<array{0: string, 1: int, 2: ?string, 3: ?string}> day, amount, code of the category and its source, for the live lines of an account
     */
    private function categorised(?Account $account = null): array
    {
        return DB::table('transactions')->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->where('transactions.account_id', ($account ?? $this->courant)->id)->whereNull('transactions.deleted_at')
            ->orderBy('transactions.booked_on')->orderBy('transactions.amount_cents')->orderBy('transactions.id')
            ->get(['transactions.booked_on', 'transactions.amount_cents', 'categories.code', 'transactions.category_source'])
            ->map(fn (object $line) => [$line->booked_on, $line->amount_cents, $line->code, $line->category_source])->all();
    }

    public function test_an_import_categorises_what_it_creates_and_never_what_a_person_chose(): void
    {
        $this->import(self::FEBRUARY);

        // The dictionary places what it knows, in the direction of the money; a café and a refund it cannot place stay without category.
        $this->assertSame([
            ['2026-02-03', -4590, 'food.groceries', 'dictionary'],
            ['2026-02-05', -120, null, null],
            ['2026-02-05', -120, null, null],
            ['2026-02-06', 250000, 'work.salary', 'dictionary'],
            ['2026-02-12', -6137, 'housing.energy', 'dictionary'],
            ['2026-02-20', 1200, null, null],
            ['2026-02-27', -8803, 'food.groceries', 'dictionary'],
        ], $this->categorised());

        // Alice corrects two lines by hand; those of the same label nobody chose follow.
        Transaction::query()->where('amount_cents', -4590)->sole()->categorise($this->common('shopping.gifts'));
        Transaction::query()->where('amount_cents', -120)->orderBy('id')->firstOrFail()->categorise($this->common('food.restaurants'));
        $corrected = [
            ['2026-02-03', -4590, 'shopping.gifts', 'manual'],
            ['2026-02-05', -120, 'food.restaurants', 'learned'],
            ['2026-02-05', -120, 'food.restaurants', 'manual'],
            ['2026-02-06', 250000, 'work.salary', 'dictionary'],
            ['2026-02-12', -6137, 'housing.energy', 'dictionary'],
            ['2026-02-20', 1200, null, null],
            ['2026-02-27', -8803, 'shopping.gifts', 'learned'],
        ];
        $sorted = fn (array $lines) => collect($lines)->sort()->values()->all();
        $this->assertSame($sorted($corrected), $sorted($this->categorised()));
        $versions = DB::table('transaction_versions')->count();

        // The same statement again: every line is found, nothing is created, no category moves, no version is written.
        $this->import(self::FEBRUARY, name: 'releve-bis.csv');
        $this->assertSame(7, DB::table('transactions')->count());
        $this->assertSame($sorted($corrected), $sorted($this->categorised()));
        $this->assertSame($versions, DB::table('transaction_versions')->count());

        // The next statement follows the choices made by hand before the dictionary: the supermarket is "gifts" here.
        $march = $this->import(self::MARCH, name: 'mars.csv');
        $this->assertSame([
            ['2026-03-03', -5210, 'shopping.gifts', 'learned'],
            ['2026-03-04', -130, 'food.restaurants', 'learned'],
            ['2026-03-12', -5800, 'housing.energy', 'dictionary'],
        ], array_values(array_filter($this->categorised(), fn (array $line) => $line[0] >= '2026-03-01')));

        // Cancelling that import removes its lines and leaves every choice as it was.
        $march->cancel();
        $this->assertSame($sorted($corrected), $sorted($this->categorised()));

        // Giving a choice back to the rules returns the line, and those that followed it, to the dictionary.
        Transaction::query()->where('amount_cents', -4590)->sole()->categorise(null);
        $this->assertSame([['2026-02-03', -4590, 'food.groceries', 'dictionary'], ['2026-02-27', -8803, 'food.groceries', 'dictionary']],
            array_values(array_filter($this->categorised(), fn (array $line) => in_array($line[1], [-4590, -8803], true))));
    }

    public function test_what_was_chosen_on_a_private_account_does_not_reach_a_statement_of_the_joint_account(): void
    {
        $this->import(self::FEBRUARY);
        Transaction::query()->where('amount_cents', -120)->get()->each->categorise($this->common('food.restaurants'));

        // Bob imports the same café on the joint account: Alice's private choice teaches nothing there.
        $this->actingAs($this->bob);
        $this->import([['04/03/2026', 'CB CAFE DE LA GARE', '-1,30'], ['05/03/2026', 'CB SUPERMARCHE DUPONT', '-20,00']], $this->joint);
        $this->assertSame([['2026-03-04', -130, null, null], ['2026-03-05', -2000, 'food.groceries', 'dictionary']], $this->categorised($this->joint));

        // A choice made on the joint account teaches the joint account, and Alice's private lines keep hers.
        Transaction::query()->where('amount_cents', -130)->sole()->categorise($this->common('leisure.outings'));
        $this->import([['11/03/2026', 'CB CAFE DE LA GARE', '-1,40']], $this->joint, 'suite.csv');
        $this->assertSame(['2026-03-11', -140, 'leisure.outings', 'learned'], $this->categorised($this->joint)[2]);
        $this->assertSame(['food.restaurants', 'food.restaurants'], array_column(array_filter($this->categorised(), fn (array $line) => $line[1] === -120), 2));
    }
}
