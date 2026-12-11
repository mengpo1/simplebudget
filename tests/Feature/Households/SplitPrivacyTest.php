<?php

namespace Tests\Feature\Households;

use App\Finance\Period;
use App\Households\Sharing;
use App\Livewire\Admin\Users;
use App\Livewire\Dashboard;
use App\Livewire\HouseholdPage;
use App\Livewire\Transactions;
use App\Models\Account;
use App\Models\SplitKey;
use App\Models\SplitKeyShare;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\TransactionSplitShare;
use App\Models\Transfer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * INV-18 for the split of the common expenses (AD-024, D): the keys of a household, their shares,
 * the splits given by hand and every figure made of them are read by the members of the moment and
 * by nobody else — no other household, no administrator, nobody who is not signed in, nobody who
 * left —; a line of a private account is in none of them; what a member spent from their private
 * accounts is read by that member alone, and can be worked out from no figure the others read.
 *
 * Foyer Martin splits at 50 / 30 / 20 from 1 February. On the joint account: 10 January, − 100,00
 * (unsplit); 10 March, − 12,34 (6,17 / 3,70 / 2,47); 10 May, − 60,00, given to Bob by hand.
 * Alice spent 345,50 from her own account, Bob 77,77.
 */
class SplitPrivacyTest extends SplitCase
{
    /** @var array<string, Transaction> */
    private array $lines = [];

    private SplitKey $key;

    private TransactionSplit $byHand;

    protected function setUp(): void
    {
        parent::setUp();
        $this->key = $this->key($this->alice, '2026-02-01', $this->shares(5000, 3000, 2000));
        $this->lines = [
            'january' => $this->spent('2026-01-10', -10000, 'Opa'),
            'march' => $this->spent('2026-03-10', -1234, 'Opb'),
            'may' => $this->spent('2026-05-10', -6000, 'Opc'),
            'alice' => $this->spent('2026-03-05', -34550, 'Opd', $this->aliceCourant),
            'bob' => $this->spent('2026-03-06', -7777, 'Ope', $this->bobCourant, $this->bob),
        ];
        $this->signIn($this->bob);
        $this->byHand = TransactionSplit::correct($this->lines['may'], $this->shares(0, 10000, 0));
    }

    /**
     * Everything a person reads of keys and splits, through the models: how many keys, shares, splits
     * by hand and their shares, and how many lines are split, unsplit or split by hand for them.
     *
     * @return array{int, int, int, int, int, int, int}
     */
    private function reads(?User $reader): array
    {
        $reader === null ? auth()->logout() : $this->signIn($reader);

        return [
            SplitKey::query()->count(), SplitKeyShare::query()->count(), TransactionSplit::query()->count(), TransactionSplitShare::query()->count(),
            Sharing::eligible()->count(), Sharing::unassigned(Transaction::query())->count(), Sharing::corrected(Transaction::query())->count(),
        ];
    }

    /**
     * @param  class-string  $page
     * @param  array<string, string>  $query
     */
    private function page(string $page, User $user, array $query = ['periode' => 'this-year']): Testable
    {
        return Livewire::actingAs($user->refresh())->withQueryParams($query)->test($page);
    }

    /** A page as it reads, without what names one rendering of it. */
    private function shown(Testable $page): string
    {
        return (string) preg_replace('/ wire:(id|key|snapshot|effects)="[^"]*"/', '', $page->html());
    }

    /**
     * The lines the journal of administration received since $after: author, person concerned, action, detail.
     *
     * @return list<array<int, mixed>>
     */
    private function journal(int $after): array
    {
        return DB::table('admin_actions')->where('id', '>', $after)->orderBy('id')->get()
            ->map(fn (object $entry) => [$entry->actor_id, $entry->subject_id, $entry->action, $entry->details])->all();
    }

    public function test_the_keys_and_the_splits_of_a_household_are_read_by_its_members_and_nobody_else(): void
    {
        // Foyer Durand has a key of its own, and a common expense split by it.
        $this->key($this->carol, '2026-01-01', [$this->carol->id => 10000]);
        $theirs = $this->line($this->carol, $this->durandJoint, '2026-03-03', -4000, 'Opf');

        // One key of three shares, one split by hand of three shares; three common expenses, one unsplit, one by hand.
        foreach ([$this->alice, $this->bob, $this->chloe] as $member) {
            $this->assertSame([1, 3, 1, 3, 3, 1, 1], $this->reads($member));
            $this->assertSame([$this->martin->id], SplitKey::query()->pluck('household_id')->all());
        }
        // Carol reads the key of her household — one share — and its one common expense, split; nothing of Foyer Martin.
        $this->assertSame([1, 1, 0, 0, 1, 0, 0], $this->reads($this->carol));
        $this->assertSame([$this->durand->id], SplitKey::query()->pluck('household_id')->all());
        // The administrator reads none of it, nor anybody who is not signed in.
        $this->assertSame([0, 0, 0, 0, 0, 0, 0], $this->reads($this->admin));
        $this->assertSame([0, 0, 0, 0, 0, 0, 0], $this->reads(null));

        // Named by their identifiers, the key, its shares, the split by hand and its shares are found by nobody else.
        foreach ([$this->carol, $this->admin, null] as $outsider) {
            $outsider === null ? auth()->logout() : $this->signIn($outsider);
            $this->assertNull(SplitKey::query()->find($this->key->id));
            $this->assertNull(TransactionSplit::query()->find($this->byHand->id));
            $this->assertSame(0, SplitKeyShare::query()->where('split_key_id', $this->key->id)->count());
            $this->assertSame(0, TransactionSplitShare::query()->where('transaction_split_id', $this->byHand->id)->count());
            $this->assertSame(0, SplitKey::query()->where('household_id', $this->martin->id)->count());
            $this->assertSame(0, TransactionSplit::query()->where('transaction_id', $this->lines['may']->id)->count());
            // And no line of that household is split for them, whatever is asked.
            $this->assertSame([], Sharing::splits(Sharing::eligible()->whereKey([$this->lines['march']->id, $this->lines['may']->id, $this->lines['january']->id])));
            $this->assertSame(0, Sharing::unassigned(Transaction::query()->whereKey($this->lines['january']->id))->count());
            $this->assertSame(0, Sharing::corrected(Transaction::query()->whereKey($this->lines['may']->id))->count());
        }
        // The members of Foyer Martin find nothing of Foyer Durand either.
        $this->signIn($this->alice);
        $this->assertSame([], Sharing::splits(Sharing::eligible()->whereKey($theirs->id)));
        $this->assertSame(0, SplitKey::query()->where('household_id', $this->durand->id)->count());

        // Their pages show nothing of it: no key, no share, no part, no name of a member of the other household.
        foreach ([$this->carol, $this->admin] as $outsider) {
            foreach ([HouseholdPage::class, Transactions::class, Dashboard::class] as $page) {
                $this->page($page, $outsider)->assertDontSee('Foyer Martin')->assertDontSee('Alice Martin')->assertDontSee('Bob Martin')
                    ->assertDontSee($this->percent('30,00'))->assertDontSee($this->euros('6,17'))->assertDontSee($this->euros('172,34'))->assertDontSee('Opb')->assertDontSee('01/02/2026');
            }
        }
        // What Carol does read is her own household: 40,00 at 100 %.
        $this->page(HouseholdPage::class, $this->carol)->assertSeeInOrder(['Foyer Durand', 'Membres : Carol Durand.', 'Depuis le 01/01/2026', 'Carol Durand '.$this->percent('100,00'), 'Ma quote-part des dépenses communes', $this->euros('40,00')]);
        $this->page(HouseholdPage::class, $this->alice)->assertDontSee('Foyer Durand')->assertDontSee('Carol Durand')->assertDontSee($this->euros('40,00'));
    }

    public function test_who_left_reads_nothing_any_more_and_who_arrives_reads_the_whole_history(): void
    {
        $this->assertSame([1, 3, 1, 3, 3, 1, 1], $this->reads($this->bob));

        // Bob leaves: not a key, not a share, not a split — not even the one he gave himself —, not a part of his own.
        $this->move($this->bob, null);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0], $this->reads($this->bob));
        $this->assertNull(SplitKey::query()->find($this->key->id));
        $this->assertNull(TransactionSplit::query()->find($this->byHand->id));
        $this->assertSame(0, TransactionSplit::query()->where('created_by', $this->bob->id)->count());
        $this->assertNull(Sharing::reading(Period::year(2026)));
        $this->assertSame([], Sharing::splits(Sharing::eligible()->whereKey($this->lines['may']->id)));
        foreach ([HouseholdPage::class, Transactions::class, Dashboard::class] as $page) {
            $this->page($page, $this->bob)->assertDontSee('Foyer Martin')->assertDontSee('Alice Martin')->assertDontSee($this->percent('30,00'))
                ->assertDontSee($this->euros('63,70'))->assertDontSee($this->euros('172,34'))->assertDontSee('Opc')->assertDontSee('Clé close');
        }
        // What he still reads is his own: his private account, and its line.
        $this->page(Transactions::class, $this->bob, [])->assertSee('Ope')->assertDontSee('répartie');

        // Those who stay read the keys of the time as they were — his name and his share among them —, and the entry that closed them.
        $this->assertSame([2, 3, 1, 3, 3, 1, 1], $this->reads($this->alice));
        $this->page(HouseholdPage::class, $this->chloe)->assertSeeInOrder(['Historique des clés', 'Clé close', '01/02/2026', 'Bob Martin '.$this->percent('30,00')]);

        // Bob joins Foyer Durand, which has a key: he reads that one, and still nothing of the household he left.
        $this->move($this->bob, $this->martin);
        $this->key($this->carol, '2026-01-01', [$this->carol->id => 10000]);
        $this->move($this->bob, $this->durand);
        $this->signIn($this->bob);
        $this->assertSame([$this->durand->id, $this->durand->id], SplitKey::query()->pluck('household_id')->all());
        $this->assertNull(SplitKey::query()->find($this->key->id));
        $this->assertNull(TransactionSplit::query()->find($this->byHand->id));
        $this->page(HouseholdPage::class, $this->bob)->assertSee('Foyer Durand')->assertSee('Carol Durand '.$this->percent('100,00'))->assertDontSee('Foyer Martin')->assertDontSee('Alice Martin');
        // And Carol reads nothing of where he came from: no key, no part, no private line of his.
        $this->page(HouseholdPage::class, $this->carol)->assertSee('Membres : Bob Martin, Carol Durand.')->assertDontSee('Foyer Martin')->assertDontSee('Alice Martin')->assertDontSee($this->euros('77,77'));

        // A person who arrives in Foyer Martin reads all its keys, the splits by hand and the parts of everybody —
        // and has a part of nothing: no key of the time lists them.
        $eve = User::factory()->inHousehold($this->martin)->create(['name' => 'Eve Martin', 'username' => 'eve']);
        $this->assertSame([2, 3, 1, 3, 3, 1, 1], array_slice($this->reads($eve), 0, 7));
        $read = Sharing::reading(Period::year(2026));
        $this->assertSame([0, -17234, 0, 0, ['lines' => 1, 'cents' => -10000]], [$read['private'] ?? null, $read['common'] ?? null, $read['own'] ?? null, $read['total'] ?? null, $read['unassigned'] ?? null]);
        $this->assertSame([[$this->alice->id, -617], [$this->chloe->id, -247], [$eve->id, 0], [$this->bob->id, -6370]], array_map(fn (array $member) => [$member['id'], $member['cents']], $read['members'] ?? []));
        $this->page(HouseholdPage::class, $eve)->assertSeeInOrder(['Membres : Alice Martin, Chloé Martin, Eve Martin.', 'Bob Martin', '(ancien membre)', $this->euros('63,70'), 'Historique des clés', '01/02/2026', 'Bob Martin '.$this->percent('30,00')], false);
    }

    public function test_a_line_of_a_private_account_is_in_no_split_no_count_and_no_figure(): void
    {
        $before = [];
        foreach ([$this->alice, $this->bob, $this->chloe] as $member) {
            $this->signIn($member);
            $before[] = [json_encode(Sharing::shares(Period::year(2026))), $this->shown($this->page(HouseholdPage::class, $member)), Sharing::eligible()->pluck('id')->sort()->values()->all()];
        }

        // Should a split ever be found on a private line — written past every rule —, it is one of nothing.
        foreach (['alice' => $this->alice, 'bob' => $this->bob] as $whose => $owner) {
            $id = (new TransactionSplit)->newUniqueId();
            DB::table('transaction_splits')->insert(['id' => $id, 'transaction_id' => $this->lines[$whose]->id, 'created_by' => $owner->id, 'created_at' => now()]);
            DB::table('transaction_split_shares')->insert(array_map(fn (int $member, int $share) => ['transaction_split_id' => $id, 'user_id' => $member, 'share' => $share], array_keys($this->shares(0, 0, 10000)), $this->shares(0, 0, 10000)));
        }

        $after = [];
        foreach ([$this->alice, $this->bob, $this->chloe] as $member) {
            $this->signIn($member);
            $after[] = [json_encode(Sharing::shares(Period::year(2026))), $this->shown($this->page(HouseholdPage::class, $member)), Sharing::eligible()->pluck('id')->sort()->values()->all()];
            // The private lines are split for nobody, listed by no filter, and named by no page.
            $this->assertSame([], Sharing::splits(Sharing::eligible()->whereKey([$this->lines['alice']->id, $this->lines['bob']->id])));
            $this->assertSame([$this->lines['may']->id], Sharing::corrected(Transaction::query())->pluck('id')->all());
            $this->assertSame([$this->lines['january']->id], Sharing::unassigned(Transaction::query())->pluck('id')->all());
            // In the register, the corrected common expense alone offers — in its detail — to come back to its key;
            // a private line says nothing of a split in its own, whatever rows were written for it.
            $register = $this->page(Transactions::class, $member, ['du' => '2026-01-01']);
            $common = [$this->lines['january']->id, $this->lines['march']->id, $this->lines['may']->id];
            $split = array_keys($register->viewData('splits'));
            sort($common);
            sort($split);
            $this->assertSame($common, $split);
            $this->assertSame(1, substr_count($register->call('toggleDetail', $this->lines['may']->id)->assertSee('Répartition entre les membres du foyer')->html(), 'Revenir à la clé'));
            foreach (['alice' => $this->alice, 'bob' => $this->bob] as $whose => $owner) {
                if ($member->is($owner)) {
                    $register->call('toggleDetail', $this->lines[$whose]->id)->assertSee('Libellé en entier')
                        ->assertDontSee('Répartition entre les membres du foyer')->assertDontSee('Corriger la répartition')->assertDontSee('Revenir à la clé');
                } else {
                    // The detail of a line of somebody else is not found, like the line.
                    $this->page(Transactions::class, $member, ['du' => '2026-01-01'])->call('toggleDetail', $this->lines[$whose]->id)->assertNotFound();
                }
            }
        }
        $this->assertSame($before, $after);
        // Chloé, who was given everything of both by those rows, reads neither of them: she does not see their lines.
        $this->signIn($this->chloe);
        $this->assertSame([1, 3], [TransactionSplit::query()->count(), TransactionSplitShare::query()->count()]);
        $this->assertSame(-247, Sharing::shares(Period::year(2026))['own'] ?? null);

        // A private expense is no common expense, even on the day of an unsplit one, even in a category of the household.
        $this->line($this->alice, $this->aliceCourant, '2026-01-10', -5000, 'Opg', $this->common('food.groceries'));
        foreach ([$this->alice, $this->bob, $this->chloe] as $member) {
            $this->signIn($member);
            $read = Sharing::reading(Period::year(2026));
            $this->assertSame([-17234, ['lines' => 1, 'cents' => -10000], -7234], [$read['common'] ?? null, $read['unassigned'] ?? null, $read['assigned'] ?? null]);
        }
    }

    public function test_what_a_member_spent_privately_is_read_by_them_alone_and_shows_in_no_figure_of_the_others(): void
    {
        $seen = function (User $reader): array {
            $this->signIn($reader);

            $read = Sharing::reading(Period::year(2026)) ?? [];
            // Every figure read, and the lines split by hand by their identifiers and parts: no state of a model.
            $read['corrected'] = array_map(fn (array $byHand) => [$byHand['line']->id, $byHand['correction']->id, $byHand['parts']], $read['corrected'] ?? []);

            return [
                json_encode($read),
                $this->shown($this->page(HouseholdPage::class, $reader)),
                $this->shown($this->page(Dashboard::class, $reader)),
                $this->shown($this->page(Transactions::class, $reader, ['du' => '2026-01-01'])),
            ];
        };
        $before = ['bob' => $seen($this->bob), 'chloe' => $seen($this->chloe)];
        $this->signIn($this->alice);
        $hers = Sharing::reading(Period::year(2026));
        $this->assertSame([-34550, -617, -35167], [$hers['private'] ?? null, $hers['own'] ?? null, $hers['total'] ?? null]);

        // Alice spends, is paid, moves money between her own accounts and removes a line — on her private accounts only.
        $this->spent('2026-04-04', -99999, 'Oph', $this->aliceCourant);
        $this->spent('2026-04-05', 250000, 'Opi', $this->aliceCourant);
        $this->spent('2026-04-06', -4444, 'Opj', $this->aliceCourant)->delete();
        $this->signIn($this->alice);
        $other = Account::factory()->ownedBy($this->alice)->opening(0, '2025-12-31')->create(['name' => 'Livret Alice']);
        Transfer::between($this->aliceCourant, $other, 12300, $this->day('2026-04-07'), 'Opk');

        // Nothing the other members read has moved: not a figure, not a page, not a line.
        $this->assertSame($before, ['bob' => $seen($this->bob), 'chloe' => $seen($this->chloe)]);
        // For her, the private figure and the total moved by what she spent — 999,99 —, and nothing else did.
        $this->signIn($this->alice);
        $now = Sharing::reading(Period::year(2026));
        $this->assertSame([-134549, -617, -135166], [$now['private'] ?? null, $now['own'] ?? null, $now['total'] ?? null]);
        $this->assertSame(
            [$hers['common'] ?? null, $hers['members'] ?? null, $hers['assigned'] ?? null, $hers['unassigned'] ?? null],
            [$now['common'] ?? null, $now['members'] ?? null, $now['assigned'] ?? null, $now['unassigned'] ?? null],
        );

        // What the others read holds no figure of hers: each reads their own private expenses, and the same common ones.
        foreach (['bob' => [$this->bob, -7777, -6370], 'chloe' => [$this->chloe, 0, -247]] as [$reader, $private, $own]) {
            $this->signIn($reader);
            $read = Sharing::reading(Period::year(2026));
            $this->assertSame([$private, -17234, $own, $private + $own], [$read['private'] ?? null, $read['common'] ?? null, $read['own'] ?? null, $read['total'] ?? null]);
            $this->assertStringNotContainsString('134549', (string) json_encode($read));
            $this->assertStringNotContainsString('34550', (string) json_encode($read));
            $this->page(HouseholdPage::class, $reader)->assertDontSee($this->euros('1 345,49'))->assertDontSee($this->euros('345,50'))->assertDontSee($this->euros('999,99'))->assertDontSee('Oph')->assertDontSee('Opd');
        }
        // Alice does read hers.
        $this->page(HouseholdPage::class, $this->alice)->assertSeeInOrder(['Mes dépenses privées', $this->euros('1 345,49'), 'Total individuel des dépenses réparties', $this->euros('1 351,66')]);
    }

    public function test_the_administrator_is_shown_the_same_whether_or_not_a_key_was_closed(): void
    {
        // Without any key: Bob is moved to Foyer Durand, then back. A fresh pair of households, to compare like with like.
        DB::table('transaction_split_shares')->delete();
        DB::table('transaction_splits')->delete();
        DB::table('split_key_shares')->delete();
        DB::table('split_keys')->delete();
        $journal = (int) DB::table('admin_actions')->max('id');
        $plain = $this->move($this->bob, $this->durand)->assertHasNoErrors();
        $written = $this->journal($journal);
        $this->assertSame(0, DB::table('split_keys')->count());
        $this->move($this->bob, $this->martin)->assertHasNoErrors();

        // Both households then have a key in force, and lines split by them.
        $this->key($this->alice, '2026-02-01', $this->shares(5000, 3000, 2000));
        $this->key($this->carol, '2026-01-01', [$this->carol->id => 10000]);
        $this->signIn($this->bob);
        TransactionSplit::correct($this->lines['may'], $this->shares(0, 10000, 0));

        $journal = (int) DB::table('admin_actions')->max('id');
        $closing = $this->move($this->bob, $this->durand)->assertHasNoErrors();

        // Both keys were closed —
        $this->assertSame(['member_left', 'member_joined'], DB::table('split_keys')->where('reason', '!=', 'defined')->orderBy('household_id')->pluck('reason')->all());
        // — and the administrator read the very same page, and the journal received the very same lines.
        $this->assertSame($this->shown($plain), $this->shown($closing));
        $this->assertSame($written, $this->journal($journal));
        $this->assertSame([
            [$this->admin->id, $this->bob->id, 'household_changed', '« Foyer Martin » → « Foyer Durand »'],
            [$this->admin->id, $this->carol->id, 'household_member_added', 'bob a rejoint le foyer « Foyer Durand »'],
        ], $written);
        $closing->assertDontSee('clé')->assertDontSee('Clé')->assertDontSee('répartition')->assertDontSee($this->percent('50,00'))->assertDontSee('%');

        // A person created straight into a household with a key: the journal says who was created and where, as ever.
        $journal = (int) DB::table('admin_actions')->max('id');
        $this->key($this->alice, '2026-06-15', [$this->alice->id => 5000, $this->chloe->id => 5000]);
        Livewire::actingAs($this->admin)->test(Users::class)->set('name', 'Dev Martin')->set('username', 'dev')->set('householdId', $this->martin->id)->call('createUser')
            ->assertHasNoErrors()->assertDontSee('clé')->assertDontSee('répartition');
        $dev = User::query()->where('username', 'dev')->sole();
        $this->assertSame([
            [$this->admin->id, $dev->id, 'user_created', 'foyer « Foyer Martin »'],
            [$this->admin->id, $this->alice->id, 'household_member_added', 'dev a rejoint le foyer « Foyer Martin »'],
            [$this->admin->id, $this->chloe->id, 'household_member_added', 'dev a rejoint le foyer « Foyer Martin »'],
        ], $this->journal($journal));
        $this->assertSame('member_joined', DB::table('split_keys')->where('household_id', $this->martin->id)->whereNull('replaced_at')->orderByDesc('starts_on')->value('reason'));
        // Nothing of a key ever names the administrator, in any table.
        $this->assertSame(0, DB::table('split_keys')->where('created_by', $this->admin->id)->orWhere('replaced_by', $this->admin->id)->count());
        $this->assertSame(0, DB::table('admin_actions')->where('details', 'ilike', '%clé%')->orWhere('details', 'ilike', '%répartition%')->orWhere('details', 'ilike', '%split%')->count());

        // And the administrator gained nothing: no key, no share, no split, no part; no page says anything of them.
        $this->assertSame([0, 0, 0, 0, 0, 0, 0], $this->reads($this->admin));
        foreach (['/', '/foyer', '/transactions'] as $path) {
            $this->actingAs($this->admin)->get($path)->assertOk()->assertDontSee('Foyer Martin')->assertDontSee('Alice Martin')->assertDontSee('Clé en vigueur')->assertDontSee('Opb')->assertDontSee($this->percent('50,00'));
        }
    }
}
