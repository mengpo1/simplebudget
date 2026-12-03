<?php

namespace Tests\Feature\Households;

use App\Finance\Period;
use App\Households\Sharing;
use App\Livewire\Admin\Users;
use App\Models\SplitKey;
use App\Models\SplitKeyShare;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * AD-024 (D4): the key of a household lists its members, so the arrival or the departure of one
 * closes the key in force, from that day on — in the household left and in the one joined. Lines
 * booked from that day on are unsplit until a member defines a key again; the keys of the past keep
 * their members and their shares, and no past part is shared out again.
 *
 * Foyer Martin splits at 50 / 30 / 20 from 1 February; read on 15 June 2026. By hand:
 * - 10 March, 12,34: 6,17 / 3,70 / 2,47; 14 June, 10,00: 5,00 / 3,00 / 2,00; 15 June, 30,00:
 *   15,00 / 9,00 / 6,00.
 */
class SplitCompositionTest extends SplitCase
{
    /** @var array<string, Transaction> */
    private array $lines = [];

    private function write(): void
    {
        $this->key($this->alice, '2026-02-01', $this->shares(5000, 3000, 2000));
        $this->lines = [
            'march' => $this->spent('2026-03-10', -1234, 'Opa'),
            'yesterday' => $this->spent('2026-06-14', -1000, 'Opb'),
            'today' => $this->spent('2026-06-15', -3000, 'Opc'),
        ];
    }

    public function test_a_member_who_leaves_closes_the_key_from_that_day_on_and_no_past_part_is_shared_out_again(): void
    {
        $this->write();
        $this->assertSame($this->abc(-1500, -900, -600), $this->parts($this->alice, $this->lines['today']));
        $register = $this->register();

        $this->move($this->bob, null);
        // Not one line of the register, nor one version, was written, changed or removed by the departure.
        $this->assertSame($register, $this->register());

        // An entry without author nor share, dated today, is added to the keys; the key itself is as it was.
        $this->assertSame([
            ['2026-02-01', 'defined', $this->alice->id, false, null, $this->shares(5000, 3000, 2000)],
            ['2026-06-15', 'member_left', null, false, null, []],
        ], $this->keys($this->martin->id));

        // The lines booked before keep the key of their day, with the part of who left; those from today on are unsplit.
        foreach ([$this->alice, $this->chloe] as $reader) {
            $this->assertSame($this->abc(-617, -370, -247), $this->parts($reader, $this->lines['march']));
            $this->assertSame($this->abc(-500, -300, -200), $this->parts($reader, $this->lines['yesterday']));
            $this->assertNull($this->parts($reader, $this->lines['today']));
        }
        $this->assertNull($this->parts($this->alice, $this->spent('2026-06-15', -700, 'Opd')));
        $this->assertSame($this->abc(-50, -30, -20), $this->parts($this->alice, $this->spent('2026-06-14', -100, 'Ope')));

        // The members still read the name of who left beside what the key of the time gave them: 6,17 + 5,00 + 0,50,
        // 3,70 + 3,00 + 0,30 and 2,47 + 2,00 + 0,20; and what is unsplit is counted apart: 30,00 + 7,00.
        $this->signIn($this->chloe);
        $shares = Sharing::shares(Period::year(2026));
        $this->assertNotNull($shares);
        $this->assertSame([
            ['id' => $this->alice->id, 'name' => 'Alice Martin', 'current' => true, 'cents' => -1167],
            ['id' => $this->chloe->id, 'name' => 'Chloé Martin', 'current' => true, 'cents' => -467],
            ['id' => $this->bob->id, 'name' => 'Bob Martin', 'current' => false, 'cents' => -700],
        ], $shares['members']);
        $this->assertSame([-467, -2334, ['lines' => 2, 'cents' => -3700]], [$shares['own'], $shares['assigned'], $shares['unassigned']]);

        // Who left reads nothing of it any more: no key, no share, no part.
        $this->signIn($this->bob);
        $this->assertSame([0, 0, null], [SplitKey::query()->count(), SplitKeyShare::query()->count(), Sharing::shares(Period::year(2026))]);
        $this->assertFalse($this->parts($this->bob, $this->lines['march']));

        // Nothing closes a key twice: the day after, the household is as it was left, and so is a line of that day.
        $this->travelTo($this->day('2026-06-16 09:00'));
        $this->assertNull($this->parts($this->alice, $this->spent('2026-06-16', -900, 'Opf')));
        $this->assertSame(2, DB::table('split_keys')->count());
    }

    public function test_a_key_is_defined_again_by_a_member_for_the_members_of_the_moment(): void
    {
        $this->write();
        $this->move($this->bob, null);
        $two = [$this->alice->id => 6000, $this->chloe->id => 4000];

        // Who left is no member any more: a key that still lists them is refused, like one that leaves a member out.
        $this->signIn($this->alice);
        $this->assertSame('Une répartition liste tous les membres actuels du foyer, et eux seuls.', $this->refusal(fn () => Sharing::consequences($this->day('2026-06-15'), $this->shares(5000, 3000, 2000))));
        $this->assertSame('Une répartition liste tous les membres actuels du foyer, et eux seuls.', $this->refusal(fn () => SplitKey::define($this->day('2026-06-15'), $this->shares(5000, 3000, 2000))));
        // And who left defines nothing for the household they were in.
        $this->signIn($this->bob);
        $this->assertSame(SplitKey::NO_HOUSEHOLD, $this->refusal(fn () => SplitKey::define($this->day('2026-06-15'), $two)));
        $this->assertSame(SplitKey::NO_HOUSEHOLD, $this->refusal(fn () => TransactionSplit::correct($this->lines['march'], $two)));

        // From today, 60 / 40 between Alice and Chloé: the line of today, unsplit, would take it — 30,00: 18,00 / 12,00.
        $this->signIn($this->alice);
        $told = Sharing::consequences($this->day('2026-06-15'), $two);
        $this->assertSame([null, 1, -3000, ['lines' => 1, 'cents' => -3000]], [$told['until'], $told['lines'], $told['cents'], $told['unassigned']]);
        $this->assertSame([
            ['id' => $this->alice->id, 'name' => 'Alice Martin', 'current' => true, 'before' => 0, 'after' => -1800],
            ['id' => $this->chloe->id, 'name' => 'Chloé Martin', 'current' => true, 'before' => 0, 'after' => -1200],
        ], $told['members']);
        SplitKey::define($this->day('2026-06-15'), $two, $told['token']);

        // The entry that closed the key made way, and stays readable; the lines of the past are as they were.
        $this->assertSame([
            ['2026-02-01', 'defined', $this->alice->id, false, null, $this->shares(5000, 3000, 2000)],
            ['2026-06-15', 'member_left', null, true, $this->alice->id, []],
            ['2026-06-15', 'defined', $this->alice->id, false, null, $two],
        ], $this->keys($this->martin->id));
        $this->assertSame([$this->alice->id => -1800, $this->chloe->id => -1200], $this->parts($this->chloe, $this->lines['today']));
        $this->assertSame($this->abc(-617, -370, -247), $this->parts($this->chloe, $this->lines['march']));

        // A key for the past lists the members of today as well: confirmed, it shares the lines of that time out
        // between them alone. What it takes from who left is told before anything is written. From 1 March, until
        // the day before the key of 15 June — 12,34 and 10,00: before, 11,17 / 4,47 and 6,70 for Bob; after, 740,4
        // and 493,6 then 6,00 and 4,00: 13,40 / 8,94, and nothing for Bob.
        $this->signIn($this->chloe);
        $told = Sharing::consequences($this->day('2026-03-01'), $two);
        $this->assertSame(['2026-06-14', 2, -2234, ['lines' => 0, 'cents' => 0]], [$told['until']?->toDateString(), $told['lines'], $told['cents'], $told['unassigned']]);
        $this->assertSame([
            ['id' => $this->alice->id, 'name' => 'Alice Martin', 'current' => true, 'before' => -1117, 'after' => -1340],
            ['id' => $this->chloe->id, 'name' => 'Chloé Martin', 'current' => true, 'before' => -447, 'after' => -894],
            ['id' => $this->bob->id, 'name' => 'Bob Martin', 'current' => false, 'before' => -670, 'after' => 0],
        ], $told['members']);
        // Unconfirmed, it writes nothing, and the part of who left is as it was.
        $this->assertSame(SplitKey::UNCONFIRMED, $this->refusal(fn () => SplitKey::define($this->day('2026-03-01'), $two)));
        $this->assertSame($this->abc(-617, -370, -247), $this->parts($this->chloe, $this->lines['march']));
        SplitKey::define($this->day('2026-03-01'), $two, $told['token']);
        $this->assertSame([$this->alice->id => -740, $this->chloe->id => -494], $this->parts($this->alice, $this->lines['march']));
        $this->assertSame([$this->alice->id => -600, $this->chloe->id => -400], $this->parts($this->alice, $this->lines['yesterday']));
    }

    public function test_a_member_who_arrives_closes_the_key_of_the_household_joined_and_reads_its_keys(): void
    {
        $this->write();
        // Foyer Durand: Carol alone, from 1 January — and a key she defined again for today itself, this morning.
        $this->key($this->carol, '2026-01-01', [$this->carol->id => 10000]);
        $this->key($this->carol, '2026-06-15', [$this->carol->id => 10000]);
        $mine = $this->line($this->carol, $this->durandJoint, '2026-05-05', -4000, 'Opg');
        $this->assertSame([$this->carol->id => -4000], $this->parts($this->carol, $mine));

        $this->travelTo($this->day('2026-06-15 16:00'));
        $this->move($this->bob, $this->durand);

        // Left: closed. Joined: closed as well — the key of today makes way for the entry that closes it, replaced by nobody.
        $this->assertSame([
            ['2026-02-01', 'defined', $this->alice->id, false, null, $this->shares(5000, 3000, 2000)],
            ['2026-06-15', 'member_left', null, false, null, []],
        ], $this->keys($this->martin->id));
        $this->assertSame([
            ['2026-01-01', 'defined', $this->carol->id, false, null, [$this->carol->id => 10000]],
            ['2026-06-15', 'defined', $this->carol->id, true, null, [$this->carol->id => 10000]],
            ['2026-06-15', 'member_joined', null, false, null, []],
        ], $this->keys($this->durand->id));
        $this->assertSame('2026-06-15 16:00:00', DB::table('split_keys')->where('household_id', $this->durand->id)->where('reason', 'defined')->whereNotNull('replaced_at')->value('replaced_at'));

        // Who arrives reads the keys of the household joined, all of them, and the parts of its lines; a line of
        // today is unsplit there, until a member — the newcomer as well — defines a key that lists them both.
        $this->assertSame([$this->carol->id => -4000], $this->parts($this->bob, $mine));
        $this->signIn($this->bob);
        $this->assertSame(3, SplitKey::query()->count());
        $this->assertSame([$this->durand->id], SplitKey::query()->distinct()->pluck('household_id')->all());
        $late = $this->line($this->carol, $this->durandJoint, '2026-06-15', -5000, 'Oph');
        $this->assertNull($this->parts($this->bob, $late));
        $this->assertSame('Une répartition liste tous les membres actuels du foyer, et eux seuls.', $this->refusal(fn () => SplitKey::define($this->day('2026-06-15'), [$this->carol->id => 10000])));
        // 50,00 at 30 / 70 between Bob and Carol: 15,00 / 35,00.
        $this->key($this->bob, '2026-06-15', [$this->bob->id => 3000, $this->carol->id => 7000]);
        $this->assertSame([$this->bob->id => -1500, $this->carol->id => -3500], $this->parts($this->carol, $late));
        $this->assertSame([$this->carol->id => -4000], $this->parts($this->carol, $mine));

        // Bob goes back the same day: the key he defined there is closed in turn, and the household left once already
        // has no key in force to close — its lines of today stay unsplit, Bob back among its members or not.
        $this->move($this->bob, $this->martin);
        $this->assertSame(['defined', 'defined', 'member_joined', 'defined', 'member_left'], array_column($this->keys($this->durand->id), 1));
        $this->assertSame([false, true, true, true, false], array_column($this->keys($this->durand->id), 3));
        $this->assertSame(2, count($this->keys($this->martin->id)));
        $this->assertNull($this->parts($this->bob, $this->lines['today']));
        $this->assertSame($this->abc(-617, -370, -247), $this->parts($this->bob, $this->lines['march']));
        $this->assertNull($this->parts($this->carol, $late));
    }

    public function test_a_person_created_straight_into_a_household_arrives_in_it(): void
    {
        $this->write();

        Livewire::actingAs($this->admin)->test(Users::class)->set('name', 'Dev Martin')->set('username', 'dev')->set('householdId', $this->martin->id)->call('createUser')->assertHasNoErrors();
        $dev = User::query()->where('username', 'dev')->sole();

        $this->assertSame([
            ['2026-02-01', 'defined', $this->alice->id, false, null, $this->shares(5000, 3000, 2000)],
            ['2026-06-15', 'member_joined', null, false, null, []],
        ], $this->keys($this->martin->id));
        $this->assertNull($this->parts($this->alice, $this->lines['today']));
        $this->assertSame($this->abc(-500, -300, -200), $this->parts($dev, $this->lines['yesterday']));
        // The key defined again lists the newcomer — who may have nothing.
        $this->signIn($this->alice);
        $this->assertSame('Une répartition liste tous les membres actuels du foyer, et eux seuls.', $this->refusal(fn () => SplitKey::define($this->day('2026-06-15'), $this->shares(5000, 3000, 2000))));
        $this->key($this->alice, '2026-06-15', $this->shares(5000, 3000, 2000) + [$dev->id => 0]);
        $this->assertSame($this->abc(-1500, -900, -600) + [$dev->id => 0], $this->parts($dev, $this->lines['today']));

        // An administrator created from the command line into a household arrives in it too.
        $this->artisan('app:create-admin', ['username' => 'eve', 'name' => 'Eve Martin', '--household' => 'Foyer Martin'])
            ->expectsQuestion('Mot de passe (12 caractères au moins)', 'A synthetic passphrase 2026')->assertSuccessful();
        $this->assertSame(['defined', 'member_joined', 'defined', 'member_joined'], array_column($this->keys($this->martin->id), 1));
        $this->assertSame([false, true, true, false], array_column($this->keys($this->martin->id), 3));
    }

    public function test_a_household_without_a_key_in_force_is_left_as_it_is(): void
    {
        // No key at all: a member leaves, another arrives, a person is created — nothing is written.
        $this->spent('2026-06-15', -3000, 'Opi');
        $this->move($this->bob, $this->durand);
        $this->move($this->bob, null);
        Livewire::actingAs($this->admin)->test(Users::class)->set('name', 'Dev Martin')->set('username', 'dev')->set('householdId', $this->martin->id)->call('createUser')->assertHasNoErrors();
        $this->assertSame(0, DB::table('split_keys')->count());

        // A key that starts later than today cannot be: a key in force is the only thing a change of household
        // closes. And a change that changes nothing — the same household again — closes nothing either.
        $this->key($this->carol, '2026-01-01', [$this->carol->id => 10000]);
        $this->move($this->carol, $this->durand);
        $this->assertSame([['2026-01-01', 'defined', $this->carol->id, false, null, [$this->carol->id => 10000]]], $this->keys($this->durand->id));
    }
}
