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
 * Internal transfers within one person's accounts (docs/FINANCE.md R-05 to R-08, R-10; INV-04, INV-08).
 * What several people see of the same transfer is in Tests\Feature\Privacy\TransferPrivacyTest.
 * Expected values are computed by hand.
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
     * @param  list<Account>|null  $accounts
     * @return array{income: int, expense: int, funds_in: int, funds_out: int}
     */
    private function flowsOf2026(?array $accounts = null): array
    {
        return Flows::between($this->day('2026-01-01'), $this->day('2026-12-31'), $accounts);
    }

    /**
     * @return array{income: int, expense: int, funds_in: int, funds_out: int}
     */
    private function flows(int $income = 0, int $expense = 0, int $fundsIn = 0, int $fundsOut = 0): array
    {
        return ['income' => $income, 'expense' => $expense, 'funds_in' => $fundsIn, 'funds_out' => $fundsOut, 'adjustments' => 0];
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
        $this->assertSame($this->owner->id, $transfer->created_by);
        $this->assertSame([-30000, 30000], $legs->pluck('amount_cents')->all());
        $this->assertSame([$this->checking->id, $this->savings->id], $legs->pluck('account_id')->all());
        $this->assertSame(['Épargne mensuelle', 'Épargne mensuelle'], $legs->pluck('label')->all());
        $this->assertSame(0, (int) $legs->sum('amount_cents'));
    }

    public function test_a_confirmed_transfer_is_neither_income_nor_expense_and_keeps_the_total_of_balances(): void
    {
        $this->line($this->checking, 250000);    // salary
        $this->line($this->checking, -5000);     // groceries
        $totalBefore = $this->checking->balanceOn($this->day('2026-12-31')) + $this->savings->balanceOn($this->day('2026-12-31'));

        Transfer::between($this->checking, $this->savings, 30000, $this->day('2026-02-10'), 'Épargne mensuelle');

        // Without the rule the transfer would be counted twice: +300,00 of income and -300,00 of expense.
        // Both lines are in the perimeter, so nothing entered or left it either.
        // Both lines are booked after the opening balances, so the total of the balances is unchanged.
        $this->assertSame($this->flows(income: 250000, expense: -5000), $this->flowsOf2026());
        $this->assertSame(315000, $this->checking->balanceOn($this->day('2026-12-31')));   // 100000 + 250000 - 5000 - 30000
        $this->assertSame(30000, $this->savings->balanceOn($this->day('2026-12-31')));
        $this->assertSame($totalBefore, 315000 + 30000);
    }

    public function test_the_same_transfer_is_internal_or_a_movement_of_funds_depending_on_the_perimeter(): void
    {
        $this->line($this->checking, 250000);    // salary
        Transfer::between($this->checking, $this->savings, 30000, $this->day('2026-02-10'), 'Épargne mensuelle');

        // Both accounts: internal. One account only: the money left it, or entered it — and that is
        // neither an expense nor an income.
        $this->assertSame($this->flows(income: 250000), $this->flowsOf2026([$this->checking, $this->savings]));
        $this->assertSame($this->flows(income: 250000, fundsOut: -30000), $this->flowsOf2026([$this->checking]));
        $this->assertSame($this->flows(fundsIn: 30000), $this->flowsOf2026([$this->savings]));
        $this->assertSame($this->flows(), $this->flowsOf2026([]), 'An empty perimeter is empty, not everything.');

        // No double counting: the two halves add up to the whole (250000 - 30000 + 30000 = 250000).
        $this->assertSame(250000, array_sum($this->flowsOf2026([$this->checking])) + array_sum($this->flowsOf2026([$this->savings])));
        $this->assertSame(250000, array_sum($this->flowsOf2026()));
    }

    public function test_a_suspected_transfer_still_counts_until_its_author_confirms_it(): void
    {
        $out = $this->line($this->checking, -30000);
        $in = $this->line($this->savings, 30000);

        $transfer = Transfer::link($out, $in, confirmed: false);

        $this->assertFalse($transfer->isConfirmed());
        $this->assertSame($this->flows(income: 30000, expense: -30000), $this->flowsOf2026(), 'A hypothesis excludes nothing.');
        $this->assertSame($this->flows(expense: -30000), $this->flowsOf2026([$this->checking]), 'Nor is it a movement of funds.');

        $transfer->confirm();

        $this->assertSame($this->flows(), $this->flowsOf2026());
        $this->assertSame($this->flows(fundsOut: -30000), $this->flowsOf2026([$this->checking]));
    }

    public function test_a_confirmed_transfer_with_a_single_known_line_is_a_movement_of_funds(): void
    {
        $toUntrackedAccount = $this->line($this->checking, -12000);
        $fromUntrackedAccount = $this->line($this->savings, 7000);

        $suspected = Transfer::ofSingleLeg($toUntrackedAccount, confirmed: false);
        $this->assertSame($this->flows(income: 7000, expense: -12000), $this->flowsOf2026());

        // Confirmed: no longer an expense, but not internal either, since the other line is in no
        // perimeter at all. The money left the tracked accounts.
        $suspected->confirm();
        Transfer::ofSingleLeg($fromUntrackedAccount, confirmed: true);
        $this->assertSame($this->flows(fundsIn: 7000, fundsOut: -12000), $this->flowsOf2026());
        $this->assertSame(1, $suspected->transactions()->count());
    }

    public function test_dissolving_a_transfer_keeps_the_lines_and_counts_them_again(): void
    {
        $transfer = Transfer::between($this->checking, $this->savings, 30000, $this->day('2026-02-10'), 'Épargne mensuelle');

        $transfer->dissolve();

        $this->assertSame(0, Transfer::query()->count());
        $this->assertSame(2, Transaction::query()->whereNull('transfer_id')->count());
        $this->assertSame($this->flows(income: 30000, expense: -30000), $this->flowsOf2026());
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
            'single zero line' => fn () => Transfer::ofSingleLeg($this->line($this->checking, 0), true),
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

    public function test_a_line_belongs_to_one_confirmed_transfer_only(): void
    {
        $out = $this->line($this->checking, -100);
        $confirmed = Transfer::link($out, $this->line($this->savings, 100), true);

        $attempts = [
            fn () => Transfer::link($out, $this->line($this->savings, 100), true),
            fn () => Transfer::link($out, $this->line($this->savings, 100), false),
            fn () => Transfer::ofSingleLeg($out, true),
        ];
        foreach ($attempts as $attempt) {
            try {
                $attempt();
                $this->fail('A line of a confirmed transfer was linked again.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([$confirmed->id], Transfer::query()->pluck('id')->all(), 'The refused attempts left nothing behind.');
        $this->assertSame(2, $confirmed->transactions()->count());
    }

    public function test_a_hypothesis_is_replaced_by_a_newer_link(): void
    {
        $out = $this->line($this->checking, -100);
        $firstGuess = $this->line($this->savings, 100, '2026-02-11');
        $rightLine = $this->line($this->savings, 100, '2026-02-12');
        $hypothesis = Transfer::link($out, $firstGuess, confirmed: false);

        $transfer = Transfer::link($out, $rightLine, confirmed: true);

        $this->assertSame([$transfer->id], Transfer::query()->pluck('id')->all());
        $this->assertNotSame($hypothesis->id, $transfer->id);
        $this->assertNull($firstGuess->refresh()->transfer_id, 'The line of the dropped hypothesis is free again.');
        $this->assertSame($this->flows(income: 100), $this->flowsOf2026());   // the first guess is an ordinary line again
    }

    public function test_a_hypothesis_never_locks_its_lines(): void
    {
        // Changing the amount: the hypothesis no longer holds and is dropped.
        $out = $this->line($this->checking, -30000);
        $in = $this->line($this->savings, 30000);
        Transfer::link($out, $in, confirmed: false);

        $in->refresh()->update(['amount_cents' => 25000]);

        $this->assertSame(0, Transfer::query()->count());
        $this->assertNull($in->refresh()->transfer_id);
        $this->assertNull($out->refresh()->transfer_id);
        $this->assertSame($this->flows(income: 25000, expense: -30000), $this->flowsOf2026());

        // Removing a line: same thing. Changing only its label or its date keeps the hypothesis.
        $hypothesis = Transfer::link($out, $this->line($this->savings, 30000), confirmed: false);
        $out->refresh()->update(['label' => 'Virement vers le livret', 'booked_on' => '2026-02-11']);
        $this->assertSame($hypothesis->id, $out->refresh()->transfer_id);

        $out->delete();

        $this->assertSame(0, Transfer::query()->count());
        $this->assertSame(0, Transaction::query()->whereNotNull('transfer_id')->count());
        $this->assertSame($this->flows(income: 55000), $this->flowsOf2026());   // 25000 + 30000 remain, both ordinary
    }

    public function test_the_lock_of_a_confirmed_transfer_holds_for_an_instance_older_than_the_link(): void
    {
        // Linking writes in the database: these instances, created before, still say "no transfer".
        $out = $this->line($this->checking, -30000);
        $in = $this->line($this->savings, 30000);
        Transfer::link($out, $in, confirmed: true);
        $this->assertNull($out->transfer_id);
        $this->assertNull($in->transfer_id);
        // And this one knows a hypothesis that a confirmed link has replaced since.
        $knowsTheHypothesis = $this->line($this->checking, -9900);
        $paired = $this->line($this->savings, 9900);
        $hypothesis = Transfer::link($knowsTheHypothesis, $paired, confirmed: false);
        $knowsTheHypothesis->refresh();
        Transfer::link($knowsTheHypothesis, $paired, confirmed: true);
        $this->assertSame($hypothesis->id, $knowsTheHypothesis->transfer_id);

        $tamperings = [
            'amount' => fn () => $in->update(['amount_cents' => 25000]),
            'removal' => fn () => $out->delete(),
            'amount of the line of the replaced hypothesis' => fn () => $knowsTheHypothesis->update(['amount_cents' => -1]),
        ];
        foreach ($tamperings as $case => $tampering) {
            try {
                $tampering();
                $this->fail("A line of a confirmed transfer was altered: {$case}.");
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([-30000, -9900, 9900, 30000], DB::table('transactions')->whereNotNull('transfer_id')->orderBy('amount_cents')->pluck('amount_cents')->all());
        $this->assertSame(2, DB::table('transfers')->whereNotNull('confirmed_at')->count());
        $this->assertSame($this->flows(), $this->flowsOf2026());   // two internal transfers, nothing else
    }

    public function test_changing_a_line_drops_a_hypothesis_made_after_the_line_was_loaded(): void
    {
        $out = $this->line($this->checking, -30000);
        $in = $this->line($this->savings, 30000);
        $hypothesis = Transfer::link($out, $in, confirmed: false);

        $in->update(['amount_cents' => 25000]);   // this instance does not know the hypothesis

        // The hypothesis is gone, so nothing can confirm a transfer of -300,00 against +250,00.
        $this->assertSame(0, DB::table('transfers')->count());
        try {
            $hypothesis->confirm();
            $this->fail('A hypothesis that no longer exists was confirmed.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame($this->flows(income: 25000, expense: -30000), $this->flowsOf2026());
    }

    public function test_confirming_checks_the_lines_again(): void
    {
        $in = $this->line($this->savings, 30000);
        $pair = Transfer::link($this->line($this->checking, -30000), $in, confirmed: false);
        $single = Transfer::ofSingleLeg($this->line($this->checking, -700), confirmed: false);
        $crowded = Transfer::link($this->line($this->checking, -900), $this->line($this->savings, 900), confirmed: false);
        // Writes that go around the model leave these hypotheses with lines that no longer fit.
        DB::table('transactions')->where('id', $in->id)->update(['amount_cents' => 25000]);
        DB::table('transactions')->where('transfer_id', $single->id)->update(['amount_cents' => 0]);
        $third = $this->line(Account::factory()->ownedBy($this->owner)->create(), 900);
        DB::table('transactions')->where('id', $third->id)->update(['transfer_id' => $crowded->id]);

        $unfit = ['amounts that do not cancel each other' => $pair, 'a single line of zero' => $single, 'three lines' => $crowded];
        foreach ($unfit as $case => $hypothesis) {
            try {
                $hypothesis->confirm();
                $this->fail("Confirmed as a transfer: {$case}.");
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, DB::table('transfers')->whereNotNull('confirmed_at')->count());
        // Still hypotheses, so every line counts: 25000 + 900 + 900 in, 30000 + 900 out.
        $this->assertSame($this->flows(income: 26800, expense: -30900), $this->flowsOf2026());
    }

    public function test_a_failed_change_of_a_line_leaves_its_hypothesis_in_place(): void
    {
        $out = $this->line($this->checking, -30000);
        $in = $this->line($this->savings, 30000);
        $hypothesis = Transfer::link($out, $in, confirmed: false);

        try {
            $in->forceFill(['amount_cents' => 25000, 'label' => null])->save();   // a label is mandatory: the write fails
            $this->fail('The write should have failed.');
        } catch (QueryException) {
            // expected
        }

        $this->assertSame([$hypothesis->id], DB::table('transfers')->pluck('id')->all());
        $this->assertSame(2, DB::table('transactions')->where('transfer_id', $hypothesis->id)->count());
        $this->assertSame(30000, DB::table('transactions')->where('id', $in->id)->value('amount_cents'));

        // Same for a removal that fails.
        DB::listen(function ($query) {
            if (str_starts_with($query->sql, 'update "transactions" set "deleted_at"')) {
                throw new \RuntimeException('simulated failure while removing');
            }
        });
        try {
            $out->delete();
            $this->fail('The simulated failure did not happen.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('simulated failure while removing', $failure->getMessage());
        }

        $this->assertSame([$hypothesis->id], DB::table('transfers')->pluck('id')->all());
        $this->assertSame(2, DB::table('transactions')->where('transfer_id', $hypothesis->id)->count());
    }

    public function test_a_refused_link_leaves_the_hypothesis_of_the_other_line_in_place(): void
    {
        $locked = $this->line($this->checking, -100);
        Transfer::link($locked, $this->line($this->savings, 100), confirmed: true);
        $supposed = $this->line($this->savings, 100, '2026-02-12');
        $hypothesis = Transfer::link($this->line($this->checking, -100, '2026-02-12'), $supposed, confirmed: false);

        try {
            Transfer::link($locked, $supposed, confirmed: true);
            $this->fail('A line of a confirmed transfer was linked again.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(2, DB::table('transactions')->where('transfer_id', $hypothesis->id)->count());
        $this->assertSame(2, DB::table('transfers')->count());
    }

    public function test_a_transfer_is_recorded_entirely_or_not_at_all(): void
    {
        // The destination disappears between loading and saving: the second line cannot be written.
        DB::table('accounts')->where('id', $this->savings->id)->delete();

        try {
            Transfer::between($this->checking, $this->savings, 30000, $this->day('2026-02-10'), 'Épargne mensuelle');
            $this->fail('The transfer should have failed.');
        } catch (DomainException) {
            // expected: the second line is refused, its account being unknown
        }

        $this->assertSame(0, DB::table('transfers')->count(), 'No transfer left behind.');
        $this->assertSame(0, DB::table('transactions')->count(), 'No orphan first line.');
        $this->assertSame(100000, $this->checking->balanceOn($this->day('2026-12-31')));
    }

    public function test_linking_is_all_or_nothing_too(): void
    {
        $out = $this->line($this->checking, -100);
        $in = $this->line($this->savings, 100);
        $hypothesis = Transfer::ofSingleLeg($out, confirmed: false);
        // The link is written last: make that final write fail.
        DB::listen(function ($query) {
            if (str_starts_with($query->sql, 'update "transactions"')) {
                throw new \RuntimeException('simulated failure while linking');
            }
        });

        foreach ([fn () => Transfer::link($out, $in, true), fn () => Transfer::ofSingleLeg($out, true)] as $attempt) {
            try {
                $attempt();
                $this->fail('The simulated failure did not happen.');
            } catch (\RuntimeException $failure) {
                $this->assertSame('simulated failure while linking', $failure->getMessage());
            }
        }

        // Nothing new, and the hypothesis that the failed link would have replaced is still there.
        $this->assertSame([$hypothesis->id], DB::table('transfers')->pluck('id')->all());
        $this->assertSame([$out->id], DB::table('transactions')->whereNotNull('transfer_id')->pluck('id')->all());
    }

    public function test_correcting_or_removing_a_transfer_changes_both_lines_or_none(): void
    {
        $transfer = Transfer::between($this->checking, $this->savings, 30000, $this->day('2026-02-10'), 'Épargne mensuelle');
        $state = fn () => DB::table('transactions')->orderBy('amount_cents')->get()
            ->map(fn (object $line) => [$line->amount_cents, $line->booked_on, $line->label, $line->transfer_id, $line->deleted_at])->all();
        $before = $state();
        // The second line written by either operation fails.
        $writes = 0;
        DB::listen(function ($query) use (&$writes) {
            if (str_starts_with($query->sql, 'update "transactions" set') && ! str_contains($query->sql, '"transfer_id" = ?') && ++$writes % 2 === 0) {
                throw new \RuntimeException('simulated failure on the second line');
            }
        });

        foreach ([fn () => $transfer->amend(45000, $this->day('2026-02-11'), 'Corrigé'), fn () => $transfer->remove()] as $operation) {
            try {
                $operation();
                $this->fail('The simulated failure did not happen.');
            } catch (\RuntimeException $failure) {
                $this->assertSame('simulated failure on the second line', $failure->getMessage());
            }
            $this->assertSame($before, $state(), 'Nothing changed: neither line, nor their link.');
        }

        $this->assertSame([$transfer->id], DB::table('transfers')->whereNotNull('confirmed_at')->pluck('id')->all());
        $this->assertSame(2, DB::table('transaction_versions')->count(), 'No version of a change that did not happen.');
        $this->assertSame($this->flows(), $this->flowsOf2026());
    }

    public function test_an_archived_account_takes_no_new_line_whatever_the_path(): void
    {
        $archived = Account::factory()->ownedBy($this->owner)->create();
        $existing = $this->line($archived, 1000);
        $archived->forceFill(['archived_at' => now()])->save();
        $elsewhere = $this->line($this->checking, -700);

        $attempts = [
            'a new line' => fn () => $this->line($archived, 500),
            'a transfer into it' => fn () => Transfer::between($this->checking, $archived, 100, $this->day('2026-02-10'), 'x'),
            'a transfer out of it' => fn () => Transfer::between($archived, $this->checking, 100, $this->day('2026-02-10'), 'x'),
            'a line moved to it' => fn () => $elsewhere->forceFill(['account_id' => $archived->id])->save(),
        ];
        foreach ($attempts as $case => $attempt) {
            try {
                $attempt();
                $this->fail("An archived account received {$case}.");
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([$existing->id], DB::table('transactions')->where('account_id', $archived->id)->pluck('id')->all());
        $this->assertSame(0, DB::table('transfers')->count());
        // Its history stays correctable.
        $existing->update(['amount_cents' => 1200]);
        $this->assertSame(1200, $archived->balanceOn($this->day('2026-12-31')));
    }

    public function test_a_line_cannot_be_created_inside_an_existing_transfer(): void
    {
        $transfer = Transfer::between($this->checking, $this->savings, 30000, $this->day('2026-02-10'), 'Épargne mensuelle');
        $third = Account::factory()->ownedBy($this->owner)->create();

        $extra = new Transaction(['amount_cents' => -99900, 'booked_on' => '2026-02-10', 'label' => 'Troisième ligne']);
        $extra->account_id = $third->id;
        $extra->transfer_id = $transfer->id;
        try {
            $extra->save();
            $this->fail('A third line entered a confirmed transfer.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame([-30000, 30000], DB::table('transactions')->where('transfer_id', $transfer->id)->orderBy('amount_cents')->pluck('amount_cents')->all());
        $this->assertSame(2, DB::table('transactions')->count());
    }

    public function test_a_line_of_a_confirmed_transfer_cannot_be_changed_or_removed_behind_its_back(): void
    {
        $transfer = Transfer::between($this->checking, $this->savings, 30000, $this->day('2026-02-10'), 'Épargne mensuelle');
        $leg = $transfer->transactions()->where('amount_cents', 30000)->sole();

        $tamperings = [
            fn () => $leg->update(['amount_cents' => 25000]),
            fn () => $leg->delete(),
            fn () => $leg->forceFill(['transfer_id' => null])->save(),
            fn () => $leg->forceFill(['account_id' => $this->checking->id])->save(),
        ];
        foreach ($tamperings as $tampering) {
            try {
                $tampering();
                $this->fail('A line of a confirmed transfer was altered.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
            $leg->refresh();
        }
        $this->assertSame([-30000, 30000], $transfer->transactions()->orderBy('amount_cents')->pluck('amount_cents')->all());

        // The label may change; and once the transfer is dissolved the line is an ordinary one again.
        $leg->refresh()->update(['label' => 'Épargne de février']);
        $transfer->dissolve();
        $leg->refresh()->update(['amount_cents' => 25000]);
        $this->assertSame(25000, $leg->refresh()->amount_cents);
    }

    public function test_the_period_of_the_flows_includes_both_of_its_days(): void
    {
        foreach ([['2026-01-31', 1], ['2026-02-01', 20], ['2026-02-28', 300], ['2026-03-01', 4000]] as [$on, $cents]) {
            $this->line($this->checking, $cents, $on);
            $this->line($this->checking, -$cents, $on);
        }
        // A transfer out on the last day of February, received on the first day of March.
        $out = $this->line($this->checking, -50000, '2026-02-28');
        Transfer::link($out, $this->line($this->savings, 50000, '2026-03-01'), confirmed: true);

        // February only: 20 + 300 in, the same out. The transfer is internal whatever the dates of its lines.
        $this->assertSame($this->flows(income: 320, expense: -320), Flows::between($this->day('2026-02-01'), $this->day('2026-02-28')));
        // Seen from the checking account alone, it left in February.
        $this->assertSame(
            $this->flows(income: 320, expense: -320, fundsOut: -50000),
            Flows::between($this->day('2026-02-01'), $this->day('2026-02-28'), [$this->checking]),
        );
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
