<?php

namespace Tests\Feature\Households;

use App\Enums\SplitKeyReason;
use App\Enums\TransactionKind;
use App\Households\Sharing;
use App\Models\SplitKey;
use App\Models\SplitKeyShare;
use App\Models\Transaction;
use App\Models\Transfer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * AD-024 (D1 to D3): the dated keys of a household. A line of a joint account that counts as an
 * expense is split by the key in force on the day the bank booked it; before the first key it is
 * unsplit. A key is defined by a member, for the members of the moment, a whole in all, today at
 * the latest; one that changes how lines that are there are split is written only once what it
 * changes was read and confirmed; a key is replaced, never changed.
 *
 * The lines of the joint account, in cents:
 * - 10 January, − 100,00; 10 February, − 25,01; 10 March, − 12,34;
 * - 10 April, + 20,00 put by hand in a category of expenses: a refund.
 *
 * By hand, for Alice, Bob and Chloé:
 * - at 50 / 30 / 20 — 25,01: 1 250,5, 750,3 and 500,2, the cent left to the remainder of 0,5:
 *   12,51 / 7,50 / 5,00. 12,34: 617, 370,2 and 246,8, the cent left to the remainder of 0,8:
 *   6,17 / 3,70 / 2,47. 20,00: 10,00 / 6,00 / 4,00.
 * - at 33,34 / 33,33 / 33,33 — 12,34: 411,4156, 411,2922 and 411,2922: 4,12 / 4,11 / 4,11.
 *   20,00: 666,8, 666,6 and 666,6, two cents left — one to the first, the other to the second
 *   before the third: 6,67 / 6,67 / 6,66.
 */
class SplitKeysTest extends SplitCase
{
    /** @var array<string, Transaction> */
    private array $lines = [];

    private function write(): void
    {
        $this->lines = [
            'january' => $this->spent('2026-01-10', -10000, 'Opa'),
            'february' => $this->spent('2026-02-10', -2501, 'Opb'),
            'march' => $this->spent('2026-03-10', -1234, 'Opc'),
            'refund' => $this->line($this->alice, $this->joint, '2026-04-10', 2000, 'Opd', $this->common('food.groceries')),
        ];
    }

    public function test_a_line_follows_the_key_in_force_on_the_day_it_was_booked(): void
    {
        $this->write();
        // There is no implied key: without one, every line that should be split is unsplit — and is one all the same.
        foreach ($this->lines as $line) {
            $this->assertNull($this->parts($this->alice, $line));
        }

        $this->key($this->alice, '2026-02-01', $this->shares(5000, 3000, 2000));

        $this->assertNull($this->parts($this->alice, $this->lines['january']), 'A line booked before the first key is unsplit.');
        $this->assertSame($this->abc(-1251, -750, -500), $this->parts($this->alice, $this->lines['february']));
        $this->assertSame($this->abc(-617, -370, -247), $this->parts($this->alice, $this->lines['march']));
        // A refund is split by the key of its own day, and gives positive parts.
        $this->assertSame($this->abc(1000, 600, 400), $this->parts($this->alice, $this->lines['refund']));

        // Bob defines another key from 1 March: the lines booked before keep the first one.
        $this->key($this->bob, '2026-03-01', $this->shares(3334, 3333, 3333));

        $this->assertNull($this->parts($this->alice, $this->lines['january']));
        $this->assertSame($this->abc(-1251, -750, -500), $this->parts($this->alice, $this->lines['february']));
        $this->assertSame($this->abc(-412, -411, -411), $this->parts($this->alice, $this->lines['march']));
        $this->assertSame($this->abc(667, 667, 666), $this->parts($this->alice, $this->lines['refund']));

        // The first day of a key is its own, the day before is the one of the key before. 1,00 at 50 / 30 / 20:
        // 0,50 / 0,30 / 0,20; at 33,34 / 33,33 / 33,33: 33,34, 33,33 and 33,33 cents — 0,34 / 0,33 / 0,33.
        $this->assertNull($this->parts($this->alice, $this->spent('2026-01-31', -100, 'Ope')));
        $this->assertSame($this->abc(-50, -30, -20), $this->parts($this->alice, $this->spent('2026-02-01', -100, 'Opf')));
        $this->assertSame($this->abc(-50, -30, -20), $this->parts($this->alice, $this->spent('2026-02-28', -100, 'Opg')));
        $this->assertSame($this->abc(-34, -33, -33), $this->parts($this->alice, $this->spent('2026-03-01', -100, 'Oph')));
        $this->assertSame($this->abc(-34, -33, -33), $this->parts($this->alice, $this->spent('2026-06-15', -100, 'Opi')));

        // Every member reads the same parts, and the parts of a line always add up to its amount.
        foreach ($this->lines as $line) {
            $read = $this->parts($this->alice, $line);
            $this->assertSame($read, $this->parts($this->bob, $line));
            $this->assertSame($read, $this->parts($this->chloe, $line));
            if ($read !== null && $read !== false) {
                $this->assertSame($line->amount_cents, array_sum($read));
            }
        }
    }

    public function test_only_the_expenses_of_a_joint_account_are_split(): void
    {
        $this->key($this->alice, '2026-01-01', $this->shares(5000, 3000, 2000));
        $this->write();

        $this->signIn($this->alice);
        $income = $this->spent('2026-02-12', 250000, 'Opj');
        $nothing = $this->spent('2026-02-13', 0, 'Opk');
        $private = $this->spent('2026-02-14', -4200, 'Opl', $this->aliceCourant);
        $adjustment = Transaction::factory()->on($this->joint)->make(['booked_on' => '2026-02-15', 'amount_cents' => -555, 'label' => 'Ajustement']);
        $adjustment->kind = TransactionKind::Adjustment;
        $adjustment->save();
        $moved = $this->spent('2026-02-16', -30000, 'Opm');
        Transfer::link($moved, $this->spent('2026-02-16', 30000, 'Opn', $this->jointSavings), confirmed: true);
        $supposed = $this->spent('2026-02-17', -700, 'Opo');
        Transfer::link($supposed, $this->spent('2026-02-17', 700, 'Opq', $this->aliceCourant), confirmed: false);
        $removed = $this->spent('2026-02-18', -800, 'Opr');
        $removed->delete();
        $paidBack = $this->line($this->alice, $this->joint, '2026-02-19', -900, 'Ops', $this->common('work.salary'));
        // A line dated after today is in the register already: written before the rule that refuses it.
        $future = $this->spent('2026-02-20', -1000, 'Opt');
        DB::table('transactions')->where('id', $future->id)->update(['booked_on' => '2026-06-16']);
        $savings = $this->spent('2026-02-21', -1000, 'Opu', $this->jointSavings, $this->chloe);

        foreach (['income' => $income, 'a line of zero' => $nothing, 'a private line' => $private, 'an adjustment' => $adjustment, 'a line of a certain transfer' => $moved,
            'a removed line' => $removed, 'a negative line in a category of income' => $paidBack, 'a line dated after today' => $future] as $what => $line) {
            $this->assertFalse($this->parts($this->alice, $line), "Split: {$what}.");
        }
        // A transfer that is only supposed leaves its line ordinary: an expense, split like any other. 7,00: 3,50 / 2,10 / 1,40.
        $this->assertSame($this->abc(-350, -210, -140), $this->parts($this->alice, $supposed));
        // Every joint account of the household is read: 10,00 on the joint savings — 5,00 / 3,00 / 2,00.
        $this->assertSame($this->abc(-500, -300, -200), $this->parts($this->bob, $savings));

        // On its day, the line dated after today is split with no write at all: 10,00 — 5,00 / 3,00 / 2,00.
        $this->travelTo($this->day('2026-06-16 09:00'));
        $this->assertSame($this->abc(-500, -300, -200), $this->parts($this->alice, $future));
    }

    public function test_a_key_that_changes_past_splits_is_written_only_once_its_consequences_are_confirmed(): void
    {
        // No line yet: nothing changes, and nothing is to confirm.
        $this->signIn($this->alice);
        $first = SplitKey::define($this->day('2026-02-01'), $this->shares(5000, 3000, 2000));
        $this->assertSame(0, Sharing::consequences($this->day('2026-02-01'), $this->shares(5000, 3000, 2000))['lines']);
        $this->write();

        // What a key from 1 March would change: the lines of March and April — − 12,34 and + 20,00, 7,66 received in
        // all. Before: 3,83 / 2,30 / 1,53 (− 6,17 + 10,00; − 3,70 + 6,00; − 2,47 + 4,00); after: 2,55 / 2,56 / 2,55.
        $this->signIn($this->bob);
        $shares = $this->shares(3334, 3333, 3333);
        $told = Sharing::consequences($this->day('2026-03-01'), $shares);
        $this->assertSame(['2026-03-01', null, 2, 766, ['lines' => 0, 'cents' => 0]], [$told['from']->toDateString(), $told['until'], $told['lines'], $told['cents'], $told['unassigned']]);
        $this->assertSame([
            ['id' => $this->alice->id, 'name' => 'Alice Martin', 'current' => true, 'before' => 383, 'after' => 255],
            ['id' => $this->bob->id, 'name' => 'Bob Martin', 'current' => true, 'before' => 230, 'after' => 256],
            ['id' => $this->chloe->id, 'name' => 'Chloé Martin', 'current' => true, 'before' => 153, 'after' => 255],
        ], $told['members']);

        // Reading them wrote nothing; and without the confirmation of exactly what was read, nothing is written either.
        $stored = $this->stored();
        $otherwise = Sharing::consequences($this->day('2026-03-01'), $this->shares(5000, 5000, 0))['token'];
        foreach ([null, '', 'confirmed', $otherwise] as $confirmed) {
            $this->assertSame(SplitKey::UNCONFIRMED, $this->refusal(fn () => SplitKey::define($this->day('2026-03-01'), $shares, $confirmed)));
        }
        $this->assertSame($stored, $this->stored());
        $this->assertSame($this->abc(-617, -370, -247), $this->parts($this->bob, $this->lines['march']));

        // The register changes after the consequences were read — a line of 3,00 on 1 May: what was confirmed is no
        // longer what would be written, and nothing is.
        $this->spent('2026-05-01', -300, 'Opv');
        $register = $this->register();
        $this->signIn($this->bob);
        $this->assertSame(SplitKey::UNCONFIRMED, $this->refusal(fn () => SplitKey::define($this->day('2026-03-01'), $shares, $told['token'])));
        $this->assertSame($stored, $this->stored());

        // Read again — three lines, 4,66 received —, then confirmed: the key is written, and the lines from 1 March follow it.
        $again = Sharing::consequences($this->day('2026-03-01'), $shares);
        $this->assertSame([3, 466], [$again['lines'], $again['cents']]);
        $this->assertNotSame($told['token'], $again['token']);
        $second = SplitKey::define($this->day('2026-03-01'), $shares, $again['token']);

        $this->assertSame($this->abc(-412, -411, -411), $this->parts($this->bob, $this->lines['march']));
        $this->assertSame($this->abc(667, 667, 666), $this->parts($this->bob, $this->lines['refund']));
        $this->assertSame($this->abc(-1251, -750, -500), $this->parts($this->bob, $this->lines['february']), 'The lines booked before the new key keep theirs.');
        $this->assertSame([
            ['2026-02-01', 'defined', $this->alice->id, false, null, $this->shares(5000, 3000, 2000)],
            ['2026-03-01', 'defined', $this->bob->id, false, null, $this->shares(3334, 3333, 3333)],
        ], $this->keys($this->martin->id));
        $this->assertSame([$this->alice->id, $this->bob->id], [$first->created_by, $second->created_by]);
        // No line of the register was written, changed or removed by any of it.
        $this->assertSame(5, DB::table('transactions')->count());
        $this->assertSame($register, $this->register());
    }

    public function test_a_confirmation_names_the_part_of_each_member_and_not_only_what_the_lines_add_up_to(): void
    {
        // No key yet, and two unsplit lines of 0,01 and 0,03. At 50 / 50 / 0 from 1 February — half a cent each of the
        // first: the cent goes to the smallest identifier; a cent and a half each of the second: one each, and the third
        // to the smallest identifier —, Alice would take 0,03 and Bob 0,01.
        $lines = [$this->spent('2026-02-10', -1, 'Opa'), $this->spent('2026-02-11', -3, 'Opb')];
        $shares = $this->shares(5000, 5000, 0);
        $told = Sharing::consequences($this->day('2026-02-01'), $shares);
        $said = fn (array $read): array => [$read['lines'], $read['cents'], $read['unassigned'], array_map(fn (array $member) => [$member['id'], $member['before'], $member['after']], $read['members'])];
        $this->assertSame([2, -4, ['lines' => 2, 'cents' => -4], [[$this->alice->id, 0, -3], [$this->bob->id, 0, -1], [$this->chloe->id, 0, 0]]], $said($told));

        // Both amounts are corrected to 0,02 after that reading: as many lines, the same sum, as many of them unsplit —
        // and other parts: 0,01 each of each line, 0,02 for Alice and 0,02 for Bob.
        foreach ($lines as $line) {
            $line->update(['amount_cents' => -2]);
        }
        $stored = $this->stored();
        $again = Sharing::consequences($this->day('2026-02-01'), $shares);
        $this->assertSame([2, -4, ['lines' => 2, 'cents' => -4], [[$this->alice->id, 0, -2], [$this->bob->id, 0, -2], [$this->chloe->id, 0, 0]]], $said($again));

        // What was confirmed is no longer what would be written: the key is refused, and nothing is written.
        $this->assertNotSame($told['token'], $again['token']);
        $this->assertSame(SplitKey::UNCONFIRMED, $this->refusal(fn () => SplitKey::define($this->day('2026-02-01'), $shares, $told['token'])));
        $this->assertSame([$stored, null, null], [$this->stored(), $this->parts($this->alice, $lines[0]), $this->parts($this->alice, $lines[1])]);

        // Confirmed as it is told now, it is written, and each line is split as it was said.
        SplitKey::define($this->day('2026-02-01'), $shares, $again['token']);
        $this->assertSame([$this->abc(-1, -1, 0), $this->abc(-1, -1, 0)], [$this->parts($this->alice, $lines[0]), $this->parts($this->alice, $lines[1])]);
        $this->assertSame([['2026-02-01', 'defined', $this->alice->id, false, null, $shares]], $this->keys($this->martin->id));
    }

    public function test_a_key_defined_for_an_earlier_day_holds_until_the_day_before_the_next_one(): void
    {
        $this->key($this->alice, '2026-02-01', $this->shares(5000, 3000, 2000));
        $this->write();

        // From 1 January, everything to Alice: only the line of January takes it — the key of 1 February holds from
        // its own first day. That line is unsplit today: 100,00, of which nobody has a part.
        $this->signIn($this->chloe);
        $told = Sharing::consequences($this->day('2026-01-01'), $this->shares(10000, 0, 0));
        $this->assertSame(['2026-01-01', '2026-01-31', 1, -10000, ['lines' => 1, 'cents' => -10000]], [$told['from']->toDateString(), $told['until']?->toDateString(), $told['lines'], $told['cents'], $told['unassigned']]);
        $this->assertSame([[0, -10000], [0, 0], [0, 0]], array_map(fn (array $member) => [$member['before'], $member['after']], $told['members']));

        SplitKey::define($this->day('2026-01-01'), $this->shares(10000, 0, 0), $told['token']);

        $this->assertSame($this->abc(-10000, 0, 0), $this->parts($this->alice, $this->lines['january']));
        $this->assertSame($this->abc(-1251, -750, -500), $this->parts($this->alice, $this->lines['february']));
        $this->assertSame($this->abc(-617, -370, -247), $this->parts($this->alice, $this->lines['march']));
    }

    public function test_a_key_is_replaced_and_never_changed_nor_erased(): void
    {
        $this->write();
        $this->key($this->alice, '2026-02-01', $this->shares(5000, 3000, 2000));
        $this->travelTo($this->day('2026-06-15 15:30'));

        // Bob defines the key of the same first day again: 25 / 25 / 50. 25,01: 625,25, 625,25 and 1 250,5 — 6,25 / 6,25 / 12,51.
        $this->key($this->bob, '2026-02-01', $this->shares(2500, 2500, 5000));

        $this->assertSame($this->abc(-625, -625, -1251), $this->parts($this->alice, $this->lines['february']));
        // The first key is still there, as it was written, with who replaced it and when.
        $this->assertSame([
            ['2026-02-01', 'defined', $this->alice->id, true, $this->bob->id, $this->shares(5000, 3000, 2000)],
            ['2026-02-01', 'defined', $this->bob->id, false, null, $this->shares(2500, 2500, 5000)],
        ], $this->keys($this->martin->id));

        $this->signIn($this->chloe);
        $history = SplitKey::query()->with(['shares', 'author', 'replacer'])->orderBy('created_at')->get();
        $this->assertSame(2, $history->count());
        $replaced = $history->first();
        $this->assertSame(['Alice Martin', 'Bob Martin', '2026-06-15 15:30', '2026-06-15 12:00'], [$replaced->author?->name, $replaced->replacer?->name, $replaced->replaced_at?->format('Y-m-d H:i'), $replaced->created_at->format('Y-m-d H:i')]);
        $this->assertSame($this->shares(5000, 3000, 2000), $replaced->byMember());
        $this->assertSame([1, SplitKeyReason::Defined, false], [SplitKey::query()->standing()->count(), $history->last()->reason, $history->last()->isClosing()]);
        $this->assertSame(6, SplitKeyShare::query()->count());

        // One entry stands for a household and a day, whatever writes it.
        $again = ['id' => '99999999-9999-4999-8999-999999999999', 'household_id' => $this->martin->id, 'starts_on' => '2026-02-01', 'reason' => 'defined', 'created_by' => $this->alice->id, 'created_at' => now()];
        try {
            DB::transaction(fn () => DB::table('split_keys')->insert($again));
            $this->fail('Two keys stand for the same day.');
        } catch (QueryException $refused) {
            $this->assertSame('23505', $refused->getCode());
        }
    }

    public function test_what_is_no_key_of_the_household_is_refused_and_writes_nothing(): void
    {
        $this->write();
        $this->signIn($this->alice);
        $confirmed = fn (string $on, array $shares): ?string => rescue(fn () => Sharing::consequences($this->day($on), $shares)['token'], null, false);
        $define = fn (string $on, array $shares) => fn () => SplitKey::define($this->day($on), $shares, $confirmed($on, $shares));

        // A key takes effect today at the latest: nothing is decided for a day to come.
        $this->assertStringContainsString('aujourd’hui au plus tard', $this->refusal($define('2026-06-16', $this->shares(5000, 3000, 2000))));
        // Shares that are no whole, or out of bounds.
        foreach ([[5000, 3000, 1999], [5000, 3000, 2001], [0, 0, 0]] as $shares) {
            $this->assertStringContainsString('exactement 100', $this->refusal($define('2026-02-01', $this->shares(...$shares))));
        }
        foreach ([[-1, 5000, 5001], [10001, 0, -1]] as $shares) {
            $this->assertStringContainsString('de 0 à 100', $this->refusal($define('2026-02-01', $this->shares(...$shares))));
        }
        // Every member of the moment, and nobody else: a member left out, a person of another household, a person who
        // does not exist, the administrator — the same refusal each time, which tells nothing about who was named.
        $answers = [];
        foreach ([
            [$this->alice->id => 5000, $this->bob->id => 5000],
            $this->shares(5000, 3000, 1000) + [$this->carol->id => 1000],
            $this->shares(5000, 3000, 1000) + [999999 => 1000],
            $this->shares(5000, 3000, 1000) + [$this->admin->id => 1000],
            [$this->alice->id => 5000, $this->bob->id => 3000, $this->carol->id => 2000],
        ] as $shares) {
            $answers[] = $this->refusal($define('2026-02-01', $shares));
        }
        $this->assertSame(['Une répartition liste tous les membres actuels du foyer, et eux seuls.'], array_values(array_unique($answers)));

        // Who belongs to no household defines no key, and nobody does without being signed in.
        $this->signIn($this->admin);
        $this->assertSame(SplitKey::NO_HOUSEHOLD, $this->refusal(fn () => SplitKey::define($this->day('2026-02-01'), $this->shares(5000, 3000, 2000))));
        $this->assertSame(SplitKey::NO_HOUSEHOLD, $this->refusal(fn () => Sharing::consequences($this->day('2026-02-01'), $this->shares(5000, 3000, 2000))));
        Auth::logout();
        try {
            SplitKey::define($this->day('2026-02-01'), $this->shares(5000, 3000, 2000));
            $this->fail('A key was defined by nobody.');
        } catch (AuthorizationException) {
            $this->assertSame(0, DB::table('split_keys')->count());
        }
        // A person of another household defines the key of their own household, never the one of this one.
        $this->signIn($this->carol);
        $this->assertSame('Une répartition liste tous les membres actuels du foyer, et eux seuls.', $this->refusal(fn () => SplitKey::define($this->day('2026-02-01'), $this->shares(5000, 3000, 2000))));

        $this->assertSame(0, DB::table('split_keys')->count());
        $this->assertSame(0, DB::table('split_key_shares')->count());

        // What is one is written: for today, and for a member who has nothing.
        $this->signIn($this->alice);
        $define('2026-06-15', $this->shares(10000, 0, 0))();
        $this->signIn($this->carol);
        SplitKey::define($this->day('2026-01-01'), [$this->carol->id => 10000]);
        $this->assertSame([['2026-06-15', 'defined', $this->alice->id, false, null, $this->shares(10000, 0, 0)]], $this->keys($this->martin->id));
        $this->assertSame([['2026-01-01', 'defined', $this->carol->id, false, null, [$this->carol->id => 10000]]], $this->keys($this->durand->id));
    }
}
