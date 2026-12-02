<?php

namespace Tests\Feature\Privacy;

use App\Finance\Flows;
use App\Models\Account;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

/**
 * A transfer seen by several people (docs/FINANCE.md R-06, R-07, R-09, R-10; INV-08, INV-09, INV-18).
 *
 * A confirmed transfer is internal to a perimeter only when both its lines are in it. For a reader
 * who sees one line only, it is a movement of funds, and nothing tells them whether the other line
 * is in a private account of someone else, in an account that is not tracked, or unknown.
 * Amounts are computed by hand: 800,00 € is 80000 cents.
 */
class TransferPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    private Account $alicePrivate;

    private Account $aliceSavings;

    private Account $bobPrivate;

    private Account $joint;

    private Account $jointSavings;

    protected function setUp(): void
    {
        parent::setUp();

        $household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($household)->create();
        $this->bob = User::factory()->inHousehold($household)->create();

        $this->alicePrivate = Account::factory()->ownedBy($this->alice)->create(['name' => 'Courant privé d’Alice']);
        $this->aliceSavings = Account::factory()->ownedBy($this->alice)->create(['name' => 'Livret privé d’Alice']);
        $this->bobPrivate = Account::factory()->ownedBy($this->bob)->create(['name' => 'Courant privé de Bob']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->create(['name' => 'Compte joint']);
        $this->jointSavings = Account::factory()->ownedBy($this->bob)->joint()->create(['name' => 'Livret joint']);

        // Ordinary lines, to check that they are never disturbed: a salary and some groceries.
        $this->line($this->alicePrivate, 250000, '2026-01-28');
        $this->line($this->joint, -4000, '2026-01-29');
    }

    private function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date);
    }

    private function line(Account $account, int $cents, string $on): Transaction
    {
        return Transaction::factory()->on($account)->create(['amount_cents' => $cents, 'booked_on' => $on]);
    }

    /**
     * @param  list<Account>|null  $accounts
     * @return array{income: int, expense: int, funds_in: int, funds_out: int}
     */
    private function flowsSeenBy(User $reader, ?array $accounts = null, string $from = '2026-01-01', string $to = '2026-12-31'): array
    {
        $this->actingAs($reader);

        return Flows::between($this->day($from), $this->day($to), $accounts);
    }

    /**
     * @return array{income: int, expense: int, funds_in: int, funds_out: int}
     */
    private function flows(int $income = 0, int $expense = 0, int $fundsIn = 0, int $fundsOut = 0): array
    {
        return ['income' => $income, 'expense' => $expense, 'funds_in' => $fundsIn, 'funds_out' => $fundsOut, 'adjustments' => 0];
    }

    private function refusal(callable $attempt): string
    {
        try {
            $attempt();
        } catch (Throwable $refusal) {
            return $refusal::class.': '.$refusal->getMessage();
        }

        return 'accepted';
    }

    /**
     * @return list<array{int, int, int|null}> [account, amount, transfer] of every line of the database
     */
    private function everyLine(): array
    {
        return DB::table('transactions')->whereNull('deleted_at')->orderBy('id')->get()
            ->map(fn (object $line) => [$line->account_id, $line->amount_cents, $line->transfer_id])->all();
    }

    public function test_between_two_private_accounts_nobody_else_sees_anything(): void
    {
        $this->actingAs($this->alice);
        Transfer::between($this->alicePrivate, $this->aliceSavings, 80000, $this->day('2026-02-05'), 'Épargne');

        // Alice: internal. Each private account alone: money left one and entered the other.
        $this->assertSame($this->flows(income: 250000, expense: -4000), $this->flowsSeenBy($this->alice));
        $this->assertSame($this->flows(income: 250000, fundsOut: -80000), $this->flowsSeenBy($this->alice, [$this->alicePrivate]));
        $this->assertSame($this->flows(fundsIn: 80000), $this->flowsSeenBy($this->alice, [$this->aliceSavings]));

        // Bob: only the groceries of the joint account, as before.
        $this->assertSame($this->flows(expense: -4000), $this->flowsSeenBy($this->bob));
        $this->assertSame(0, Transfer::query()->count());
        $this->assertSame([-4000], Transaction::query()->pluck('amount_cents')->all());
    }

    public function test_from_a_private_account_to_the_joint_account(): void
    {
        $this->actingAs($this->alice);
        Transfer::between($this->alicePrivate, $this->joint, 80000, $this->day('2026-02-05'), 'Alimentation du compte joint');

        // Alice sees both lines: internal transfer, no income, no expense, nothing in or out.
        $this->assertSame($this->flows(income: 250000, expense: -4000), $this->flowsSeenBy($this->alice));
        // Bob sees the joint line only: 800,00 € of funds came in, which is not an income.
        $this->assertSame($this->flows(expense: -4000, fundsIn: 80000), $this->flowsSeenBy($this->bob));

        // Individual and common perimeters, for either reader of the joint accounts.
        $common = [$this->joint, $this->jointSavings];
        $this->assertSame($this->flows(expense: -4000, fundsIn: 80000), $this->flowsSeenBy($this->alice, $common));
        $this->assertSame($this->flows(expense: -4000, fundsIn: 80000), $this->flowsSeenBy($this->bob, $common));
        $this->assertSame($this->flows(income: 250000, fundsOut: -80000), $this->flowsSeenBy($this->alice, [$this->alicePrivate, $this->aliceSavings]));
        $this->assertSame($this->flows(), $this->flowsSeenBy($this->bob, [$this->bobPrivate]));

        // No double counting: for Alice, individual + common = everything (170000 + 76000 = 246000).
        $this->assertSame(246000, array_sum($this->flowsSeenBy($this->alice)));
        $this->assertSame(246000, array_sum($this->flowsSeenBy($this->alice, [$this->alicePrivate, $this->aliceSavings])) + array_sum($this->flowsSeenBy($this->alice, $common)));

        // What Bob is told matches what he can check: the balance of the joint account rose by 800,00 €.
        $this->actingAs($this->bob);
        $jointSeenByBob = Account::query()->findOrFail($this->joint->id);
        $this->assertSame(-4000, $jointSeenByBob->balanceOn($this->day('2026-02-04')));
        $this->assertSame(76000, $jointSeenByBob->balanceOn($this->day('2026-02-05')));
    }

    public function test_a_hypothesis_of_someone_else_yields_to_a_newer_one(): void
    {
        $this->actingAs($this->alice);
        $privateLine = $this->line($this->alicePrivate, -80000, '2026-02-05');
        $jointLine = $this->line($this->joint, 80000, '2026-02-05');
        Transfer::link($privateLine, $jointLine, confirmed: false);

        // Bob supposes that the joint line comes from his own account. Nothing tells him that a
        // hypothesis was already there: his replaces it, and the private line of Alice is free again.
        $this->actingAs($this->bob);
        $guess = Transfer::link($jointLine, $this->line($this->bobPrivate, -80000, '2026-02-05'), confirmed: false);

        $this->assertSame([$guess->id], DB::table('transfers')->pluck('id')->all());
        $this->assertSame([-80000, null], array_values((array) DB::table('transactions')->where('id', $privateLine->id)->first(['amount_cents', 'transfer_id'])));
        // Hypotheses change no total: +80000 on the joint account; -4000 there and -80000 on each private account.
        $this->assertSame($this->flows(income: 80000, expense: -84000), $this->flowsSeenBy($this->bob));
        $this->assertSame($this->flows(income: 330000, expense: -84000), $this->flowsSeenBy($this->alice));
    }

    public function test_from_the_joint_account_to_a_private_account(): void
    {
        $this->actingAs($this->bob);
        $transfer = Transfer::between($this->joint, $this->bobPrivate, 80000, $this->day('2026-02-05'), 'Remboursement');

        // The record belongs to the person who declared it: Bob finds it, Alice does not.
        $this->assertSame($this->bob->id, $transfer->created_by);
        $this->assertSame([$transfer->id], Transfer::query()->pluck('id')->all());
        $this->actingAs($this->alice);
        $this->assertSame(0, Transfer::query()->count());

        $this->assertSame($this->flows(expense: -4000), $this->flowsSeenBy($this->bob), 'Internal for Bob.');
        $this->assertSame($this->flows(income: 250000, expense: -4000, fundsOut: -80000), $this->flowsSeenBy($this->alice), 'Funds left what Alice sees.');
        $this->assertSame($this->flows(expense: -4000, fundsOut: -80000), $this->flowsSeenBy($this->bob, [$this->joint, $this->jointSavings]));
        $this->assertSame($this->flows(fundsIn: 80000), $this->flowsSeenBy($this->bob, [$this->bobPrivate]));
    }

    public function test_between_two_joint_accounts(): void
    {
        $this->actingAs($this->alice);
        $transfer = Transfer::between($this->joint, $this->jointSavings, 80000, $this->day('2026-02-05'), 'Épargne commune');

        // Both lines are visible to both members: internal for each of them.
        $this->assertSame($this->flows(income: 250000, expense: -4000), $this->flowsSeenBy($this->alice));
        $this->assertSame($this->flows(expense: -4000), $this->flowsSeenBy($this->bob));
        $this->assertSame($this->flows(expense: -4000, fundsOut: -80000), $this->flowsSeenBy($this->bob, [$this->joint]));
        $this->assertSame($this->flows(fundsIn: 80000), $this->flowsSeenBy($this->bob, [$this->jointSavings]));

        // Only its author manages a transfer, even when the other member sees both lines.
        $this->actingAs($this->bob);
        $this->assertSame(0, Transfer::query()->count());
        $this->assertSame(DomainException::class.': Ce virement n’existe pas ou ne peut pas être modifié.', $this->refusal(fn () => $transfer->dissolve()));
        $this->actingAs($this->alice);
        $transfer->dissolve();
        $this->assertSame(0, DB::table('transfers')->count());
    }

    public function test_an_unconfirmed_transfer_is_an_ordinary_line_for_everybody(): void
    {
        $this->actingAs($this->alice);
        $out = $this->line($this->alicePrivate, -80000, '2026-02-05');
        $in = $this->line($this->joint, 80000, '2026-02-05');
        $hypothesis = Transfer::link($out, $in, confirmed: false);

        // 250000 + 80000 in, 4000 + 80000 out for Alice; the joint line is plain income for Bob.
        $this->assertSame($this->flows(income: 330000, expense: -84000), $this->flowsSeenBy($this->alice));
        $this->assertSame($this->flows(income: 80000, expense: -4000), $this->flowsSeenBy($this->bob));

        // The hypothesis of Alice is invisible to Bob and locks nothing: he corrects the joint line
        // like any other line, which drops the hypothesis without touching the private line.
        $this->actingAs($this->bob);
        $this->assertSame(0, Transfer::query()->count());
        $seenByBob = Transaction::query()->findOrFail($in->id);
        $this->assertNull($seenByBob->transfer);
        $seenByBob->update(['amount_cents' => 79000]);

        $this->assertSame(0, DB::table('transfers')->count());
        $this->assertSame([-80000, null], array_values((array) DB::table('transactions')->where('id', $out->id)->first(['amount_cents', 'transfer_id'])));
        $this->assertSame($this->flows(income: 79000, expense: -4000), $this->flowsSeenBy($this->bob));
        $this->actingAs($this->alice);
        $this->assertSame('DomainException: Ce virement n’existe pas ou ne peut pas être modifié.', $this->refusal(fn () => $hypothesis->confirm()));
    }

    public function test_confirming_turns_the_joint_line_into_funds_received_for_the_other_member(): void
    {
        $this->actingAs($this->alice);
        $hypothesis = Transfer::link(
            $this->line($this->alicePrivate, -80000, '2026-02-05'),
            $this->line($this->joint, 80000, '2026-02-06'),
            confirmed: false,
        );
        $this->assertSame($this->flows(income: 80000, expense: -4000), $this->flowsSeenBy($this->bob));

        $this->actingAs($this->alice);
        $hypothesis->confirm();

        $this->assertSame($this->flows(expense: -4000, fundsIn: 80000), $this->flowsSeenBy($this->bob));
        $this->assertSame($this->flows(income: 250000, expense: -4000), $this->flowsSeenBy($this->alice));
    }

    /**
     * Everything Bob can learn about a line of the joint account that belongs to a confirmed
     * transfer declared by Alice: what he reads, and how each of his attempts is answered.
     *
     * @return array<string, mixed>
     */
    private function whatBobLearnsAbout(Transaction $jointLine, string $month): array
    {
        $transferId = DB::table('transactions')->where('id', $jointLine->id)->value('transfer_id');
        $recordHeldAnyway = Transfer::withoutGlobalScope(VisibleToCurrentUser::class)->findOrFail($transferId);

        $this->actingAs($this->bob);
        $line = Transaction::query()->findOrFail($jointLine->id);
        $own = $this->line($this->bobPrivate, -$line->amount_cents, "{$month}-06");
        [$from, $to] = ["{$month}-01", "{$month}-28"];

        $learnt = [
            // Left out: the identifier and the dates, which differ from one line to the next anyway.
            'line as an array' => array_diff_key($line->toArray(), array_flip(['id', 'booked_on', 'created_at', 'updated_at'])),
            'line unchanged since it was created' => $line->created_at->equalTo($line->updated_at),
            'transfer of the line' => $line->transfer,
            'transfers he can list' => Transfer::query()->count(),
            'transfer found by its identifier' => Transfer::query()->find($transferId),
            'lines of that transfer he can list' => Transaction::query()->where('transfer_id', $transferId)->count(),
            'flows, everything he sees' => Flows::between($this->day($from), $this->day($to)),
            'flows, joint account' => Flows::between($this->day($from), $this->day($to), [$this->joint]),
            'flows, own account' => Flows::between($this->day($from), $this->day($to), [$this->bobPrivate]),
            'flows, asking for the private account of Alice' => Flows::between($this->day($from), $this->day($to), [$this->alicePrivate]),
            'flows, joint account with the private account of Alice' => Flows::between($this->day($from), $this->day($to), [$this->joint, $this->alicePrivate]),
            'change the amount' => $this->refusal(fn () => $line->update(['amount_cents' => 1])),
            'remove the line' => $this->refusal(fn () => $line->refresh()->delete()),
            'link it to a line of his own' => $this->refusal(fn () => Transfer::link($line->refresh(), $own, true)),
            'suspect a link with a line of his own' => $this->refusal(fn () => Transfer::link($line, $own, false)),
            'declare it as a transfer himself' => $this->refusal(fn () => Transfer::ofSingleLeg($line, true)),
            'undo the transfer' => $this->refusal(fn () => $recordHeldAnyway->dissolve()),
            'confirm the transfer' => $this->refusal(fn () => $recordHeldAnyway->confirm()),
            'change the label' => $this->refusal(fn () => $line->refresh()->update(['label' => 'Vu par Bob'])),
        ];
        $own->delete();

        return $learnt;
    }

    public function test_a_hidden_counterpart_cannot_be_told_from_an_untracked_one(): void
    {
        // February: Alice moves 800,00 € from her private account to the joint account (two lines).
        $this->actingAs($this->alice);
        $withHiddenLine = Transfer::between($this->alicePrivate, $this->joint, 80000, $this->day('2026-02-05'), 'Alimentation du compte joint');
        $februaryLine = $withHiddenLine->transactions()->where('account_id', $this->joint->id)->sole();
        // March: the joint account receives 800,00 € from an account that is not tracked (one line).
        $marchLine = Transaction::factory()->on($this->joint)->create(['amount_cents' => 80000, 'booked_on' => '2026-03-05', 'label' => 'Alimentation du compte joint']);
        $this->travel(5)->minutes();   // declaring it later leaves no date on the line
        Transfer::ofSingleLeg($marchLine, confirmed: true);
        $before = $this->everyLine();

        $february = $this->whatBobLearnsAbout($februaryLine, '2026-02');
        $march = $this->whatBobLearnsAbout($marchLine, '2026-03');

        // The two situations are indistinguishable for Bob, field by field and answer by answer.
        $this->assertSame($february, $march);

        // And here is what he does learn: the line itself, and that funds came in.
        // The label is the one typed by Alice, on both lines: nothing is derived from the other account.
        $this->assertSame(
            [
                'account_id' => $this->joint->id, 'kind' => 'ordinary', 'amount_cents' => 80000, 'label' => 'Alimentation du compte joint', 'deleted_at' => null,
                // Since LOT-04: no category (no word of this label names one), the key of its own label.
                // Since LOT-05: nothing said of it as a fixed charge, and not an exceptional expense.
                'category_id' => null, 'category_source' => null, 'label_key' => 'ALIMENTATION DU COMPTE JOINT', 'fixed_charge' => null, 'exceptional' => false,
            ],
            $february['line as an array'],
        );
        $this->assertTrue($february['line unchanged since it was created'], 'Linking a line leaves its dates alone.');
        $this->assertNull($february['transfer of the line']);
        $this->assertSame(0, $february['transfers he can list']);
        $this->assertNull($february['transfer found by its identifier']);
        $this->assertSame(1, $february['lines of that transfer he can list']);
        $this->assertSame($this->flows(fundsIn: 80000, expense: -80000), $february['flows, everything he sees']);   // -80000: his own test line
        $this->assertSame($this->flows(fundsIn: 80000), $february['flows, joint account']);
        $this->assertSame($this->flows(expense: -80000), $february['flows, own account']);
        $this->assertSame($this->flows(), $february['flows, asking for the private account of Alice']);
        $this->assertSame($this->flows(fundsIn: 80000), $february['flows, joint account with the private account of Alice'], 'Naming her account does not make the transfer internal.');
        $locked = 'DomainException: Cette ligne fait partie d’un virement confirmé : ni son montant ni son compte ne changent, et elle ne se supprime pas.';
        $this->assertSame($locked, $february['change the amount']);
        $this->assertSame($locked, $february['remove the line']);
        $this->assertSame('DomainException: Une de ces transactions fait déjà partie d’un virement confirmé.', $february['link it to a line of his own']);
        $this->assertSame('DomainException: Une de ces transactions fait déjà partie d’un virement confirmé.', $february['suspect a link with a line of his own']);
        $this->assertSame('DomainException: Cette transaction fait déjà partie d’un virement confirmé.', $february['declare it as a transfer himself']);
        $this->assertSame('DomainException: Ce virement n’existe pas ou ne peut pas être modifié.', $february['undo the transfer']);
        $this->assertSame('DomainException: Ce virement n’existe pas ou ne peut pas être modifié.', $february['confirm the transfer']);
        $this->assertSame('accepted', $february['change the label'], 'The line stays an ordinary line of an account he may update.');

        // None of his attempts damaged the transfers of Alice: same lines, same links, same amounts.
        $after = $this->everyLine();
        $this->assertSame($before, $after);
        $this->assertSame([-80000, 80000], DB::table('transactions')->where('transfer_id', $withHiddenLine->id)->orderBy('amount_cents')->pluck('amount_cents')->all());
        $this->assertSame(2, DB::table('transfers')->whereNotNull('confirmed_at')->count());
    }

    public function test_acting_on_a_line_one_cannot_see_is_answered_as_if_it_did_not_exist(): void
    {
        $privateLine = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('account_id', $this->alicePrivate->id)->sole();
        $noSuchLine = (new Transaction)->forceFill(['id' => (string) Str::uuid()]);
        $this->actingAs($this->bob);
        $jointLine = $this->line($this->joint, -250000, '2026-02-01');

        $this->assertNull(Transaction::query()->find($privateLine->id));
        $this->assertSame(
            $this->refusal(fn () => Transfer::link($jointLine, $noSuchLine, true)),
            $this->refusal(fn () => Transfer::link($jointLine, $privateLine, true)),
        );
        $this->assertSame(
            $this->refusal(fn () => Transfer::ofSingleLeg($noSuchLine, true)),
            $this->refusal(fn () => Transfer::ofSingleLeg($privateLine, true)),
        );
        $this->assertStringContainsString('exister et être accessible', $this->refusal(fn () => Transfer::ofSingleLeg($privateLine, true)));
        $this->assertSame(0, DB::table('transfers')->count());
    }

    public function test_only_the_two_models_release_hypotheses(): void
    {
        // Transfer::dropHypotheses() works on any transfer, visible or not: no screen may call it.
        $callers = [];
        foreach ([app_path(), resource_path(), base_path('routes')] as $directory) {
            foreach (File::allFiles($directory) as $file) {
                if (str_contains($file->getContents(), 'dropHypotheses(')) {
                    $callers[] = $file->getFilename();
                }
            }
        }
        sort($callers);

        $this->assertSame(['Transaction.php', 'Transfer.php'], $callers);
    }

    public function test_the_author_cannot_undo_a_transfer_once_one_of_its_lines_is_out_of_reach(): void
    {
        $this->actingAs($this->bob);
        $transfer = Transfer::between($this->joint, $this->bobPrivate, 80000, $this->day('2026-02-05'), 'Remboursement');

        // Bob leaves the household: the joint account, and the line on it, are no longer his to see.
        $this->bob->forceFill(['household_id' => null])->save();
        DB::table('accounts')->where('id', $this->jointSavings->id)->delete();   // his own joint account goes with him
        $this->actingAs($this->bob->refresh());

        $this->assertSame($this->flows(fundsIn: 80000), $this->flowsSeenBy($this->bob));
        $this->assertSame('DomainException: Ce virement n’existe pas ou ne peut pas être modifié.', $this->refusal(fn () => $transfer->dissolve()));
        $this->assertSame(2, DB::table('transactions')->where('transfer_id', $transfer->id)->count(), 'The pair is intact.');
        // For Alice the line of the joint account still shows funds leaving, as before.
        $this->assertSame($this->flows(income: 250000, expense: -4000, fundsOut: -80000), $this->flowsSeenBy($this->alice));
    }
}
