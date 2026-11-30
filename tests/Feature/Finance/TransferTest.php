<?php

namespace Tests\Feature\Finance;

use App\Finance\Flows;
use App\Models\Account;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Internal transfers (docs/FINANCE.md R-05 to R-07; INV-04, INV-08). Expected values are computed by hand.
 */
class TransferTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Account $checking;

    private Account $savings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->checking = Account::factory()->ownedBy($this->owner)->opening(100000, '2026-01-01')->create();
        $this->savings = Account::factory()->ownedBy($this->owner)->opening(0, '2026-01-01')->create();
        $this->actingAs($this->owner);
    }

    private function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date);
    }

    /**
     * @return array{income: int, expense: int}
     */
    private function flowsOf2026(): array
    {
        return Flows::between($this->day('2026-01-01'), $this->day('2026-12-31'));
    }

    private function line(Account $account, int $cents, string $on = '2026-02-10'): Transaction
    {
        return Transaction::factory()->on($account)->create(['amount_cents' => $cents, 'booked_on' => $on]);
    }

    public function test_a_transfer_is_two_linked_lines_with_opposite_amounts(): void
    {
        $transfer = Transfer::between($this->checking, $this->savings, 30000, $this->day('2026-02-10'), 'Épargne mensuelle');

        $legs = $transfer->transactions()->orderBy('amount_cents')->get();
        $this->assertTrue($transfer->isConfirmed());
        $this->assertSame([-30000, 30000], $legs->pluck('amount_cents')->all());
        $this->assertSame([$this->checking->id, $this->savings->id], $legs->pluck('account_id')->all());
        $this->assertSame(0, (int) $legs->sum('amount_cents'));
    }

    public function test_a_confirmed_transfer_is_neither_income_nor_expense_and_keeps_the_total_of_balances(): void
    {
        $this->line($this->checking, 250000);    // salary
        $this->line($this->checking, -5000);     // groceries
        $totalBefore = $this->checking->balanceOn($this->day('2026-12-31')) + $this->savings->balanceOn($this->day('2026-12-31'));

        Transfer::between($this->checking, $this->savings, 30000, $this->day('2026-02-10'), 'Épargne mensuelle');

        // Without the rule the transfer would be counted twice: +300,00 of income and -300,00 of expense.
        $this->assertSame(['income' => 250000, 'expense' => -5000], $this->flowsOf2026());
        $this->assertSame(315000, $this->checking->balanceOn($this->day('2026-12-31')));   // 100000 + 250000 - 5000 - 30000
        $this->assertSame(30000, $this->savings->balanceOn($this->day('2026-12-31')));
        $this->assertSame($totalBefore, 315000 + 30000);
    }

    public function test_a_suspected_transfer_still_counts_until_the_user_confirms_it(): void
    {
        $out = $this->line($this->checking, -30000);
        $in = $this->line($this->savings, 30000);

        $transfer = Transfer::link($out, $in, confirmed: false);

        $this->assertFalse($transfer->isConfirmed());
        $this->assertSame(['income' => 30000, 'expense' => -30000], $this->flowsOf2026(), 'A hypothesis excludes nothing.');

        $transfer->confirm();

        $this->assertSame(['income' => 0, 'expense' => 0], $this->flowsOf2026());
    }

    public function test_a_transfer_with_a_single_known_line_follows_the_same_rule(): void
    {
        $toUntrackedAccount = $this->line($this->checking, -12000);

        $suspected = Transfer::ofSingleLeg($toUntrackedAccount, confirmed: false);
        $this->assertSame(['income' => 0, 'expense' => -12000], $this->flowsOf2026());

        $suspected->confirm();
        $this->assertSame(['income' => 0, 'expense' => 0], $this->flowsOf2026());
        $this->assertSame(1, $suspected->transactions()->count());
    }

    public function test_dissolving_a_transfer_keeps_the_lines_and_counts_them_again(): void
    {
        $transfer = Transfer::between($this->checking, $this->savings, 30000, $this->day('2026-02-10'), 'Épargne mensuelle');

        $transfer->dissolve();

        $this->assertSame(0, Transfer::query()->count());
        $this->assertSame(2, Transaction::query()->whereNull('transfer_id')->count());
        $this->assertSame(['income' => 30000, 'expense' => -30000], $this->flowsOf2026());
    }

    public function test_invalid_transfers_are_refused(): void
    {
        $refused = [
            'zero amount' => fn () => Transfer::between($this->checking, $this->savings, 0, $this->day('2026-02-10'), 'x'),
            'negative amount' => fn () => Transfer::between($this->checking, $this->savings, -100, $this->day('2026-02-10'), 'x'),
            'same account' => fn () => Transfer::between($this->checking, $this->checking, 100, $this->day('2026-02-10'), 'x'),
            'lines of one account' => fn () => Transfer::link($this->line($this->checking, -100), $this->line($this->checking, 100), true),
            'amounts not opposite' => fn () => Transfer::link($this->line($this->checking, -100), $this->line($this->savings, 99), true),
            'same sign' => fn () => Transfer::link($this->line($this->checking, 100), $this->line($this->savings, 100), true),
            'zero lines' => fn () => Transfer::link($this->line($this->checking, 0), $this->line($this->savings, 0), true),
        ];

        foreach ($refused as $case => $attempt) {
            try {
                $attempt();
                $this->fail("Accepted: {$case}");
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, Transfer::query()->count());
    }

    public function test_a_line_belongs_to_one_transfer_only(): void
    {
        $out = $this->line($this->checking, -100);
        Transfer::link($out, $this->line($this->savings, 100), true);

        $this->expectException(DomainException::class);
        Transfer::link($out, $this->line($this->savings, 100), true);
    }

    public function test_a_transfer_is_recorded_entirely_or_not_at_all(): void
    {
        // The destination disappears between loading and saving: the second line cannot be written.
        DB::table('accounts')->where('id', $this->savings->id)->delete();

        try {
            Transfer::between($this->checking, $this->savings, 30000, $this->day('2026-02-10'), 'Épargne mensuelle');
            $this->fail('The transfer should have failed.');
        } catch (QueryException) {
            // expected: foreign key violation on the second line
        }

        $this->assertSame(0, DB::table('transfers')->count(), 'No transfer left behind.');
        $this->assertSame(0, DB::table('transactions')->count(), 'No orphan first line.');
        $this->assertSame(100000, $this->checking->balanceOn($this->day('2026-12-31')));
    }

    public function test_a_transfer_cannot_involve_an_account_of_someone_else(): void
    {
        $stranger = User::factory()->create();
        $foreign = Account::factory()->ownedBy($stranger)->create();
        $foreignLine = $this->line($foreign, 100);
        $ownLine = $this->line($this->checking, -100);

        try {
            Transfer::between($this->checking, $foreign, 100, $this->day('2026-02-10'), 'x');
            $this->fail('A transfer to a foreign account was accepted.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        try {
            Transfer::link($ownLine, $foreignLine, true);
            $this->fail('A foreign line was linked.');
        } catch (DomainException $refusal) {
            // Same answer as for a line that does not exist: nothing is revealed.
            $this->assertStringContainsString('exister et être accessibles', $refusal->getMessage());
        }

        $this->assertSame(0, DB::table('transfers')->count());
        $this->assertNull(Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->findOrFail($foreignLine->id)->transfer_id);
    }
}
