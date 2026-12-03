<?php

namespace Tests\Feature\Households;

use App\Households\Sharing;
use App\Imports\CsvProfile;
use App\Models\Import;
use App\Models\SplitKey;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\TransactionSplitShare;
use App\Models\Transfer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * AD-024 (D2): the split a person gives one line, in place of the key of its day — shares, a whole
 * in all, for the members of the moment —, what taking it back gives the line again, and what a
 * split becomes when its line is removed, restored, corrected, classified otherwise, tied into a
 * transfer, moved, or imported again.
 *
 * The key of the household: 50 / 30 / 20 from 1 February, 20 / 30 / 50 from 1 April. By hand:
 * - 12,34 at 50 / 30 / 20: 617, 370,2 and 246,8 — 6,17 / 3,70 / 2,47;
 * - 12,34 at 0 / 100 / 0: 0 / 12,34 / 0;
 * - 12,34 at 25 / 25 / 50: 308,5, 308,5 and 617; one cent left, two equal remainders: to the smallest
 *   identifier — 3,09 / 3,08 / 6,17;
 * - 12,34 at 10 / 20 / 70: 123,4, 246,8 and 863,8; two cents left, to the two remainders of 0,8 —
 *   1,23 / 2,47 / 8,64;
 * - 20,00 at 10 / 20 / 70: 2,00 / 4,00 / 14,00.
 */
class SplitCorrectionTest extends SplitCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->key($this->alice, '2026-02-01', $this->shares(5000, 3000, 2000));
        $this->key($this->alice, '2026-04-01', $this->shares(2000, 3000, 5000));
    }

    /**
     * The splits given by hand to a line, as the database holds them, in the order they were given:
     * author, shares by member, and who took each back.
     *
     * @return list<array{int, array<int, int>, ?int}>
     */
    private function history(Transaction $line): array
    {
        return DB::table('transaction_splits')->where('transaction_id', $line->id)->orderBy('created_at')->get()
            ->map(fn (object $split) => [
                $split->created_by,
                DB::table('transaction_split_shares')->where('transaction_split_id', $split->id)->orderBy('user_id')->pluck('share', 'user_id')->all(),
                $split->removed_by,
            ])->all();
    }

    /** A person gives a line its own split. */
    private function correct(User $author, Transaction $line, int $alice, int $bob, int $chloe): TransactionSplit
    {
        $this->signIn($author);

        return TransactionSplit::correct($line, $this->shares($alice, $bob, $chloe));
    }

    public function test_a_line_takes_the_split_a_person_gives_it_and_finds_its_key_again_when_it_is_taken_back(): void
    {
        $line = $this->spent('2026-03-10', -1234, 'Opa');
        [$register, $keys] = [$this->register(), $this->keys($this->martin->id)];
        $this->assertSame($this->abc(-617, -370, -247), $this->parts($this->alice, $line));

        // Any member may: Bob takes the whole of it.
        $this->correct($this->bob, $line, 0, 10000, 0);
        $this->assertSame($this->abc(0, -1234, 0), $this->parts($this->alice, $line));
        $this->assertSame($this->abc(0, -1234, 0), $this->parts($this->chloe, $line));

        // Chloé gives it another split, an hour later: the first one goes to the history, with who replaced it.
        $this->travelTo($this->day('2026-06-15 13:00'));
        $this->correct($this->chloe, $line, 2500, 2500, 5000);
        $this->assertSame($this->abc(-309, -308, -617), $this->parts($this->bob, $line));

        // Alice takes it back, an hour later still: the line follows the key of its day again.
        $this->travelTo($this->day('2026-06-15 14:00'));
        $this->signIn($this->alice);
        TransactionSplit::revert($line);
        $this->assertSame($this->abc(-617, -370, -247), $this->parts($this->bob, $line));
        $this->assertSame([
            [$this->bob->id, $this->shares(0, 10000, 0), $this->chloe->id],
            [$this->chloe->id, $this->shares(2500, 2500, 5000), $this->alice->id],
        ], $this->history($line));

        // What was said stays readable by the members, with who said it, who took it back, and when.
        $this->signIn($this->bob);
        $told = TransactionSplit::query()->with(['author', 'remover', 'shares'])->where('transaction_id', $line->id)->orderBy('created_at')->get()
            ->map(fn (TransactionSplit $split) => [$split->author?->name, $split->created_at->format('H:i'), $split->remover?->name, $split->removed_at?->format('H:i'), $split->byMember()])->all();
        $this->assertSame([
            ['Bob Martin', '12:00', 'Chloé Martin', '13:00', $this->shares(0, 10000, 0)],
            ['Chloé Martin', '13:00', 'Alice Martin', '14:00', $this->shares(2500, 2500, 5000)],
        ], $told);

        // Nothing is left to take back; and none of it wrote a line, a version or a key.
        $this->assertStringContainsString('n’est pas corrigée', $this->refusal(fn () => TransactionSplit::revert($line)));
        $this->assertSame($register, $this->register());
        $this->assertSame($keys, $this->keys($this->martin->id));
    }

    public function test_a_line_that_no_key_covers_takes_a_split_by_hand_as_well(): void
    {
        // Booked before the first key: unsplit. 100,00 at 60 / 40 / 0: 60,00 / 40,00 / 0,00.
        $line = $this->spent('2026-01-10', -10000, 'Opb');
        $this->assertNull($this->parts($this->alice, $line));
        $this->signIn($this->alice);
        $this->assertSame(1, Sharing::unassigned(Transaction::query())->count());

        $this->correct($this->alice, $line, 6000, 4000, 0);

        $this->assertSame($this->abc(-6000, -4000, 0), $this->parts($this->bob, $line));
        $this->assertSame(0, Sharing::unassigned(Transaction::query())->count());
        $this->assertSame([$line->id], Sharing::corrected(Transaction::query())->pluck('id')->all());

        // Taken back, it is unsplit again: never split by a key that does not cover its day.
        TransactionSplit::revert($line);
        $this->assertNull($this->parts($this->bob, $line));
        $this->assertSame([$line->id], Sharing::unassigned(Transaction::query())->pluck('id')->all());
        $this->assertSame(0, Sharing::corrected(Transaction::query())->count());
    }

    public function test_a_key_defined_afterwards_leaves_the_lines_split_by_hand_as_they_are(): void
    {
        $followed = $this->spent('2026-03-10', -1234, 'Opc');
        $byHand = $this->spent('2026-03-20', -6000, 'Opd');
        $this->correct($this->bob, $byHand, 0, 10000, 0);

        // A key from 1 March would change the line that follows its key, and that one alone. 12,34 at
        // 33,34 / 33,33 / 33,33: 411,4156, 411,2922 and 411,2922 — 4,12 / 4,11 / 4,11.
        $this->signIn($this->chloe);
        $told = Sharing::consequences($this->day('2026-03-01'), $this->shares(3334, 3333, 3333));
        $this->assertSame(['2026-03-31', 1, -1234], [$told['until']?->toDateString(), $told['lines'], $told['cents']]);
        $this->assertSame([[-617, -412], [-370, -411], [-247, -411]], array_map(fn (array $member) => [$member['before'], $member['after']], $told['members']));

        $this->key($this->chloe, '2026-03-01', $this->shares(3334, 3333, 3333));
        $this->assertSame($this->abc(-412, -411, -411), $this->parts($this->alice, $followed));
        $this->assertSame($this->abc(0, -6000, 0), $this->parts($this->alice, $byHand));

        // Taken back, the line follows the key that now holds on its day. 60,00 at 33,34 / 33,33 / 33,33: 2 000,4,
        // 1 999,8 and 1 999,8; two cents left, to the two remainders of 0,8 — 20,00 / 20,00 / 20,00.
        $this->signIn($this->alice);
        TransactionSplit::revert($byHand);
        $this->assertSame($this->abc(-2000, -2000, -2000), $this->parts($this->alice, $byHand));
    }

    public function test_what_is_no_split_of_a_line_of_the_household_is_refused_and_writes_nothing(): void
    {
        $line = $this->spent('2026-03-10', -1234, 'Ope');
        $stored = $this->stored();
        $this->signIn($this->bob);

        // Shares that are no whole, out of bounds, or that do not list the members of the moment and them alone.
        $this->assertStringContainsString('exactement 100', $this->refusal(fn () => TransactionSplit::correct($line, $this->shares(5000, 3000, 1999))));
        $this->assertStringContainsString('exactement 100', $this->refusal(fn () => TransactionSplit::correct($line, $this->shares(5000, 3000, 2001))));
        $this->assertStringContainsString('de 0 à 100', $this->refusal(fn () => TransactionSplit::correct($line, $this->shares(-1, 5000, 5001))));
        foreach ([[$this->alice->id => 5000, $this->bob->id => 5000], $this->shares(5000, 3000, 1000) + [$this->carol->id => 1000], $this->shares(5000, 3000, 1000) + [999999 => 1000]] as $shares) {
            $this->assertSame('Une répartition liste tous les membres actuels du foyer, et eux seuls.', $this->refusal(fn () => TransactionSplit::correct($line, $shares)));
        }

        // Lines that are not split at all: one answer, which tells nothing about them.
        $private = $this->spent('2026-03-11', -4200, 'Opf', $this->aliceCourant);
        $bobs = $this->spent('2026-03-11', -4300, 'Opg', $this->bobCourant, $this->bob);
        $income = $this->spent('2026-03-12', 250000, 'Oph');
        $removed = $this->spent('2026-03-13', -800, 'Opi');
        $removed->delete();
        $elsewhere = $this->spent('2026-03-14', -900, 'Opj', $this->durandJoint, $this->carol);
        $unknown = (new Transaction)->forceFill(['id' => '99999999-9999-4999-8999-999999999999']);
        $this->signIn($this->bob);
        foreach ([$private, $bobs, $income, $removed, $elsewhere, $unknown] as $other) {
            $this->assertSame(TransactionSplit::NOT_SPLIT, $this->refusal(fn () => TransactionSplit::correct($other, $this->shares(5000, 3000, 2000))));
            $this->assertSame(TransactionSplit::NOT_SPLIT, $this->refusal(fn () => TransactionSplit::revert($other)));
        }

        // A person of another household, with the shares of their own household: the line is not one of theirs.
        $this->signIn($this->carol);
        $this->assertSame(TransactionSplit::NOT_SPLIT, $this->refusal(fn () => TransactionSplit::correct($line, [$this->carol->id => 10000])));
        $this->assertSame(TransactionSplit::NOT_SPLIT, $this->refusal(fn () => TransactionSplit::revert($line)));
        // Who belongs to no household splits nothing, and nobody does without being signed in.
        $this->signIn($this->admin);
        $this->assertSame(SplitKey::NO_HOUSEHOLD, $this->refusal(fn () => TransactionSplit::correct($line, $this->shares(5000, 3000, 2000))));
        $this->assertSame(SplitKey::NO_HOUSEHOLD, $this->refusal(fn () => TransactionSplit::revert($line)));
        Auth::logout();
        foreach ([fn () => TransactionSplit::correct($line, $this->shares(5000, 3000, 2000)), fn () => TransactionSplit::revert($line)] as $write) {
            try {
                $write();
                $this->fail('A line was split by nobody.');
            } catch (AuthorizationException) {
                $this->assertSame(0, DB::table('transaction_splits')->count());
            }
        }

        $this->assertSame($stored, $this->stored());
        $this->assertSame($this->abc(-617, -370, -247), $this->parts($this->alice, $line));
    }

    public function test_one_split_stands_for_a_line_whatever_writes_it(): void
    {
        $line = $this->spent('2026-03-10', -1234, 'Opk');
        $this->correct($this->bob, $line, 0, 10000, 0);

        $again = ['id' => '99999999-9999-4999-8999-999999999999', 'transaction_id' => $line->id, 'created_by' => $this->alice->id, 'created_at' => now()];
        try {
            DB::transaction(fn () => DB::table('transaction_splits')->insert($again));
            $this->fail('Two splits stand for the same line.');
        } catch (QueryException $refused) {
            $this->assertSame('23505', $refused->getCode());
        }
        // And a share is a share: from 0 to 10 000.
        $split = DB::table('transaction_splits')->value('id');
        foreach ([-1, 10001] as $share) {
            try {
                DB::transaction(fn () => DB::table('transaction_split_shares')->where('transaction_split_id', $split)->where('user_id', $this->alice->id)->update(['share' => $share]));
                $this->fail('A share out of bounds was written.');
            } catch (QueryException $refused) {
                $this->assertSame('23514', $refused->getCode());
            }
        }
    }

    public function test_the_split_of_a_line_follows_what_the_line_becomes(): void
    {
        $followed = $this->spent('2026-03-12', -1000, 'Opl');
        $byHand = $this->spent('2026-03-10', -1234, 'Opm');
        $this->correct($this->bob, $byHand, 1000, 2000, 7000);
        $stored = $this->stored();
        $this->assertSame($this->abc(-500, -300, -200), $this->parts($this->alice, $followed));
        $this->assertSame($this->abc(-123, -247, -864), $this->parts($this->alice, $byHand));

        // Its amount is corrected: the parts are worked out again, by the same shares. 10,01 at 50 / 30 / 20: 500,5,
        // 300,3 and 200,2 — 5,01 / 3,00 / 2,00.
        $this->signIn($this->alice);
        $followed->update(['amount_cents' => -1001]);
        $byHand->update(['amount_cents' => -2000]);
        $this->assertSame($this->abc(-501, -300, -200), $this->parts($this->chloe, $followed));
        $this->assertSame($this->abc(-200, -400, -1400), $this->parts($this->chloe, $byHand));

        // Its day is corrected: the key of the new day applies — 20 / 30 / 50 from 1 April: 10,01 gives 200,2, 300,3
        // and 500,5, 2,00 / 3,00 / 5,01 —, none before the first key; a split by hand holds whatever the day.
        $this->signIn($this->alice);
        $followed->update(['booked_on' => '2026-04-12']);
        $byHand->update(['booked_on' => '2026-04-10']);
        $this->assertSame($this->abc(-200, -300, -501), $this->parts($this->chloe, $followed));
        $this->assertSame($this->abc(-200, -400, -1400), $this->parts($this->chloe, $byHand));
        $this->signIn($this->alice);
        $followed->update(['booked_on' => '2026-01-15']);
        $byHand->update(['booked_on' => '2026-01-16']);
        $this->assertNull($this->parts($this->chloe, $followed));
        $this->assertSame($this->abc(-200, -400, -1400), $this->parts($this->chloe, $byHand));

        // Removed: split no longer. Restored: split again, by the split it had.
        $this->signIn($this->alice);
        $byHand->delete();
        $this->assertFalse($this->parts($this->chloe, $byHand));
        $this->signIn($this->bob);
        Transaction::onlyTrashed()->findOrFail($byHand->id)->restore();
        $this->assertSame($this->abc(-200, -400, -1400), $this->parts($this->chloe, $byHand));

        // Put in a category of income: no expense, hence not split. Back in a category of expenses: split again.
        $this->signIn($this->alice);
        $byHand->refresh()->categorise($this->common('work.salary'));
        $this->assertFalse($this->parts($this->chloe, $byHand));
        $this->signIn($this->alice);
        $byHand->refresh()->categorise($this->common('food.groceries'));
        $this->assertSame($this->abc(-200, -400, -1400), $this->parts($this->chloe, $byHand));

        // One line of a certain transfer: no expense. The transfer undone: split again.
        $other = $this->spent('2026-01-16', 2000, 'Opn', $this->jointSavings);
        $this->signIn($this->alice);
        $transfer = Transfer::link($byHand->refresh(), $other, confirmed: true);
        $this->assertFalse($this->parts($this->chloe, $byHand));
        $this->assertFalse($this->parts($this->chloe, $other));
        $this->signIn($this->alice);
        $transfer->dissolve();
        $this->assertSame($this->abc(-200, -400, -1400), $this->parts($this->chloe, $byHand));
        // The other line, now ordinary again and positive without category of expenses, is income: never split.
        $this->assertFalse($this->parts($this->chloe, $other));

        // Moved to the other joint account of the household: the same people see it, and it is split as it was.
        $this->signIn($this->alice);
        $byHand->refresh()->forceFill(['account_id' => $this->jointSavings->id])->save();
        $this->assertSame($this->jointSavings->id, DB::table('transactions')->where('id', $byHand->id)->value('account_id'));
        $this->assertSame($this->abc(-200, -400, -1400), $this->parts($this->chloe, $byHand));

        // A line never moves from a joint account to a private one; should it be found on one all the same, it is
        // split no longer, and the members who do not see the account read nothing of the split it had.
        $this->assertStringContainsString('vus par les mêmes personnes', $this->refusal(fn () => $byHand->refresh()->forceFill(['account_id' => $this->bobCourant->id])->save()));
        DB::table('transactions')->where('id', $byHand->id)->update(['account_id' => $this->bobCourant->id]);
        foreach ([$this->alice, $this->chloe, $this->bob] as $reader) {
            $this->assertFalse($this->parts($reader, $byHand));
        }
        $this->signIn($this->alice);
        $this->assertSame(0, TransactionSplit::query()->count());
        $this->assertSame(0, TransactionSplitShare::query()->count());
        $this->assertSame(TransactionSplit::NOT_SPLIT, $this->refusal(fn () => TransactionSplit::revert($byHand)));

        // None of it wrote, changed or erased a key or a split: what a person said by hand is as it was said.
        $this->assertSame($stored, $this->stored());
    }

    public function test_a_statement_imported_again_after_its_import_was_cancelled_makes_lines_without_split_by_hand(): void
    {
        $statement = "Date;Libellé;Montant\r\n10/03/2026;CB MARCHE IMPORT;-12,34\r\n";
        $import = function () use ($statement): Import {
            $this->signIn($this->alice);
            $import = Import::start($this->joint, 'mars.csv', $statement);
            $import->read(new CsvProfile(
                delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ',
                dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant',
            ));
            $import->confirm();

            return $import;
        };

        $first = $import();
        $line = Transaction::query()->sole();
        $this->correct($this->bob, $line, 1000, 2000, 7000);
        $this->assertSame($this->abc(-123, -247, -864), $this->parts($this->alice, $line));

        // The import is cancelled: its line goes to the removed operations, and is split no longer.
        $this->signIn($this->alice);
        $first->cancel();
        $this->assertFalse($this->parts($this->alice, $line));

        // The same statement again: another line, which never had a split by hand, follows the key of its day.
        $import();
        $this->signIn($this->alice);
        $again = Transaction::query()->sole();
        $this->assertNotSame($line->id, $again->id);
        $this->assertSame($this->abc(-617, -370, -247), $this->parts($this->alice, $again));
        $this->assertSame(0, Sharing::corrected(Transaction::query())->count());

        // The split by hand stayed with the line that was removed, and comes back with it.
        $this->signIn($this->alice);
        Transaction::onlyTrashed()->findOrFail($line->id)->restore();
        $this->assertSame($this->abc(-123, -247, -864), $this->parts($this->alice, $line));
        $this->assertSame($this->abc(-617, -370, -247), $this->parts($this->alice, $again));
    }
}
