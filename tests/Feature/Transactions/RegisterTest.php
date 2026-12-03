<?php

namespace Tests\Feature\Transactions;

use App\Enums\TransactionKind;
use App\Enums\TransactionNature;
use App\Finance\Flows;
use App\Livewire\Transactions;
use App\Models\Account;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The register (AD-011, AD-012; docs/FINANCE.md R-05 to R-13): entry, correction, removal and
 * restoration of lines, transfers handled as a whole, search, sorting, filters and pagination,
 * and nothing of what the reader may not see. Balances and totals are computed by hand.
 */
class RegisterTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    private Account $courant;

    private Account $livret;

    private Account $joint;

    private Account $bobPrivate;

    protected function setUp(): void
    {
        parent::setUp();

        $household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($household)->create(['name' => 'Bob Martin']);

        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create(['name' => 'Courant Alice']);
        $this->livret = Account::factory()->ownedBy($this->alice)->opening(0, '2026-01-01')->create(['name' => 'Livret Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(20000, '2026-01-01')->create(['name' => 'Compte joint']);
        $this->bobPrivate = Account::factory()->ownedBy($this->bob)->opening(5000, '2026-01-01')->create(['name' => 'Courant Bob']);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function register(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Transactions::class);
    }

    private function enter(Testable $page, string $type, string $account, string $amount, string $label, string $on = '2026-02-03', string $to = ''): Testable
    {
        return $page->set('entry.type', $type)->set('entry.on', $on)->set('entry.account', $account)->set('entry.to', $to)
            ->set('entry.amount', $amount)->set('entry.label', $label)->call('add');
    }

    private function line(Account $account, int $cents, string $on, string $label = 'Opération de test'): Transaction
    {
        return Transaction::factory()->on($account)->create(['amount_cents' => $cents, 'booked_on' => $on, 'label' => $label]);
    }

    private function balance(Account $account, string $on = '2026-12-31'): ?int
    {
        return $account->balanceOn(CarbonImmutable::parse($on));
    }

    /**
     * @return list<string>
     */
    private function labels(Testable $page): array
    {
        return collect($page->viewData('lines')->items())->pluck('label')->all();
    }

    /**
     * @return array<string, int>
     */
    private function flowsOf2026(User $reader): array
    {
        $this->actingAs($reader);

        return Flows::between(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31'));
    }

    public function test_entering_an_expense_an_income_and_a_transfer_updates_the_balances(): void
    {
        $page = $this->register($this->alice);

        $this->enter($page, 'expense', $this->courant->id, '45,90', '  Courses ')->assertHasNoErrors()->assertSee('Dépense enregistrée sur « Courant Alice ».')
            // Ready for the next line: type, date and account are kept.
            ->assertSet('entry.amount', '')->assertSet('entry.label', '')->assertSet('entry.account', $this->courant->id)->assertSet('entry.on', '2026-02-03');
        $this->enter($page, 'income', $this->courant->id, '2 500,00', 'Salaire')->assertHasNoErrors();
        $this->enter($page, 'transfer', $this->courant->id, '300', 'Épargne', '2026-02-04', $this->livret->id)->assertHasNoErrors();

        $this->assertSame(
            [['Épargne', -30000, true], ['Courses', -4590, false], ['Épargne', 30000, true], ['Salaire', 250000, false]],
            DB::table('transactions')->orderBy('amount_cents')->get()->map(fn (object $line) => [$line->label, $line->amount_cents, $line->transfer_id !== null])->all(),
        );
        // 1 000,00 - 45,90 + 2 500,00 - 300,00 = 3 154,10 ; the savings account received 300,00.
        $this->assertSame(315410, $this->balance($this->courant));
        $this->assertSame(30000, $this->balance($this->livret));
        $this->assertSame(['income' => 250000, 'expense' => -4590, 'funds_in' => 0, 'funds_out' => 0, 'adjustments' => 0], $this->flowsOf2026($this->alice));
        $this->assertSame(1, DB::table('transfers')->where('created_by', $this->alice->id)->whereNotNull('confirmed_at')->count());
    }

    public function test_invalid_entries_are_refused_and_leave_nothing(): void
    {
        $archived = Account::factory()->ownedBy($this->alice)->create();
        $archived->forceFill(['archived_at' => now()])->save();
        $page = $this->register($this->alice);

        foreach (['-5', '12,345', 'douze', ''] as $amount) {
            $this->enter($page, 'expense', $this->courant->id, $amount, 'Essai')->assertHasErrors('entry.amount');
        }
        // A transfer of nothing is not a transfer.
        $this->enter($page, 'transfer', $this->courant->id, '0', 'Essai', '2026-02-03', $this->livret->id)->assertHasErrors('entry.amount');
        // An account that is unknown, out of reach or archived gets the very same answer.
        $answers = [];
        foreach (['', (string) Str::uuid(), 'x', $this->bobPrivate->id, $archived->id] as $account) {
            $refused = $this->enter($page, 'expense', $account, '10', 'Essai')->assertHasErrors('entry.account');
            $answers[] = $refused->errors()->first('entry.account');
        }
        $this->assertCount(1, array_unique($answers));
        $this->enter($page, 'expense', $this->courant->id, '10', '')->assertHasErrors('entry.label');
        $this->enter($page, 'expense', $this->courant->id, '10', 'Essai', '03/02/2026')->assertHasErrors('entry.on');
        $this->enter($page, 'virement', $this->courant->id, '10', 'Essai')->assertHasErrors('entry.type');
        $this->enter($page, 'transfer', $this->courant->id, '10', 'Essai', '2026-02-03', $this->courant->id)->assertHasErrors('entry.to');
        $this->enter($page, 'transfer', $this->courant->id, '10', 'Essai', '2026-02-03', $this->bobPrivate->id)->assertHasErrors('entry.to');

        $this->assertSame(0, DB::table('transactions')->count());
        $this->assertSame(0, DB::table('transfers')->count());
    }

    public function test_correcting_removing_and_restoring_a_line_keeps_its_history_and_the_balances_right(): void
    {
        $page = $this->register($this->alice);
        $this->enter($page, 'expense', $this->courant->id, '45,90', 'Courses');
        $id = DB::table('transactions')->value('id');

        // Amount, date and label corrected: 1 000,00 - 54,90 = 945,10.
        $page->call('startEditing', $id)
            ->assertSet('editMode', 'line')->assertSet('edit.type', 'expense')->assertSet('edit.amount', '45,90')->assertSet('edit.on', '2026-02-03')
            ->set('edit.amount', '54,90')->set('edit.on', '2026-02-04')->set('edit.label', 'Courses du mardi')
            ->call('save')->assertHasNoErrors()->assertSet('editingId', null);
        $this->assertSame(94510, $this->balance($this->courant));

        // Moved to her other private account and turned into an income of 10,00: each balance follows.
        $page->call('startEditing', $id)->set('edit.account', $this->livret->id)->set('edit.type', 'income')->set('edit.amount', '10')->call('save')->assertHasNoErrors();
        $this->assertSame([100000, 1000], [$this->balance($this->courant), $this->balance($this->livret)]);

        // Removed: out of the register, of the balance and of the totals, but not erased.
        $page->call('remove', $id)->assertHasNoErrors();
        $this->assertSame([], $this->labels($page));
        $this->assertSame(0, $this->balance($this->livret));
        $this->assertSame(0, array_sum($this->flowsOf2026($this->alice)));
        $this->assertSame(1, DB::table('transactions')->whereNotNull('deleted_at')->count());
        $this->assertSame(['Courses du mardi'], $this->labels($this->register($this->alice, ['type' => 'deleted'])));

        // Restored: it counts again.
        $this->register($this->alice, ['type' => 'deleted'])->call('restore', $id)->assertHasNoErrors();
        $this->assertSame(1000, $this->balance($this->livret));
        $this->assertSame(['income' => 1000, 'expense' => 0, 'funds_in' => 0, 'funds_out' => 0, 'adjustments' => 0], $this->flowsOf2026($this->alice));

        // The whole story of the line, with its author each time.
        $this->assertSame([
            ['created', $this->courant->id, -4590, '2026-02-03', 'Courses'],
            ['updated', $this->courant->id, -5490, '2026-02-04', 'Courses du mardi'],
            ['updated', $this->livret->id, 1000, '2026-02-04', 'Courses du mardi'],
            ['deleted', $this->livret->id, 1000, '2026-02-04', 'Courses du mardi'],
            ['restored', $this->livret->id, 1000, '2026-02-04', 'Courses du mardi'],
        ], DB::table('transaction_versions')->where('transaction_id', $id)->orderBy('id')->get()
            ->map(fn (object $version) => [$version->action, $version->account_id, $version->amount_cents, $version->booked_on, $version->label])->all());
        $this->assertSame([$this->alice->id], DB::table('transaction_versions')->distinct()->pluck('user_id')->all());
        $this->register($this->alice)->call('startEditing', $id)
            ->assertSee('Historique')->assertSee('Création')->assertSee('Suppression')->assertSee('Restauration')->assertSee('Alice Martin');
    }

    public function test_a_transfer_is_corrected_and_removed_as_a_whole_by_its_author_only(): void
    {
        $this->enter($this->register($this->alice), 'transfer', $this->courant->id, '800', 'Alimentation', '2026-02-05', $this->joint->id)->assertHasNoErrors();
        $privateLeg = DB::table('transactions')->where('account_id', $this->courant->id)->value('id');
        $jointLeg = DB::table('transactions')->where('account_id', $this->joint->id)->value('id');
        $this->assertSame([20000, 100000], [$this->balance($this->courant), $this->balance($this->joint)]);

        // Alice corrects it from either line: both lines change together and stay one confirmed transfer.
        $this->register($this->alice)->call('startEditing', $jointLeg)->assertSet('editMode', 'transfer')->assertSet('edit.amount', '800,00')
            ->set('edit.amount', '900')->set('edit.on', '2026-02-06')->set('edit.label', 'Alimentation corrigée')
            ->call('save')->assertHasNoErrors();
        $this->assertSame(
            [[-90000, '2026-02-06', 'Alimentation corrigée'], [90000, '2026-02-06', 'Alimentation corrigée']],
            DB::table('transactions')->orderBy('amount_cents')->get()->map(fn (object $line) => [$line->amount_cents, $line->booked_on, $line->label])->all(),
        );
        $this->assertSame(1, DB::table('transfers')->whereNotNull('confirmed_at')->count());
        $this->assertSame(1, DB::table('transactions')->whereNotNull('transfer_id')->distinct()->count('transfer_id'));
        $this->assertSame([10000, 110000], [$this->balance($this->courant), $this->balance($this->joint)]);
        $this->assertSame(0, array_sum($this->flowsOf2026($this->alice)), 'Still internal for Alice.');

        // Bob sees funds received on the joint account. He may change its date and label, nothing else.
        $bob = $this->register($this->bob);
        $this->assertSame([TransactionNature::FundsIn], collect($bob->viewData('lines')->items())->map->nature()->all());
        $bob->assertSee('Entrée de fonds')->assertDontSee('Courant Alice')->assertDontSee('Supprimer');
        $bob->call('startEditing', $jointLeg)->assertSet('editMode', 'locked')
            ->set('edit.on', '2026-02-07')->set('edit.label', 'Vu par Bob')->call('save')->assertHasNoErrors();
        // When Alice then corrects the amount only, each line keeps its own date; saving without any
        // change writes nothing. The label is one for the whole transfer.
        $this->register($this->alice)->call('startEditing', $privateLeg)->set('edit.amount', '950')->call('save')->assertHasNoErrors();
        $this->assertSame(['2026-02-06', '2026-02-07'], DB::table('transactions')->orderBy('amount_cents')->pluck('booked_on')->all());
        $versions = DB::table('transaction_versions')->count();
        $this->register($this->alice)->call('startEditing', $privateLeg)->call('save')->assertHasNoErrors();
        $this->assertSame($versions, DB::table('transaction_versions')->count(), 'Nothing changed, nothing recorded.');
        $this->register($this->alice)->call('startEditing', $privateLeg)->set('edit.amount', '900')->set('edit.on', '2026-02-06')->call('save')->assertHasNoErrors();
        $this->register($this->bob)->call('startEditing', $jointLeg)->set('edit.label', 'Vu par Bob')->call('save')->assertHasNoErrors();
        // Forcing another mode from the browser changes nothing: the rules are not in the form.
        $this->register($this->bob)->call('startEditing', $jointLeg)->set('editMode', 'line')->set('edit.type', 'income')->set('edit.amount', '1')
            ->call('save')->assertHasErrors('edit.amount');
        $this->register($this->bob)->call('startEditing', $jointLeg)->set('editMode', 'transfer')->set('edit.amount', '1')->call('save')->assertNotFound();
        $this->register($this->bob)->call('remove', $jointLeg)->assertHasErrors('register');
        $this->register($this->bob)->call('startEditing', $privateLeg)->assertNotFound();
        $this->assertSame([[-90000, 'Alimentation corrigée'], [90000, 'Vu par Bob']],
            DB::table('transactions')->whereNull('deleted_at')->orderBy('amount_cents')->get()->map(fn (object $line) => [$line->amount_cents, $line->label])->all());
        $this->assertSame(2, DB::table('transactions')->whereNotNull('transfer_id')->count());

        // Alice removes the transfer: both lines go together, and the balances come back.
        $this->register($this->alice)->call('remove', $privateLeg)->assertHasNoErrors();
        $this->assertSame(1, DB::table('transfers')->whereNotNull('removed_at')->count(), 'The removed transfer stays on record.');
        $this->assertSame(2, DB::table('transactions')->whereNotNull('deleted_at')->whereNotNull('transfer_id')->count());
        $this->assertSame([100000, 20000], [$this->balance($this->courant), $this->balance($this->joint)]);
        $this->assertSame(0, array_sum($this->flowsOf2026($this->alice)));
        $this->assertSame(0, array_sum($this->flowsOf2026($this->bob)));

        // A line removed with its transfer never comes back alone, as an income nobody received:
        // Bob, who sees only one of the two lines, is refused, and nothing changes.
        $this->register($this->bob, ['type' => 'deleted'])->call('restore', $jointLeg)->assertHasErrors('register');
        $this->assertSame(2, DB::table('transactions')->whereNotNull('deleted_at')->count());
        $this->assertSame(0, array_sum($this->flowsOf2026($this->bob)));

        // Alice restores from either line: the transfer comes back whole, still certain.
        $this->register($this->alice, ['type' => 'deleted'])->call('restore', $jointLeg)->assertHasNoErrors();
        $this->assertSame(0, DB::table('transactions')->whereNotNull('deleted_at')->count());
        $this->assertSame(1, DB::table('transfers')->whereNotNull('confirmed_at')->whereNull('removed_at')->count());
        $this->assertSame(2, DB::table('transactions')->whereNotNull('transfer_id')->count());
        // 1 000,00 - 900,00 and 200,00 + 900,00 again; nobody's income or expense.
        $this->assertSame([10000, 110000], [$this->balance($this->courant), $this->balance($this->joint)]);
        $this->assertSame(0, array_sum($this->flowsOf2026($this->alice)), 'Internal for Alice again.');
        $this->assertSame(['income' => 0, 'expense' => 0, 'funds_in' => 90000, 'funds_out' => 0, 'adjustments' => 0], $this->flowsOf2026($this->bob));
        $this->assertSame(['restored', 'restored'], DB::table('transaction_versions')->orderByDesc('id')->limit(2)->pluck('action')->all());
    }

    public function test_a_date_out_of_the_calendar_the_application_handles_is_refused(): void
    {
        $page = $this->register($this->alice);

        foreach (['1899-12-31', '1900-01-01', '2200-01-01', '9999-12-31', '2026-02-30', '03/02/2026'] as $day) {
            $this->enter($page, 'expense', $this->courant->id, '10', 'Essai', $day)->assertHasErrors('entry.on');
        }
        $this->assertSame(0, DB::table('transactions')->count());

        // The first and the last day accepted. The last one is today: no line is dated after it (AD-022),
        // so the last day of the calendar, accepted until then, is refused like any day to come.
        $today = CarbonImmutable::today()->toDateString();
        $this->enter($page, 'expense', $this->courant->id, '10', 'Premier jour', '1900-01-02')->assertHasNoErrors();
        $this->enter($page, 'expense', $this->courant->id, '10', 'Jour à venir', '2199-12-31')->assertHasErrors('entry.on');
        $this->enter($page, 'expense', $this->courant->id, '10', 'Dernier jour', $today)->assertHasNoErrors();
        $this->assertSame(['1900-01-02', $today], DB::table('transactions')->orderBy('booked_on')->pluck('booked_on')->all());

        // The same bounds hold when a line is corrected.
        $id = DB::table('transactions')->orderBy('booked_on')->value('id');
        foreach (['1900-01-01', '2200-01-01'] as $day) {
            $this->register($this->alice)->call('startEditing', $id)->set('edit.on', $day)->call('save')->assertHasErrors('edit.on');
        }
        $this->assertSame('1900-01-02', DB::table('transactions')->where('id', $id)->value('booked_on'));
    }

    public function test_a_line_of_zero_is_recorded_and_counts_for_nothing(): void
    {
        $page = $this->register($this->alice);
        $this->enter($page, 'expense', $this->courant->id, '0', 'Frais offerts')->assertHasNoErrors();
        $this->enter($page, 'income', $this->courant->id, '0,00', 'Intérêts nuls')->assertHasNoErrors();

        $this->assertSame([0, 0], DB::table('transactions')->pluck('amount_cents')->all());
        $this->assertSame(100000, $this->balance($this->courant));
        $this->assertSame(0, array_sum(array_map(abs(...), $this->flowsOf2026($this->alice))));
        $lines = collect($this->register($this->alice)->viewData('lines')->items());
        $this->assertSame([TransactionNature::Nil, TransactionNature::Nil], $lines->map->nature()->all());

        // It is corrected like any line, and cannot be half of a transfer.
        $id = $lines[0]->id;
        $this->register($this->alice)->call('startEditing', $id)->assertSet('editMode', 'line')->set('edit.amount', '0')->set('edit.label', 'Frais offerts (geste)')
            ->call('save')->assertHasNoErrors();
        $this->assertSame(0, DB::table('transactions')->where('id', $id)->value('amount_cents'));
        $this->actingAs($this->alice);
        $this->assertThrows(fn () => Transfer::ofSingleLeg(Transaction::query()->findOrFail($id), true), DomainException::class);
    }

    public function test_the_register_searches_sorts_filters_and_paginates(): void
    {
        $this->line($this->courant, -70000, '2026-02-01', 'Loyer');
        $this->line($this->courant, 250000, '2026-02-02', 'Salaire');
        $this->line($this->courant, -4590, '2026-02-03', 'Courses Bio 100%');
        $this->line($this->courant, -1250, '2026-02-10', 'courses marché');
        $this->line($this->joint, -6000, '2026-02-05', 'Électricité');
        $this->line($this->courant, -100, '2026-02-07', 'Erreur')->delete();
        $this->actingAs($this->alice);
        Transfer::between($this->courant, $this->livret, 30000, CarbonImmutable::parse('2026-02-06'), 'Épargne');
        $adjustment = new Transaction(['amount_cents' => 500, 'booked_on' => '2026-02-20', 'label' => 'Ajustement']);
        $adjustment->account_id = $this->joint->id;
        $adjustment->kind = TransactionKind::Adjustment;
        $adjustment->save();

        // Everything, most recent first; removed lines are apart.
        $this->assertSame(
            ['Ajustement', 'courses marché', 'Épargne', 'Épargne', 'Électricité', 'Courses Bio 100%', 'Salaire', 'Loyer'],
            $this->labels($this->register($this->alice)),
        );
        $filtered = fn (array $query) => $this->labels($this->register($this->alice, $query));
        $this->assertSame(['Ajustement', 'Électricité'], $filtered(['compte' => $this->joint->id]));
        $this->assertSame(['Épargne', 'Épargne', 'Électricité', 'Courses Bio 100%'], $filtered(['du' => '2026-02-03', 'au' => '2026-02-06']));
        $this->assertSame(['Électricité', 'Courses Bio 100%'], $filtered(['min' => '40', 'max' => '60,00']), 'Amounts are compared without their sign.');
        $this->assertSame(['courses marché', 'Électricité', 'Courses Bio 100%', 'Loyer'], $filtered(['type' => 'expense']));
        $this->assertSame(['Salaire'], $filtered(['type' => 'income']));
        $this->assertSame(['Épargne', 'Épargne'], $filtered(['type' => 'transfer']));
        $this->assertSame(['Ajustement'], $filtered(['type' => 'adjustment']));
        $this->assertSame(['Erreur'], $filtered(['type' => 'deleted']));
        $this->assertSame(['courses marché', 'Courses Bio 100%'], $filtered(['q' => 'COURSES']));
        $this->assertSame(['Courses Bio 100%'], $filtered(['q' => '100%']), 'A percent sign is searched as such.');
        $this->assertSame([], $filtered(['q' => '_']), 'So is an underscore.');
        $this->assertSame(['Courses Bio 100%'], $filtered(['compte' => $this->courant->id, 'type' => 'expense', 'du' => '2026-02-02', 'q' => 'bio']));
        // An unusable filter is reported and ignored; a malformed date or account matches as written.
        $this->register($this->alice, ['min' => 'abc'])->assertHasErrors('min');
        $this->assertCount(8, $filtered(['min' => 'abc', 'du' => 'hier']));
        $this->assertSame([], $filtered(['compte' => 'not-an-identifier']));

        // Sorting, by a click on a column: ascending first, then descending.
        $page = $this->register($this->alice)->call('sortBy', 'amount');
        $this->assertSame(['Loyer', 'Épargne', 'Électricité', 'Courses Bio 100%', 'courses marché', 'Ajustement', 'Épargne', 'Salaire'], $this->labels($page));
        $this->assertSame('Salaire', $this->labels($page->call('sortBy', 'amount'))[0]);
        $this->assertSame('Ajustement', $this->labels($page->call('sortBy', 'label'))[0]);
        $this->assertSame([], $this->labels($page->set('search', 'introuvable')));
        $this->assertCount(8, $this->labels($page->call('clearFilters')));

        // Pagination: 8 + 55 lines, 50 per page, each line on one page only.
        Transaction::factory()->count(55)->on($this->courant)->create(['booked_on' => '2026-01-15']);
        $page = $this->register($this->alice);
        $first = collect($page->viewData('lines')->items())->pluck('id');
        $second = collect($page->call('nextPage')->viewData('lines')->items())->pluck('id');
        $this->assertSame([50, 13, 63], [$first->count(), $second->count(), $first->merge($second)->unique()->count()]);
        $this->assertSame(63, $page->viewData('lines')->total());
        // Changing a filter goes back to the first page.
        $this->assertSame(1, $page->set('type', 'income')->viewData('lines')->currentPage());
    }

    public function test_filters_identifiers_and_history_never_reach_what_the_reader_cannot_see(): void
    {
        $secret = $this->line($this->courant, -7777, '2026-02-08', 'Cadeau secret');
        $this->line($this->bobPrivate, -1000, '2026-02-09', 'Café');
        $this->actingAs($this->alice);
        Transfer::between($this->courant, $this->joint, 80000, CarbonImmutable::parse('2026-02-05'), 'Alimentation du compte joint');
        $private = $this->line($this->courant, -3000, '2026-02-10', 'Achat');
        $shared = $this->line($this->joint, -2000, '2026-02-11', 'Plein essence');

        // Bob: the joint lines and his own, nothing that names the private accounts of Alice.
        $bob = $this->register($this->bob);
        $this->assertSame(['Plein essence', 'Café', 'Alimentation du compte joint'], $this->labels($bob));
        $this->assertSame(3, $bob->viewData('lines')->total());
        $bob->assertDontSee('Cadeau secret')->assertDontSee('Courant Alice')->assertDontSee('Livret Alice')->assertDontSee('77,77');
        // The same line is funds received for Bob and an internal transfer for Alice.
        $natureOfJointLeg = fn (User $reader) => collect($this->register($reader, ['compte' => $this->joint->id, 'type' => 'transfer'])->viewData('lines')->items())->sole()->nature();
        $this->assertSame([TransactionNature::FundsIn, TransactionNature::InternalTransfer], [$natureOfJointLeg($this->bob), $natureOfJointLeg($this->alice)]);

        // No filter reaches further: an account, a text or an amount of Alice matches nothing, without any error.
        foreach ([['compte' => $this->courant->id], ['q' => 'Cadeau'], ['min' => '77,77', 'max' => '77,77'], ['q' => 'Achat']] as $query) {
            $page = $this->register($this->bob, $query)->assertHasNoErrors()->assertDontSee('Cadeau secret')->assertDontSee('Courant Alice');
            $this->assertSame(0, $page->viewData('lines')->total());
        }
        $this->actingAs($this->bob)->get('/transactions?compte='.$this->courant->id)->assertOk()->assertSee('Aucune opération ne correspond')->assertDontSee('Courant Alice');
        $this->get('/transactions?q=%ff%fe&compte=%ff')->assertOk();   // not even valid text

        // An identifier grants nothing: a line out of reach answers like one that does not exist,
        // be it in the register (« Achat ») or among the removed lines (« Cadeau secret », from now on).
        $this->actingAs($this->alice);
        $secret->delete();
        foreach ([$private, $secret] as $hidden) {
            foreach (['startEditing', 'remove', 'restore'] as $action) {
                foreach ([$hidden->id, (string) Str::uuid(), 'x', '1'] as $identifier) {
                    $this->register($this->bob)->call($action, $identifier)->assertNotFound();
                }
            }
            $this->register($this->bob)->set('editingId', $hidden->id)->set('edit.on', '2026-02-01')->set('edit.label', 'Vu')->call('save')->assertNotFound();
            // Put in the form by the browser, such an identifier shows nothing either.
            $forced = $this->register($this->bob)->set('editingId', $hidden->id)->assertStatus(200)->assertDontSee('Achat')->assertDontSee('Cadeau secret')->assertDontSee('Historique');
            $this->assertNull($forced->viewData('editing'));
        }
        $this->assertNull($this->register($this->bob)->set('editingId', 'x')->assertStatus(200)->viewData('editing'));
        $removed = $this->register($this->bob, ['type' => 'deleted'])->assertDontSee('Cadeau secret');
        $this->assertSame(0, $removed->viewData('lines')->total());
        $this->assertSame(['Cadeau secret'], $this->labels($this->register($this->alice, ['type' => 'deleted'])));
        $this->assertSame([-3000, 'Achat'], array_values((array) DB::table('transactions')->where('id', $private->id)->first(['amount_cents', 'label'])));

        // History: on a joint line, each member reads every version, with its author.
        $this->register($this->alice)->call('startEditing', $shared->id)->set('edit.amount', '25,00')->call('save')->assertHasNoErrors();
        $history = $this->register($this->bob)->call('startEditing', $shared->id)->assertSee('Historique')->assertSee('Alice Martin');
        $this->assertSame([['created', -2000], ['updated', -2500]], $history->viewData('editing')->versions->map(fn ($version) => [$version->action->value, $version->amount_cents])->all());
    }

    public function test_a_line_only_moves_between_accounts_seen_by_the_same_people(): void
    {
        $otherJoint = Account::factory()->ownedBy($this->bob)->joint()->create(['name' => 'Livret joint']);
        $private = $this->line($this->courant, -3000, '2026-02-10', 'Achat');
        $shared = $this->line($this->joint, -2000, '2026-02-11', 'Plein essence');

        // Private to joint: the history of the line would tell Bob that it came from an account he
        // cannot see. Joint to private: the line would vanish from his register without a trace.
        $this->register($this->alice)->call('startEditing', $private->id)->set('edit.account', $this->joint->id)->call('save')->assertHasErrors('edit.account');
        $this->register($this->alice)->call('startEditing', $shared->id)->set('edit.account', $this->courant->id)->call('save')->assertHasErrors('edit.account');
        $this->register($this->bob)->call('startEditing', $shared->id)->set('edit.account', $this->bobPrivate->id)->call('save')->assertHasErrors('edit.account');
        $this->assertSame([$this->courant->id, $this->joint->id], [$private->refresh()->account_id, $shared->refresh()->account_id]);
        $this->assertSame(2, DB::table('transaction_versions')->count(), 'A refused move leaves no version.');

        // Between two private accounts of one person, or two joint accounts of one household: allowed,
        // and every reader of the line still reads all of its history.
        $this->register($this->alice)->call('startEditing', $private->id)->set('edit.account', $this->livret->id)->call('save')->assertHasNoErrors();
        $this->register($this->bob)->call('startEditing', $shared->id)->set('edit.account', $otherJoint->id)->call('save')->assertHasNoErrors();
        $this->assertSame([$this->livret->id, $otherJoint->id], [$private->refresh()->account_id, $shared->refresh()->account_id]);
        $history = $this->register($this->alice)->call('startEditing', $shared->id);
        $this->assertSame([['created', $this->joint->id], ['updated', $otherJoint->id]], $history->viewData('editing')->versions->map(fn ($version) => [$version->action->value, $version->account_id])->all());

        // The rule is in the model, not in the form.
        $this->actingAs($this->alice);
        foreach ([[$private, $this->joint], [$shared, $this->courant]] as [$line, $destination]) {
            try {
                $line->refresh()->forceFill(['account_id' => $destination->id])->save();
                $this->fail('A line crossed from a private account to a joint one, or back.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([$this->livret->id, $otherJoint->id], [$private->refresh()->account_id, $shared->refresh()->account_id]);
    }

    public function test_an_adjustment_is_never_changed_only_removed(): void
    {
        $this->actingAs($this->alice);
        $label = 'Ajustement, solde constaté 205,00 € : écart inexpliqué';
        $adjustment = new Transaction(['amount_cents' => 500, 'booked_on' => '2026-01-31', 'label' => $label]);
        $adjustment->account_id = $this->joint->id;
        $adjustment->kind = TransactionKind::Adjustment;
        $adjustment->save();
        $otherJoint = Account::factory()->ownedBy($this->bob)->joint()->create();

        // The page shows its history and no form; whatever the browser sends, nothing changes:
        // neither its amount, nor its day (the day compared), nor its label (which holds the reason).
        $this->register($this->bob)->call('startEditing', $adjustment->id)->assertSet('editMode', 'fixed')->assertSee('Historique')->assertDontSee('Enregistrer');
        foreach (['fixed', 'locked'] as $mode) {
            $this->register($this->bob)->call('startEditing', $adjustment->id)->set('editMode', $mode)->set('edit.on', '2026-01-01')->set('edit.label', 'Sans motif')
                ->call('save')->assertHasErrors('edit.label');
        }
        $this->register($this->bob)->call('startEditing', $adjustment->id)->set('editMode', 'line')->set('edit.type', 'expense')->set('edit.amount', '999')
            ->call('save')->assertHasErrors('edit.amount');
        $this->register($this->bob)->call('startEditing', $adjustment->id)->set('editMode', 'line')->set('edit.type', 'income')->set('edit.amount', '5')->set('edit.account', $otherJoint->id)
            ->call('save')->assertHasErrors('edit.account');
        $changes = [['amount_cents' => -99900], ['account_id' => $otherJoint->id], ['kind' => TransactionKind::Ordinary], ['booked_on' => '2026-01-01'], ['label' => 'Sans motif']];
        $attempts = array_map(fn (array $change) => fn () => $adjustment->refresh()->forceFill($change)->save(), $changes);
        // Nor does it enter a transfer.
        $attempts[] = fn () => Transfer::ofSingleLeg($adjustment, confirmed: true);
        $attempts[] = fn () => Transfer::link($adjustment, $this->line($otherJoint, -500, '2026-01-31'), confirmed: false);
        foreach ($attempts as $index => $attempt) {
            try {
                $attempt();
                $this->fail("An adjustment was changed (attempt {$index}).");
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(
            [500, $this->joint->id, 'adjustment', '2026-01-31', $label, null],
            array_values((array) DB::table('transactions')->where('id', $adjustment->id)->first(['amount_cents', 'account_id', 'kind', 'booked_on', 'label', 'transfer_id'])),
        );
        $this->assertSame(1, DB::table('transaction_versions')->where('transaction_id', $adjustment->id)->count());
        $this->assertSame(20500, $this->balance($this->joint));
        // It can be removed, like any line; then the reconciliation is done again.
        $this->register($this->bob)->call('remove', $adjustment->id)->assertHasNoErrors();
        $this->assertSame(20000, $this->balance($this->joint));
    }

    public function test_a_restoration_is_written_with_its_version_or_not_at_all(): void
    {
        $line = $this->line($this->courant, -4590, '2026-02-03', 'Courses');
        $this->actingAs($this->alice);
        $line->delete();
        DB::listen(function ($query) {
            if (str_starts_with($query->sql, 'insert into "transaction_versions"')) {
                throw new \RuntimeException('simulated failure while writing the history');
            }
        });

        try {
            $line->restore();
            $this->fail('The simulated failure did not happen.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('simulated failure while writing the history', $failure->getMessage());
        }

        $this->assertNotNull(DB::table('transactions')->where('id', $line->id)->value('deleted_at'), 'Still removed.');
        $this->assertSame(['created', 'deleted'], DB::table('transaction_versions')->orderBy('id')->pluck('action')->all());
        $this->assertSame(100000, $this->balance($this->courant));
    }

    public function test_a_page_that_no_longer_exists_falls_back_on_the_first_one(): void
    {
        Transaction::factory()->count(51)->on($this->courant)->create(['booked_on' => '2026-01-15']);

        $page = $this->register($this->alice)->call('nextPage');
        $last = collect($page->viewData('lines')->items())->sole();
        $page->call('remove', $last->id)->assertHasNoErrors();

        $this->assertSame([50, 1], [$page->viewData('lines')->count(), $page->viewData('lines')->currentPage()]);
        $this->assertSame(50, $this->register($this->alice, ['page' => '9'])->viewData('lines')->count());
    }

    public function test_an_archived_account_keeps_its_lines_but_takes_no_new_one(): void
    {
        $this->line($this->livret, 12300, '2026-02-01', 'Intérêts');
        $this->livret->forceFill(['archived_at' => now()])->save();

        $page = $this->register($this->alice);
        $this->assertSame(['Intérêts'], $this->labels($page));
        $page->assertSee('Livret Alice (archivé)');
        $this->enter($page, 'income', $this->livret->id, '10', 'Essai')->assertHasErrors('entry.account');
        $this->enter($page, 'transfer', $this->courant->id, '10', 'Essai', '2026-02-03', $this->livret->id)->assertHasErrors('entry.to');
        $moved = $this->line($this->courant, -500, '2026-02-02', 'Frais');
        $page->call('startEditing', $moved->id)->set('edit.account', $this->livret->id)->call('save')->assertHasErrors('edit.account');

        $this->assertSame(12300, $this->balance($this->livret));
        $this->assertSame(1, DB::table('transactions')->where('account_id', $this->livret->id)->count());
        // Its history can still be corrected.
        $interest = DB::table('transactions')->where('account_id', $this->livret->id)->value('id');
        $page->call('startEditing', $interest)->set('edit.amount', '124,00')->call('save')->assertHasNoErrors();
        $this->assertSame(12400, $this->balance($this->livret));
    }
}
