<?php

namespace Tests\Feature\Privacy;

use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * INV-18 for the two readings the navigation brought with it (UX-01, DESIGN.md §2): the names of « Accès rapide aux comptes »
 * and the number of operations left to categorise, shown on every page. Each is read among what its reader
 * sees and nothing else: a private account is in nobody else's menu, and nothing that happens on it moves
 * anybody else's counter. Every number expected is counted by hand from the lines written here.
 */
class NavigationPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    private User $admin;

    private Account $alicePrivate;

    private Account $joint;

    private Account $bobPrivate;

    protected function setUp(): void
    {
        parent::setUp();
        $household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($household)->create(['name' => 'Bob Martin']);
        $this->admin = User::factory()->admin()->create(['name' => 'Administrateur Exemple']);

        $this->alicePrivate = Account::factory()->ownedBy($this->alice)->opening(123456, '2026-01-01')->create(['name' => 'Courant Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(50000, '2026-01-01')->create(['name' => 'Compte commun']);
        $this->bobPrivate = Account::factory()->ownedBy($this->bob)->opening(987654, '2026-01-01')->create(['name' => 'Livret secret de Bob']);
    }

    /** A page that lists no account and counts nothing by itself: what it shows of them comes from the frame alone. */
    private function frame(User $reader): TestResponse
    {
        return $this->actingAs($reader)->get('/exports')->assertOk();
    }

    /** The counter as the menu writes it, next to « Opérations ». */
    private function counter(int $count): string
    {
        return '<span class="count hot">'.$count.'<span class="sr"> à catégoriser</span></span>';
    }

    public function test_the_accounts_of_the_menu_are_those_the_reader_sees_by_name_only(): void
    {
        Account::factory()->ownedBy($this->alice)->create(['name' => 'Ancien compte clos', 'archived_at' => now()]);
        $link = fn (Account $account): string => '<li><a href="'.e(route('transactions', ['compte' => $account->id])).'">'.$account->name.'</a></li>';

        $this->frame($this->alice)
            ->assertSeeInOrder(['Accès rapide aux comptes', $link($this->joint), $link($this->alicePrivate)], false)
            ->assertDontSee('Livret secret de Bob')
            // In service only, and never an amount: neither a balance of hers nor one of his.
            ->assertDontSee('Ancien compte clos')
            ->assertDontSee("1\u{202F}234,56")->assertDontSee('500,00')->assertDontSee("9\u{202F}876,54");

        $this->frame($this->bob)
            ->assertSeeInOrder(['Accès rapide aux comptes', $link($this->joint), $link($this->bobPrivate)], false)
            ->assertDontSee('Courant Alice')
            ->assertDontSee('Ancien compte clos');

        // Someone who sees no account has no such list: an administrator, by that role, sees none.
        $this->frame($this->admin)
            ->assertSee('Administrateur Exemple')
            ->assertDontSee('Accès rapide aux comptes')
            ->assertDontSee('Courant Alice')->assertDontSee('Compte commun')->assertDontSee('Livret secret de Bob');
    }

    public function test_the_counter_of_the_menu_counts_only_what_the_reader_would_list(): void
    {
        $household = $this->alice->household;
        $this->assertNotNull($household);
        Category::seedFor($household);
        $category = Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $household->id)->where('kind', 'expense')->whereNull('parent_id')->firstOrFail();

        // Alice's own account: three lines without a category, and three that the register would not list as such —
        // one that has a category, one dated after today, one removed. (The categorised one has a label of its own:
        // a line entered later under the same label would be given that category, R-18.)
        Transaction::factory()->on($this->alicePrivate)->count(3)->create();
        $this->actingAs($this->alice);
        Transaction::factory()->on($this->alicePrivate)->create(['label' => 'Courses déjà rangées'])->categorise($category);
        // (A line dated after today is only met in what was entered before such a date was refused: written as it is kept.)
        DB::table('transactions')->where('id', Transaction::factory()->on($this->alicePrivate)->create()->id)
            ->update(['booked_on' => CarbonImmutable::today()->addDay()->toDateString()]);
        Transaction::factory()->on($this->alicePrivate)->create()->delete();
        // The joint account: one. Bob's own account: two.
        Transaction::factory()->on($this->joint)->create();
        Transaction::factory()->on($this->bobPrivate)->count(2)->create();

        // Alice: 3 + 1 = 4. Bob: 2 + 1 = 3. The administrator sees no line: no counter at all.
        $this->frame($this->alice)->assertSee($this->counter(4), false);
        $this->frame($this->bob)->assertSee($this->counter(3), false);
        $this->frame($this->admin)->assertSee('Opérations')->assertDontSee('à catégoriser');

        // One more line on Alice's own account: her counter moves, and nobody else's.
        Transaction::factory()->on($this->alicePrivate)->create();
        $this->frame($this->alice)->assertSee($this->counter(5), false);
        $this->frame($this->bob)->assertSee($this->counter(3), false)->assertDontSee($this->counter(4), false);
        $this->frame($this->admin)->assertDontSee('à catégoriser');

        // One more on the joint account: both see it.
        Transaction::factory()->on($this->joint)->create();
        $this->frame($this->alice)->assertSee($this->counter(6), false);
        $this->frame($this->bob)->assertSee($this->counter(4), false);

        // Bob gives a category to his two lines: his counter falls to the two lines of the joint account, hers stays.
        $this->actingAs($this->bob);
        Transaction::query()->where('account_id', $this->bobPrivate->id)->get()->each(fn (Transaction $line) => $line->categorise($category));
        $this->frame($this->bob)->assertSee($this->counter(2), false);
        $this->frame($this->alice)->assertSee($this->counter(6), false);
    }
}
