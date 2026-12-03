<?php

namespace Tests\Feature\Households;

use App\Enums\TransactionKind;
use App\Finance\Analysis;
use App\Finance\Flows;
use App\Finance\Period;
use App\Households\Sharing;
use App\Models\Account;
use App\Models\SplitKey;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\Transfer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * AD-024 (D7): what a member reads beside the bank analyses, over a period — the expenses of their
 * private accounts, the common expenses whole, their own part of them, the total of both, and the
 * common expenses that are not split. A split is neither a line, nor a transfer, nor a debt: no
 * balance and no figure of the register moves.
 *
 * Foyer Martin splits at 50 / 30 / 20 from 1 February. Its common expenses of 2026, in cents, with
 * the part of Alice, Bob and Chloé worked out by hand:
 * - 10 January, − 100,00: before the first key, unsplit;
 * - 10 February, − 25,01: − 12,51 / − 7,50 / − 5,00 (1 250,5, 750,3, 500,2);
 * - 10 March, − 12,34: − 6,17 / − 3,70 / − 2,47 (617, 370,2, 246,8);
 * - 10 April, + 20,00, a refund: + 10,00 / + 6,00 / + 4,00;
 * - 10 May, − 60,00, given to Bob by hand: 0 / − 60,00 / 0;
 * - 20 May, − 10,00 on the joint savings: − 5,00 / − 3,00 / − 2,00.
 * In all − 187,35, of which − 100,00 unsplit and − 87,35 split: − 13,68 for Alice
 * (− 12,51 − 6,17 + 10,00 − 5,00), − 68,20 for Bob (− 7,50 − 3,70 + 6,00 − 60,00 − 3,00) and
 * − 5,47 for Chloé (− 5,00 − 2,47 + 4,00 − 2,00).
 *
 * Beside them, what is no common expense: income, a transfer between the two joint accounts, a
 * transfer from a private account, an adjustment, a removed line, a line dated after today. And
 * the private expenses: − 345,50 for Alice, − 77,77 for Bob, none for Chloé.
 */
class SplitReadingTest extends SplitCase
{
    /** @var array<string, Transaction> */
    private array $lines = [];

    private function write(): void
    {
        $this->key($this->alice, '2026-02-01', $this->shares(5000, 3000, 2000));
        $this->lines = [
            'january' => $this->spent('2026-01-10', -10000, 'Opa'),
            'february' => $this->spent('2026-02-10', -2501, 'Opb'),
            'march' => $this->spent('2026-03-10', -1234, 'Opc'),
            'refund' => $this->line($this->alice, $this->joint, '2026-04-10', 2000, 'Opd', $this->common('food.groceries')),
            'may' => $this->spent('2026-05-10', -6000, 'Ope'),
            'savings' => $this->spent('2026-05-20', -1000, 'Opf', $this->jointSavings, $this->chloe),
        ];
        $this->signIn($this->bob);
        TransactionSplit::correct($this->lines['may'], $this->shares(0, 10000, 0));

        // What is no common expense.
        $this->spent('2026-02-15', 50000, 'Opg');
        $this->signIn($this->alice);
        Transfer::between($this->joint, $this->jointSavings, 30000, $this->day('2026-03-15'), 'Oph');
        Transfer::between($this->aliceCourant, $this->joint, 50000, $this->day('2026-03-16'), 'Opi');
        $adjustment = Transaction::factory()->on($this->joint)->make(['booked_on' => '2026-03-17', 'amount_cents' => -555, 'label' => 'Ajustement']);
        $adjustment->kind = TransactionKind::Adjustment;
        $adjustment->save();
        $this->spent('2026-03-18', -800, 'Opj')->delete();
        $future = $this->spent('2026-03-19', -1000, 'Opk');
        DB::table('transactions')->where('id', $future->id)->update(['booked_on' => '2026-06-16']);

        // The private expenses, and private lines that are none.
        $this->spent('2026-03-05', -34550, 'Opl', $this->aliceCourant);
        $this->spent('2026-03-06', 100000, 'Opm', $this->aliceCourant);
        $this->spent('2026-03-06', -7777, 'Opn', $this->bobCourant, $this->bob);
        $this->signIn($this->bob);
        Transfer::between($this->bobCourant, $this->bobLivret, 20000, $this->day('2026-03-07'), 'Opo');
    }

    /**
     * The five figures of a reader over a period: private, common, own part, total, and what is unsplit.
     *
     * @return array{int, int, int, int, int, int}|null
     */
    private function five(User $reader, Period $period): ?array
    {
        $this->signIn($reader);
        $read = Sharing::reading($period);

        return $read === null ? null : [$read['private'], $read['common'], $read['own'], $read['total'], $read['unassigned']['lines'], $read['unassigned']['cents']];
    }

    /**
     * What a reader is shown by the bank analyses and the accounts: every figure a split must leave as it is.
     */
    private function figures(User $reader): string
    {
        $this->signIn($reader);
        $year = Period::year(2026);
        $joint = Account::query()->whereNotNull('household_id')->orderBy('id')->get();

        return (string) json_encode([
            Analysis::totals($year), Analysis::totals($year, $joint), Analysis::totals(Period::month(2026, 3)), Analysis::totals(Period::month(2026, 6)),
            Flows::between($this->day('2026-01-01'), $this->day('2026-12-31')), Flows::between($this->day('2026-01-01'), $this->day('2026-12-31'), $joint),
            Analysis::liquidity($this->day('2026-06-15')), Analysis::liquidity($this->day('2026-06-15'), $joint),
            Analysis::monthly($this->day('2026-01-01'), $this->day('2026-06-30')),
            Account::query()->orderBy('id')->get()->map(fn (Account $account) => [$account->id, $account->balanceOn(), $account->balanceOn($this->day('2026-03-31'))])->all(),
        ]);
    }

    public function test_a_member_reads_their_private_expenses_the_common_ones_their_part_and_what_is_unsplit(): void
    {
        $this->write();
        $year = Period::year(2026);

        // Private, common, own part, total = private + own part, unsplit lines and their sum.
        $this->assertSame([-34550, -18735, -1368, -35918, 1, -10000], $this->five($this->alice, $year));
        $this->assertSame([-7777, -18735, -6820, -14597, 1, -10000], $this->five($this->bob, $year));
        $this->assertSame([0, -18735, -547, -547, 1, -10000], $this->five($this->chloe, $year));

        // The part of each member is read by every member, the same; the two private figures by their reader alone.
        foreach ([$this->alice, $this->bob, $this->chloe] as $reader) {
            $this->signIn($reader);
            $read = Sharing::reading($year);
            $this->assertNotNull($read);
            $this->assertSame([
                ['id' => $this->alice->id, 'name' => 'Alice Martin', 'current' => true, 'cents' => -1368],
                ['id' => $this->bob->id, 'name' => 'Bob Martin', 'current' => true, 'cents' => -6820],
                ['id' => $this->chloe->id, 'name' => 'Chloé Martin', 'current' => true, 'cents' => -547],
            ], $read['members']);
            $this->assertSame(-8735, $read['assigned']);
            // The lines split by hand are listed, with their parts, who gave them and when.
            $this->assertSame([[$this->lines['may']->id, $this->abc(0, -6000, 0), 'Bob Martin', '2026-06-15']], array_map(
                fn (array $byHand) => [$byHand['line']->id, $byHand['parts'], $byHand['correction']->author?->name, $byHand['correction']->created_at->toDateString()], $read['corrected']));
        }

        // A month: March — 12,34 of common expenses, split; and the private expenses of the month.
        $this->assertSame([-34550, -1234, -617, -35167, 0, 0], $this->five($this->alice, Period::month(2026, 3)));
        $this->assertSame([-7777, -1234, -370, -8147, 0, 0], $this->five($this->bob, Period::month(2026, 3)));
        $this->assertSame([0, -1234, -247, -247, 0, 0], $this->five($this->chloe, Period::month(2026, 3)));
        // January: all of it is unsplit — counted and summed apart, never taken for a part of zero that would be known.
        $this->assertSame([0, -10000, 0, 0, 1, -10000], $this->five($this->alice, Period::month(2026, 1)));
        // April: a refund alone gives positive parts, and a positive total.
        $this->assertSame([0, 2000, 600, 600, 0, 0], $this->five($this->bob, Period::month(2026, 4)));
        // June, until today: nothing; the line dated tomorrow is not there yet.
        $this->assertSame([0, 0, 0, 0, 0, 0], $this->five($this->alice, Period::month(2026, 6)));
        // Any two days: from 10 February to 10 March — 25,01 and 12,34: 18,68 for Alice, 11,20 for Bob, 7,47 for Chloé.
        $this->assertSame([-34550, -3735, -1868, -36418, 0, 0], $this->five($this->alice, Period::between('2026-02-10', '2026-03-10')));

        // The unsplit lines are those the register lists as such, and the lines split by hand likewise.
        $this->signIn($this->chloe);
        $this->assertSame([$this->lines['january']->id], Sharing::unassigned(Transaction::query())->pluck('id')->all());
        $this->assertSame([$this->lines['may']->id], Sharing::corrected(Transaction::query())->pluck('id')->all());

        // The common figure is the one of the bank analyses on the joint accounts, nothing else.
        $this->assertSame(-18735, Analysis::totals($year, [$this->joint, $this->jointSavings])['expense']);
        $this->signIn($this->alice);
        $this->assertSame(-34550, Analysis::totals($year, [$this->aliceCourant])['expense']);
    }

    public function test_the_parts_of_all_the_members_and_what_is_unsplit_add_up_to_the_common_expenses(): void
    {
        $this->write();
        $today = $this->spent('2026-06-15', -3000, 'Opq');
        $periods = [Period::year(2026), Period::month(2026, 1), Period::month(2026, 2), Period::month(2026, 3), Period::month(2026, 4), Period::month(2026, 5), Period::month(2026, 6), Period::between('2026-02-10', '2026-05-10')];
        $adds = function (array $readers) use ($periods): void {
            foreach ($readers as $reader) {
                $this->signIn($reader);
                foreach ($periods as $period) {
                    $read = Sharing::reading($period);
                    $this->assertNotNull($read);
                    $this->assertSame($read['common'], array_sum(array_column($read['members'], 'cents')) + $read['unassigned']['cents'], $period->label());
                    $this->assertSame($read['assigned'], array_sum(array_column($read['members'], 'cents')));
                    $this->assertSame($read['total'], $read['private'] + $read['own']);
                }
            }
        };

        // 30,00 more, today: 15,00 / 9,00 / 6,00.
        $adds([$this->alice, $this->bob, $this->chloe]);
        $this->assertSame([-34550, -21735, -2868, -37418, 1, -10000], $this->five($this->alice, Period::year(2026)));

        // Bob leaves today: the line of today is unsplit, and the parts of the past are whole — his own among them,
        // read by those who stay: nothing of them is shared out again.
        $this->move($this->bob, null);
        $adds([$this->alice, $this->chloe]);
        $this->assertSame([-34550, -21735, -1368, -35918, 2, -13000], $this->five($this->alice, Period::year(2026)));
        $this->assertSame([0, -21735, -547, -547, 2, -13000], $this->five($this->chloe, Period::year(2026)));
        $this->signIn($this->alice);
        $this->assertSame([
            ['id' => $this->alice->id, 'name' => 'Alice Martin', 'current' => true, 'cents' => -1368],
            ['id' => $this->chloe->id, 'name' => 'Chloé Martin', 'current' => true, 'cents' => -547],
            ['id' => $this->bob->id, 'name' => 'Bob Martin', 'current' => false, 'cents' => -6820],
        ], Sharing::reading(Period::year(2026))['members'] ?? null);
        // Who left reads no common figure any more — and still has no household to read one in.
        $this->assertNull($this->five($this->bob, Period::year(2026)));
        $this->assertNull($this->parts($this->alice, $today));

        // Alice and Chloé define a key again from today, at 60 / 40: 30,00 gives 18,00 / 12,00.
        $this->key($this->chloe, '2026-06-15', [$this->alice->id => 6000, $this->chloe->id => 4000]);
        $adds([$this->alice, $this->chloe]);
        $this->assertSame([-34550, -21735, -3168, -37718, 1, -10000], $this->five($this->alice, Period::year(2026)));
        $this->assertSame([0, -21735, -1747, -1747, 1, -10000], $this->five($this->chloe, Period::year(2026)));
    }

    public function test_a_split_moves_no_balance_and_no_figure_of_the_register(): void
    {
        $this->write();
        $before = [$this->figures($this->alice), $this->figures($this->bob), $this->figures($this->chloe), $this->figures($this->carol)];
        $register = $this->register();
        $same = function () use ($before, $register): void {
            $this->assertSame($before, [$this->figures($this->alice), $this->figures($this->bob), $this->figures($this->chloe), $this->figures($this->carol)]);
            $this->assertSame($register, $this->register());
        };

        // A key that changes the split of lines that are there; a key that replaces another; a key for today.
        $this->key($this->bob, '2026-03-01', $this->shares(3334, 3333, 3333));
        $same();
        $this->key($this->chloe, '2026-02-01', $this->shares(10000, 0, 0));
        $same();
        $this->key($this->alice, '2026-01-01', $this->shares(0, 0, 10000));
        $same();
        // A split by hand, another in its place, and the last one taken back.
        $this->signIn($this->alice);
        TransactionSplit::correct($this->lines['march'], $this->shares(0, 0, 10000));
        $same();
        $this->signIn($this->chloe);
        TransactionSplit::correct($this->lines['march'], $this->shares(2500, 2500, 5000));
        TransactionSplit::revert($this->lines['may']);
        $same();
        // Reading a split, its consequences or its figures writes nothing either.
        $this->signIn($this->bob);
        Sharing::reading(Period::year(2026));
        Sharing::consequences($this->day('2026-04-01'), $this->shares(5000, 5000, 0));
        $same();

        // Nothing was written but keys and splits — four keys of three shares, three splits by hand of three shares.
        $this->assertSame([4, 12, 3, 9], [DB::table('split_keys')->count(), DB::table('split_key_shares')->count(), DB::table('transaction_splits')->count(), DB::table('transaction_split_shares')->count()]);
    }

    public function test_who_has_no_household_reads_nothing_and_another_household_reads_its_own(): void
    {
        $this->write();
        $this->line($this->carol, $this->durandJoint, '2026-03-03', -4000, 'Opr');

        // The administrator belongs to no household; nobody is no member of any.
        $this->assertNull($this->five($this->admin, Period::year(2026)));
        $this->assertNull(Sharing::shares(Period::year(2026)));
        $this->assertSame(0, Sharing::eligible()->count());
        $this->assertSame([], Sharing::members()->all());
        auth()->logout();
        $this->assertNull(Sharing::reading(Period::year(2026)));
        $this->assertSame(0, Sharing::eligible()->count());

        // Carol reads the common expenses of Foyer Durand — 40,00, unsplit: it has no key —, and nothing of Foyer Martin.
        $this->assertSame([0, -4000, 0, 0, 1, -4000], $this->five($this->carol, Period::year(2026)));
        $this->signIn($this->carol);
        $this->assertSame([['id' => $this->carol->id, 'name' => 'Carol Durand', 'current' => true, 'cents' => 0]], Sharing::reading(Period::year(2026))['members'] ?? null);
        $this->assertSame([0, 0, 0], [SplitKey::query()->count(), TransactionSplit::query()->count(), Sharing::corrected(Transaction::query())->count()]);
    }
}
