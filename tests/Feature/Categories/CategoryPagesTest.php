<?php

namespace Tests\Feature\Categories;

use App\Enums\CategoryKind;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Livewire\Categories;
use App\Livewire\Transactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The screens of LOT-04 that deal with categories: the page "Catégories" and the register
 * (docs/FINANCE.md R-17, R-18, R-20). Synthetic data only.
 */
class CategoryPagesTest extends TestCase
{
    use RefreshDatabase;

    private Household $household;

    private User $alice;

    private User $bob;

    private User $carol;

    private Account $courant;

    private Account $joint;

    protected function setUp(): void
    {
        parent::setUp();

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        $this->carol = User::factory()->inHousehold(Household::factory()->create())->create();
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create(['name' => 'Courant Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2026-01-01')->create(['name' => 'Compte joint']);
    }

    private function common(string $code, ?Household $household = null): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', ($household ?? $this->household)->id)->where('code', $code)->sole();
    }

    private function named(string $name): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('name', $name)->sole();
    }

    private function line(Account $account, string $label, int $cents = -1000, string $on = '2026-02-03'): Transaction
    {
        $this->actingAs($this->alice);

        return Transaction::factory()->on($account)->create(['label' => $label, 'amount_cents' => $cents, 'booked_on' => $on]);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function register(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Transactions::class)->set('learnSimilar', true)->set('learnSelected', true);
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: ?bool} name of the category stored on the line, its source, and what a person said of it as a fixed charge: yes, no, or nothing (null)
     */
    private function stored(Transaction $line): array
    {
        $row = DB::table('transactions')->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->where('transactions.id', $line->id)->first(['categories.name', 'transactions.category_source', 'transactions.fixed_charge']);

        return [$row->name, $row->category_source, $row->fixed_charge];
    }

    public function test_categories_are_created_renamed_archived_and_brought_back(): void
    {
        $page = Livewire::actingAs($this->alice)->test(Categories::class)
            ->assertSee('Alimentation')->assertSee('Courses')->assertSee("Revenus d'activité")->assertSee('Commune');

        // A common sub-category, then a private category of income.
        $page->set('entry.name', 'Marché')->set('entry.parent', $this->common('food')->id)->call('add')->assertHasNoErrors()->assertSee('Marché');
        $market = $this->named('Marché');
        $this->assertSame([$this->household->id, null, $this->common('food')->id, CategoryKind::Expense], [$market->household_id, $market->user_id, $market->parent_id, $market->kind]);
        $page->set('entry.kind', 'income')->set('entry.parent', '')->set('entry.sharing', 'private')->set('entry.name', 'Cours particuliers')->call('add')->assertHasNoErrors();
        $lessons = $this->named('Cours particuliers');
        $this->assertSame([null, $this->alice->id, null, CategoryKind::Income], [$lessons->household_id, $lessons->user_id, $lessons->parent_id, $lessons->kind]);

        // No name, a name already taken at the same place, a parent of the other kind: refused.
        $page->set('entry.name', '   ')->call('add')->assertHasErrors('entry.name');
        $page->set('entry.kind', 'expense')->set('entry.sharing', 'common')->set('entry.parent', $this->common('food')->id)->set('entry.name', 'marché')->call('add')->assertHasErrors('entry.name');
        $page->set('entry.kind', 'income')->set('entry.parent', $this->common('food')->id)->set('entry.name', 'Autre')->call('add')->assertHasErrors('entry.parent');
        $this->assertSame(0, Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('name', 'Autre')->count());

        // Renamed: the same category under another name.
        $page->call('startRenaming', $market->id)->assertSet('newName', 'Marché')->set('newName', 'Marché du dimanche')->call('rename')->assertHasNoErrors();
        $this->assertSame('Marché du dimanche', $market->fresh()->name);
        $page->call('startRenaming', $market->id)->set('newName', 'Courses')->call('rename')->assertHasErrors('newName')->set('renamingId', null);

        // Archived with its sub-categories: out of the page unless asked, and the line that carries one keeps it.
        $line = $this->line($this->courant, 'Épicerie Exemple');
        $line->categorise($market);
        $page->assertSee('Marché du dimanche')->call('archive', $this->common('food')->id)->assertHasNoErrors()->assertDontSee('Marché du dimanche')->assertDontSee('Restaurants et cafés');
        $this->assertNotNull($market->fresh()->archived_at);
        $this->assertNotNull($this->common('food.restaurants')->archived_at);
        $this->assertSame(['Marché du dimanche', 'manual', null], $this->stored($line));
        $page->set('showArchived', true)->assertSee('Marché du dimanche')->assertSeeHtml('<span class="badge">Archivée</span>');
        // A sub-category brought back brings its category back; the others stay archived.
        $page->call('bringBack', $market->id)->assertHasNoErrors();
        $this->assertSame([null, null], [$market->fresh()->archived_at, $this->common('food')->archived_at]);
        $this->assertNotNull($this->common('food.restaurants')->archived_at);
    }

    public function test_the_categories_of_others_are_out_of_reach(): void
    {
        $this->actingAs($this->alice);
        $secret = new Category(['name' => 'Projet secret']);
        $secret->forceFill(['user_id' => $this->alice->id, 'kind' => CategoryKind::Expense])->save();
        $elsewhere = $this->common('food', $this->carol->household);

        // Bob, of the same household: the common categories, not the private one of Alice; he may change the common ones.
        $bob = Livewire::actingAs($this->bob)->test(Categories::class)->assertSee('Alimentation')->assertDontSee('Projet secret')->assertDontSeeHtml($secret->id);
        Livewire::actingAs($this->alice)->test(Categories::class)->assertSeeHtml('href="'.route('transactions', ['categorie' => $secret->id]).'"');
        foreach (['startRenaming', 'archive', 'bringBack'] as $action) {
            foreach ([$secret->id, $elsewhere->id, (string) Str::uuid(), 'x'] as $identifier) {
                Livewire::actingAs($this->bob)->test(Categories::class)->call($action, $identifier)->assertNotFound();
            }
        }
        $bob->set('entry.name', 'Sous Bob')->set('entry.parent', $secret->id)->call('add')->assertNotFound();
        Livewire::actingAs($this->bob)->test(Categories::class)->set('renamingId', $secret->id)->set('newName', 'Vu')->call('rename')->assertNotFound();
        $this->assertSame(['Projet secret', null], [$secret->fresh()->name, $secret->fresh()->archived_at]);
        Livewire::actingAs($this->bob)->test(Categories::class)->call('startRenaming', $this->common('housing')->id)->set('newName', 'Habitation')->call('rename')->assertHasNoErrors();
        $this->assertSame('Habitation', $this->common('housing')->name);

        // Carol, of another household: her own common categories only; the renaming made by Bob is not hers.
        Livewire::actingAs($this->carol)->test(Categories::class)->assertSee('Logement')->assertDontSee('Habitation')->assertDontSee('Projet secret');
        Livewire::actingAs($this->carol)->test(Categories::class)->call('archive', $this->common('housing')->id)->assertNotFound();

        // A person without household has private categories only, and nothing to share.
        $dave = User::factory()->create();
        Livewire::actingAs($dave)->test(Categories::class)->assertSee('Alimentation')->assertSee('Privée')->assertDontSee('Commune au foyer')
            ->set('entry.name', 'À moi')->set('entry.sharing', 'common')->call('add')->assertHasNoErrors();
        $this->assertSame([null, $dave->id], [$this->named('À moi')->household_id, $this->named('À moi')->user_id]);
        $this->get('/categories')->assertOk();
    }

    public function test_the_register_shows_and_corrects_the_category_of_each_line(): void
    {
        $shop = $this->line($this->courant, 'CARTE 02/02/26 CARREFOUR CITY');
        $first = $this->line($this->courant, 'CARTE 03/02/26 LIBRAIRIE EXEMPLE');
        $second = $this->line($this->courant, 'CARTE 09/02/26 LIBRAIRIE EXEMPLE');
        $books = $this->common('leisure.outings');

        // The category the dictionary gave is shown as automatic; a line without category says so, on what gives it one:
        // the name of the field in which a category is searched — a column from 720 px, a word of the row below.
        $page = $this->register($this->alice)->assertSee('Alimentation › Courses')->assertSeeHtml('<span class="hint wide-only">auto</span>');
        $this->assertSame(4, substr_count($page->html(), '>À catégoriser</label>'));
        $this->assertSame(1, substr_count($page->html(), '>Alimentation › Courses</label>'));
        // One line corrected in place. The other line of that label would follow: nothing is written before the
        // page has said so, then the choice is made as said, and the page links to the two lines it changed.
        $page->call('startCategorising', $first->id)->set('learnSimilar', true)->assertSee('Sorties et culture')
            ->set('learnSimilar', true)->call('categorise', $first->id, $books->id)->assertHasErrors('register')
            ->assertSee('1 opération(s) seront classée(s) en « Loisirs et vacances › Sorties et culture ». 1 autre(s) opération(s) de même libellé prendront cette catégorie. Validez de nouveau pour l’enregistrer.');
        $this->assertSame([[null, null, null], [null, null, null]], [$this->stored($first), $this->stored($second)]);
        $page->set('learnSimilar', true)->call('categorise', $first->id, $books->id)->assertHasNoErrors()
            ->assertSee('Opération classée en « Loisirs et vacances › Sorties et culture ». 1 autre(s) opération(s) de même libellé ont pris cette catégorie.')
            ->assertSee('Voir les 2 opération(s) modifiée(s)');
        $this->assertSame(['Sorties et culture', 'manual', null], $this->stored($first));
        $this->assertSame(['Sorties et culture', 'learned', null], $this->stored($second));
        // The choice given back to the rules: no manual choice is left for that label, and the line that had learnt
        // it loses it — said first, as any choice that changes another line.
        $page->set('learnSimilar', true)->call('categorise', $first->id, '')->assertHasErrors('register')
            ->assertSee('1 opération(s) seront rendue(s) aux règles automatiques. 1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées. Validez de nouveau pour l’enregistrer.');
        $this->assertSame(['Sorties et culture', 'manual', null], $this->stored($first));
        $page->set('learnSimilar', true)->call('categorise', $first->id, '')->assertHasNoErrors()
            ->assertSee('Catégorie rendue aux règles automatiques. 1 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.');
        $this->assertSame([[null, null, null], [null, null, null]], [$this->stored($first), $this->stored($second)]);

        // Filters: a category with its sub-categories, a sub-category, what has no category.
        $this->assertSame([$shop->id], $this->register($this->alice, ['categorie' => $this->common('food')->id])->viewData('lines')->pluck('id')->all());
        $this->assertSame([$shop->id], $this->register($this->alice, ['categorie' => $this->common('food.groceries')->id])->viewData('lines')->pluck('id')->all());
        $this->assertSame(0, $this->register($this->alice, ['categorie' => $this->common('food.restaurants')->id])->viewData('lines')->total());
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $this->register($this->alice, ['categorie' => 'none'])->viewData('lines')->pluck('id')->all());
        $this->assertSame(0, $this->register($this->alice, ['categorie' => 'x'])->viewData('lines')->total());

        // The history of the line tells its categories, and who chose.
        $first->categorise($books);
        $this->register($this->alice)->call('startEditing', $first->id)->assertSee('Historique')->assertSee('choisie')->assertSee('Alice Martin');
    }

    public function test_several_lines_are_categorised_and_marked_at_once(): void
    {
        $lines = collect(['A', 'B', 'C'])->map(fn (string $name) => $this->line($this->courant, 'Commerce '.$name));
        $income = $this->line($this->courant, 'Vente Exemple', 5000);
        $onJoint = $this->line($this->joint, 'Commerce D');
        $this->actingAs($this->alice);
        $secret = new Category(['name' => 'Projet secret']);
        $secret->forceFill(['user_id' => $this->alice->id, 'kind' => CategoryKind::Expense])->save();
        $gifts = $this->common('shopping.gifts');

        // Nothing ticked: refused. Then three lines at once.
        $page = $this->register($this->alice)->set('bulkCategory', $gifts->id)->call('categoriseSelected')->assertHasErrors('register');
        $page->set('selected', $lines->pluck('id')->all())->set('learnSelected', true)->call('categoriseSelected')->assertHasNoErrors()->assertSet('selected', []);
        $lines->each(fn (Transaction $line) => $this->assertSame(['Cadeaux', 'manual', null], $this->stored($line)));

        // A private category for a private line and a joint line: the joint line cannot take it and is left alone.
        $page->set('selected', [$lines[0]->id, $onJoint->id])->set('learnSelected', true)->set('bulkCategory', $secret->id)->call('categoriseSelected')->assertHasNoErrors()->assertSee('1 laissée(s)');
        $this->assertSame(['Projet secret', 'manual', null], $this->stored($lines[0]));
        $this->assertSame([null, null, null], $this->stored($onJoint));
        // Ticking the whole page, then nothing.
        $page->call('tickPage')->assertCount('selected', 5)->call('tickPage')->assertSet('selected', []);

        // Fixed charges: marked by hand, expenses only, one by one or several at once.
        $page->call('markFixed', $lines[1]->id, true)->assertHasNoErrors()->assertSee('charge fixe');
        $this->assertTrue($this->stored($lines[1])[2]);
        $page->call('markFixed', $income->id, true)->assertHasErrors('register');
        $page->set('selected', [$lines[2]->id, $income->id])->set('learnSelected', true)->call('markSelectedFixed', true)->assertHasNoErrors()->assertSee('1 laissée(s)');
        $this->assertSame([true, null], [$this->stored($lines[2])[2], $this->stored($income)[2]]);
        $this->assertSame(2, $this->register($this->alice, ['fixe' => '1'])->viewData('lines')->total());
        $page->call('markFixed', $lines[1]->id, false)->assertHasNoErrors();
        $this->assertNull($this->stored($lines[1])[2], 'The mark taken back, nothing is said of the line any more.');

        // The rules applied again on request: the line of the joint account is still without category, nothing changes.
        $page->call('recategorise')->assertSee('Aucune opération à classer automatiquement');
    }

    public function test_nobody_categorises_what_they_do_not_see_nor_with_what_they_do_not_see(): void
    {
        $private = $this->line($this->courant, 'Commerce A');
        $onJoint = $this->line($this->joint, 'Commerce B');
        $this->actingAs($this->alice);
        $secret = new Category(['name' => 'Projet secret']);
        $secret->forceFill(['user_id' => $this->alice->id, 'kind' => CategoryKind::Expense])->save();
        $private->categorise($secret);
        $gifts = $this->common('shopping.gifts');
        $elsewhere = $this->common('shopping.gifts', $this->carol->household);

        // Bob: the line of Alice's private account does not exist for him, nor her private category.
        $this->register($this->bob)->assertDontSee('Commerce A')->assertDontSee('Projet secret')->assertSee('Commerce B');
        $this->register($this->bob)->set('learnSimilar', true)->call('categorise', $private->id, $gifts->id)->assertNotFound();
        $this->register($this->bob)->call('markFixed', $private->id, true)->assertNotFound();
        $this->register($this->bob)->set('learnSimilar', true)->call('categorise', $onJoint->id, $secret->id)->assertNotFound();
        $this->register($this->bob)->set('learnSimilar', true)->call('categorise', $onJoint->id, $elsewhere->id)->assertNotFound();
        $this->register($this->bob)->set('selected', [$private->id, $onJoint->id])->set('learnSelected', true)->set('bulkCategory', $gifts->id)->call('categoriseSelected')->assertHasNoErrors();
        $this->assertSame(['Projet secret', 'manual', null], $this->stored($private), 'Ticking a line one does not see changes nothing of it.');
        $this->assertSame(['Cadeaux', 'manual', null], $this->stored($onJoint));
        $this->assertSame(0, $this->register($this->bob, ['categorie' => $secret->id])->viewData('lines')->total());
        // Alice herself cannot put her private category on the joint account.
        $this->register($this->alice)->set('learnSimilar', true)->call('categorise', $onJoint->id, $secret->id)->assertHasErrors('register');
        $this->assertSame(['Cadeaux', 'manual', null], $this->stored($onJoint));

        // Carol, of another household, reaches neither the lines nor the categories.
        $this->register($this->carol)->assertDontSee('Commerce B')->set('learnSimilar', true)->call('categorise', $onJoint->id, $elsewhere->id)->assertNotFound();
        // An administrator has no more access than anybody.
        $admin = User::factory()->admin()->create();
        $this->register($admin)->assertDontSee('Commerce')->set('learnSimilar', true)->call('categorise', $onJoint->id, '')->assertNotFound();
    }

    public function test_the_category_filter_lists_what_a_category_counts(): void
    {
        $this->actingAs($this->alice);
        $savings = Account::factory()->ownedBy($this->alice)->opening(0, '2026-01-01')->create(['name' => 'Livret Alice']);
        $rent = $this->line($this->courant, 'PRLV LOYER EXEMPLE', -70000);
        // A transfer entered under a label the dictionary knows: its lines are no expense of housing.
        Transfer::between($this->courant, $savings, 50000, CarbonImmutable::parse('2026-02-05'), 'Loyer du garage');
        $housing = $this->common('housing');

        $listed = $this->register($this->alice, ['categorie' => $housing->id])->assertSee('PRLV LOYER EXEMPLE')->assertDontSee('Loyer du garage')->viewData('lines');
        $this->assertSame([$rent->id], $listed->pluck('id')->all());
        $this->assertSame(Analysis::byCategory(Period::month(2026, 2))['expense'][0]['total'], $listed->sum('amount_cents'));
        // Without the filter both lines of the transfer are there, as transfers, with no category to choose.
        $transfers = $this->register($this->alice, ['type' => 'transfer'])->assertSee('Loyer du garage')->viewData('lines');
        $this->assertSame([50000, -50000], $transfers->pluck('amount_cents')->sortDesc()->values()->all());

        // The account filter may name several accounts, as the links of the syntheses do: quick entry then starts on none.
        $this->register($this->alice, ['compte' => $this->courant->id.','.$savings->id])->assertSet('entry.account', '')
            ->assertSee('PRLV LOYER EXEMPLE')->assertSee('Loyer du garage');
        $this->register($this->alice, ['compte' => $this->courant->id])->assertSet('entry.account', $this->courant->id);
        $this->register($this->bob, ['compte' => $this->courant->id.','.$this->joint->id])->assertDontSee('LOYER')->assertDontSee('garage');
    }

    public function test_what_a_browser_never_sends_is_answered_like_nothing(): void
    {
        $line = $this->line($this->courant, 'Commerce A');

        // A tick that is no identifier, a form that lost its fields: no error page, no change.
        $this->register($this->alice)->set('selected', [['x']])->set('learnSelected', true)->call('tickPage')->assertOk()->assertSet('selected', [$line->id]);
        $this->register($this->alice)->set('selected', [['x'], $line->id])->set('learnSelected', true)->call('tickPage')->assertOk()->assertSet('selected', []);
        $this->register($this->alice)->set('selected', [['x'], 7])->set('learnSelected', true)->set('bulkCategory', $this->common('shopping.gifts')->id)->call('categoriseSelected')->assertHasErrors('register');
        $this->assertSame([null, null, null], $this->stored($line));
        $before = DB::table('categories')->count();
        Livewire::actingAs($this->alice)->test(Categories::class)->set('entry', [])->assertOk()->call('add')->assertHasErrors('entry.name');
        Livewire::actingAs($this->alice)->test(Categories::class)->set('entry', ['name' => 'Forgée', 'kind' => ['x'], 'sharing' => 'private'])->call('add')->assertHasErrors('entry.kind');
        $this->assertSame($before, DB::table('categories')->count());
    }

    public function test_a_private_sub_category_stays_listed_when_someone_else_archives_its_category(): void
    {
        Livewire::actingAs($this->alice)->test(Categories::class)
            ->set('entry.name', 'Jardin secret')->set('entry.parent', $this->common('leisure')->id)->set('entry.sharing', 'private')->call('add')->assertHasNoErrors();

        // Bob archives the common category above it: he neither sees nor archives what is private to Alice.
        Livewire::actingAs($this->bob)->test(Categories::class)->assertDontSee('Jardin secret')
            ->call('archive', $this->common('leisure')->id)->assertHasNoErrors()->assertDontSee('Sorties et culture');
        $this->assertNotNull($this->common('leisure')->archived_at);
        $this->assertNull($this->named('Jardin secret')->archived_at);

        // Alice still finds her sub-category, under its category shown as archived, and can still use it.
        Livewire::actingAs($this->alice)->test(Categories::class)->assertSee('Jardin secret')->assertSee('Loisirs et vacances')->assertDontSee('Sorties et culture');
        $line = $this->line($this->courant, 'Commerce A');
        $this->register($this->alice)->set('learnSimilar', true)->call('categorise', $line->id, $this->named('Jardin secret')->id)->assertHasNoErrors();
        $this->assertSame(['Jardin secret', 'manual', null], $this->stored($line));
    }
}
