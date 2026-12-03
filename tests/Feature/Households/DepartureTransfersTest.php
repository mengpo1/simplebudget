<?php

namespace Tests\Feature\Households;

use App\Enums\TransactionNature;
use App\Households\Transition;
use App\Livewire\Transactions;
use App\Livewire\Transfers;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use App\Recurring\Detector;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * AD-024 (A1), R-05 to R-10: when a person leaves a household, the transfers they declared that
 * reach an account they no longer see are untied with the change itself — a hypothesis is dropped,
 * a certain transfer goes to the holder of the joint account, split in two when one of its lines
 * is private. No line is created, removed or changed, and nothing counts differently for anybody.
 */
class DepartureTransfersTest extends HouseholdCase
{
    /**
     * Lines, or versions, as the database holds them, without what a change of household does write: the link
     * that only a transfer writes and, on the private lines of the person, the category carried over (A4).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function withoutLink(array $rows): array
    {
        return array_map(fn (array $row) => Arr::except($row, ['transfer_id', 'category_id']), $rows);
    }

    /**
     * The lines of the joint accounts — whole but for the link, which a dropped hypothesis loses — and their
     * versions, whole: nothing else of them is ever written, their category least of all.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function ofJointAccounts(): array
    {
        $joint = DB::table('accounts')->whereNotNull('household_id')->select('id');

        return [
            array_map(fn (array $row) => Arr::except($row, ['transfer_id']), $this->rows('transactions', fn ($line) => $line->whereIn('account_id', $joint))),
            $this->rows('transaction_versions', fn ($version) => $version->whereIn('account_id', $joint)),
        ];
    }

    private function nature(User $reader, string $lineId): TransactionNature
    {
        $this->signIn($reader);

        return Transaction::query()->withNature()->findOrFail($lineId)->nature();
    }

    public function test_a_certain_transfer_between_a_private_and_a_joint_account_is_split_in_two(): void
    {
        $this->line($this->bob, $this->bobCourant, '2026-01-28', 250000, 'Salaire');
        $this->line($this->alice, $this->joint, '2026-01-29', -4000, 'Courses');
        $this->signIn($this->bob);
        $transfer = Transfer::between($this->bobCourant, $this->joint, 80000, $this->day('2026-02-05'), 'Alimentation du compte commun');
        $privateLeg = DB::table('transactions')->where('transfer_id', $transfer->id)->where('account_id', $this->bobCourant->id)->value('id');
        $jointLeg = DB::table('transactions')->where('transfer_id', $transfer->id)->where('account_id', $this->joint->id)->value('id');

        // Bob sees both accounts: nothing entered, nothing left. Alice and Chloé see 800,00 entering the joint account.
        $this->assertSame($this->flows(income: 250000, expense: -4000), $this->flowsSeenBy($this->bob));
        $this->assertSame($this->flows(expense: -4000, fundsIn: 80000), $this->flowsSeenBy($this->alice));
        $this->assertSame($this->flows(expense: -4000, fundsIn: 80000), $this->flowsSeenBy($this->chloe));
        $record = $this->rows('transfers')[0];
        [$lines, $versions, $accounts, $common] = [$this->rows('transactions'), $this->rows('transaction_versions'), $this->rows('accounts'), $this->ofJointAccounts()];

        $this->travel(5)->minutes();   // anything written by the change would bear another time
        $this->move($this->bob, null)->assertHasNoErrors();

        // Two transfers of one line. The part of the household keeps the record — identifier and dates —, now
        // in the name of the holder of the joint account; the private line has a record of its own, as certain.
        $after = collect($this->rows('transfers'))->keyBy('created_by');
        $this->assertSame([$this->alice->id, $this->bob->id], $after->keys()->sort()->values()->all());
        $this->assertSame(array_merge($record, ['created_by' => $this->alice->id]), $after[$this->alice->id]);
        $own = $after[$this->bob->id];
        $this->assertNotSame($record['id'], $own['id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $own['id']);
        $this->assertSame([$record['confirmed_at'], null], [$own['confirmed_at'], $own['removed_at']]);
        $this->assertSame([$record['id'], $own['id']], [
            DB::table('transactions')->where('id', $jointLeg)->value('transfer_id'), DB::table('transactions')->where('id', $privateLeg)->value('transfer_id'),
        ]);

        // No line was created, removed or changed — amount, day, label, date of change —, no version was written,
        // and no account was touched. The line of the joint account is the very same row.
        $this->assertSame($this->withoutLink($lines), $this->withoutLink($this->rows('transactions')));
        $this->assertSame($this->withoutLink($versions), $this->withoutLink($this->rows('transaction_versions')));
        $this->assertSame($common, $this->ofJointAccounts());
        $this->assertSame($accounts, $this->rows('accounts'));

        // Nothing counts differently for those who stay; for Bob, his line is still the line of a transfer:
        // 800,00 left the accounts he sees.
        $this->assertSame($this->flows(expense: -4000, fundsIn: 80000), $this->flowsSeenBy($this->alice));
        $this->assertSame($this->flows(expense: -4000, fundsIn: 80000), $this->flowsSeenBy($this->chloe));
        $this->assertSame($this->flows(income: 250000, fundsOut: -80000), $this->flowsSeenBy($this->bob));
        $this->assertSame(TransactionNature::FundsOut, $this->nature($this->bob, $privateLeg));
        $this->assertSame(TransactionNature::FundsIn, $this->nature($this->alice, $jointLeg));

        // Each part is now held by someone who reaches it. While it holds, its line is locked; its holder undoes
        // it, then corrects the line — Alice from the register, like any transfer of hers.
        $this->signIn($this->alice);
        $this->assertSame([$record['id']], Transfer::query()->pluck('id')->all());
        $locked = 'Cette ligne fait partie d’un virement confirmé : ni son montant ni son compte ne changent, et elle ne se supprime pas.';
        $this->assertSame($locked, $this->refusal(fn () => Transaction::query()->findOrFail($jointLeg)->update(['amount_cents' => 79000])));
        Livewire::actingAs($this->alice)->test(Transactions::class)->call('startEditing', $jointLeg)->assertSet('editMode', 'locked')
            ->call('dissolve')->assertHasNoErrors()->assertSee('Virement dissocié');
        Transaction::query()->findOrFail($jointLeg)->update(['amount_cents' => 79000]);
        // 790,00 received on the joint account are ordinary income again; the line of Bob is still that of his transfer.
        $this->assertSame($this->flows(income: 79000, expense: -4000), $this->flowsSeenBy($this->alice));
        $this->assertSame($this->flows(income: 250000, fundsOut: -80000), $this->flowsSeenBy($this->bob));

        $this->signIn($this->bob);
        $this->assertSame([$own['id']], Transfer::query()->pluck('id')->all());
        $this->assertSame($locked, $this->refusal(fn () => Transaction::query()->findOrFail($privateLeg)->update(['amount_cents' => -81000])));
        Transfer::query()->sole()->dissolve();
        Transaction::query()->findOrFail($privateLeg)->update(['amount_cents' => -81000]);
        $this->assertSame($this->flows(income: 250000, expense: -81000), $this->flowsSeenBy($this->bob));
        $this->assertSame(0, DB::table('transfers')->count());
    }

    public function test_for_the_household_a_split_transfer_is_one_that_never_had_another_line(): void
    {
        // Two lines of 300,00 received on the joint account on the same day, both declared by Bob as transfers:
        // the first comes from his private account, the second from an account that is not followed.
        $this->signIn($this->bob);
        $mixed = Transfer::between($this->bobCourant, $this->joint, 30000, $this->day('2026-02-05'), 'Virement Bob');
        $withPrivateLine = DB::table('transactions')->where('transfer_id', $mixed->id)->where('account_id', $this->joint->id)->value('id');
        $alone = $this->line($this->bob, $this->joint, '2026-02-05', 30000, 'Virement Bob');
        Transfer::ofSingleLeg($alone, confirmed: true);

        // What a member may learn of a line: its row, how it counts, its history, the transfer they hold, and
        // what the register and the page of transfers make of it.
        $observe = function (User $reader, string $lineId): array {
            $this->signIn($reader);
            $line = Transaction::query()->withNature()->with('versions')->findOrFail($lineId);
            $transfer = $line->transfer;
            $single = Livewire::actingAs($reader)->test(Transfers::class)->viewData('single');

            return [
                'row' => Arr::except($line->getAttributes(), ['id', 'transfer_id']),
                'nature' => $line->nature()->value,
                'history' => $line->versions->map(fn ($version) => Arr::except($version->getAttributes(), ['id', 'transaction_id']))->all(),
                'transfer' => $transfer === null ? null : Arr::except($transfer->getAttributes(), ['id']) + ['lines' => DB::table('transactions')->where('transfer_id', $transfer->id)->count()],
                'edited as' => Livewire::actingAs($reader)->test(Transactions::class)->call('startEditing', $lineId)->get('editMode'),
                'listed to complete' => $single->contains(fn (Transfer $listed) => $listed->transactions->contains('id', $lineId)),
            ];
        };
        $before = [$observe($this->chloe, $withPrivateLine), $observe($this->chloe, $alone->id)];
        $this->assertSame($before[0], $before[1], 'Already before the change, a member who is not its author tells nothing apart.');

        $this->travel(5)->minutes();
        $this->move($this->bob, null)->assertHasNoErrors();

        foreach ([$this->alice, $this->chloe] as $member) {
            $this->assertSame($observe($member, $alone->id), $observe($member, $withPrivateLine));
        }
        // For a member who does not hold the account, nothing moved at all.
        $this->assertSame($before, [$observe($this->chloe, $withPrivateLine), $observe($this->chloe, $alone->id)]);
        // Its holder now holds both transfers, each of one line, as certain and as old as they were.
        $held = $observe($this->alice, $withPrivateLine)['transfer'];
        $this->assertSame([$this->alice->id, 1, true], [$held['created_by'], $held['lines'], $observe($this->alice, $withPrivateLine)['listed to complete']]);
        $seenByChloe = $observe($this->chloe, $withPrivateLine);
        $this->assertSame([null, false, 'locked'], [$seenByChloe['transfer'], $seenByChloe['listed to complete'], $seenByChloe['edited as']]);
        // And the two records of the household differ by their identifier alone.
        $records = array_map(fn (array $row) => Arr::except($row, ['id']), $this->rows('transfers', fn ($transfer) => $transfer->where('created_by', $this->alice->id)));
        $this->assertCount(2, $records);
        $this->assertSame($records[0], $records[1]);
    }

    public function test_a_transfer_between_two_joint_accounts_goes_to_the_holder_of_the_account_debited(): void
    {
        $this->signIn($this->bob);
        $toSavings = Transfer::between($this->joint, $this->jointSavings, 5000, $this->day('2026-03-01'), 'Épargne du mois');
        $back = Transfer::between($this->jointSavings, $this->joint, 2000, $this->day('2026-03-10'), 'Retour épargne');
        $received = Transfer::ofSingleLeg($this->line($this->bob, $this->jointSavings, '2026-03-11', 1500, 'Versement extérieur'), confirmed: true);
        $removed = Transfer::between($this->joint, $this->jointSavings, 700, $this->day('2026-03-12'), 'Saisi par erreur');
        $removed->remove();
        // Three hypotheses of Bob: two reach a joint account, one holds two of his private lines.
        $reaching = Transfer::link($this->line($this->bob, $this->bobCourant, '2026-03-15', -900, 'Vers le commun'), $this->line($this->bob, $this->joint, '2026-03-15', 900, 'De Bob'), confirmed: false);
        $between = Transfer::link($this->line($this->bob, $this->joint, '2026-03-16', -300, 'Vers épargne'), $this->line($this->bob, $this->jointSavings, '2026-03-16', 300, 'Du commun'), confirmed: false);
        $private = Transfer::link($this->line($this->bob, $this->bobCourant, '2026-03-17', -100, 'Vers livret'), $this->line($this->bob, $this->bobLivret, '2026-03-17', 100, 'Du courant'), confirmed: false);

        // For Alice: the two transfers between joint accounts are internal; 15,00 entered from elsewhere; the lines
        // of the hypotheses are ordinary — 9,00 and 3,00 of income, 3,00 of expense —; the removed lines count nowhere.
        $this->assertSame($this->flows(income: 1200, expense: -300, fundsIn: 1500), $this->flowsSeenBy($this->alice));
        [$lines, $versions, $accounts] = [$this->rows('transactions'), $this->rows('transaction_versions'), $this->rows('accounts', fn ($account) => $account->whereNotNull('household_id'))];
        $common = $this->ofJointAccounts();
        $records = collect($this->rows('transfers'))->keyBy('id');

        $this->travel(5)->minutes();
        $this->move($this->bob, $this->durand)->assertHasNoErrors();

        // Certain: kept as they are, in the name of the holder of the account money left from — or of the only line.
        $after = collect($this->rows('transfers'))->keyBy('id');
        $this->assertSame([$this->alice->id, $this->chloe->id, $this->chloe->id, $this->alice->id, $this->bob->id], [
            $after[$toSavings->id]['created_by'], $after[$back->id]['created_by'], $after[$received->id]['created_by'], $after[$removed->id]['created_by'], $after[$private->id]['created_by'],
        ]);
        foreach ([$toSavings, $back, $received, $removed, $private] as $kept) {
            $this->assertSame(Arr::except($records[$kept->id], ['created_by']), Arr::except($after[$kept->id], ['created_by']));
        }
        // Supposed and out of reach: dropped, their lines as ordinary as before. Supposed and private: untouched.
        $this->assertSame([false, false, 5], [$after->has($reaching->id), $after->has($between->id), $after->count()]);
        $this->assertSame(0, DB::table('transactions')->whereIn('transfer_id', [$reaching->id, $between->id])->count());
        $this->assertSame($this->withoutLink($lines), $this->withoutLink($this->rows('transactions')));
        $this->assertSame($this->withoutLink($versions), $this->withoutLink($this->rows('transaction_versions')));
        // On the joint accounts, the link of a dropped hypothesis is all that went: categories and versions are as they were.
        $this->assertSame($common, $this->ofJointAccounts());
        $this->assertSame($accounts, $this->rows('accounts', fn ($account) => $account->whereNotNull('household_id')), 'No joint account was written.');
        $this->assertSame($this->flows(income: 1200, expense: -300, fundsIn: 1500), $this->flowsSeenBy($this->alice));

        // Bob, now elsewhere, holds his private hypothesis and nothing of the household he left.
        $this->signIn($this->bob);
        $this->assertSame([$private->id], Transfer::query()->pluck('id')->all());

        // Chloé does not hold the transfer Alice received; Alice corrects it, removes it, brings it back and undoes it.
        $this->signIn($this->chloe);
        $this->assertEqualsCanonicalizing([$back->id, $received->id], Transfer::query()->pluck('id')->all());
        $this->assertNull(Transfer::query()->find($toSavings->id));
        $this->signIn($this->alice);
        $corrected = Transfer::query()->findOrFail($toSavings->id)->amend(6000, null, 'Épargne du mois, corrigée');
        $this->assertSame([-6000, 6000], DB::table('transactions')->where('transfer_id', $corrected->id)->orderBy('amount_cents')->pluck('amount_cents')->all());
        $this->assertSame($this->flows(income: 1200, expense: -300, fundsIn: 1500), $this->flowsSeenBy($this->alice));
        $corrected->remove();
        $this->assertSame(2, DB::table('transactions')->where('transfer_id', $corrected->id)->whereNotNull('deleted_at')->count());
        Transfer::query()->findOrFail($corrected->id)->restoreRemoved();
        $this->assertSame(2, DB::table('transactions')->where('transfer_id', $corrected->id)->whereNull('deleted_at')->count());
        Transfer::query()->findOrFail($corrected->id)->dissolve();
        // Undone, its two lines are ordinary: 60,00 more of income and of expense.
        $this->assertSame($this->flows(income: 7200, expense: -6300, fundsIn: 1500), $this->flowsSeenBy($this->alice));

        // The transfer Bob had removed comes back whole by Alice, who now holds it: 7,00 from one joint account to the other.
        $this->signIn($this->alice);
        Transfer::query()->findOrFail($removed->id)->restoreRemoved();
        $this->assertSame([-700, 700], Transaction::query()->where('transfer_id', $removed->id)->orderBy('amount_cents')->pluck('amount_cents')->all());
        $this->assertSame($this->flows(income: 7200, expense: -6300, fundsIn: 1500), $this->flowsSeenBy($this->alice));

        // Chloé undoes the one she holds: 20,00 left the savings and entered the joint account, as ordinary lines.
        $this->signIn($this->chloe);
        Transfer::query()->findOrFail($back->id)->dissolve();
        $this->assertSame($this->flows(income: 9200, expense: -8300, fundsIn: 1500), $this->flowsSeenBy($this->chloe));
    }

    public function test_a_removed_transfer_is_split_too_and_each_part_comes_back_by_its_holder(): void
    {
        $this->signIn($this->bob);
        $transfer = Transfer::between($this->bobLivret, $this->joint, 1200, $this->day('2026-04-02'), 'Saisi puis supprimé');
        $transfer->remove();
        $privateLeg = DB::table('transactions')->where('transfer_id', $transfer->id)->where('account_id', $this->bobLivret->id)->value('id');
        $jointLeg = DB::table('transactions')->where('transfer_id', $transfer->id)->where('account_id', $this->joint->id)->value('id');
        $record = $this->rows('transfers')[0];
        $lines = $this->rows('transactions');

        $this->travel(5)->minutes();
        $this->move($this->bob, null)->assertHasNoErrors();

        $after = collect($this->rows('transfers'))->keyBy('created_by');
        $this->assertSame(array_merge($record, ['created_by' => $this->alice->id]), $after[$this->alice->id]);
        $this->assertSame([$record['confirmed_at'], $record['removed_at']], [$after[$this->bob->id]['confirmed_at'], $after[$this->bob->id]['removed_at']]);
        $this->assertNotNull($record['removed_at']);
        $this->assertSame($this->withoutLink($lines), $this->withoutLink($this->rows('transactions')), 'Both lines are still removed, untouched.');

        // A line removed with its transfer does not come back alone; the transfer does, by who holds it.
        $this->signIn($this->alice);
        $alone = 'Cette ligne a été supprimée avec son virement : seule la personne qui a déclaré le virement peut le restaurer, en entier.';
        $this->assertSame($alone, $this->refusal(fn () => Transaction::onlyTrashed()->findOrFail($jointLeg)->restore()));
        Transfer::query()->findOrFail($record['id'])->restoreRemoved();
        $this->assertSame(TransactionNature::FundsIn, $this->nature($this->alice, $jointLeg));
        $this->assertSame($this->flows(fundsIn: 1200), $this->flowsSeenBy($this->alice));
        $this->assertNotNull(DB::table('transactions')->where('id', $privateLeg)->value('deleted_at'), 'The private line of Bob is still removed.');

        $this->signIn($this->bob);
        Transfer::query()->whereNotNull('removed_at')->sole()->restoreRemoved();
        $this->assertSame(TransactionNature::FundsOut, $this->nature($this->bob, $privateLeg));
        $this->assertSame($this->flows(fundsOut: -1200), $this->flowsSeenBy($this->bob));
    }

    public function test_only_the_private_accounts_of_the_person_are_worked_out_again(): void
    {
        $this->signIn($this->bob);
        Transfer::between($this->bobCourant, $this->joint, 80000, $this->day('2026-02-05'), 'Alimentation du compte commun');
        foreach ([$this->alice, $this->chloe, $this->bob, $this->carol] as $reader) {
            $this->signIn($reader);
            Detector::refreshVisible(all: true);
        }
        $this->assertSame(0, DB::table('accounts')->whereNull('detected_on')->count());
        $others = $this->rows('accounts', fn ($account) => $account->where('owner_id', '!=', $this->bob->id));

        $this->travel(5)->minutes();
        $this->move($this->bob, $this->durand)->assertHasNoErrors();

        // No joint account — of the household left or of the one joined — and no account of anybody else is written.
        $this->assertSame($others, $this->rows('accounts', fn ($account) => $account->where('owner_id', '!=', $this->bob->id)));
        $this->assertEqualsCanonicalizing([$this->bobCourant->id, $this->bobLivret->id], DB::table('accounts')->whereNull('detected_on')->pluck('id')->all());
    }

    public function test_settling_again_changes_nothing(): void
    {
        $this->signIn($this->bob);
        Transfer::between($this->bobCourant, $this->joint, 80000, $this->day('2026-02-05'), 'Alimentation du compte commun');
        Transfer::between($this->joint, $this->jointSavings, 5000, $this->day('2026-03-01'), 'Épargne du mois');
        Transfer::link($this->line($this->bob, $this->bobCourant, '2026-03-15', -900, 'Vers le commun'), $this->line($this->bob, $this->joint, '2026-03-15', 900, 'De Bob'), confirmed: false);
        $this->move($this->bob, null)->assertHasNoErrors();

        $tables = ['transfers', 'transactions', 'transaction_versions', 'accounts', 'categories', 'reimbursements', 'alerts', 'admin_actions'];
        $settled = array_map(fn (string $table) => $this->rows($table), $tables);
        $this->assertSame(3, DB::table('transfers')->count());

        $this->travel(5)->minutes();
        foreach (User::query()->orderBy('id')->get() as $anyone) {
            Transition::settle($anyone);
        }

        $this->assertSame($settled, array_map(fn (string $table) => $this->rows($table), $tables));
        $this->assertSame(1, Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('transfer_id', DB::table('transfers')->where('created_by', $this->bob->id)->value('id'))->count());
    }
}
