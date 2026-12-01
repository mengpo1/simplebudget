<?php

namespace Tests\Feature\Categories;

use App\Enums\CategoryKind;
use App\Livewire\Categories;
use App\Livewire\Transactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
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
        return Livewire::actingAs($user)->withQueryParams($query)->test(Transactions::class);
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: bool} name of the category stored on the line, its source, the fixed mark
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
        $this->assertSame(['Marché du dimanche', 'manual', false], $this->stored($line));
        $page->set('showArchived', true)->assertSee('Marché du dimanche')->assertSee('(archivée)');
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
        $bob = Livewire::actingAs($this->bob)->test(Categories::class)->assertSee('Alimentation')->assertDontSee('Projet secret');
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

        // The category the dictionary gave is shown as automatic; a line without category says so.
        $page = $this->register($this->alice)->assertSee('Alimentation › Courses')->assertSee('auto')->assertSee('Non catégorisée');
        // One line corrected in place: the other line of that label follows, and the page says so.
        $page->set('categorisingId', $first->id)->assertSee('Automatique')
            ->call('categorise', $first->id, $books->id)->assertHasNoErrors()
            ->assertSee('Loisirs et vacances › Sorties et culture')->assertSee('1 autre(s) opération(s) de même libellé ont suivi');
        $this->assertSame(['Sorties et culture', 'manual', false], $this->stored($first));
        $this->assertSame(['Sorties et culture', 'learned', false], $this->stored($second));
        // The choice given back to the rules: no manual choice is left for that label.
        $page->call('categorise', $first->id, '')->assertHasNoErrors();
        $this->assertSame([[null, null, false], [null, null, false]], [$this->stored($first), $this->stored($second)]);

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
        $page->set('selected', $lines->pluck('id')->all())->call('categoriseSelected')->assertHasNoErrors()->assertSet('selected', []);
        $lines->each(fn (Transaction $line) => $this->assertSame(['Cadeaux', 'manual', false], $this->stored($line)));

        // A private category for a private line and a joint line: the joint line cannot take it and is left alone.
        $page->set('selected', [$lines[0]->id, $onJoint->id])->set('bulkCategory', $secret->id)->call('categoriseSelected')->assertHasNoErrors()->assertSee('1 laissée(s)');
        $this->assertSame(['Projet secret', 'manual', false], $this->stored($lines[0]));
        $this->assertSame([null, null, false], $this->stored($onJoint));
        // Ticking the whole page, then nothing.
        $page->call('tickPage')->assertCount('selected', 5)->call('tickPage')->assertSet('selected', []);

        // Fixed charges: marked by hand, expenses only, one by one or several at once.
        $page->call('markFixed', $lines[1]->id, true)->assertHasNoErrors()->assertSee('charge fixe');
        $this->assertTrue($this->stored($lines[1])[2]);
        $page->call('markFixed', $income->id, true)->assertHasErrors('register');
        $page->set('selected', [$lines[2]->id, $income->id])->call('markSelectedFixed', true)->assertHasNoErrors()->assertSee('1 laissée(s)');
        $this->assertSame([true, false], [$this->stored($lines[2])[2], $this->stored($income)[2]]);
        $this->assertSame(2, $this->register($this->alice, ['fixe' => '1'])->viewData('lines')->total());
        $page->call('markFixed', $lines[1]->id, false)->assertHasNoErrors();
        $this->assertFalse($this->stored($lines[1])[2]);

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
        $this->register($this->bob)->call('categorise', $private->id, $gifts->id)->assertNotFound();
        $this->register($this->bob)->call('markFixed', $private->id, true)->assertNotFound();
        $this->register($this->bob)->call('categorise', $onJoint->id, $secret->id)->assertNotFound();
        $this->register($this->bob)->call('categorise', $onJoint->id, $elsewhere->id)->assertNotFound();
        $this->register($this->bob)->set('selected', [$private->id, $onJoint->id])->set('bulkCategory', $gifts->id)->call('categoriseSelected')->assertHasNoErrors();
        $this->assertSame(['Projet secret', 'manual', false], $this->stored($private), 'Ticking a line one does not see changes nothing of it.');
        $this->assertSame(['Cadeaux', 'manual', false], $this->stored($onJoint));
        $this->assertSame(0, $this->register($this->bob, ['categorie' => $secret->id])->viewData('lines')->total());
        // Alice herself cannot put her private category on the joint account.
        $this->register($this->alice)->call('categorise', $onJoint->id, $secret->id)->assertHasErrors('register');
        $this->assertSame(['Cadeaux', 'manual', false], $this->stored($onJoint));

        // Carol, of another household, reaches neither the lines nor the categories.
        $this->register($this->carol)->assertDontSee('Commerce B')->call('categorise', $onJoint->id, $elsewhere->id)->assertNotFound();
        // An administrator has no more access than anybody.
        $admin = User::factory()->admin()->create();
        $this->register($admin)->assertDontSee('Commerce')->call('categorise', $onJoint->id, '')->assertNotFound();
    }
}
