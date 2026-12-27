<?php

namespace Tests\Feature\Finance;

use App\Enums\AccountType;
use App\Enums\TransactionKind;
use App\Enums\TransactionNature;
use App\Finance\Analysis;
use App\Finance\Flows;
use App\Finance\Period;
use App\Imports\CsvProfile;
use App\Livewire\Accounts;
use App\Livewire\Analyses;
use App\Livewire\Dashboard;
use App\Livewire\ImportPage;
use App\Livewire\Transactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Import;
use App\Models\Recurrence;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use App\Recurring\Detector;
use App\Recurring\Overview;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Imports\ReadsImportPages;
use Tests\TestCase;

/**
 * The rule of time (AD-022): SimpleBudget follows what happened, not what is planned. No line is
 * written on a day after today — entered, corrected, transferred or imported —, and the lines that
 * were dated after today before that rule are kept, shown as such and counted nowhere until their
 * day: then they count, without anything being written.
 *
 * A synthetic register read on Monday 15 June 2026. Every expected amount is worked out by hand
 * in the comments, from the lines written in each test. A line "entered in advance" is one of
 * those the rule found there: no path of the application writes one any more, so it is entered on
 * a past day, then dated straight in the database.
 */
class FutureDatedLinesTest extends TestCase
{
    use ReadsImportPages, RefreshDatabase;

    private const REFUSAL = 'La date d’une opération ne peut pas être postérieure à aujourd’hui';

    private Household $household;

    private User $alice;

    private User $bob;

    private User $carol;

    private User $admin;

    private Account $courant;

    private Account $livret;

    private Account $joint;

    private Account $carolCourant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        $this->carol = User::factory()->inHousehold(Household::factory()->create())->create(['name' => 'Carol Durand']);
        $this->admin = User::factory()->admin()->create(['name' => 'Dana Admin']);
        // Known at the end of 2025: 1 000,00, 5 000,00 of savings, 200,00 in common.
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2025-12-31')->create(['name' => 'Courant Alice']);
        $this->livret = Account::factory()->ownedBy($this->alice)->opening(500000, '2025-12-31')->create(['name' => 'Livret Alice', 'type' => AccountType::Savings]);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(20000, '2025-12-31')->create(['name' => 'Compte commun']);
        $this->carolCourant = Account::factory()->ownedBy($this->carol)->opening(0, '2025-12-31')->create(['name' => 'Courant Carol']);
        $this->actingAs($this->alice);
    }

    /** A line of a made-up label, which the dictionary does not know: only the choice made here categorises it. */
    private function line(Account $account, string $on, int $cents, string $label, ?string $code = null): Transaction
    {
        $line = Transaction::factory()->on($account)->create(['booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
        if ($code !== null) {
            $line->categorise(Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', $code)->sole());
        }

        return $line;
    }

    /** A line entered in advance, before AD-022: entered on the 1st of June, then dated straight in the database. */
    private function inAdvance(Account $account, string $on, int $cents, string $label, ?string $code = null): Transaction
    {
        return $this->postdate($this->line($account, '2026-06-01', $cents, $label, $code), $on);
    }

    private function postdate(Transaction $line, string $on): Transaction
    {
        DB::table('transactions')->where('id', $line->id)->update(['booked_on' => $on]);

        return $line->refresh();
    }

    private function adjustment(Account $account, string $on, int $cents): Transaction
    {
        $adjustment = new Transaction(['amount_cents' => $cents, 'booked_on' => $on, 'label' => 'Ajustement de test']);
        $adjustment->account_id = $account->id;
        $adjustment->kind = TransactionKind::Adjustment;
        $adjustment->save();

        return $adjustment;
    }

    /**
     * June 2026 as it stands on the 15th, and what was entered in advance for the days after.
     *
     * Until today — income 2 000,00; expenses 700,00 + 13,49 + 80,50 + 300,00 + 40,00 = 1 133,99;
     * 60,00 sent to an account that is not tracked; an adjustment of 5,00.
     * In advance — income 500,00 (18th); adjustment 7,77 (19th); expenses 120,00 (20th), 25,00 (22nd),
     * 700,00 (25th), 13,49 (26th) and 400,00 (28th); 90,00 sent away (27th); 30,00 received from
     * elsewhere (29th); and 15,99 on the 6th of July.
     */
    private function june(): void
    {
        // A subscription at 13,49 a month, found by the detection and followed as a fixed charge and a subscription.
        foreach (['2026-04-06', '2026-05-05', '2026-06-05'] as $day) {
            $this->line($this->courant, $day, -1349, 'PRLV SEPA STREAMFLIX');
        }
        Detector::refresh($this->courant);
        Recurrence::query()->sole()->confirm(fixedCharge: true, subscription: true);

        $this->line($this->courant, '2026-06-02', 200000, 'Opa', 'work.salary');
        $this->line($this->courant, '2026-06-03', -70000, 'Opb', 'housing.rent')->markFixed(true);
        $this->line($this->courant, '2026-06-10', -8050, 'Opc', 'food.groceries');
        $this->line($this->courant, '2026-06-12', -30000, 'Opd', 'leisure')->forceFill(['exceptional' => true])->save();
        $this->line($this->joint, '2026-06-11', -4000, 'Ope');
        Transfer::ofSingleLeg($this->line($this->courant, '2026-06-09', -6000, 'Opg'), confirmed: true);
        $this->adjustment($this->courant, '2026-06-13', 500);

        $this->inAdvance($this->courant, '2026-06-18', 50000, 'Opfa', 'work.salary');
        $this->postdate($this->adjustment($this->courant, '2026-06-01', 777), '2026-06-19');
        $this->inAdvance($this->courant, '2026-06-20', -12000, 'Opfb', 'food.groceries');
        $this->inAdvance($this->joint, '2026-06-22', -2500, 'Opfe');
        $this->inAdvance($this->courant, '2026-06-25', -70000, 'Opfc', 'housing.rent')->markFixed(true);
        $this->inAdvance($this->courant, '2026-06-26', -1349, 'PRLV SEPA STREAMFLIX');
        Transfer::ofSingleLeg($this->inAdvance($this->courant, '2026-06-27', -9000, 'Opff'), confirmed: true);
        $this->inAdvance($this->courant, '2026-06-28', -40000, 'Opfd', 'leisure')->forceFill(['exceptional' => true])->save();
        Transfer::ofSingleLeg($this->inAdvance($this->joint, '2026-06-29', 3000, 'Opfh'), confirmed: true);
        $this->inAdvance($this->courant, '2026-07-06', -1599, 'Opfz');
    }

    /**
     * @param  list<Account>|null  $accounts
     * @return list<int|null> income, expense, funds in, funds out, adjustments, flow balance, fixed charges and how many, what is left after them, exceptional expenses and how many, subscriptions paid and how many, lines without category
     */
    private function totals(int $month, ?array $accounts = null): array
    {
        $totals = Analysis::totals(Period::month(2026, $month), $accounts);

        return [
            $totals['income'], $totals['expense'], $totals['funds_in'], $totals['funds_out'], $totals['adjustments'], $totals['flow_balance'],
            $totals['fixed_charges'], $totals['fixed_count'], $totals['left_after_fixed_charges'],
            $totals['exceptional'], $totals['exceptional_count'], $totals['subscriptions'], $totals['subscription_count'], $totals['uncategorised'],
        ];
    }

    /**
     * @return array<string, list<array{0: ?string, 1: int, 2: int}>> for expenses and for income: code of the category, total and number of lines, largest first
     */
    private function categories(int $month): array
    {
        return array_map(
            fn (array $rows) => array_map(fn (array $row) => [$row['category']?->code, $row['total'], $row['count']], $rows),
            Analysis::byCategory(Period::month(2026, $month)),
        );
    }

    /**
     * @param  list<Account>|null  $accounts
     * @return array{0: int, 1: int} funds entering and leaving the perimeter in June
     */
    private function funds(?array $accounts = null): array
    {
        $flows = Flows::between(CarbonImmutable::parse('2026-06-01'), CarbonImmutable::parse('2026-06-30'), $accounts);
        $this->assertSame([0, 0, 0], [$flows['income'], $flows['expense'], $flows['adjustments']], 'A confirmed transfer is neither income nor expense.');

        return [$flows['funds_in'], $flows['funds_out']];
    }

    /**
     * @return list<int|null> the balances of the current account, the savings and the joint account, at the end of a day or today
     */
    private function balances(?string $on = null): array
    {
        $day = $on === null ? null : CarbonImmutable::parse($on);

        return [$this->courant->balanceOn($day), $this->livret->balanceOn($day), $this->joint->balanceOn($day)];
    }

    /** What the register holds, line by line and version by version: to see that a day that comes writes nothing. */
    private function written(): string
    {
        return DB::table('transactions')->orderBy('id')->get()->toJson().DB::table('transaction_versions')->orderBy('id')->get()->toJson();
    }

    /**
     * @param  array<string, string>  $query
     */
    private function register(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Transactions::class)->set('learnSimilar', true)->set('learnSelected', true);
    }

    /**
     * @param  array<string, string>  $query
     * @return list<string> the labels the register lists, in alphabetical order
     */
    private function listed(User $user, array $query = []): array
    {
        return collect($this->register($user, $query)->viewData('lines')->items())->pluck('label')->sort()->values()->all();
    }

    /**
     * @param  array<string, string>  $query
     * @return array{0: int, 1: int} how many lines the register lists, and their sum
     */
    private function sum(User $user, array $query): array
    {
        $lines = $this->register($user, $query)->viewData('lines');

        return [$lines->count(), (int) $lines->sum('amount_cents')];
    }

    private function enter(Testable $page, string $type, string $on, string $amount, string $label, string $to = ''): Testable
    {
        return $page->set('entry.type', $type)->set('entry.on', $on)->set('entry.account', $this->courant->id)->set('entry.to', $to)
            ->set('entry.amount', $amount)->set('entry.label', $label)->call('add');
    }

    /** The refusal of a write that the rules do not allow; the test fails if it is accepted. */
    private function refusal(callable $write): string
    {
        try {
            $write();
        } catch (DomainException $refusal) {
            return $refusal->getMessage();
        }
        $this->fail('What the rule of time refuses was accepted.');
    }

    /** An amount as the pages print it: "1 234,56 €". */
    private function euros(string $amount): string
    {
        return str_replace(' ', "\u{202F}", $amount)."\u{00A0}€";
    }

    /**
     * @param  list<string>  $texts
     */
    private function inOrder(Testable $page, array $texts): Testable
    {
        return $page->assertSeeHtmlInOrder(array_map(e(...), $texts));
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $operations  date, label, amount
     */
    private function statement(array $operations): Import
    {
        $lines = ['Date;Libellé;Montant'];
        foreach ($operations as $operation) {
            $lines[] = implode(';', $operation);
        }
        $import = Import::start($this->courant, 'releve-juin.csv', implode("\r\n", $lines)."\r\n");
        $import->read(new CsvProfile(
            delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ',
            dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant',
        ));

        return $import;
    }

    /**
     * @return list<array{0: int, 1: string, 2: ?string, 3: ?int, 4: ?string}> position, classification, day, amount and outcome of each line of a statement
     */
    private function rows(Import $import): array
    {
        return DB::table('import_rows')->where('import_id', $import->id)->orderBy('position')->get()
            ->map(fn (object $row) => [$row->position, $row->classification, $row->booked_on, $row->amount_cents, $row->outcome])->all();
    }

    public function test_no_line_is_entered_on_a_day_after_today(): void
    {
        // The form of an entry is open, as « Saisir » opens it: a refusal is read beside its field.
        $page = $this->register($this->alice, ['saisir' => '1']);

        // Tomorrow, next month, next year: an expense, an income and a transfer are refused on their date.
        foreach (['2026-06-16', '2026-07-01', '2027-01-01'] as $day) {
            $this->enter($page, 'expense', $day, '10', 'Dépense à venir')->assertHasErrors('entry.on')->assertSee(self::REFUSAL);
            $this->enter($page, 'income', $day, '10', 'Revenu à venir')->assertHasErrors('entry.on')->assertSee(self::REFUSAL);
            $this->enter($page, 'transfer', $day, '10', 'Virement à venir', $this->livret->id)->assertHasErrors('entry.on')->assertSee(self::REFUSAL);
        }
        // A request made up by the browser, the whole form at once, is refused the same way.
        $page->set('entry', ['type' => 'transfer', 'on' => '2026-06-16', 'account' => $this->courant->id, 'to' => $this->livret->id, 'amount' => '10', 'label' => 'Forgé'])
            ->call('add')->assertHasErrors('entry.on');

        // Past the screens, the model refuses whoever asks: one line, both lines of a transfer, lines written in bulk
        // — the valid line that comes with a line of tomorrow is not written either.
        $this->assertStringStartsWith(self::REFUSAL, $this->refusal(fn () => Transaction::factory()->on($this->courant)->create(['booked_on' => '2026-06-16'])));
        $this->assertStringStartsWith(self::REFUSAL, $this->refusal(fn () => Transfer::between($this->courant, $this->livret, 1000, CarbonImmutable::parse('2026-06-16'), 'Virement à venir')));
        $this->assertStringStartsWith(self::REFUSAL, $this->refusal(fn () => Transaction::recordMany($this->courant, [
            ['amount_cents' => -100, 'booked_on' => '2026-06-15', 'label' => 'Aujourd’hui'],
            ['amount_cents' => -200, 'booked_on' => '2026-06-16', 'label' => 'Demain'],
        ])));
        $this->assertSame([0, 0, 0], [DB::table('transactions')->count(), DB::table('transfers')->count(), DB::table('transaction_versions')->count()]);

        // Today is a day like any other: 10,00 spent, 20,00 received, 5,00 put aside.
        $this->enter($page, 'expense', '2026-06-15', '10', 'Dépense du jour')->assertHasNoErrors();
        $this->enter($page, 'income', '2026-06-15', '20', 'Revenu du jour')->assertHasNoErrors();
        $this->enter($page, 'transfer', '2026-06-15', '5', 'Virement du jour', $this->livret->id)->assertHasNoErrors();
        $this->assertSame(['2026-06-15'], DB::table('transactions')->distinct()->pluck('booked_on')->all());
        // 1 000,00 - 10,00 + 20,00 - 5,00 = 1 005,00 ; 5 000,00 + 5,00.
        $this->assertSame([100500, 500500, 20000], $this->balances());
        $this->assertSame([2000, -1000, 0, 0], array_slice($this->totals(6), 0, 4));
    }

    public function test_the_day_of_a_line_is_not_moved_after_today(): void
    {
        $line = $this->line($this->courant, '2026-06-10', -2500, 'Opc');
        $transfer = Transfer::between($this->courant, $this->livret, 30000, CarbonImmutable::parse('2026-06-10'), 'Opt');
        $leg = Transaction::query()->where('label', 'Opt')->where('amount_cents', -30000)->sole();
        $before = $this->written();

        // On the screen: the line, then the transfer, whose date would go to both of its lines.
        $this->register($this->alice)->call('startEditing', $line->id)->set('edit.on', '2026-06-16')->call('save')
            ->assertHasErrors('edit.on')->assertSee(self::REFUSAL);
        $this->register($this->alice)->call('startEditing', $leg->id)->assertSet('editMode', 'transfer')->set('edit.on', '2026-06-16')->call('save')
            ->assertHasErrors('edit.on')->assertSee(self::REFUSAL);
        // A request made up by the browser, for a line that was not opened on the screen.
        $this->register($this->alice)->set('editingId', $line->id)->set('edit', ['type' => 'expense', 'on' => '2027-01-01', 'account' => $this->courant->id, 'amount' => '25', 'label' => 'Forgé'])
            ->call('save')->assertHasErrors('edit.on');

        // In the model: the line, and the transfer — whose two lines stay as they were, still tied.
        $this->assertStringStartsWith(self::REFUSAL, $this->refusal(fn () => $line->update(['booked_on' => '2026-06-16'])));
        $this->assertStringStartsWith(self::REFUSAL, $this->refusal(fn () => $transfer->amend(40000, CarbonImmutable::parse('2026-06-16'), 'Opt')));
        $this->assertSame($before, $this->written());
        $this->assertSame([1, 2], [DB::table('transfers')->whereNotNull('confirmed_at')->count(), DB::table('transactions')->whereNotNull('transfer_id')->count()]);

        // Moved to today or before, as ever: the line to today, the transfer to the 12th on both lines.
        $this->register($this->alice)->call('startEditing', $line->id)->set('edit.on', '2026-06-15')->call('save')->assertHasNoErrors();
        $this->register($this->alice)->call('startEditing', $leg->id)->set('edit.on', '2026-06-12')->call('save')->assertHasNoErrors();
        $this->assertSame(
            [['Opt', -30000, '2026-06-12'], ['Opc', -2500, '2026-06-15'], ['Opt', 30000, '2026-06-12']],
            DB::table('transactions')->orderBy('amount_cents')->get()->map(fn (object $each) => [$each->label, $each->amount_cents, $each->booked_on])->all(),
        );
    }

    public function test_a_line_already_dated_after_today_is_kept_shown_corrected_removed_and_restored(): void
    {
        $line = $this->inAdvance($this->courant, '2026-06-20', -12000, 'Opfb', 'food.groceries');
        $day = fn (): string => (string) DB::table('transactions')->where('id', $line->id)->value('booked_on');

        // Shown in the register like any line, with what it is: not counted before its day.
        $this->register($this->alice)->assertSee('Opfb')->assertSee('datée dans le futur · non comptée avant le 20/06/2026');
        $this->assertSame([100000, 0], [$this->courant->balanceOn(), $this->totals(6)[1]]);

        // Its label, its amount, its category and its marks are corrected while its day stays what it was.
        $page = $this->register($this->alice)->call('startEditing', $line->id)->assertSet('edit.on', '2026-06-20')
            ->assertSee('Cette opération est datée dans le futur')
            ->set('edit.label', 'Opfb corrigée')->set('edit.amount', '130,00')->call('save')->assertHasNoErrors()->assertSee('Modification enregistrée.');
        $page->call('markFixed', $line->id, true)->assertHasNoErrors();
        $page->call('markExceptional', $line->id, true)->assertHasNoErrors();
        $page->set('learnSimilar', true)->call('categorise', $line->id, '')->assertHasNoErrors();
        $this->assertSame(['2026-06-20', 'Opfb corrigée', -13000, true, true, null], [$day(), $line->refresh()->label, $line->amount_cents, $line->fixed_charge, $line->exceptional, $line->category_id]);
        // It moves to another account seen by the same people, still on its day.
        $this->register($this->alice)->call('startEditing', $line->id)->set('edit.account', $this->livret->id)->call('save')->assertHasNoErrors();
        $this->assertSame([$this->livret->id, '2026-06-20'], [$line->refresh()->account_id, $day()]);

        // Its day does not go to another day to come — on the screen or in the model — …
        $this->register($this->alice)->call('startEditing', $line->id)->set('edit.on', '2026-06-21')->call('save')->assertHasErrors('edit.on')->assertSee(self::REFUSAL);
        $this->register($this->alice)->call('startEditing', $line->id)->set('edit.on', '2026-06-16')->call('save')->assertHasErrors('edit.on');
        $this->assertStringStartsWith(self::REFUSAL, $this->refusal(fn () => $line->update(['booked_on' => '2026-06-30'])));
        $this->assertSame('2026-06-20', $day());

        // … it is removed, and restored, as it was: nothing is decided for it.
        $this->register($this->alice)->call('remove', $line->id)->assertHasNoErrors();
        $this->assertSame([0, 1], [Transaction::query()->count(), Transaction::onlyTrashed()->count()]);
        $this->register($this->alice, ['type' => 'deleted'])->assertSee('Opfb corrigée')->call('restore', $line->id)->assertHasNoErrors()->assertSee('Opération restaurée.');
        $this->assertSame(['2026-06-20', null], [$day(), DB::table('transactions')->where('id', $line->id)->value('deleted_at')]);
        $this->assertSame(['created', 'updated', 'updated', 'updated', 'updated', 'updated', 'updated', 'deleted', 'restored'], DB::table('transaction_versions')->orderBy('id')->pluck('action')->all());

        // Brought back to yesterday, it is a line like any other, and counts: 130,00 spent on the savings account.
        $this->register($this->alice)->call('startEditing', $line->id)->set('edit.on', '2026-06-14')->call('save')->assertHasNoErrors();
        $this->register($this->alice)->assertSee('Opfb corrigée')->assertDontSee('datée dans le futur');
        $this->assertSame(['2026-06-14', 487000, -13000], [$day(), $this->livret->balanceOn(), $this->totals(6)[1]]);
    }

    public function test_a_transfer_with_a_line_already_dated_after_today_is_corrected_removed_and_restored_as_a_whole(): void
    {
        // 50,00 left the current account on the 12th; the line of the joint account was dated the 22nd.
        Transfer::between($this->courant, $this->joint, 5000, CarbonImmutable::parse('2026-06-12'), 'Opv');
        $arrival = $this->postdate(Transaction::query()->where('label', 'Opv')->where('amount_cents', 5000)->sole(), '2026-06-22');
        $lines = fn (): array => DB::table('transactions')->whereNull('deleted_at')->orderBy('amount_cents')->get()
            ->map(fn (object $each) => [$each->label, $each->amount_cents, $each->booked_on, $each->transfer_id !== null])->all();

        // Its author corrects its amount and its label on both lines, from either of them: each line keeps its own day.
        $this->register($this->alice)->call('startEditing', $arrival->id)->assertSet('editMode', 'transfer')->assertSet('edit.on', '2026-06-22')
            ->set('edit.amount', '60,00')->set('edit.label', 'Opv corrigé')->call('save')->assertHasNoErrors();
        $this->assertSame([['Opv corrigé', -6000, '2026-06-12', true], ['Opv corrigé', 6000, '2026-06-22', true]], $lines());
        // A day set there would go to both lines: not to a day to come, even the one a line already has.
        $departure = Transaction::query()->where('amount_cents', -6000)->sole();
        $this->register($this->alice)->call('startEditing', $arrival->id)->set('edit.on', '2026-06-23')->call('save')->assertHasErrors('edit.on');
        $this->register($this->alice)->call('startEditing', $departure->id)->assertSet('edit.on', '2026-06-12')->set('edit.on', '2026-06-22')->call('save')->assertHasErrors('edit.on');
        $this->assertStringStartsWith(self::REFUSAL, $this->refusal(fn () => $arrival->refresh()->transfer->amend(6000, CarbonImmutable::parse('2026-06-22'), 'Opv corrigé')));
        $this->assertSame([['Opv corrigé', -6000, '2026-06-12', true], ['Opv corrigé', 6000, '2026-06-22', true]], $lines());
        // 1 000,00 - 60,00 on the current account; nothing on the joint account before the 22nd.
        $this->assertSame([94000, 500000, 20000], $this->balances());

        // Removed and restored whole, each line on the day it had.
        $this->register($this->alice)->call('remove', $arrival->id)->assertHasNoErrors();
        $this->assertSame([[], [100000, 500000, 20000]], [$lines(), $this->balances()]);
        $this->register($this->alice, ['type' => 'deleted'])->call('restore', $arrival->id)->assertHasNoErrors()->assertSee('Virement restauré, avec ses deux lignes.');
        $this->assertSame([['Opv corrigé', -6000, '2026-06-12', true], ['Opv corrigé', 6000, '2026-06-22', true]], $lines());

        // Its day brought back to today goes to both lines, as for any transfer: 200,00 + 60,00 on the joint account.
        $this->register($this->alice)->call('startEditing', $arrival->id)->set('edit.on', '2026-06-15')->call('save')->assertHasNoErrors();
        $this->assertSame([['Opv corrigé', -6000, '2026-06-15', true], ['Opv corrigé', 6000, '2026-06-15', true]], $lines());
        $this->assertSame([94000, 500000, 26000], $this->balances());
    }

    public function test_an_account_that_only_has_lines_to_come_has_no_data_yet(): void
    {
        // No opening balance, and one line entered in advance for the 20th.
        $account = Account::factory()->ownedBy($this->alice)->opening(null, null)->create(['name' => 'Compte en attente']);
        $this->inAdvance($account, '2026-06-20', -1500, 'Opy');
        $june = Period::month(2026, 6);

        $this->assertSame([['Compte en attente', null]], Analysis::dataStarts([$account]));
        $this->assertSame(['La période n’est pas terminée : elle va jusqu’au 30/06/2026.', '« Compte en attente » n’a encore aucune donnée.'], Analysis::gaps($june, [$account], CarbonImmutable::today()));
        $this->assertSame([null, 0], [$account->balanceOn(), Analysis::totals($june, [$account])['expense']]);

        // On the 20th its data start that day, with 15,00 spent.
        $this->travelTo('2026-06-20 09:00');
        $this->assertSame([['Compte en attente', '2026-06-20']], Analysis::dataStarts([$account]));
        $this->assertSame(
            ['La période n’est pas terminée : elle va jusqu’au 30/06/2026.', 'Les données de « Compte en attente » commencent le 20/06/2026 : la période commence avant.'],
            Analysis::gaps($june, [$account], CarbonImmutable::today()),
        );
        $this->assertSame(-1500, Analysis::totals($june, [$account])['expense']);
    }

    public function test_lines_dated_after_today_count_nowhere_until_their_day_and_then_count_without_any_write(): void
    {
        $this->june();
        $written = $this->written();
        // Ten lines until today — three of them before June —, ten entered in advance.
        $this->assertSame([10, 10], [Transaction::query()->effective()->count(), Transaction::query()->futureDated()->count()]);

        // The 15th. Income 2 000,00; expenses 1 133,99; 60,00 went out; adjustment 5,00; flows 2 000,00 - 1 133,99 - 60,00 = 806,01.
        // Fixed charges: the rent marked by hand and the subscription followed, 700,00 + 13,49; left 2 000,00 - 713,49.
        // One exceptional expense, 300,00; one payment of the subscription; two lines without category (13,49 and 40,00).
        $this->assertSame([200000, -113399, 0, -6000, 500, 80601, -71349, 2, 128651, -30000, 1, -1349, 1, 2], $this->totals(6));
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0, null, 0, 0, 0, 0, 0], $this->totals(7));
        $this->assertSame([
            'expense' => [['housing', -70000, 1], ['leisure', -30000, 1], ['food', -8050, 1], [null, -5349, 2]],
            'income' => [['work', 200000, 1]],
        ], $this->categories(6));
        $this->assertSame(
            ['2026-05' => ['income' => 0, 'expense' => -1349], '2026-06' => ['income' => 200000, 'expense' => -113399], '2026-07' => ['income' => 0, 'expense' => 0]],
            Analysis::monthly(CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-07-31')),
        );
        // 1 000,00 - 3 × 13,49 + 2 000,00 - 700,00 - 80,50 - 300,00 - 60,00 + 5,00 = 1 824,03 ; 200,00 - 40,00 = 160,00.
        $this->assertSame([182403, 500000, 16000], $this->balances());
        // Asked for a day to come, a balance holds the lines up to today, and so does the available cash.
        $this->assertSame([182403, 500000, 16000], $this->balances('2026-06-30'));
        $this->assertSame([198403, 0], array_values(array_intersect_key(Analysis::liquidity(CarbonImmutable::parse('2026-06-30')), array_flip(['total', 'unknown']))));
        // The subscription: three payments so far, 40,47 paid; the line of the 26th is not a payment yet.
        $followed = Overview::of(null, CarbonImmutable::today())[0];
        $this->assertSame([3, '2026-06-05', 4047], [$followed['count'], $followed['last_on'], $followed['paid']]);
        $this->assertSame(3, Recurrence::query()->sole()->payments()->count());
        // Narrower perimeters follow the same rule: the joint account alone, then the current account alone.
        $this->assertSame([0, -4000, 0, 0], array_slice($this->totals(6, [$this->joint]), 0, 4));
        $this->assertSame([200000, -109399, 0, -6000], array_slice($this->totals(6, [$this->courant]), 0, 4));

        // The 20th: the income of the 18th, the adjustment of the 19th and the expense of the 20th count, and nothing else.
        // Income 2 500,00; expenses 1 133,99 + 120,00 = 1 253,99; adjustments 5,00 + 7,77; flows 2 500,00 - 1 253,99 - 60,00 = 1 186,01.
        $this->travelTo('2026-06-20 08:00');
        $this->assertSame([250000, -125399, 0, -6000, 1277, 118601, -71349, 2, 178651, -30000, 1, -1349, 1, 2], $this->totals(6));
        // 1 824,03 + 500,00 + 7,77 - 120,00 = 2 211,80.
        $this->assertSame([221180, 500000, 16000], $this->balances());
        $this->assertSame(237180, Analysis::liquidity(CarbonImmutable::today())['total']);

        // The 30th: everything of June counts. Income 2 500,00; expenses 1 253,99 + 25,00 + 700,00 + 13,49 + 400,00 = 2 392,48;
        // 30,00 came in, 60,00 + 90,00 went out; flows 2 500,00 - 2 392,48 + 30,00 - 150,00 = -12,48.
        // Fixed charges 713,49 twice = 1 426,98, in four lines; left 2 500,00 - 1 426,98; exceptional 300,00 + 400,00.
        $this->travelTo('2026-06-30 12:00');
        $this->assertSame([250000, -239248, 3000, -15000, 1277, -1248, -142698, 4, 107302, -70000, 2, -2698, 2, 4], $this->totals(6));
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0, null, 0, 0, 0, 0, 0], $this->totals(7));
        $this->assertSame([
            'expense' => [['housing', -140000, 2], ['leisure', -70000, 2], ['food', -20050, 2], [null, -9198, 4]],
            'income' => [['work', 250000, 2]],
        ], $this->categories(6));
        $this->assertSame(
            ['2026-05' => ['income' => 0, 'expense' => -1349], '2026-06' => ['income' => 250000, 'expense' => -239248], '2026-07' => ['income' => 0, 'expense' => 0]],
            Analysis::monthly(CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-07-31')),
        );
        // 2 211,80 - 700,00 - 13,49 - 90,00 - 400,00 = 1 008,31 ; 160,00 - 25,00 + 30,00 = 165,00.
        $this->assertSame([100831, 500000, 16500], $this->balances());
        $this->assertSame(117331, Analysis::liquidity(CarbonImmutable::today())['total']);
        $followed = Overview::of(null, CarbonImmutable::today())[0];
        $this->assertSame([4, '2026-06-26', 5396], [$followed['count'], $followed['last_on'], $followed['paid']]);
        $this->assertSame([0, -6500, 3000, 0], array_slice($this->totals(6, [$this->joint]), 0, 4));

        // The 6th of July: the last line counts in July. 1 008,31 - 15,99 = 992,32.
        $this->travelTo('2026-07-06 07:00');
        $this->assertSame([0, -1599, 0, 0, 0, -1599, 0, 0, null, 0, 0, 0, 0, 1], $this->totals(7));
        $this->assertSame([99232, 500000, 16500], $this->balances());

        // Days came, and nothing was written: not a line, not a version.
        $this->assertSame($written, $this->written());
    }

    public function test_the_pages_leave_them_out_until_their_day(): void
    {
        $this->june();
        $written = $this->written();

        // The dashboard of June, on the 15th: the figures of the lines until today.
        $dashboard = Livewire::actingAs($this->alice)->test(Dashboard::class)->assertSee('Juin 2026');
        $this->inOrder($dashboard, ['Revenus encaissés', $this->euros('2 000,00'), 'Dépenses effectuées', $this->euros('1 133,99'), 'Entrées de fonds', $this->euros('0,00'), 'Sorties de fonds', $this->euros('60,00'), 'Ajustements', $this->euros('5,00')]);
        $this->inOrder($dashboard, ['Solde des flux', $this->euros('806,01'), 'Reste à vivre après charges fixes', $this->euros('1 286,51'), '2 charge(s) fixe(s) payée(s)', $this->euros('713,49'), 'Liquidités disponibles au 15/06/2026', $this->euros('1 984,03')]);
        $this->inOrder($dashboard, ['Abonnements payés sur la période', $this->euros('13,49'), '1 paiement(s).', 'Dépenses exceptionnelles', $this->euros('300,00'), '1 opération(s)']);
        $dashboard->assertSee('Compte commun ('.$this->euros('160,00').'), Courant Alice ('.$this->euros('1 824,03').')', false)->assertSee('2 opération(s) sans catégorie');
        // The accounts page gives the same balance, not the one the lines to come would make (1 008,31).
        Livewire::actingAs($this->alice)->test(Accounts::class)->assertSee($this->euros('1 824,03'))->assertDontSee($this->euros('1 008,31'));

        // The analyses: June beside May (13,49 spent), whole or at equal dates — the 1st to the 14th —, and month by month.
        $analyses = Livewire::actingAs($this->alice)->test(Analyses::class)->assertSee('Juin 2026 comparé à mai 2026');
        $this->inOrder($analyses, ['Revenus encaissés', $this->euros('0,00'), $this->euros('2 000,00'), 'Dépenses effectuées', $this->euros('13,49'), $this->euros('1 133,99'), 'dont dépenses exceptionnelles', $this->euros('0,00'), $this->euros('300,00')]);
        $this->inOrder($analyses, ['Solde des flux', $this->euros('-13,49'), $this->euros('806,01')]);
        $this->inOrder($analyses, ['Voir les chiffres', 'Mai 2026', $this->euros('13,49'), $this->euros('0,00'), 'Juin 2026', '(mois non terminé)', $this->euros('1 133,99'), $this->euros('2 000,00')]);
        $equal = Livewire::actingAs($this->alice)->withQueryParams(['date-egale' => '1'])->test(Analyses::class)->assertSee('Comparaison à date égale.');
        $this->inOrder($equal, ['Revenus encaissés', $this->euros('0,00'), $this->euros('2 000,00'), 'Dépenses effectuées', $this->euros('13,49'), $this->euros('1 133,99')]);

        // The 30th: the same pages give the figures of the whole month, the lines entered in advance included.
        $this->travelTo('2026-06-30 12:00');
        $dashboard = Livewire::actingAs($this->alice)->test(Dashboard::class)->assertSee('Juin 2026');
        $this->inOrder($dashboard, ['Revenus encaissés', $this->euros('2 500,00'), 'Dépenses effectuées', $this->euros('2 392,48'), 'Entrées de fonds', $this->euros('30,00'), 'Sorties de fonds', $this->euros('150,00'), 'Ajustements', $this->euros('12,77')]);
        $this->inOrder($dashboard, ['Solde des flux', $this->euros('-12,48'), 'Reste à vivre après charges fixes', $this->euros('1 073,02'), '4 charge(s) fixe(s) payée(s)', $this->euros('1 426,98'), 'Liquidités disponibles au 30/06/2026', $this->euros('1 173,31')]);
        $this->inOrder($dashboard, ['Abonnements payés sur la période', $this->euros('26,98'), '2 paiement(s).', 'Dépenses exceptionnelles', $this->euros('700,00'), '2 opération(s)']);
        $dashboard->assertSee('4 opération(s) sans catégorie');
        Livewire::actingAs($this->alice)->test(Accounts::class)->assertSee($this->euros('1 008,31'));
        $analyses = Livewire::actingAs($this->alice)->test(Analyses::class);
        $this->inOrder($analyses, ['Revenus encaissés', $this->euros('0,00'), $this->euros('2 500,00'), 'Dépenses effectuées', $this->euros('13,49'), $this->euros('2 392,48')]);

        // The pages wrote nothing in the register.
        $this->assertSame($written, $this->written());
    }

    public function test_each_figure_leads_to_its_lines_and_one_filter_lists_the_lines_dated_after_today(): void
    {
        $this->june();
        $june = ['du' => '2026-06-01', 'au' => '2026-06-30'];
        $totals = Analysis::totals(Period::month(2026, 6));

        // The links of the pages: each lists the lines of its figure and no line dated after today.
        // Expenses: Opb, the subscription, Opc, Opd and Ope. Fixed charges: Opb and the subscription.
        $this->assertSame([[5, -113399], [1, 200000], [0, 0], [1, -6000], [1, 500], [2, -71349], [1, -30000]], [
            $this->sum($this->alice, $june + ['type' => 'expense']), $this->sum($this->alice, $june + ['type' => 'income']),
            $this->sum($this->alice, $june + ['type' => 'funds_in']), $this->sum($this->alice, $june + ['type' => 'funds_out']),
            $this->sum($this->alice, $june + ['type' => 'adjustment']), $this->sum($this->alice, $june + ['fixe' => '1']), $this->sum($this->alice, $june + ['exceptionnelle' => '1']),
        ]);
        $this->assertSame(
            [$totals['expense'], $totals['income'], $totals['funds_in'], $totals['funds_out'], $totals['adjustments'], $totals['fixed_charges'], $totals['exceptional']],
            array_map(fn (array $more) => $this->sum($this->alice, $june + $more)[1], [['type' => 'expense'], ['type' => 'income'], ['type' => 'funds_in'], ['type' => 'funds_out'], ['type' => 'adjustment'], ['fixe' => '1'], ['exceptionnelle' => '1']]),
        );
        foreach (Analysis::byCategory(Period::month(2026, 6)) as $kind => $rows) {
            foreach ($rows as $row) {
                $this->assertSame([$row['count'], $row['total']], $this->sum($this->alice, $june + ['type' => $kind, 'categorie' => $row['category']?->id ?? 'none']), $row['category']?->name ?? 'Non catégorisé');
            }
        }
        $this->assertSame([$totals['uncategorised'], ['Ope', 'PRLV SEPA STREAMFLIX']], [2, $this->listed($this->alice, $june + ['categorie' => 'none'])]);
        $this->assertSame(['Opb', 'Opc', 'Opd', 'Ope', 'PRLV SEPA STREAMFLIX'], $this->listed($this->alice, $june + ['type' => 'expense']));
        // A narrower perimeter, as the pages name it: the current account alone, 1 133,99 - 40,00.
        $this->assertSame([4, -109399], $this->sum($this->alice, $june + ['compte' => $this->courant->id, 'type' => 'expense']));

        // Without any of these filters, the register of June lists everything: 8 lines until today, 9 after.
        $this->assertSame(17, $this->register($this->alice, $june)->viewData('lines')->total());
        // One filter lists the lines dated after today, those of July too — with what each will be, and that it is not counted.
        $future = ['Ajustement de test', 'Opfa', 'Opfb', 'Opfc', 'Opfd', 'Opfe', 'Opff', 'Opfh', 'Opfz', 'PRLV SEPA STREAMFLIX'];
        $this->assertSame($future, $this->listed($this->alice, ['futur' => '1']));
        $page = $this->register($this->alice, ['futur' => '1'])->assertSet('future', '1')->assertSee('Seules les opérations datées après aujourd\'hui sont listées.', false)
            ->assertSee('datée dans le futur · non comptée avant le 20/06/2026')->assertSee('datée dans le futur · non comptée avant le 06/07/2026')
            ->assertDontSee('Opa')->assertDontSee('Opg');
        $this->assertSame(10, substr_count($page->html(), 'datée dans le futur · non comptée avant le'));
        $this->assertSame(['Opfe', 'Opfh'], $this->listed($this->alice, ['futur' => '1', 'compte' => $this->joint->id]));
        $this->assertSame(['Opfb'], $this->listed($this->alice, ['futur' => '1', 'q' => 'opfb']));
        // Asked together with a filter of what counts, it lists nothing: these lines count nowhere yet.
        foreach ([['type' => 'expense'], ['type' => 'income'], ['type' => 'funds_in'], ['type' => 'funds_out'], ['type' => 'adjustment'], ['fixe' => '1'], ['exceptionnelle' => '1'], ['categorie' => 'none']] as $counted) {
            $this->assertSame([], $this->listed($this->alice, ['futur' => '1'] + $counted), json_encode($counted));
        }
        // The filter is one of those the page clears, and anything but "1" in the address asks for nothing.
        $page->call('clearFilters')->assertSet('future', '');
        $this->assertSame(20, $this->register($this->alice, ['futur' => 'oui'])->viewData('lines')->total());

        // The 30th: the same links list the whole month, and the filter the one line still to come.
        $this->travelTo('2026-06-30 12:00');
        $this->assertSame([[10, -239248], [2, 250000], [1, 3000], [2, -15000], [2, 1277], [4, -142698], [2, -70000]], [
            $this->sum($this->alice, $june + ['type' => 'expense']), $this->sum($this->alice, $june + ['type' => 'income']),
            $this->sum($this->alice, $june + ['type' => 'funds_in']), $this->sum($this->alice, $june + ['type' => 'funds_out']),
            $this->sum($this->alice, $june + ['type' => 'adjustment']), $this->sum($this->alice, $june + ['fixe' => '1']), $this->sum($this->alice, $june + ['exceptionnelle' => '1']),
        ]);
        $this->assertSame(['Opfz'], $this->listed($this->alice, ['futur' => '1']));
    }

    public function test_a_transfer_with_one_line_dated_after_today_keeps_its_rule_in_every_perimeter(): void
    {
        // Four confirmed transfers, each with one line dated after today:
        // 300,00 left the current account on the 10th, and reach the savings on the 20th;
        // 100,00 reached the current account on the 11th, and leave the savings on the 25th;
        // 50,00 left the current account on the 12th, and reach the joint account on the 22nd;
        // 20,00 left the joint account on the 13th, and reach the current account on the 23rd.
        $leg = fn (string $label, int $cents): Transaction => Transaction::query()->where('label', $label)->where('amount_cents', $cents)->sole();
        Transfer::between($this->courant, $this->livret, 30000, CarbonImmutable::parse('2026-06-10'), 'Opt');
        $this->postdate($leg('Opt', 30000), '2026-06-20');
        Transfer::between($this->livret, $this->courant, 10000, CarbonImmutable::parse('2026-06-11'), 'Opu');
        $this->postdate($leg('Opu', -10000), '2026-06-25');
        Transfer::between($this->courant, $this->joint, 5000, CarbonImmutable::parse('2026-06-12'), 'Opv');
        $this->postdate($leg('Opv', 5000), '2026-06-22');
        Transfer::between($this->joint, $this->courant, 2000, CarbonImmutable::parse('2026-06-13'), 'Opw');
        $this->postdate($leg('Opw', 2000), '2026-06-23');
        $written = $this->written();
        $june = ['du' => '2026-06-01', 'au' => '2026-06-30'];

        // The 15th. Each line counts in the balance of its account on its own day, and not before:
        // 1 000,00 - 300,00 + 100,00 - 50,00 = 750,00 ; 5 000,00 ; 200,00 - 20,00 = 180,00.
        $this->assertSame([75000, 500000, 18000], $this->balances());
        // A perimeter that holds both accounts of a transfer: internal, whichever of its lines is still to come —
        // the line that came does not pass for funds going out because the other has not. Nothing enters, nothing leaves.
        $this->assertSame([0, 0], $this->funds());
        // The current account and the savings hold the first two transfers whole: only the 50,00 sent to the joint account left.
        $this->assertSame([0, -5000], $this->funds([$this->courant, $this->livret]));
        // The current and the joint accounts hold the last two whole: 100,00 came from the savings, 300,00 left for them.
        $this->assertSame([10000, -30000], $this->funds([$this->courant, $this->joint]));
        // A perimeter that holds one account: its line that came is funds entering or leaving it; its line to come is nothing yet.
        $this->assertSame([10000, -35000], $this->funds([$this->courant]));   // + 100,00 ; - 300,00 - 50,00
        $this->assertSame([0, 0], $this->funds([$this->livret]));
        $this->assertSame([0, -2000], $this->funds([$this->joint]));
        // The savings and the joint account together hold both lines of no transfer: 20,00 left for the current account.
        $this->assertSame([0, -2000], $this->funds([$this->livret, $this->joint]));
        // The register tells the same: internal for who sees both lines, and the lists of funds follow the perimeter.
        $natures = Transaction::query()->withNature()->get()->map(fn (Transaction $line) => $line->nature())->unique()->values()->all();
        $this->assertSame([TransactionNature::InternalTransfer], $natures);
        $this->assertSame([[0, 0], [0, 0]], [$this->sum($this->alice, $june + ['type' => 'funds_out']), $this->sum($this->alice, $june + ['type' => 'funds_in'])]);
        $this->assertSame([[2, -35000], [1, 10000]], [$this->sum($this->alice, $june + ['compte' => $this->courant->id, 'type' => 'funds_out']), $this->sum($this->alice, $june + ['compte' => $this->courant->id, 'type' => 'funds_in'])]);
        $this->assertSame([[0, 0], [0, 0]], [$this->sum($this->alice, $june + ['compte' => $this->livret->id, 'type' => 'funds_out']), $this->sum($this->alice, $june + ['compte' => $this->livret->id, 'type' => 'funds_in'])]);
        $this->assertSame([8, 4], [$this->register($this->alice, ['type' => 'transfer'])->viewData('lines')->total(), $this->register($this->alice, ['futur' => '1'])->viewData('lines')->total()]);

        // Bob sees the joint account alone. The 20,00 that left it are funds going out, whether the line he
        // cannot see has come or not; the 50,00 to come are nothing yet.
        $this->actingAs($this->bob);
        $this->assertSame([[0, -2000], 18000], [$this->funds(), $this->joint->balanceOn()]);
        $this->assertSame([[1, -2000], [0, 0]], [$this->sum($this->bob, $june + ['type' => 'funds_out']), $this->sum($this->bob, $june + ['type' => 'funds_in'])]);
        $this->assertSame(['Opv'], $this->listed($this->bob, ['futur' => '1']));
        $this->actingAs($this->alice);

        // The 22nd: the savings and the joint account received what was sent to them. 5 000,00 + 300,00 ; 180,00 + 50,00.
        $this->travelTo('2026-06-22 09:00');
        $this->assertSame([75000, 530000, 23000], $this->balances());
        $this->assertSame([[0, 0], [10000, -35000], [30000, 0], [5000, -2000]], [$this->funds(), $this->funds([$this->courant]), $this->funds([$this->livret]), $this->funds([$this->joint])]);
        $this->assertSame([[0, -5000], [10000, -30000]], [$this->funds([$this->courant, $this->livret]), $this->funds([$this->courant, $this->joint])]);
        $this->actingAs($this->bob);
        $this->assertSame([5000, -2000], $this->funds());
        $this->actingAs($this->alice);

        // The 25th: every line counts. The accounts hold together what they held before the four transfers:
        // 770,00 + 5 200,00 + 230,00 = 6 200,00 = 1 000,00 + 5 000,00 + 200,00 (R-07).
        $this->travelTo('2026-06-25 09:00');
        $this->assertSame([77000, 520000, 23000], $this->balances());
        $this->assertSame([[0, 0], [12000, -35000], [30000, -10000], [5000, -2000]], [$this->funds(), $this->funds([$this->courant]), $this->funds([$this->livret]), $this->funds([$this->joint])]);
        // The 20,00 that reached the current account on the 23rd came from outside the current account and the savings.
        $this->assertSame([[2000, -5000], [10000, -30000]], [$this->funds([$this->courant, $this->livret]), $this->funds([$this->courant, $this->joint])]);
        $this->assertSame([[2, -35000], [2, 12000]], [$this->sum($this->alice, $june + ['compte' => $this->courant->id, 'type' => 'funds_out']), $this->sum($this->alice, $june + ['compte' => $this->courant->id, 'type' => 'funds_in'])]);
        $this->assertSame($written, $this->written());
    }

    public function test_a_statement_line_dated_after_today_is_invalid_and_the_other_lines_are_imported(): void
    {
        $import = $this->statement([
            ['12/06/2026', 'CB LIBRAIRIE MARTIN', '-23,50'],
            ['15/06/2026', 'CB CAFE DE LA GARE', '-1,20'],
            ['16/06/2026', 'PRLV ELECTRICITE', '-61,37'],
            ['30/06/2026', 'VIR SALAIRE EXEMPLE SA', '2 500,00'],
        ]);

        // The preview: the lines of tomorrow and of the 30th are invalid, with their reason; nothing of them is kept but what the file says.
        $this->assertSame([[1, 'new', '2026-06-12', -2350, null], [2, 'new', '2026-06-15', -120, null], [3, 'invalid', null, null, null], [4, 'invalid', null, null, null]], $this->rows($import));
        $this->assertSame(
            ['Datée dans le futur (16/06/2026) : une opération n’est importée qu’à partir de son jour.', 'Datée dans le futur (30/06/2026) : une opération n’est importée qu’à partir de son jour.'],
            DB::table('import_rows')->where('import_id', $import->id)->whereNotNull('error')->orderBy('position')->pluck('error')->all(),
        );
        $page = Livewire::actingAs($this->alice)->test(ImportPage::class, ['id' => $import->id])->assertSee('Étape 3 sur 4')->call('showAllLines')
            ->assertSee('Ligne invalide')->assertSee('Datée dans le futur (16/06/2026)')->assertSee('Datée dans le futur (30/06/2026)')
            ->assertSee('PRLV ELECTRICITE')->assertSee('16/06/2026 · PRLV ELECTRICITE · -61,37');
        $summary = $page->viewData('summary');
        // Out: -23,50 - 1,20 = -24,70 ; the income of the 30th is not announced.
        $this->assertSame([4, ['new' => 2, 'invalid' => 2], ['created' => 2, 'invalid' => 2], 0, -2470, 0, -2470], [$summary['lines'], $summary['classes'], $summary['outcomes'], $summary['in'], $summary['out'], $summary['created_in'], $summary['created_out']]);
        $this->assertSame(['2026-06-12', '2026-06-15'], [$summary['from']->toDateString(), $summary['to']->toDateString()]);
        // No choice is offered for such a line.
        $page->call('decide', 3, 'create')->assertHasErrors('import');
        $this->assertSame(0, DB::table('transactions')->count());

        // They are announced with their reason, counted together, and the statement is not confirmed without saying so (AD-031).
        $page->assertSee('2 ligne(s) sur 4 ne peuvent pas être importées')->assertSee('2 ligne(s) — Datée dans le futur : une opération n’est importée qu’à partir de son jour.');
        $page->call('confirm')->assertHasErrors('import');
        $this->assertSame(0, DB::table('transactions')->count());

        // Accepted on this preview: the two other lines are written, and the report keeps the two invalid lines with their reason.
        $page->set('withoutInvalid', true)->call('confirm')->assertHasNoErrors()->assertSee('Étape 4 sur 4')
            ->assertSee('Invalide')->assertSee('Datée dans le futur (16/06/2026)')->assertSee('Datée dans le futur (30/06/2026)');
        $this->assertStringContainsString(' Créées 2 ', self::pageText($page));
        $this->assertStringContainsString(' Ignorées 0 ', self::pageText($page));
        $this->assertStringContainsString(' Invalides 2 ', self::pageText($page));
        $this->assertSame([[1, 'new', '2026-06-12', -2350, 'created'], [2, 'new', '2026-06-15', -120, 'created'], [3, 'invalid', null, null, 'invalid'], [4, 'invalid', null, null, 'invalid']], $this->rows($import));
        $this->assertSame([['2026-06-12', -2350], ['2026-06-15', -120]], DB::table('transactions')->orderBy('booked_on')->get()->map(fn (object $line) => [$line->booked_on, $line->amount_cents])->all());
        // 1 000,00 - 23,50 - 1,20 = 975,30.
        $this->assertSame(97530, $this->courant->balanceOn());

        // The same statement on the 16th: its line of that day is new, the two others are found, the last is still invalid.
        $this->travelTo('2026-06-16 10:00');
        $again = $this->statement([
            ['12/06/2026', 'CB LIBRAIRIE MARTIN', '-23,50'],
            ['15/06/2026', 'CB CAFE DE LA GARE', '-1,20'],
            ['16/06/2026', 'PRLV ELECTRICITE', '-61,37'],
            ['30/06/2026', 'VIR SALAIRE EXEMPLE SA', '2 500,00'],
        ]);
        $this->assertSame(['probable', 'probable', 'new', 'invalid'], array_column($this->rows($again), 1));
        $this->assertStringContainsString('acceptez explicitement l’import sans elles', $this->refusal(fn () => $again->confirm($again->state())));
        $this->assertSame(2, DB::table('transactions')->count());
        $again->confirm($again->state(), withoutInvalid: true);
        // 975,30 - 61,37 = 913,93.
        $this->assertSame([3, 91393], [DB::table('transactions')->count(), $this->courant->balanceOn()]);
    }

    public function test_confirming_never_writes_a_line_that_is_after_today_by_then(): void
    {
        // The day is not the one the preview saw: the clock of the installation, one day ahead, is put right.
        $import = $this->statement([['12/06/2026', 'CB LIBRAIRIE MARTIN', '-23,50'], ['15/06/2026', 'CB CAFE DE LA GARE', '-1,20']]);
        $this->assertSame(['new', 'new'], array_column($this->rows($import), 1));
        $this->travelTo('2026-06-14 12:00');
        // Nothing is written: the line of the 15th is now invalid, and the preview is to be looked at again.
        $this->assertStringContainsString('l’une de ses lignes est désormais datée dans le futur : vérifiez-la de nouveau avant de confirmer', $this->refusal(fn () => $import->confirm($import->state())));
        $this->assertSame([0, 'draft'], [DB::table('transactions')->count(), DB::table('imports')->where('id', $import->id)->value('status')]);
        $this->assertSame([[1, 'new', '2026-06-12', -2350, null], [2, 'invalid', null, null, null]], $this->rows($import));
        $this->assertSame('Datée dans le futur (15/06/2026) : une opération n’est importée qu’à partir de son jour.', DB::table('import_rows')->where('import_id', $import->id)->where('position', 2)->value('error'));
        // Looked at again: the statement now has a line that cannot be imported, and is confirmed only without it, accepted (AD-031).
        $this->assertStringContainsString('acceptez explicitement l’import sans elles', $this->refusal(fn () => $import->confirm($import->state())));
        $this->assertSame(0, DB::table('transactions')->count());
        // Accepted: the other line is written, alone.
        $import->confirm($import->state(), withoutInvalid: true);
        $this->assertSame([['2026-06-12', -2350]], DB::table('transactions')->get()->map(fn (object $line) => [$line->booked_on, $line->amount_cents])->all());

        // A preview older than the rule: a draft that still holds, as valid, a line dated after today.
        $this->travelTo('2026-06-15 12:00');
        $old = $this->statement([['13/06/2026', 'CB BOULANGERIE PETIT', '-4,10'], ['15/06/2026', 'CB PRESSE DU CENTRE', '-2,30']]);
        DB::table('import_rows')->where('import_id', $old->id)->where('position', 2)->update(['booked_on' => '2026-06-20']);
        $page = Livewire::actingAs($this->alice)->test(ImportPage::class, ['id' => $old->id])->assertSee('Étape 3 sur 4')->assertDontSee('Datée dans le futur');
        $page->call('confirm')->assertHasErrors('import')->assertSee('Étape 3 sur 4')->call('showAllLines')->assertSee('Datée dans le futur (20/06/2026)');
        $this->assertSame(1, DB::table('transactions')->count());
        // The preview is shown again with its invalid line: confirming it is asked again, and needs the acceptance.
        $page->assertSet('withoutInvalid', false)->call('confirm')->assertHasErrors('import');
        $this->assertSame(1, DB::table('transactions')->count());
        $page->set('withoutInvalid', true)->call('confirm')->assertHasNoErrors()->assertSee('Étape 4 sur 4');
        $this->assertStringContainsString('Créées 1 ', self::pageText($page));
        $this->assertSame([[1, 'new', '2026-06-13', -410, 'created'], [2, 'invalid', null, null, 'invalid']], $this->rows($old));

        // Whatever was confirmed, no line of the register is dated after today.
        $this->assertSame(['2026-06-12', '2026-06-13'], DB::table('transactions')->orderBy('booked_on')->pluck('booked_on')->all());
    }

    public function test_an_opening_balance_is_not_dated_after_today_and_one_already_there_stays(): void
    {
        $refusal = 'La date du solde initial ne peut pas être postérieure à aujourd’hui';
        $page = Livewire::actingAs($this->alice)->test(Accounts::class);

        // A new account: refused for tomorrow, accepted for today.
        $page->set('new.name', 'Compte à venir')->set('new.opening_balance', '100,00')->set('new.opening_on', '2026-06-16')->call('create')
            ->assertHasErrors('new.opening_on')->assertSee($refusal);
        $this->assertSame(0, DB::table('accounts')->where('name', 'Compte à venir')->count());
        $page->set('new.opening_on', '2026-06-15')->call('create')->assertHasNoErrors();
        $new = Account::query()->where('name', 'Compte à venir')->sole();
        $this->assertSame(['2026-06-15', 10000], [$new->opening_balance_on->toDateString(), $new->balanceOn()]);

        // An account that has one: its day does not move after today, on the screen or in the model.
        Livewire::actingAs($this->alice)->test(Accounts::class)->call('startEditing', $this->courant->id)->set('edit.opening_on', '2026-06-16')->call('update')
            ->assertHasErrors('edit.opening_on')->assertSee($refusal);
        $this->assertStringStartsWith($refusal, $this->refusal(fn () => $this->courant->update(['opening_balance_on' => '2026-07-01'])));
        $this->assertStringStartsWith($refusal, $this->refusal(fn () => Account::factory()->ownedBy($this->alice)->opening(0, '2026-06-16')->create()));
        $this->assertSame(['2025-12-31', 100000], [DB::table('accounts')->where('id', $this->courant->id)->value('opening_balance_on'), $this->courant->refresh()->balanceOn()]);

        // An opening balance that was dated after today before the rule — 500,00 at the end of the 1st of July —
        // is not changed: the balance is unknown before that day, as before any opening balance, and is not counted for zero.
        $old = Account::factory()->ownedBy($this->alice)->opening(50000, '2026-06-01')->create(['name' => 'Compte ouvert en avance']);
        DB::table('accounts')->where('id', $old->id)->update(['opening_balance_on' => '2026-07-01']);
        $old->refresh();
        $line = $this->postdate($this->line($old, '2026-06-02', -1000, 'Opx'), '2026-07-05');
        $this->assertSame([null, null, 50000, 50000], [$old->balanceOn(), $old->balanceOn(CarbonImmutable::parse('2026-06-30')), $old->balanceOn(CarbonImmutable::parse('2026-07-01')), $old->balanceOn(CarbonImmutable::parse('2026-07-10'))]);
        $this->assertSame(1, Analysis::liquidity(CarbonImmutable::today(), [$old])['unknown']);
        // Its name and its amount are corrected while its day stays; the day goes to today or before, not to another day to come.
        $edit = fn (): Testable => Livewire::actingAs($this->alice)->test(Accounts::class)->call('startEditing', $old->id)->assertSet('edit.opening_on', '2026-07-01');
        $edit()->set('edit.name', 'Compte renommé')->set('edit.opening_balance', '600,00')->call('update')->assertHasNoErrors();
        $this->assertSame(['Compte renommé', 60000, '2026-07-01'], [$old->refresh()->name, $old->opening_balance_cents, $old->opening_balance_on->toDateString()]);
        $edit()->set('edit.opening_on', '2026-07-02')->call('update')->assertHasErrors('edit.opening_on')->assertSee($refusal);
        $this->assertSame('2026-07-01', DB::table('accounts')->where('id', $old->id)->value('opening_balance_on'));

        // Its day comes, then the day of its line: 600,00, then 600,00 - 10,00 — nothing was written meanwhile.
        $this->travelTo('2026-07-01 09:00');
        $this->assertSame(60000, $old->balanceOn());
        $this->travelTo('2026-07-05 09:00');
        $this->assertSame([59000, '2026-07-05'], [$old->balanceOn(), DB::table('transactions')->where('id', $line->id)->value('booked_on')]);

        // Brought back to today or before, it is an opening balance like any other.
        $this->travelTo('2026-06-15 12:00');
        $edit()->set('edit.opening_on', '2026-06-10')->call('update')->assertHasNoErrors();
        $this->assertSame(60000, $old->refresh()->balanceOn());
    }

    public function test_nothing_of_a_line_dated_after_today_reaches_anybody_else(): void
    {
        $this->june();
        $private = Transaction::query()->where('label', 'Opfb')->sole();
        $nothing = [0, 0, 0, 0, 0, 0, 0, 0, null, 0, 0, 0, 0, 0];

        // The filter lists what its reader sees, and nothing else: for Bob, the lines of the joint account;
        // for Carol, of another household, and for the administrator, nothing — whatever account the address names.
        $this->assertSame(['Opfe', 'Opfh'], $this->listed($this->bob, ['futur' => '1']));
        $this->register($this->bob, ['futur' => '1'])->assertDontSee('Opfb')->assertDontSee('Opfa')->assertDontSee('STREAMFLIX')->assertDontSee('20/06/2026');
        foreach ([$this->bob, $this->carol, $this->admin] as $reader) {
            $this->assertSame([], $this->listed($reader, ['futur' => '1', 'compte' => $this->courant->id]), $reader->name);
            $this->assertSame([], $this->listed($reader, ['futur' => '1', 'q' => 'Opfb']), $reader->name);
            $this->register($reader)->call('startEditing', $private->id)->assertNotFound();
        }
        foreach ([$this->carol, $this->admin] as $reader) {
            $this->assertSame([], $this->listed($reader, ['futur' => '1']), $reader->name);
            $this->register($reader, ['futur' => '1'])->assertSee('Aucune opération ne correspond.')->assertDontSee('datée dans le futur · non comptée');
            $this->register($reader, ['futur' => '1', 'compte' => $this->joint->id])->assertSee('Aucune opération ne correspond.');
        }

        // Their figures hold nothing of it, before its day or after: for Bob the joint account alone, for the others nothing.
        $figures = function (User $reader) {
            $this->actingAs($reader);

            return [$this->totals(6), $this->categories(6), Analysis::liquidity(CarbonImmutable::today())['total']];
        };
        $this->assertSame([[0, -4000, 0, 0, 0, -4000, 0, 0, null, 0, 0, 0, 0, 1], ['expense' => [[null, -4000, 1]], 'income' => []], 16000], $figures($this->bob));
        $this->assertSame([$nothing, ['expense' => [], 'income' => []], 0], $figures($this->carol));
        $this->assertSame([$nothing, ['expense' => [], 'income' => []], 0], $figures($this->admin));
        Livewire::actingAs($this->bob)->test(Dashboard::class)->assertDontSee($this->euros('1 133,99'))->assertDontSee($this->euros('2 392,48'))->assertDontSee('Courant Alice');

        // The 30th: 40,00 + 25,00 spent and 30,00 received on the joint account; 160,00 - 25,00 + 30,00 there.
        $this->travelTo('2026-06-30 12:00');
        $this->assertSame([[0, -6500, 3000, 0, 0, -3500, 0, 0, null, 0, 0, 0, 0, 2], ['expense' => [[null, -6500, 2]], 'income' => []], 16500], $figures($this->bob));
        $this->assertSame([$nothing, ['expense' => [], 'income' => []], 0], $figures($this->carol));
        $this->assertSame([$nothing, ['expense' => [], 'income' => []], 0], $figures($this->admin));
        $this->assertSame([], $this->listed($this->bob, ['futur' => '1']));
        Livewire::actingAs($this->bob)->test(Dashboard::class)->assertDontSee($this->euros('2 392,48'))->assertDontSee('Courant Alice');
    }
}
