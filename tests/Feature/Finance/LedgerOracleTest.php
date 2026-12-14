<?php

namespace Tests\Feature\Finance;

use App\Enums\AccountType;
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
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

/**
 * An independent oracle for the syntheses (docs/FINANCE.md R-10, R-19, R-20; INV-08, INV-18).
 *
 * A synthetic register is drawn at random from a fixed seed: lines of every sign, categories of both
 * kinds, refunds, marks of fixed charge, removed lines, adjustments, transfers that are confirmed,
 * of one line, or only suspected, and a category the reader does not see. The expected figures come
 * from a plain reading of the raw rows, line by line, in this file — no model, no scope, no SQL
 * sum — and are compared with what the application computes, for each reader, each choice of
 * accounts and several periods; and with the balances of the accounts, computed elsewhere.
 */
class LedgerOracleTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<object> */
    private array $lines;

    /** @var array<string, object> */
    private array $transfers;

    /** @var array<string, object> */
    private array $categories;

    public function test_a_random_register_adds_up_like_a_plain_reading_of_its_rows(): void
    {
        $random = new Randomizer(new Mt19937(20261201));
        $household = Household::factory()->create();
        $alice = User::factory()->inHousehold($household)->create();
        $bob = User::factory()->inHousehold($household)->create();
        $stranger = User::factory()->inHousehold(Household::factory()->create())->create();
        $accounts = [
            'a1' => Account::factory()->ownedBy($alice)->opening(100000, '2025-11-30')->create(),
            'a2' => Account::factory()->ownedBy($alice)->opening(50000, '2025-11-30')->create(['type' => AccountType::Savings]),
            'j' => Account::factory()->ownedBy($alice)->joint()->opening(20000, '2025-11-30')->create(),
            'b' => Account::factory()->ownedBy($bob)->opening(0, '2025-11-30')->create(),
        ];
        $reach = ['a1' => [$alice], 'a2' => [$alice], 'j' => [$alice, $bob], 'b' => [$bob]];
        $common = Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $household->id)->orderBy('code')->get()->all();
        $made = 0;
        // Labels of letters only, all different: the dictionary knows none, and no line follows another.
        $label = function () use (&$made) {
            $made++;

            return 'Zz'.chr(97 + intdiv($made, 676) % 26).chr(97 + intdiv($made, 26) % 26).chr(97 + $made % 26);
        };
        $day = fn () => CarbonImmutable::parse('2025-12-01')->addDays($random->getInt(0, 120))->toDateString();
        $line = function (string $account, int $cents) use ($accounts, $reach, $random, $label, $day) {
            $this->actingAs($reach[$account][$random->getInt(0, count($reach[$account]) - 1)]);

            return Transaction::factory()->on($accounts[$account])->create(['booked_on' => $day(), 'amount_cents' => $cents, 'label' => $label()]);
        };
        $anyAccount = fn () => array_keys($accounts)[$random->getInt(0, 3)];

        // Ordinary lines: six in ten get a category of either kind, whatever their sign; one in five a mark of fixed charge.
        for ($i = 0; $i < 150; $i++) {
            $cents = [0, $random->getInt(-90000, -1), $random->getInt(-90000, -1), $random->getInt(1, 250000)][$random->getInt(0, 3)];
            $new = $line($anyAccount(), $cents);
            if ($random->getInt(0, 9) < 6) {
                $new->categorise($common[$random->getInt(0, count($common) - 1)]);
            }
            if ($random->getInt(0, 4) === 0) {
                $new->fixed_charge = true;
                $new->save();
            }
            if ($random->getInt(0, 11) === 0) {
                $new->delete();
            }
        }
        // Adjustments, transfers entered as such, transfers of one line, and guesses that stay guesses.
        for ($i = 0; $i < 5; $i++) {
            $account = $anyAccount();
            $this->actingAs($reach[$account][0]);
            $adjustment = new Transaction(['amount_cents' => $random->getInt(-500, 500), 'booked_on' => $day(), 'label' => $label()]);
            $adjustment->account_id = $accounts[$account]->id;
            $adjustment->kind = TransactionKind::Adjustment;
            $adjustment->save();
        }
        foreach ([['a1', 'a2', $alice], ['a1', 'j', $alice], ['j', 'a2', $alice], ['j', 'b', $bob], ['b', 'j', $bob], ['a2', 'a1', $alice], ['a1', 'j', $alice], ['b', 'j', $bob]] as [$from, $to, $author]) {
            $this->actingAs($author);
            Transfer::between($accounts[$from], $accounts[$to], $random->getInt(1, 60000), CarbonImmutable::parse($day()), $label());
        }
        for ($i = 0; $i < 6; $i++) {
            $leg = $line($anyAccount(), $random->getInt(0, 1) === 0 ? $random->getInt(-40000, -1) : $random->getInt(1, 40000));
            Transfer::ofSingleLeg($leg, confirmed: true);
        }
        for ($i = 0; $i < 4; $i++) {
            $amount = $random->getInt(1, 30000);
            $this->actingAs($alice);
            $out = Transaction::factory()->on($accounts['a1'])->create(['booked_on' => $day(), 'amount_cents' => -$amount, 'label' => $label()]);
            $in = Transaction::factory()->on($accounts[['a2', 'j'][$i % 2]])->create(['booked_on' => $out->booked_on, 'amount_cents' => $amount, 'label' => $label()]);
            Transfer::link($out, $in, confirmed: false);
        }
        // What a change of household would leave: lines of the joint account in a category neither reader sees.
        // The six are the first by label, which follows the order of drawing: identifiers are random (UUID v4), so an
        // order by identifier would pick other lines, and another count of assertions, at each run.
        $foreign = Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $stranger->household_id)->where('code', 'work.salary')->value('id');
        DB::table('transactions')->whereIn('id', DB::table('transactions')->where('account_id', $accounts['j']->id)->orderBy('label')->limit(6)->pluck('id'))->update(['category_id' => $foreign, 'category_source' => 'manual']);

        $this->lines = DB::table('transactions')->get()->all();
        $this->transfers = DB::table('transfers')->get()->keyBy('id')->all();
        $this->categories = DB::table('categories')->get()->keyBy('id')->all();
        $this->assertGreaterThan(170, count($this->lines));

        $periods = [['2025-12-01', '2026-03-31'], ['2025-12-01', '2025-12-31'], ['2026-01-01', '2026-01-31'], ['2026-02-01', '2026-02-28'], ['2026-03-01', '2026-03-31'], ['2026-01-20', '2026-02-09']];
        $compared = 0;
        foreach ([[$alice, ['a1', 'a2', 'j']], [$bob, ['j', 'b']]] as [$reader, $seen]) {
            $this->actingAs($reader);
            // Every choice among the accounts the reader sees, no choice at all, and a choice that names accounts out of reach.
            $choices = [null, array_keys($accounts)];
            for ($bits = 1; $bits < 2 ** count($seen); $bits++) {
                $choices[] = array_values(array_filter($seen, fn (int $at) => ($bits >> $at) % 2 === 1, ARRAY_FILTER_USE_KEY));
            }
            foreach ($choices as $choice) {
                $perimeter = array_map(fn (string $key) => $accounts[$key]->id, array_values(array_intersect($choice ?? $seen, $seen)));
                $models = $choice === null ? null : array_map(fn (string $key) => $accounts[$key], $choice);
                foreach ($periods as [$from, $to]) {
                    $expected = $this->plainReading($reader, $perimeter, $from, $to);
                    $totals = Analysis::totals(Period::between($from, $to), $models);
                    $where = $reader->name.' '.implode('+', $choice ?? ['all'])." {$from} {$to}";

                    $this->assertSame($expected['totals'], array_intersect_key($totals, $expected['totals']), $where);
                    $this->assertSame($expected['totals']['income'] + $expected['totals']['expense'] + $expected['totals']['funds_in'] + $expected['totals']['funds_out'], $totals['flow_balance'], $where);
                    $this->assertSame($expected['totals']['fixed_count'] === 0 ? null : $expected['totals']['income'] + $expected['totals']['fixed_charges'], $totals['left_after_fixed_charges'], $where);
                    $byCategory = ['expense' => [], 'income' => []];
                    foreach (Analysis::byCategory(Period::between($from, $to), $models) as $kind => $rows) {
                        foreach ($rows as $row) {
                            $byCategory[$kind][$row['category']?->id ?? ''] = $row['total'];
                            $this->assertSame($row['total'], array_sum(array_column($row['subs'], 'total')), $where);
                        }
                        ksort($byCategory[$kind]);
                    }
                    $this->assertSame($expected['by_category'], $byCategory, $where);
                    $monthly = Analysis::monthly(CarbonImmutable::parse($from), CarbonImmutable::parse($to), $models);
                    $this->assertSame([$expected['totals']['income'], $expected['totals']['expense']], [array_sum(array_column($monthly, 'income')), array_sum(array_column($monthly, 'expense'))], $where);
                    $compared++;
                }
                // Over the whole register nothing is in transit: what entered the perimeter is what its balances gained.
                $whole = $this->plainReading($reader, $perimeter, '2025-12-01', '2026-03-31')['totals'];
                $gained = array_sum(array_map(fn (string $id) => Account::query()->findOrFail($id)->balanceOn(CarbonImmutable::parse('2026-03-31')) - Account::query()->findOrFail($id)->opening_balance_cents, $perimeter));
                $this->assertSame($gained, $whole['income'] + $whole['expense'] + $whole['funds_in'] + $whole['funds_out'] + $whole['adjustments'], $reader->name.' '.implode('+', $choice ?? ['all']));
            }
        }
        $this->assertSame(84, $compared, 'Nine choices of accounts for one reader, five for the other, six periods each.');

        // And for someone of another household, whatever is asked: nothing.
        $this->actingAs($stranger);
        $this->assertSame(0, array_sum(array_map(abs(...), array_filter(Analysis::totals(Period::between('2025-12-01', '2026-03-31'), array_values($accounts)), is_int(...)))));
    }

    /**
     * What the rules say, read on the raw rows: each line of the perimeter falls into one case (R-10, R-19).
     *
     * @param  list<string>  $perimeter  identifiers of accounts
     * @return array{totals: array<string, int>, by_category: array<string, array<string, int>>}
     */
    private function plainReading(User $reader, array $perimeter, string $from, string $to): array
    {
        $totals = ['income' => 0, 'expense' => 0, 'funds_in' => 0, 'funds_out' => 0, 'adjustments' => 0, 'fixed_charges' => 0, 'fixed_count' => 0, 'uncategorised' => 0];
        $byCategory = ['expense' => [], 'income' => []];
        foreach ($this->lines as $line) {
            if ($line->deleted_at !== null || ! in_array($line->account_id, $perimeter, true) || $line->booked_on < $from || $line->booked_on > $to) {
                continue;
            }
            if ($line->kind === 'adjustment') {
                $totals['adjustments'] += $line->amount_cents;

                continue;
            }
            if ($line->transfer_id !== null && $this->transfers[$line->transfer_id]->confirmed_at !== null) {
                $otherLineInside = false;
                foreach ($this->lines as $other) {
                    $otherLineInside = $otherLineInside || ($other->transfer_id === $line->transfer_id && $other->id !== $line->id && $other->deleted_at === null && in_array($other->account_id, $perimeter, true));
                }
                if (! $otherLineInside) {
                    $totals[$line->amount_cents > 0 ? 'funds_in' : 'funds_out'] += $line->amount_cents;
                }

                continue;
            }
            $category = $line->category_id === null ? null : $this->categories[$line->category_id];
            if ($category !== null && ($category->household_id !== null ? $category->household_id !== $reader->household_id : $category->user_id !== $reader->id)) {
                $category = null;   // not seen by this reader
            }
            $totals['uncategorised'] += $category === null ? 1 : 0;
            if ($line->amount_cents === 0) {
                continue;
            }
            $kind = $category->kind ?? ($line->amount_cents < 0 ? 'expense' : 'income');
            $totals[$kind] += $line->amount_cents;
            if ($kind === 'expense' && $line->fixed_charge) {
                $totals['fixed_charges'] += $line->amount_cents;
                $totals['fixed_count']++;
            }
            $top = $category === null ? '' : ($category->parent_id ?? $category->id);
            $byCategory[$kind][$top] = ($byCategory[$kind][$top] ?? 0) + $line->amount_cents;
        }
        array_walk($byCategory, function (array &$sums) {
            ksort($sums);
        });

        return ['totals' => $totals, 'by_category' => $byCategory];
    }
}
