<?php

namespace Tests\Feature\Finance;

use App\Finance\Flows;
use App\Models\Account;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Opening balance and balances (docs/FINANCE.md R-03, INV-16). Expected values are computed by hand.
 */
class BalanceTest extends TestCase
{
    use RefreshDatabase;

    private function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date);
    }

    public function test_balance_is_the_dated_opening_balance_plus_later_transactions(): void
    {
        // Statement of 31 December: 1 000,00 at the end of that day.
        $account = Account::factory()->opening(100000, '2025-12-31')->create();
        foreach ([['2025-12-30', -1999], ['2025-12-31', 100], ['2026-01-05', 250000], ['2026-01-10', -45050]] as [$on, $cents]) {
            Transaction::factory()->on($account)->create(['booked_on' => $on, 'amount_cents' => $cents]);
        }

        // Lines up to and including 31 December are already in the opening balance: kept as history, not added.
        $this->assertSame(100000, $account->balanceOn($this->day('2025-12-31')));
        $this->assertSame(100000, $account->balanceOn($this->day('2026-01-04')));
        $this->assertSame(350000, $account->balanceOn($this->day('2026-01-05')));   // + 250000
        $this->assertSame(304950, $account->balanceOn($this->day('2026-01-31')));   // - 45050
        $this->assertNull($account->balanceOn($this->day('2025-12-30')), 'Unknown before the opening date.');
    }

    public function test_the_day_of_a_balance_is_a_calendar_date_in_any_time_zone(): void
    {
        $account = Account::factory()->opening(100000, '2026-01-01')->create();
        Transaction::factory()->on($account)->create(['booked_on' => '2026-01-02', 'amount_cents' => 100]);

        $this->assertSame(100000, $account->balanceOn(CarbonImmutable::parse('2026-01-01 00:30', 'Asia/Tokyo')));
        $this->assertSame(100100, $account->balanceOn(CarbonImmutable::parse('2026-01-02 23:30', 'America/New_York')));
    }

    public function test_a_transaction_always_has_an_amount_a_date_and_an_account_and_zero_is_an_amount(): void
    {
        $account = Account::factory()->opening(5000, '2026-01-01')->create();
        Transaction::factory()->on($account)->create(['booked_on' => '2026-01-02', 'amount_cents' => 0]);

        $this->assertSame(0, Transaction::withoutGlobalScopes()->sole()->amount_cents, 'Zero is stored as zero.');
        $this->assertSame(5000, $account->balanceOn($this->day('2026-01-31')));

        foreach (['amount_cents', 'booked_on', 'account_id'] as $column) {
            try {
                // Inside a savepoint: PostgreSQL aborts the surrounding transaction otherwise.
                DB::transaction(fn () => DB::table('transactions')->insert(array_merge(
                    ['account_id' => $account->id, 'amount_cents' => 100, 'booked_on' => '2026-01-03', 'label' => 'x'],
                    [$column => null],
                )));
                $this->fail("A transaction without {$column} was stored.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_unknown_balance_is_null_and_never_zero(): void
    {
        $unknown = Account::factory()->opening(null, null)->create();
        Transaction::factory()->on($unknown)->create(['amount_cents' => 5000, 'booked_on' => '2026-02-01']);
        $knownZero = Account::factory()->opening(0, '2026-01-01')->create();

        $this->assertNull($unknown->balanceOn($this->day('2026-03-01')), 'No opening balance: the balance is unknown.');
        $this->assertSame(0, $knownZero->balanceOn($this->day('2026-03-01')), 'A known balance of zero is zero.');
        $this->assertNull($knownZero->balanceOn($this->day('2025-12-31')), 'Before the opening date the balance is unknown.');
    }

    public function test_an_opening_balance_is_an_amount_with_its_date_or_nothing(): void
    {
        $account = Account::factory()->create();

        foreach (['opening_balance_on', 'opening_balance_cents'] as $column) {
            try {
                DB::transaction(fn () => DB::table('accounts')->where('id', $account->id)->update([$column => null]));
                $this->fail("Half an opening balance was stored ({$column} missing).");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_opening_balance_is_not_income(): void
    {
        $owner = User::factory()->create();
        Account::factory()->ownedBy($owner)->opening(500000, '2026-01-01')->create();

        $this->actingAs($owner);

        $this->assertSame(
            ['income' => 0, 'expense' => 0, 'funds_in' => 0, 'funds_out' => 0, 'adjustments' => 0],
            Flows::between($this->day('2026-01-01'), $this->day('2026-12-31')),
        );
    }

    public function test_a_balance_does_not_depend_on_who_reads_it(): void
    {
        $household = Household::factory()->create();
        [$alice, $bob] = User::factory()->count(2)->inHousehold($household)->create()->all();
        $joint = Account::factory()->ownedBy($alice)->joint()->opening(20000, '2026-01-01')->create();
        Transaction::factory()->on($joint)->create(['amount_cents' => -7550, 'booked_on' => '2026-01-15']);

        $this->actingAs($alice);
        $seenByAlice = Account::query()->findOrFail($joint->id)->balanceOn($this->day('2026-01-31'));
        $this->actingAs($bob);
        $seenByBob = Account::query()->findOrFail($joint->id)->balanceOn($this->day('2026-01-31'));
        Auth::logout();
        $computedWithoutReader = $joint->balanceOn($this->day('2026-01-31'));   // e.g. a scheduled task

        $this->assertSame(12450, $seenByAlice);   // 200,00 - 75,50
        $this->assertSame(12450, $seenByBob);
        $this->assertSame(12450, $computedWithoutReader);
    }
}
