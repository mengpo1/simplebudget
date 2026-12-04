<?php

namespace Tests\Feature\Exports;

use App\Enums\TransactionKind;
use App\Livewire\Transactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Which lines a file of the register holds (REQ-24, DF-033): those the filters of the page list —
 * every page of them, in its order —, or those that were ticked.
 *
 * One synthetic person, read on 15 June 2026. For each filter, the lines expected are named by hand
 * from what was written below; the page is then asked the same thing, and lists the same lines.
 */
class RegisterExportLinesTest extends TestCase
{
    use ReadsExports, RefreshDatabase;

    private User $zoe;

    private Account $checking;

    private Account $savings;

    /** @var array<string, string> the identifier of each line, by the name it has in this test */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));

        $this->zoe = User::factory()->create(['name' => 'Zoé Test']);
        $this->actingAs($this->zoe);
        $this->checking = Account::factory()->ownedBy($this->zoe)->create(['name' => 'Compte chèques']);
        $this->savings = Account::factory()->ownedBy($this->zoe)->create(['name' => 'Livret']);

        $this->ids['bread'] = $this->line('2026-01-05', -1250, 'Pain du matin')->id;
        $rent = $this->line('2026-02-10', -70000, 'Bail février');
        $rent->markFixed(true);
        $this->ids['rent'] = $rent->id;
        $this->ids['pay'] = $this->line('2026-03-15', 250000, 'Versement employeur')->id;
        $basket = $this->line('2026-03-20', -4210, 'Panier du samedi');
        $basket->categorise(Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('user_id', $this->zoe->id)->where('code', 'food.groceries')->sole());
        $basket->forceFill(['exceptional' => true])->save();
        $this->ids['basket'] = $basket->id;
        // 300,00 from the checking account to the savings account: two lines, internal to what the person sees.
        $legs = Transfer::between($this->checking, $this->savings, 30000, CarbonImmutable::parse('2026-04-01'), 'Vers livret')->transactions()->get();
        $this->ids['out'] = $legs->firstWhere('amount_cents', -30000)->id;
        $this->ids['in'] = $legs->firstWhere('amount_cents', 30000)->id;
        $removed = $this->line('2026-04-10', -900, 'Ligne retirée');
        $removed->delete();
        $this->ids['removed'] = $removed->id;
        // 150,00 sent to an account that is not tracked: funds leaving.
        $away = $this->line('2026-05-02', -15000, 'Vers ailleurs');
        Transfer::ofSingleLeg($away, true);
        $this->ids['away'] = $away->id;
        $adjustment = new Transaction(['amount_cents' => 777, 'booked_on' => '2026-05-20', 'label' => 'Écart constaté']);
        $adjustment->account_id = $this->checking->id;
        $adjustment->kind = TransactionKind::Adjustment;
        $adjustment->save();
        $this->ids['adjustment'] = $adjustment->id;
        // Dated after today: written while that day had come, read before it.
        $this->travelTo(CarbonImmutable::parse('2026-07-01 12:00'));
        $this->ids['later'] = $this->line('2026-06-20', -300, 'Datée plus tard')->id;
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));
    }

    private function line(string $on, int $cents, string $label, ?Account $account = null): Transaction
    {
        return Transaction::factory()->on($account ?? $this->checking)->create(['booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
    }

    /**
     * The names, in this test, of the lines whose identifiers are given — in their order.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function named(array $ids): array
    {
        return array_map(fn (string $id) => (string) array_search($id, $this->ids, true), $ids);
    }

    /**
     * The lines the page lists for an address.
     *
     * @param  array<string, string>  $address
     * @return list<string>
     */
    private function listed(array $address): array
    {
        $page = Livewire::actingAs($this->zoe)->withQueryParams($address)->test(Transactions::class);

        return $this->named(collect($page->viewData('lines')->items())->map(fn (Transaction $line) => $line->id)->all());
    }

    /**
     * @return array<string, array{array<string, string>, list<string>}> the filters of an address, and the lines expected, sorted by name
     */
    public static function filters(): array
    {
        return [
            'no filter: every line that is not removed' => [[], ['adjustment', 'away', 'basket', 'bread', 'in', 'later', 'out', 'pay', 'rent']],
            'a period' => [['du' => '2026-02-01', 'au' => '2026-03-31'], ['basket', 'pay', 'rent']],
            'from a day on' => [['du' => '2026-05-02'], ['adjustment', 'away', 'later']],
            'at least 700,00, whatever the sign' => [['min' => '700'], ['pay', 'rent']],
            'at most 12,50, whatever the sign' => [['max' => '12,50'], ['adjustment', 'bread', 'later']],
            'between two amounts' => [['min' => '42,10', 'max' => '300,00'], ['away', 'basket', 'in', 'out']],
            'expenses: none dated after today' => [['type' => 'expense'], ['basket', 'bread', 'rent']],
            'income' => [['type' => 'income'], ['pay']],
            'lines of confirmed transfers' => [['type' => 'transfer'], ['away', 'in', 'out']],
            'funds leaving what the person sees' => [['type' => 'funds_out'], ['away']],
            'funds entering what the person sees' => [['type' => 'funds_in'], []],
            'adjustments' => [['type' => 'adjustment'], ['adjustment']],
            'removed lines' => [['type' => 'deleted'], ['removed']],
            'without category' => [['categorie' => 'none'], ['bread', 'pay', 'rent']],
            'fixed charges' => [['fixe' => '1'], ['rent']],
            'exceptional expenses' => [['exceptionnelle' => '1'], ['basket']],
            'dated after today' => [['futur' => '1'], ['later']],
            'dated after today, among what counts: nothing' => [['futur' => '1', 'type' => 'expense'], []],
            'a text of the label, whatever the case' => [['q' => 'VERS'], ['away', 'in', 'out', 'pay']],
            'a text with a character that means something to the database' => [['q' => '%'], []],
            'one label' => [['libelle' => 'PANIER DU SAMEDI'], ['basket']],
            'filters together' => [['type' => 'expense', 'max' => '50', 'du' => '2026-01-01', 'au' => '2026-03-31', 'q' => 'du'], ['basket', 'bread']],
            'a split, for a person without household: nothing' => [['repartition' => 'none'], []],
            'a day that does not exist is no filter' => [['du' => '2026-02-30'], ['adjustment', 'away', 'basket', 'bread', 'in', 'later', 'out', 'pay', 'rent']],
            'a bound that is no amount is no filter' => [['min' => 'beaucoup', 'max' => '12,50'], ['adjustment', 'bread', 'later']],
            'a type nobody knows is no filter' => [['type' => 'everything'], ['adjustment', 'away', 'basket', 'bread', 'in', 'later', 'out', 'pay', 'rent']],
            'an account that is no identifier matches nothing' => [['compte' => 'tous'], []],
            'an account nobody has matches nothing' => [['compte' => '99999999-9999-4999-8999-999999999999'], []],
            'a category that is no identifier matches nothing' => [['categorie' => 'toutes'], []],
        ];
    }

    /**
     * @param  array<string, string>  $address
     * @param  list<string>  $expected
     */
    #[DataProvider('filters')]
    public function test_a_file_holds_the_lines_the_page_lists(array $address, array $expected): void
    {
        $csv = $this->named($this->csvIds($this->csvFile($this->zoe, $address)));
        $json = $this->named($this->jsonIds($this->jsonFile($this->zoe, $address)));

        $this->assertSame($expected, $this->sorted($csv));
        // Both files hold the same lines in the same order — the order of the page, which lists them all here.
        $this->assertSame($csv, $json);
        $this->assertSame($this->listed($address), $csv);
    }

    public function test_the_filters_by_account_and_category_read_identifiers(): void
    {
        $savings = ['compte' => $this->savings->id];
        $both = ['compte' => $this->checking->id.','.$this->savings->id, 'type' => 'transfer'];
        // Seen from the checking account alone, the transfer to the savings account leaves it.
        $leaving = ['compte' => $this->checking->id, 'type' => 'funds_out'];
        $entering = ['compte' => $this->savings->id, 'type' => 'funds_in'];
        $food = Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('user_id', $this->zoe->id)->where('code', 'food')->sole();

        foreach ([[$savings, ['in']], [$both, ['away', 'in', 'out']], [$leaving, ['away', 'out']], [$entering, ['in']], [['categorie' => $food->id], ['basket']]] as [$address, $expected]) {
            $csv = $this->named($this->csvIds($this->csvFile($this->zoe, $address)));
            $this->assertSame($expected, $this->sorted($csv));
            $this->assertSame($csv, $this->named($this->jsonIds($this->jsonFile($this->zoe, $address))));
            $this->assertSame($this->listed($address), $csv);
        }
    }

    public function test_a_file_follows_the_order_of_the_page(): void
    {
        // The two lines of the transfer share a day and an amount, apart from the sign: left out where that would decide.
        $this->assertSame(
            ['bread', 'rent', 'pay', 'basket', 'away', 'adjustment', 'later'],
            array_values(array_diff($this->named($this->csvIds($this->csvFile($this->zoe, ['tri' => 'date', 'sens' => 'asc']))), ['in', 'out'])),
        );
        $this->assertSame(
            ['later', 'adjustment', 'away', 'basket', 'pay', 'rent', 'bread'],
            array_values(array_diff($this->named($this->jsonIds($this->jsonFile($this->zoe))), ['in', 'out'])),
        );
        // By amount, signed: -700,00, -300,00, -150,00, -42,10, -12,50, -3,00, 7,77, 300,00, 2 500,00.
        $this->assertSame(
            ['rent', 'out', 'away', 'basket', 'bread', 'later', 'adjustment', 'in', 'pay'],
            $this->named($this->csvIds($this->csvFile($this->zoe, ['tri' => 'amount', 'sens' => 'asc']))),
        );
        $this->assertSame(
            ['pay', 'in', 'adjustment', 'later', 'bread', 'basket', 'away', 'out', 'rent'],
            $this->named($this->jsonIds($this->jsonFile($this->zoe, ['tri' => 'amount', 'sens' => 'desc']))),
        );
        // By label, as the database sorts text — and as the page lists them: "Bail février", then "Datée plus tard", first.
        $byLabel = $this->named($this->csvIds($this->csvFile($this->zoe, ['tri' => 'label', 'sens' => 'asc'])));
        $this->assertSame($this->listed(['tri' => 'label', 'sens' => 'asc']), $byLabel);
        $this->assertSame(['rent', 'later'], array_slice($byLabel, 0, 2));
        $this->assertCount(9, array_unique($byLabel));
    }

    /**
     * Ticked lines: exactly those, among the lines the person sees and that are not removed, in the
     * order of the page — whatever the filters, and whatever else came with their identifiers.
     */
    public function test_a_file_of_ticked_lines_holds_exactly_those_lines(): void
    {
        $ticked = implode(',', [$this->ids['pay'], $this->ids['bread'], $this->ids['later'], $this->ids['removed'], 'n-importe-quoi', '', $this->ids['bread']]);

        $this->assertSame(['bread', 'pay', 'later'], $this->named($this->csvIds($this->csvFile($this->zoe, ['ids' => $ticked, 'tri' => 'date', 'sens' => 'asc']))));
        $this->assertSame(['later', 'pay', 'bread'], $this->named($this->jsonIds($this->jsonFile($this->zoe, ['ids' => $ticked]))));
        // The filters of the page do not narrow what was ticked.
        $this->assertSame(['pay', 'later', 'bread'], $this->named($this->csvIds($this->csvFile($this->zoe, ['ids' => $ticked, 'type' => 'deleted', 'compte' => $this->savings->id, 'tri' => 'amount']))));

        // Nothing ticked, or a field left empty: the lines of the filters.
        $this->assertSame(['pay'], $this->named($this->csvIds($this->csvFile($this->zoe, ['ids' => '', 'type' => 'income']))));
        $this->assertSame(['pay'], $this->named($this->csvIds($this->csvFile($this->zoe, ['ids' => '   ', 'type' => 'income']))));
        // Identifiers that name no line: a file without any line, never the lines of the filters.
        $this->assertSame([], $this->csvIds($this->csvFile($this->zoe, ['ids' => 'n-importe-quoi', 'type' => 'income'])));
        $this->assertSame([], $this->jsonIds($this->jsonFile($this->zoe, ['ids' => '99999999-9999-4999-8999-999999999999'])));
    }

    /**
     * Every page of the register, and more lines than are read at once: 1 203 lines after the ten of
     * this test, the page showing fifty of them. Each line once, in the order of the page.
     */
    public function test_a_file_holds_every_page_of_the_register(): void
    {
        $lines = [];
        for ($n = 1; $n <= 1203; $n++) {
            // One a day from 1 January 2020 on, each with its own amount: 10,01, 10,02…
            $lines[] = ['booked_on' => CarbonImmutable::parse('2020-01-01')->addDays($n - 1)->toDateString(), 'amount_cents' => -1000 - $n, 'label' => 'En nombre '.$n];
        }
        Transaction::recordMany($this->savings, $lines);
        $address = ['compte' => $this->savings->id, 'au' => '2025-12-31', 'tri' => 'date', 'sens' => 'asc'];

        $csv = $this->csvFile($this->zoe, $address);
        $json = json_decode($this->jsonFile($this->zoe, $address), true, flags: JSON_THROW_ON_ERROR)['transactions'];

        $this->assertSame(1203, substr_count($csv, "\r\n") - 1);
        $this->assertCount(1203, array_unique($this->csvIds($csv)));
        $this->assertSame($this->csvIds($csv), array_column($json, 'id'));
        // The first, the lines on either side of each reading of 500, and the last: -10,01 … -22,03.
        foreach ([1 => '10,01', 500 => '15,00', 501 => '15,01', 1000 => '20,00', 1001 => '20,01', 1203 => '22,03'] as $n => $amount) {
            $this->assertSame('En nombre '.$n, $json[$n - 1]['label']);
            $this->assertSame('En nombre '.$n, $json[$n - 1]['original_label']);
            $this->assertStringContainsString(';"En nombre '.$n.'";"En nombre '.$n.'";-'.$amount.';EUR;', explode("\r\n", $csv)[$n]);
        }
        // 10,01 + 10,02 + … + 22,03 = 1 203 × 10,00 + (1 203 × 1 204 ÷ 2) cents = 12 030,00 + 7 242,06.
        $this->assertSame(-1927206, array_sum(array_column($json, 'amount_cents')));
        // The page shows fifty of them, and says how many there are.
        $page = Livewire::actingAs($this->zoe)->withQueryParams($address)->test(Transactions::class);
        $this->assertSame([50, 1203], [count($page->viewData('lines')->items()), $page->viewData('lines')->total()]);
    }
}
