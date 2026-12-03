<?php

namespace Tests\Feature\Households;

use App\Enums\AssetType;
use App\Livewire\Admin\Users;
use App\Models\Asset;
use App\Models\AssetValuation;
use App\Models\Household;
use App\Models\SplitKey;
use App\Models\SplitKeyShare;
use App\Models\User;
use App\Wealth\NetWorth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * AD-024 (A3), DF-016: what is common to a household stays with it when its last member leaves —
 * its assets valued by hand, its keys, the names of who shared what. A household left by its last
 * member therefore takes back that person alone: whoever else an administrator puts or creates
 * there is refused, by who belongs where and never by what the household holds, and nothing is
 * written.
 *
 * Foyer Leroy, read on 15 June 2026: Emma and Farid, no joint account; a house common to both,
 * valued 250 000,00 on 1 January; a key at 60 / 40 from that day. Gaël belongs to no household and
 * has nothing. Every name and amount is made up.
 */
class VacatedHouseholdTest extends SplitCase
{
    /** What the administrator is answered, written here by hand: the same words in every case. */
    private const REFUSAL = 'Ce foyer n’a plus de membre : seule la dernière personne à l’avoir quitté peut y revenir. Créez un autre foyer.';

    private Household $leroy;

    private User $emma;

    private User $farid;

    private User $gael;

    private Asset $house;

    protected function setUp(): void
    {
        parent::setUp();
        $this->leroy = Household::factory()->create(['name' => 'Foyer Leroy']);
        $this->emma = User::factory()->inHousehold($this->leroy)->create(['name' => 'Emma Leroy', 'username' => 'emma']);
        $this->farid = User::factory()->inHousehold($this->leroy)->create(['name' => 'Farid Leroy', 'username' => 'farid']);
        $this->gael = User::factory()->create(['name' => 'Gaël Petit', 'username' => 'gael']);

        $this->signIn($this->emma);
        $this->house = Asset::open('Maison Leroy', AssetType::RealEstate, $this->day('2026-01-01'), true);
        $this->house->addValuation($this->day('2026-01-01'), 25000000);
        SplitKey::define($this->day('2026-01-01'), [$this->emma->id => 6000, $this->farid->id => 4000]);
    }

    /** Who a household remembers as the last member to have left it; nobody while it has members, or never had any. */
    private function vacatedBy(Household $household): ?int
    {
        return DB::table('households')->where('id', $household->id)->value('vacated_by');
    }

    /** The administrator creates a person in a household, from the administration page. */
    private function create(string $username, Household $in): Testable
    {
        return Livewire::actingAs($this->admin)->test(Users::class)
            ->set('name', 'Personne Nouvelle')->set('username', $username)->set('householdId', $in->id)->call('createUser');
    }

    /**
     * Everything a refusal could leave behind, as the database holds it: people, households, the
     * journal of administration, keys and splits, assets and their valuations, categories.
     *
     * @return array<int, mixed>
     */
    private function everything(): array
    {
        return [...array_map(fn (string $table) => $this->rows($table), ['users', 'households', 'admin_actions', 'assets', 'asset_valuations', 'categories']), $this->stored()];
    }

    /**
     * The journal of administration: who was told what, in the order it was written.
     *
     * @return list<array{string, string, ?string}> person concerned, action, details
     */
    private function journal(): array
    {
        return DB::table('admin_actions')->join('users', 'users.id', '=', 'admin_actions.subject_id')->orderBy('admin_actions.id')
            ->get(['users.username', 'admin_actions.action', 'admin_actions.details'])
            ->map(fn (object $row) => [$row->username, $row->action, $row->details])->all();
    }

    /**
     * What a person reads of what is common to a household: the assets and valuations they see, the
     * keys and shares they see, and the gross wealth common to their household.
     *
     * @return array{list<string>, int, int, int, int}
     */
    private function commonReadBy(User $reader): array
    {
        $this->signIn($reader);

        return [
            Asset::query()->orderBy('name')->pluck('name')->all(), AssetValuation::query()->count(), SplitKey::query()->count(), SplitKeyShare::query()->count(),
            NetWorth::on(NetWorth::read('common', CarbonImmutable::today()), CarbonImmutable::today())['gross'],
        ];
    }

    public function test_a_household_left_by_its_last_member_takes_back_that_person_alone(): void
    {
        // While a member is left, nobody is remembered: Farid leaves, Emma stays.
        $this->move($this->farid, null)->assertHasNoErrors();
        $this->assertNull($this->vacatedBy($this->leroy));
        // Emma leaves in her turn: the household has no member any more, and remembers her.
        $this->move($this->emma, null)->assertHasNoErrors();
        $this->assertSame($this->emma->id, $this->vacatedBy($this->leroy));
        // What is common stayed with the household — the house, its valuation, the key and the entry that closed it —
        // and nobody reads any of it.
        $this->assertSame([1, 1, 2, 2], array_map(fn (string $table) => DB::table($table)->count(), ['assets', 'asset_valuations', 'split_keys', 'split_key_shares']));
        foreach ([$this->emma, $this->farid, $this->gael] as $outside) {
            $this->assertSame([[], 0, 0, 0, 0], $this->commonReadBy($outside));
        }
        $before = $this->everything();
        $people = DB::table('users')->count();

        // Somebody created straight into it: refused on the household chosen, nobody is created and no password is shown.
        $created = $this->create('ines', $this->leroy)->assertHasErrors('householdId')->assertSet('temporaryPassword', null)->assertSee(self::REFUSAL);
        $this->assertSame([self::REFUSAL], $created->errors()->get('householdId'));
        $this->assertSame([$people, 0], [DB::table('users')->count(), DB::table('users')->where('username', 'ines')->count()]);
        // Somebody who exists, moved into it: refused, and still where they were.
        $moved = $this->move($this->gael, $this->leroy)->assertHasErrors('users')->assertSee(self::REFUSAL);
        $this->assertSame([self::REFUSAL], $moved->errors()->get('users'));
        $this->assertNull($this->gael->household_id);
        // Who left before the last one is somebody else too.
        $this->assertSame([self::REFUSAL], $this->move($this->farid, $this->leroy)->errors()->get('users'));
        $this->assertNull($this->farid->household_id);

        // None of these refusals left anything: neither a person, nor a line of the journal, nor an entry in the
        // keys, nor a category — and the household still remembers Emma.
        $this->assertSame($before, $this->everything());
        $this->assertSame([
            ['farid', 'household_changed', '« Foyer Leroy » → aucun foyer'],
            ['emma', 'household_changed', '« Foyer Leroy » → aucun foyer'],
        ], $this->journal());
        foreach ([$this->farid, $this->gael] as $refused) {
            $this->assertSame([[], 0, 0, 0, 0], $this->commonReadBy($refused));
        }

        // Emma comes back: accepted. The household remembers nobody any more, and she reads again the house at
        // 250 000,00, the key and its two shares, and the entry that closed it.
        $this->move($this->emma, $this->leroy)->assertHasNoErrors();
        $this->assertSame([$this->leroy->id, null], [$this->emma->household_id, $this->vacatedBy($this->leroy)]);
        $this->assertSame([['Maison Leroy'], 1, 2, 2, 25000000], $this->commonReadBy($this->emma));
        $this->assertSame([
            ['2026-01-01', 'defined', $this->emma->id, false, null, [$this->emma->id => 6000, $this->farid->id => 4000]],
            ['2026-06-15', 'member_left', null, false, null, []],
        ], $this->keys($this->leroy->id));
        $this->assertSame(['emma', 'household_changed', 'aucun foyer → « Foyer Leroy »'], $this->journal()[2]);
        $this->assertCount(3, $this->journal());

        // With a member again it is a household like any other: Farid joins it, and Emma is told.
        $this->move($this->farid, $this->leroy)->assertHasNoErrors();
        $this->assertSame([['Maison Leroy'], 1, 2, 2, 25000000], $this->commonReadBy($this->farid));
        $this->assertSame([
            ['farid', 'household_changed', 'aucun foyer → « Foyer Leroy »'],
            ['emma', 'household_member_added', 'farid a rejoint le foyer « Foyer Leroy »'],
        ], array_slice($this->journal(), 3));
        // And who leaves it last, another time, is remembered in turn.
        $this->move($this->emma, null)->assertHasNoErrors();
        $this->assertNull($this->vacatedBy($this->leroy));
        $this->move($this->farid, null)->assertHasNoErrors();
        $this->assertSame($this->farid->id, $this->vacatedBy($this->leroy));
        $this->assertSame([self::REFUSAL], $this->move($this->emma, $this->leroy)->errors()->get('users'));
        $this->move($this->farid, $this->leroy)->assertHasNoErrors();
    }

    public function test_the_refusal_is_the_same_whatever_the_household_holds_and_a_household_never_left_takes_anybody(): void
    {
        // Foyer Vide holds nothing of its own: neither asset, nor key. Hugo, its only member, leaves it.
        $empty = Household::factory()->create(['name' => 'Foyer Vide']);
        $hugo = User::factory()->inHousehold($empty)->create(['name' => 'Hugo Seul', 'username' => 'hugo']);
        $this->move($hugo, null)->assertHasNoErrors();
        $this->move($this->farid, null)->assertHasNoErrors();
        $this->move($this->emma, null)->assertHasNoErrors();
        $this->assertSame([$hugo->id, $this->emma->id], [$this->vacatedBy($empty), $this->vacatedBy($this->leroy)]);
        $this->assertSame([[0, 0], [1, 1]], array_map(
            fn (Household $household) => [DB::table('assets')->where('household_id', $household->id)->count(), DB::table('split_keys')->where('household_id', $household->id)->where('reason', 'defined')->count()],
            [$empty, $this->leroy],
        ));
        $before = $this->everything();

        // The same answer, word for word and on the same field, for the household that holds a house and a key and
        // for the one that holds nothing: nothing of what a household holds is told by it.
        $answers = [];
        foreach ([$this->leroy, $empty] as $household) {
            $created = $this->create('ines', $household);
            $moved = $this->move($this->gael, $household);
            $answers[] = [$created->errors()->toArray(), $created->get('temporaryPassword'), $moved->errors()->toArray(), $this->gael->household_id];
        }
        $this->assertSame([['householdId' => [self::REFUSAL]], null, ['users' => [self::REFUSAL]], null], $answers[0]);
        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame($before, $this->everything());

        // A household nobody ever was a member of takes whoever is created or put there.
        $new = Household::factory()->create(['name' => 'Foyer Neuf']);
        $this->assertNull($this->vacatedBy($new));
        $this->create('ines', $new)->assertHasNoErrors();
        $this->assertSame($new->id, DB::table('users')->where('username', 'ines')->value('household_id'));
        $other = Household::factory()->create(['name' => 'Foyer Autre']);
        $this->move($this->gael, $other)->assertHasNoErrors();
        $this->assertSame([$other->id, null], [$this->gael->household_id, $this->vacatedBy($other)]);

        // A household emptied without this rule — before it existed — remembers nobody, and stays open to anybody: it
        // can hold neither an asset nor a key, which came with the rule.
        $old = Household::factory()->create(['name' => 'Foyer Ancien']);
        $jade = User::factory()->inHousehold($old)->create(['username' => 'jade']);
        DB::table('users')->where('id', $jade->id)->update(['household_id' => null]);
        $this->move($hugo, $old)->assertHasNoErrors();
        $this->assertSame([$old->id, null], [$hugo->household_id, $this->vacatedBy($old)]);
    }

    public function test_who_leaves_last_for_another_household_comes_back_from_it_and_nobody_else_does(): void
    {
        // Farid, then Emma, go straight to the Durand household, where Carol is: Foyer Leroy remembers Emma, and the
        // household joined, which keeps a member, remembers nobody.
        $this->move($this->farid, $this->durand)->assertHasNoErrors();
        $this->move($this->emma, $this->durand)->assertHasNoErrors();
        $this->assertSame([$this->emma->id, null], [$this->vacatedBy($this->leroy), $this->vacatedBy($this->durand)]);
        $before = $this->everything();

        // Farid is refused, and stays a member of the Durand household: nothing was written, there or here.
        $this->assertSame([self::REFUSAL], $this->move($this->farid, $this->leroy)->errors()->get('users'));
        $this->assertSame($this->durand->id, $this->farid->household_id);
        $this->assertSame($before, $this->everything());
        $this->assertSame([[], 0, 0, 0, 0], $this->commonReadBy($this->farid));

        // Emma comes straight back: accepted, and she reads the house again.
        $this->move($this->emma, $this->leroy)->assertHasNoErrors();
        $this->assertSame([$this->leroy->id, null, null], [$this->emma->household_id, $this->vacatedBy($this->leroy), $this->vacatedBy($this->durand)]);
        $this->assertSame([['Maison Leroy'], 1, 2, 2, 25000000], $this->commonReadBy($this->emma));
    }

    public function test_the_command_line_creates_no_administrator_in_a_household_left_by_its_last_member(): void
    {
        $this->move($this->farid, null)->assertHasNoErrors();
        $this->move($this->emma, null)->assertHasNoErrors();
        $before = $this->everything();

        $this->artisan('app:create-admin', ['username' => 'root', 'name' => 'Sam', '--household' => 'Foyer Leroy'])
            ->expectsQuestion('Mot de passe (12 caractères au moins)', 'a long enough passphrase')
            ->expectsOutputToContain(self::REFUSAL)
            ->assertFailed();

        $this->assertSame(0, DB::table('users')->where('username', 'root')->count());
        $this->assertSame($before, $this->everything());
    }
}
