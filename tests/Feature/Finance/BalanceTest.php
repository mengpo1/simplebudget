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
        $account = Account::factory()->opening(100000, '2026-01-01')->create();   // 1 000,00 on 1 January
        foreach ([['2025-12-31', -1999], ['2026-01-01', 100], ['2026-01-05', 250000], ['2026-01-10', -45050]] as [$on, $cents]) {
            Transaction::factory()->on($account)->create(['booked_on' => $on, 'amount_cents' => $cents]);
        }

        // The line of 31 December is history before the opening balance: kept, not added.
        $this->assertSame(100100, $account->balanceOn($this->day('2026-01-01')));   // 100000 + 100
        $this->assertSame(350100, $account->balanceOn($this->day('2026-01-05')));   // + 250000
        $this->assertSame(305050, $account->balanceOn($this->day('2026-01-31')));   // - 45050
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

    public function test_an_opening_balance_always_has_a_date(): void
    {
        $account = Account::factory()->create();

        $this->expectException(QueryException::class);
        DB::table('accounts')->where('id', $account->id)->update(['opening_balance_on' => null]);
    }

    public function test_an_opening_balance_is_not_income(): void
    {
        $owner = User::factory()->create();
        Account::factory()->ownedBy($owner)->opening(500000, '2026-01-01')->create();

        $this->actingAs($owner);

        $this->assertSame(['income' => 0, 'expense' => 0], Flows::between($this->day('2026-01-01'), $this->day('2026-12-31')));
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

        $this->assertSame(12450, $seenByAlice);   // 200,00 - 75,50
        $this->assertSame(12450, $seenByBob);
    }
}
