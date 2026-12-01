<?php

namespace Tests\Feature\Finance;

use App\Enums\AccountType;
use App\Enums\CategoryKind;
use App\Enums\TransactionKind;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Totals, indicators, sums by category and by month (docs/FINANCE.md R-19 to R-21; INV-08, INV-16, INV-18).
 *
 * One synthetic register for a household of two and a stranger. Every expected amount is worked
 * out by hand from the table in setUp(), and checked a second way against the balances of the
 * accounts, which another part of the code computes: what entered a perimeter is what its
 * balances gained.
 */
class AnalysisTest extends TestCase
{
    use RefreshDatabase;

    private Household $household;

    private User $alice;

    private User $bob;

    /** Of another household. */
    private User $carol;

    private Account $checking;

    private Account $savings;

    private Account $joint;

    private Account $bobChecking;

    protected function setUp(): void
    {
        parent::setUp();

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create();
        $this->bob = User::factory()->inHousehold($this->household)->create();
        $this->carol = User::factory()->inHousehold(Household::factory()->create())->create();

        // Opening balances at the end of 2025: 1 000,00 + 5 000,00 + 200,00 for Alice, 300,00 more for Bob.
        $this->checking = Account::factory()->ownedBy($this->alice)->opening(100000, '2025-12-31')->create(['name' => 'Courant Alice']);
        $this->savings = Account::factory()->ownedBy($this->alice)->opening(500000, '2025-12-31')->create(['name' => 'Livret Alice', 'type' => AccountType::Savings]);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(20000, '2025-12-31')->create(['name' => 'Compte commun']);
        $this->bobChecking = Account::factory()->ownedBy($this->bob)->opening(30000, '2025-12-31')->create(['name' => 'Courant Bob']);

        // Labels are made-up words: the dictionary knows none, so only the choices below categorise.
        $this->actingAs($this->alice);
        // January 2026, private account of Alice.
        $this->line($this->checking, '2026-01-05', 250000, 'Opa', 'work.salary');
        $this->line($this->checking, '2026-01-06', -80000, 'Opb', 'housing.rent', fixed: true);
        $this->line($this->checking, '2026-01-10', -12050, 'Opc', 'food.groceries');
        $this->line($this->checking, '2026-01-12', -4599, 'Opd', 'food.restaurants');
        $this->line($this->checking, '2026-01-15', 2000, 'Ope', 'food.groceries');       // a refund
        $this->line($this->checking, '2026-01-20', -3000, 'Opf');                         // uncategorised
        $this->line($this->checking, '2026-01-21', 1500, 'Opg');                          // uncategorised
        $this->line($this->checking, '2026-01-25', 0, 'Oph');                             // a line of zero
        $this->line($this->checking, '2026-01-14', -1000, 'Opo', 'other-income');         // income given back
        $this->line($this->checking, '2026-01-11', -99999, 'Opp', 'food.groceries')->delete();
        Transfer::between($this->checking, $this->savings, 20000, CarbonImmutable::parse('2026-01-28'), 'Opi');
        // A transfer that leaves at the end of January and arrives in February.
        Transfer::link($this->line($this->checking, '2026-01-30', -50000, 'Opj'), $this->line($this->joint, '2026-02-01', 50000, 'Opjj'), confirmed: true);
        $adjustment = new Transaction(['amount_cents' => 123, 'booked_on' => '2026-01-31', 'label' => 'Ajustement de test']);
        $adjustment->account_id = $this->checking->id;
        $adjustment->kind = TransactionKind::Adjustment;
        $adjustment->save();
        // January, joint account.
        $this->line($this->joint, '2026-01-08', -6000, 'Opk', 'housing.energy', fixed: true);
        $this->line($this->joint, '2026-01-18', -9000, 'Opl', 'food.groceries');
        // February.
        $this->line($this->checking, '2026-02-05', 250000, 'Opq', 'work.salary');
        $this->line($this->checking, '2026-02-06', -82000, 'Opr', 'housing.rent', fixed: true);
        $this->line($this->checking, '2026-02-10', -15000, 'Ops', 'food.groceries');
        $this->line($this->joint, '2026-02-12', -3000, 'Opt', 'housing.energy');
        $garden = new Category(['name' => 'Jardin secret']);
        $garden->user_id = $this->alice->id;
        $garden->kind = CategoryKind::Expense;
        $garden->save();
        $this->line($this->checking, '2026-02-15', -2500, 'Opu')->categorise($garden);

        // January, private account of Bob.
        $this->actingAs($this->bob);
        $this->line($this->bobChecking, '2026-01-09', -7777, 'Opm', 'leisure');

        $this->actingAs($this->alice);
    }

    private function line(Account $account, string $on, int $cents, string $label, ?string $code = null, bool $fixed = false): Transaction
    {
        $line = Transaction::factory()->on($account)->create(['booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
        $this->assertNull($line->category_id, "The label « {$label} » must not be known to the dictionary.");
        if ($code !== null) {
            $line->categorise(Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', $code)->sole());
        }
        if ($fixed) {
            $line->fixed_charge = true;
            $line->save();
        }

        return $line;
    }

    /** What the balances of these accounts gained from the end of a day to the end of another. */
    private function gained(array $accounts, string $after, string $until): int
    {
        return array_sum(array_map(fn (Account $account) => $account->balanceOn(CarbonImmutable::parse($until)) - $account->balanceOn(CarbonImmutable::parse($after)), $accounts));
    }

    /**
     * @param  list<array{category: ?Category, total: int, count: int, subs?: list<array{category: ?Category, total: int, count: int}>}>  $rows
     * @return list<array<int|string, mixed>> name — a dash for none —, total, count and sub-categories alike, in the order given
     */
    private function named(array $rows): array
    {
        return array_map(fn (array $row) => array_merge(
            [$row['category']?->name ?? '—', $row['total'], $row['count']],
            isset($row['subs']) ? [$this->named($row['subs'])] : [],
        ), $rows);
    }

    public function test_totals_and_indicators_of_a_month_for_every_account_of_the_reader(): void
    {
        $january = Analysis::totals(Period::month(2026, 1));

        // Income: 2 500,00 + 15,00 uncategorised - 10,00 given back.
        $this->assertSame(250500, $january['income']);
        // Expenses: 800,00 + 120,50 + 45,99 - 20,00 refunded + 30,00 + 60,00 + 90,00; the removed line counts nowhere.
        $this->assertSame(-112649, $january['expense']);
        // Both transfers stay inside what Alice sees — even the one whose other line is booked in February.
        $this->assertSame(0, $january['funds_in']);
        $this->assertSame(0, $january['funds_out']);
        $this->assertSame(123, $january['adjustments']);
        // 2 505,00 - 1 126,49.
        $this->assertSame(137851, $january['flow_balance']);
        // The rent and the energy bill, marked by hand: 800,00 + 60,00. What is left: 2 505,00 - 860,00.
        $this->assertSame(-86000, $january['fixed_charges']);
        $this->assertSame(2, $january['fixed_count']);
        $this->assertSame(164500, $january['left_after_fixed_charges']);
        // Two lines without category, and the line of zero.
        $this->assertSame(3, $january['uncategorised']);

        // A second way: the balances gained the flows and the adjustment, less the 500,00 that left
        // on the 30th and had not arrived on the 31st.
        $accounts = [$this->checking, $this->savings, $this->joint];
        $this->assertSame(137851 + 123 - 50000, $this->gained($accounts, '2025-12-31', '2026-01-31'));

        $february = Analysis::totals(Period::month(2026, 2));
        $this->assertSame(250000, $february['income']);
        $this->assertSame(-102500, $february['expense']);          // 820,00 + 150,00 + 30,00 + 25,00
        $this->assertSame([0, 0, 0], [$february['funds_in'], $february['funds_out'], $february['adjustments']]);
        $this->assertSame(147500, $february['flow_balance']);
        $this->assertSame(168000, $february['left_after_fixed_charges']);   // 2 500,00 - 820,00
        $this->assertSame(0, $february['uncategorised']);
        $this->assertSame(147500 + 50000, $this->gained($accounts, '2026-01-31', '2026-02-28'));

        // Over both months the transfer astride them has left and arrived: flows and adjustments are all the balances gained.
        $both = Analysis::totals(Period::between('2026-01-01', '2026-02-28'));
        $this->assertSame(137851 + 147500, $both['flow_balance']);
        $this->assertSame($both['flow_balance'] + $both['adjustments'], $this->gained($accounts, '2025-12-31', '2026-02-28'));
        $this->assertSame($both['flow_balance'], $both['income'] + $both['expense'] + $both['funds_in'] + $both['funds_out']);
    }

    public function test_a_narrower_perimeter_turns_internal_transfers_into_funds_entering_or_leaving(): void
    {
        $january = Analysis::totals(Period::month(2026, 1), [$this->checking]);

        $this->assertSame(250500, $january['income']);
        $this->assertSame(-97649, $january['expense']);            // 800,00 + 120,50 + 45,99 - 20,00 + 30,00
        $this->assertSame(0, $january['funds_in']);
        $this->assertSame(-70000, $january['funds_out']);          // 200,00 to the savings, 500,00 to the joint account
        $this->assertSame(82851, $january['flow_balance']);        // 2 505,00 - 976,49 - 700,00
        $this->assertSame(82851 + 123, $this->gained([$this->checking], '2025-12-31', '2026-01-31'));
        // Only the rent is in this perimeter.
        $this->assertSame([-80000, 1, 170500], [$january['fixed_charges'], $january['fixed_count'], $january['left_after_fixed_charges']]);

        $february = Analysis::totals(Period::month(2026, 2), [$this->joint]);
        $this->assertSame([0, -3000, 50000, 0], [$february['income'], $february['expense'], $february['funds_in'], $february['funds_out']]);
        $this->assertSame(47000, $february['flow_balance']);
        $this->assertSame(47000, $this->gained([$this->joint], '2026-01-31', '2026-02-28'));
        // No fixed charge is marked there in February: what is left is not known, and it is not the income.
        $this->assertSame(0, $february['fixed_count']);
        $this->assertNull($february['left_after_fixed_charges']);
    }

    public function test_sums_by_category_put_refunds_and_sub_categories_where_they_belong(): void
    {
        $january = Analysis::byCategory(Period::month(2026, 1));

        // Largest first. Courses: 120,50 - 20,00 refunded + 90,00 on the joint account.
        $this->assertSame([
            ['Logement', -86000, 2, [['Loyer et charges', -80000, 1], ['Électricité et gaz', -6000, 1]]],
            ['Alimentation', -23649, 4, [['Courses', -19050, 3], ['Restaurants et cafés', -4599, 1]]],
            ['—', -3000, 1, [['—', -3000, 1]]],
        ], $this->named($january['expense']));
        $this->assertSame([
            ['Revenus d\'activité', 250000, 1, [['Salaire', 250000, 1]]],
            ['—', 1500, 1, [['—', 1500, 1]]],
            ['Autres revenus', -1000, 1, [['—', -1000, 1]]],
        ], $this->named($january['income']));

        // Each line counts once: the categories add up to the totals.
        $totals = Analysis::totals(Period::month(2026, 1));
        $this->assertSame($totals['expense'], array_sum(array_column($january['expense'], 'total')));
        $this->assertSame($totals['income'], array_sum(array_column($january['income'], 'total')));
        foreach ([...$january['expense'], ...$january['income']] as $row) {
            $this->assertSame($row['total'], array_sum(array_column($row['subs'], 'total')));
            $this->assertSame($row['count'], array_sum(array_column($row['subs'], 'count')));
        }

        // On the joint account alone.
        $this->assertSame([
            ['Alimentation', -9000, 1, [['Courses', -9000, 1]]],
            ['Logement', -6000, 1, [['Électricité et gaz', -6000, 1]]],
        ], $this->named(Analysis::byCategory(Period::month(2026, 1), [$this->joint])['expense']));
    }

    public function test_categories_of_equal_amounts_come_in_the_order_of_their_names(): void
    {
        // 60,00 of energy on the joint account in January; the same amount in two other categories.
        $this->line($this->joint, '2026-01-09', -6000, 'Opx', 'transport.fuel');
        $this->line($this->joint, '2026-01-09', -6000, 'Opy', 'health.pharmacy');
        $this->line($this->joint, '2026-01-09', -3000, 'Opz', 'health.care');
        $this->line($this->joint, '2026-01-09', -3000, 'Opzz', 'health.insurance');

        $january = Analysis::byCategory(Period::month(2026, 1), [$this->joint])['expense'];
        $this->assertSame(
            [['Santé', -12000, [['Pharmacie', -6000], ['Médecins et soins', -3000], ['Mutuelle', -3000]]], ['Alimentation', -9000, [['Courses', -9000]]], ['Logement', -6000, [['Électricité et gaz', -6000]]], ['Transports', -6000, [['Carburant', -6000]]]],
            array_map(fn (array $row) => [$row['category']->name, $row['total'], array_map(fn (array $sub) => [$sub['category']->name, $sub['total']], $row['subs'])], $january),
        );
        $this->assertSame(
            ['Santé', 'Alimentation', 'Logement', 'Transports'],
            array_map(fn (array $row) => $row['category']->name, Analysis::sideBySide($january, [])),
        );
    }

    public function test_income_and_expenses_month_by_month(): void
    {
        $this->assertSame([
            '2025-12' => ['income' => 0, 'expense' => 0],
            '2026-01' => ['income' => 250500, 'expense' => -112649],
            '2026-02' => ['income' => 250000, 'expense' => -102500],
            '2026-03' => ['income' => 0, 'expense' => 0],
        ], Analysis::monthly(CarbonImmutable::parse('2025-12-01'), CarbonImmutable::parse('2026-03-31')));

        $this->assertSame([
            '2026-01' => ['income' => 0, 'expense' => -15000],
            '2026-02' => ['income' => 0, 'expense' => -3000],
        ], Analysis::monthly(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-02-28'), [$this->joint]));
    }

    public function test_available_cash_is_the_balance_of_the_accounts_counted_as_available(): void
    {
        // A savings account is not counted unless its owner says so.
        $this->assertTrue($this->checking->available);
        $this->assertFalse($this->savings->available);

        // End of January: 1 829,74 on the current account, 50,00 on the joint one; the 5 200,00 of the savings are no cash.
        $cash = Analysis::liquidity(CarbonImmutable::parse('2026-01-31'));
        $this->assertSame(187974, $cash['total']);
        $this->assertSame(0, $cash['unknown']);
        $this->assertSame([['Compte commun', 5000], ['Courant Alice', 182974]], array_map(fn (array $entry) => [$entry['account']->name, $entry['balance']], $cash['accounts']));

        // End of February: 3 334,74 and 520,00.
        $this->assertSame(385474, Analysis::liquidity(CarbonImmutable::parse('2026-02-28'))['total']);
        $this->assertSame(52000, Analysis::liquidity(CarbonImmutable::parse('2026-02-28'), [$this->joint, $this->savings])['total']);

        // Money moved to the savings left the available cash without being spent; counting the
        // savings as available brings it back.
        $this->savings->update(['available' => true]);
        $this->assertSame(187974 + 520000, Analysis::liquidity(CarbonImmutable::parse('2026-01-31'))['total']);
    }

    public function test_a_balance_that_is_not_known_is_reported_and_never_counted_as_zero(): void
    {
        $old = Account::factory()->ownedBy($this->alice)->opening(null, null)->create(['name' => 'Ancien compte']);
        Transaction::factory()->on($old)->create(['booked_on' => '2026-01-03', 'amount_cents' => -500, 'label' => 'Opv']);

        $cash = Analysis::liquidity(CarbonImmutable::parse('2026-01-31'));
        $this->assertSame(187974, $cash['total']);      // what is known, and said to be partial
        $this->assertSame(1, $cash['unknown']);
        $this->assertSame([['Ancien compte', null], ['Compte commun', 5000], ['Courant Alice', 182974]], array_map(fn (array $entry) => [$entry['account']->name, $entry['balance']], $cash['accounts']));

        // Before the opening balances nothing is known at all.
        $before = Analysis::liquidity(CarbonImmutable::parse('2025-12-30'));
        $this->assertSame(3, $before['unknown']);
        $this->assertSame([null, null, null], array_column($before['accounts'], 'balance'));

        // An archived account keeps its place.
        $this->joint->forceFill(['archived_at' => now()])->save();
        $this->assertSame(187974, Analysis::liquidity(CarbonImmutable::parse('2026-01-31'))['total']);
        $this->assertSame(-112649 - 500, Analysis::totals(Period::month(2026, 1))['expense']);
    }

    public function test_a_period_is_said_incomplete_when_unfinished_or_older_than_the_data(): void
    {
        $today = CarbonImmutable::parse('2026-03-10');

        $this->assertSame([], Analysis::gaps(Period::month(2026, 1), null, $today));
        $this->assertSame([], Analysis::gaps(Period::month(2026, 2), [$this->joint], $today));

        $this->assertSame(['La période n’est pas terminée : elle va jusqu’au 31/03/2026.'], Analysis::gaps(Period::month(2026, 3), null, $today));

        // The accounts are known from the end of 2025: December starts before.
        $this->assertSame(
            ['Les données de « Compte commun », « Courant Alice » et « Livret Alice » commencent le 31/12/2025 : la période commence avant.'],
            Analysis::gaps(Period::month(2025, 12), null, $today),
        );
        // The year in progress is unfinished and nothing else; the year before is over, but older than the data of all three.
        $this->assertSame(['La période n’est pas terminée : elle va jusqu’au 31/12/2026.'], Analysis::gaps(Period::year(2026), [$this->checking], $today));
        $this->assertCount(1, Analysis::gaps(Period::year(2025), null, $today));

        // A period that starts the very day the data start is complete; one day earlier, it is not.
        $this->assertSame([], Analysis::gaps(Period::between('2025-12-31', '2026-01-31'), null, $today));
        $this->assertCount(1, Analysis::gaps(Period::between('2025-12-30', '2026-01-31'), null, $today));
        $this->assertSame(
            [['Compte commun', '2025-12-31'], ['Courant Alice', '2025-12-31'], ['Livret Alice', '2025-12-31']],
            Analysis::dataStarts(null),
        );

        // An older line pushes the start of the data back; an account without anything is named.
        Transaction::factory()->on($this->joint)->create(['booked_on' => '2025-11-17', 'amount_cents' => -100, 'label' => 'Opw']);
        Account::factory()->ownedBy($this->alice)->opening(null, null)->create(['name' => 'Tout neuf']);
        $this->assertSame([
            'Les données de « Courant Alice » et « Livret Alice » commencent le 31/12/2025 : la période commence avant.',
            '« Tout neuf » n’a encore aucune donnée.',
        ], Analysis::gaps(Period::month(2025, 12), null, $today));
        // Each day the data start on has its sentence, the oldest first.
        $this->assertSame([
            'Les données de « Compte commun » commencent le 17/11/2025 : la période commence avant.',
            'Les données de « Courant Alice » et « Livret Alice » commencent le 31/12/2025 : la période commence avant.',
            '« Tout neuf » n’a encore aucune donnée.',
        ], Analysis::gaps(Period::month(2025, 10), null, $today));
        $this->assertSame(['Les données de « Compte commun » commencent le 17/11/2025 : la période commence avant.'], Analysis::gaps(Period::month(2025, 11), [$this->joint], $today));
    }

    public function test_two_periods_side_by_side_category_by_category(): void
    {
        $rows = Analysis::sideBySide(Analysis::byCategory(Period::month(2026, 1))['expense'], Analysis::byCategory(Period::month(2026, 2))['expense']);

        // What weighs most in either month comes first; a category absent from a month counts zero there.
        $this->assertSame([
            ['Logement', -86000, -85000, [['Loyer et charges', -80000, -82000], ['Électricité et gaz', -6000, -3000]]],
            ['Alimentation', -23649, -15000, [['Courses', -19050, -15000], ['Restaurants et cafés', -4599, 0]]],
            ['—', -3000, 0, [['—', -3000, 0]]],
            ['Jardin secret', 0, -2500, [['—', 0, -2500]]],
        ], array_map(fn (array $row) => [
            $row['category']?->name ?? '—', $row['first'], $row['second'],
            array_map(fn (array $sub) => [$sub['category']?->name ?? '—', $sub['first'], $sub['second']], $row['subs']),
        ], $rows));
    }

    public function test_another_member_sees_the_joint_account_and_nothing_private(): void
    {
        $this->actingAs($this->bob);

        // Bob sees the joint account and his own: 60,00 + 90,00 + 77,77.
        $january = Analysis::totals(Period::month(2026, 1));
        $this->assertSame([0, -22777, 0, 0, 0], [$january['income'], $january['expense'], $january['funds_in'], $january['funds_out'], $january['adjustments']]);
        $this->assertSame(-22777, $january['flow_balance']);
        $this->assertSame([-6000, 1, -6000], [$january['fixed_charges'], $january['fixed_count'], $january['left_after_fixed_charges']]);
        $this->assertSame(0, $january['uncategorised']);
        $this->assertSame([
            ['Alimentation', -9000, 1, [['Courses', -9000, 1]]],
            ['Loisirs et vacances', -7777, 1, [['—', -7777, 1]]],
            ['Logement', -6000, 1, [['Électricité et gaz', -6000, 1]]],
        ], $this->named(Analysis::byCategory(Period::month(2026, 1))['expense']));
        $this->assertSame([], Analysis::byCategory(Period::month(2026, 1))['income']);

        // The 500,00 Alice sent from her private account are funds entering, whatever their source.
        $february = Analysis::totals(Period::month(2026, 2));
        $this->assertSame([0, -3000, 50000, 0], [$february['income'], $february['expense'], $february['funds_in'], $february['funds_out']]);
        $this->assertSame(['Logement'], array_column($this->named(Analysis::byCategory(Period::month(2026, 2))['expense']), 0));

        // 50,00 on the joint account, 300,00 - 77,77 on his own.
        $cash = Analysis::liquidity(CarbonImmutable::parse('2026-01-31'));
        $this->assertSame(27223, $cash['total']);
        $this->assertSame(['Compte commun', 'Courant Bob'], array_map(fn (array $entry) => $entry['account']->name, $cash['accounts']));

        $this->assertSame([], Analysis::gaps(Period::month(2026, 1), null, CarbonImmutable::parse('2026-03-10')));
    }

    public function test_naming_an_account_one_cannot_see_adds_nothing(): void
    {
        $this->actingAs($this->bob);
        $hidden = [$this->checking, $this->savings];
        $period = Period::between('2026-01-01', '2026-02-28');

        $totals = Analysis::totals($period, $hidden);
        $this->assertSame(0, array_sum(array_map(abs(...), array_filter($totals, is_int(...)))));
        $this->assertNull($totals['left_after_fixed_charges']);
        $this->assertSame(['expense' => [], 'income' => []], Analysis::byCategory($period, $hidden));
        $this->assertSame(['2026-01' => ['income' => 0, 'expense' => 0], '2026-02' => ['income' => 0, 'expense' => 0]], Analysis::monthly($period->from, $period->to, $hidden));
        $this->assertSame(['total' => 0, 'accounts' => [], 'unknown' => 0], Analysis::liquidity($period->to, $hidden));
        $this->assertSame([], Analysis::gaps(Period::month(2025, 6), $hidden, CarbonImmutable::parse('2026-03-10')));

        // With an account he sees among them, only that one counts.
        $this->assertSame(Analysis::totals($period, [$this->joint]), Analysis::totals($period, [$this->joint, ...$hidden]));
        $this->assertSame(
            $this->named(Analysis::byCategory($period, [$this->joint])['expense']),
            $this->named(Analysis::byCategory($period, [$this->joint, ...$hidden])['expense']),
        );
        $this->assertSame([], Analysis::byCategory($period, [$this->joint, ...$hidden])['income']);
        $this->assertSame(
            Analysis::gaps(Period::month(2025, 6), [$this->joint], CarbonImmutable::parse('2026-03-10')),
            Analysis::gaps(Period::month(2025, 6), [$this->joint, ...$hidden], CarbonImmutable::parse('2026-03-10')),
        );
    }

    public function test_a_stranger_and_an_administrator_get_nothing(): void
    {
        $period = Period::year(2026);
        foreach ([$this->carol, User::factory()->admin()->create()] as $reader) {
            $this->actingAs($reader);

            foreach ([null, [$this->checking, $this->joint, $this->bobChecking]] as $accounts) {
                $totals = Analysis::totals($period, $accounts);
                $this->assertSame(0, array_sum(array_map(abs(...), array_filter($totals, is_int(...)))));
                $this->assertNull($totals['left_after_fixed_charges']);
                $this->assertSame(['expense' => [], 'income' => []], Analysis::byCategory($period, $accounts));
                $this->assertSame(0, array_sum(array_merge(...array_map(array_values(...), array_values(Analysis::monthly($period->from, $period->to, $accounts))))));
                $this->assertSame(['total' => 0, 'accounts' => [], 'unknown' => 0], Analysis::liquidity(CarbonImmutable::parse('2026-02-28'), $accounts));
                $this->assertSame([], Analysis::gaps(Period::month(2025, 6), $accounts, CarbonImmutable::parse('2026-03-10')));
            }
        }
    }

    public function test_a_category_the_reader_does_not_see_counts_as_none(): void
    {
        // What a change of household leaves behind: a line of the joint account in a category of a
        // household Bob does not belong to. The rules never write this; it is forced here.
        $foreign = Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->carol->household_id)->where('code', 'work.salary')->sole();
        $refund = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('label', 'Opl')->sole();
        DB::table('transactions')->where('id', $refund->id)->update(['category_id' => $foreign->id, 'amount_cents' => -9000]);

        $this->actingAs($this->bob);

        // The 90,00 are still an expense, by their sign: the kind of a hidden category decides nothing.
        $january = Analysis::totals(Period::month(2026, 1));
        $this->assertSame([0, -22777], [$january['income'], $january['expense']]);
        $this->assertSame(1, $january['uncategorised']);
        $this->assertSame([
            ['—', -9000, 1, [['—', -9000, 1]]],
            ['Loisirs et vacances', -7777, 1, [['—', -7777, 1]]],
            ['Logement', -6000, 1, [['Électricité et gaz', -6000, 1]]],
        ], $this->named(Analysis::byCategory(Period::month(2026, 1))['expense']));
    }
}
