<?php

namespace Tests\Feature\Transactions;

use App\Categories\LabelKey;
use App\Enums\CategoryKind;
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
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Choosing a category from the register (DESIGN.md §4.2, §7.2; docs/FINANCE.md R-17, R-18; AD-034): the search of
 * a line, what a choice does to the other lines — told before it is made, for one line and for the lines ticked —,
 * the lines a choice changed, and what a forged request cannot do. Synthetic data only.
 */
class RegisterCategorisingTest extends TestCase
{
    use RefreshDatabase;

    private Household $household;

    private User $alice;

    private User $bob;

    private Account $courant;

    private Account $joint;

    protected function setUp(): void
    {
        parent::setUp();

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create(['name' => 'Courant Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2026-01-01')->create(['name' => 'Compte joint']);
    }

    private function common(string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', $code)->sole();
    }

    private function line(Account $account, string $label, int $cents = -1000, ?User $by = null): Transaction
    {
        $this->actingAs($by ?? $this->alice);

        return Transaction::factory()->on($account)->create(['label' => $label, 'amount_cents' => $cents, 'booked_on' => '2026-02-03']);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function register(User $reader, array $query = []): Testable
    {
        return Livewire::actingAs($reader)->withQueryParams($query)->test(Transactions::class)->set('learnSimilar', true)->set('learnSelected', true);
    }

    /**
     * @return array{0: ?string, 1: ?string} the code — or the name — of the category of the line as stored, and its source
     */
    private function stored(Transaction $line): array
    {
        $row = DB::table('transactions')->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->where('transactions.id', $line->id)->first(['categories.code', 'categories.name', 'transactions.category_source']);

        return [$row->code ?? $row->name, $row->category_source];
    }

    public function test_individual_and_selected_choices_do_not_teach_by_default(): void
    {
        $first = $this->line($this->courant, 'ZORGLUB EXEMPLE');
        $second = $this->line($this->courant, 'ZORGLUB EXEMPLE', -1500);
        $third = $this->line($this->courant, 'ZORGLUB EXEMPLE', -2000);
        $joint = $this->line($this->joint, 'ZORGLUB EXEMPLE');
        $hiddenAccount = Account::factory()->ownedBy($this->bob)->create();
        $hidden = $this->line($hiddenAccount, 'ZORGLUB EXEMPLE', -2500, $this->bob);
        $category = $this->common('food.groceries');

        $page = Livewire::actingAs($this->alice)->test(Transactions::class)
            ->assertSet('learnSimilar', false)->assertSet('learnSelected', false);
        $page->call('startCategorising', $first->id)->call('categorise', $first->id, $category->id)->assertHasNoErrors();
        $this->assertSame(['food.groceries', 'manual_isolated'], $this->stored($first));
        foreach ([$second, $third, $joint, $hidden] as $untouched) {
            $this->assertSame([null, null], $this->stored($untouched));
        }
        $page->set('selected', [$second->id])->set('bulkCategory', $category->id)
            ->call('categoriseSelected')->assertHasNoErrors();
        $this->assertSame(['food.groceries', 'manual_isolated'], $this->stored($second));
        $new = $this->line($this->courant, 'ZORGLUB EXEMPLE', -3000);
        $page->call('recategorise')->assertHasNoErrors();
        foreach ([$third, $joint, $hidden, $new] as $untouched) {
            $this->assertSame([null, null], $this->stored($untouched));
        }
        $this->assertSame(['food.groceries', 'manual_isolated'], $this->stored($first));
        $this->assertSame(['food.groceries', 'manual_isolated'], $this->stored($second));

        // An explicitly teaching choice is previewed, and does not overwrite isolated choices.
        $other = $this->common('food.restaurants');
        $page->set('learnSimilar', true)->call('startCategorising', $third->id)
            ->call('categorise', $third->id, $other->id)->assertHasErrors('register');
        $page->call('categorise', $third->id, $other->id)->assertHasNoErrors()->assertSet('learnSimilar', false);
        $this->assertSame(['food.restaurants', 'manual'], $this->stored($third));
        $this->assertSame(['food.restaurants', 'learned'], $this->stored($new));
        $this->assertSame(['food.groceries', 'manual_isolated'], $this->stored($first));
        $this->assertSame([null, null], $this->stored($hidden));
    }

    public function test_three_letters_bring_any_category_of_the_nomenclature_among_the_first_eight_found(): void
    {
        $this->actingAs($this->alice);
        $all = Category::query()->inService()->with('parent')->get();
        $this->assertCount(60, $all, 'The nomenclature a household starts with.');

        $beyond = [];
        foreach ($all as $wanted) {
            // The first three letters of its name, as a person types them: no capital, no accent.
            $typed = Str::lower(Str::ascii(mb_substr($wanted->name, 0, 3)));
            $found = Category::matching($all, $typed, $wanted->kind === CategoryKind::Expense ? -1000 : 1000)->take(8);
            if (! $found->contains('id', $wanted->id)) {
                $beyond[] = "{$wanted->path()} ({$typed})";
            }
        }
        $this->assertSame([], $beyond);
    }

    public function test_the_search_of_a_line_puts_a_category_forward_and_the_key_validates_it(): void
    {
        $line = $this->line($this->courant, 'ZED BOUTIQUE');
        $other = $this->line($this->courant, 'ZED BOUTIQUE', -2000);
        $elsewhere = $this->line($this->courant, 'ATELIER QUARTZ');

        // Typed: the first category found is put forward with what choosing it does; the others follow, each once.
        $page = $this->register($this->alice)->set("categorySearch.{$line->id}", 'cou')
            ->assertSet('categorisingId', $line->id)
            ->assertSee('Classer en « Alimentation › Courses »')
            ->assertSee('1 autre(s) opération(s) de même libellé prendront cette catégorie.');
        $this->assertSame([1, 0], [substr_count($page->html(), 'Classer en « Alimentation › Courses »'), substr_count($page->html(), '>Alimentation › Courses</button>')]);
        $this->assertSame([null, null], $this->stored($line));

        // « Entrée »: the choice is made as told — no second question.
        $page->call('pick', $line->id)->assertHasNoErrors()
            ->assertSet('notice', 'Opération classée en « Alimentation › Courses ». 1 autre(s) opération(s) de même libellé ont pris cette catégorie.')
            ->assertSee('Voir les 2 opération(s) modifiée(s)')
            ->assertSet('categorisingId', null)->assertSet("categorySearch.{$line->id}", '');
        $this->assertSame(['food.groceries', 'manual'], $this->stored($line));
        $this->assertSame(['food.groceries', 'learned'], $this->stored($other));

        // The teaching option was reset: the next choice is isolated, says so, and is made at once.
        $page->set("categorySearch.{$elsewhere->id}", 'restau')
            ->assertSet('learnSimilar', false)->assertSee('Classer en « Alimentation › Restaurants et cafés »')->assertSee('Aucune autre opération ne changera.')
            ->call('pick', $elsewhere->id)->assertHasNoErrors()
            ->assertSet('notice', 'Opération classée en « Alimentation › Restaurants et cafés ».');
        $this->assertSame(['food.restaurants', 'manual_isolated'], $this->stored($elsewhere));

        // Nothing found: said, and the key validates nothing. Nothing typed: the key opens the whole list.
        $page->set("categorySearch.{$elsewhere->id}", 'zzzz')->assertSee('Aucune catégorie utilisable ici ne correspond à « zzzz ».')
            ->call('pick', $elsewhere->id);
        $this->assertSame(['food.restaurants', 'manual_isolated'], $this->stored($elsewhere));
        $page->set("categorySearch.{$elsewhere->id}", '')->call('pick', $elsewhere->id)->assertSet('categorisingId', $elsewhere->id)
            ->assertSee('Catégories de dépenses')->assertSee('Rendre le choix aux règles automatiques');
        $this->assertSame(['food.restaurants', 'manual_isolated'], $this->stored($elsewhere));

        // The page holds the search of each of its lines from the start, and of no other: a browser then names the
        // line typed for, and no answer of the page takes back a letter typed meanwhile. A search typed for another
        // line opens the chooser of that line; what was typed for the first stays in its field, unread.
        $page->assertSet('categorySearch', [$line->id => '', $other->id => '', $elsewhere->id => ''])
            ->set("categorySearch.{$elsewhere->id}", 'cou ')->assertSet('categorySearch', [$line->id => '', $other->id => '', $elsewhere->id => 'cou '])
            ->set("categorySearch.{$other->id}", 'restau')
            ->assertSet('categorisingId', $other->id)->assertSet('categorySearch', [$line->id => '', $other->id => 'restau', $elsewhere->id => 'cou '])
            // The only other line of its label holds a choice made by hand, which nothing changes.
            ->assertSee('Classer en « Alimentation › Restaurants et cafés »')->assertSee('Aucune autre opération ne changera.')
            ->assertDontSee('Classer en « Alimentation › Courses »');
        // Searches sent without naming a line, or for lines that are not of the page, open nothing and are not kept.
        $page->set('categorySearch', [$other->id => 'restau', $elsewhere->id => 'cou', 'x' => 'cou', 12 => 'cou'])->assertOk()
            ->assertSet('categorisingId', null)->assertSet('categorySearch', [$line->id => '', $other->id => 'restau', $elsewhere->id => 'cou'])
            ->assertDontSee('Classer en');
        $this->assertSame([['food.groceries', 'manual'], ['food.groceries', 'learned'], ['food.restaurants', 'manual_isolated']], [$this->stored($line), $this->stored($other), $this->stored($elsewhere)]);
    }

    public function test_each_of_the_three_things_the_choice_of_one_line_does_is_told_then_done(): void
    {
        // The dictionary gives « Courses » to the three lines of this label.
        [$first, $second, $third] = [$this->line($this->courant, 'CARREFOUR MARKET'), $this->line($this->courant, 'CARREFOUR MARKET'), $this->line($this->courant, 'CARREFOUR MARKET')];
        $this->assertSame(['food.groceries', 'dictionary'], $this->stored($third));
        $page = $this->register($this->alice);

        // The same category, chosen by hand: the two others keep it, and now hold it from this choice.
        $page->set("categorySearch.{$first->id}", 'courses')
            ->assertSee('2 autre(s) opération(s) de même libellé garderont leur catégorie : seule la provenance de leur classement changera.')
            ->call('pick', $first->id)->assertHasNoErrors()
            ->assertSet('notice', 'Opération classée en « Alimentation › Courses ». 2 autre(s) opération(s) de même libellé ont gardé leur catégorie : seule la provenance de leur classement a changé.');
        $this->assertSame([['food.groceries', 'manual'], ['food.groceries', 'learned'], ['food.groceries', 'learned']], [$this->stored($first), $this->stored($second), $this->stored($third)]);

        // Another category for that line: the two others take it.
        $page->set("categorySearch.{$first->id}", 'restaurants')->assertSet('learnSimilar', false)->set('learnSimilar', true)
            ->assertSee('2 autre(s) opération(s) de même libellé prendront cette catégorie.')
            ->call('pick', $first->id)->assertHasNoErrors()
            ->assertSet('notice', 'Opération classée en « Alimentation › Restaurants et cafés ». 2 autre(s) opération(s) de même libellé ont pris cette catégorie.');
        $this->assertSame([['food.restaurants', 'manual'], ['food.restaurants', 'learned'], ['food.restaurants', 'learned']], [$this->stored($first), $this->stored($second), $this->stored($third)]);

        // A different category chosen by hand for the second: two choices for one label, the third has nothing to follow.
        $page->set("categorySearch.{$second->id}", 'courses')->assertSet('learnSimilar', false)->set('learnSimilar', true)
            ->assertSee('1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées.')
            ->call('pick', $second->id)->assertHasNoErrors()
            ->assertSet('notice', 'Opération classée en « Alimentation › Courses ». 1 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.');
        $this->assertSame([['food.restaurants', 'manual'], ['food.groceries', 'manual'], [null, null]], [$this->stored($first), $this->stored($second), $this->stored($third)]);

        // The second given back to the rules, from the whole list: a click that was told nothing writes nothing, tells
        // what it does — the third line is classified again —, and is validated again.
        $page->call('startCategorising', $second->id)->assertSet('learnSimilar', false)->set('learnSimilar', true)->call('categorise', $second->id, 'rules')->assertHasErrors('register')
            ->assertSee('1 opération(s) seront rendue(s) aux règles automatiques. 1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées. Validez de nouveau pour l’enregistrer.')
            ->assertSee('Rendre le choix aux règles');
        $this->assertSame([['food.groceries', 'manual'], [null, null]], [$this->stored($second), $this->stored($third)]);
        $page->set('learnSimilar', true)->call('categorise', $second->id, 'rules')->assertHasNoErrors()
            ->assertSet('notice', 'Catégorie rendue aux règles automatiques. 1 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.');
        $this->assertSame([['food.restaurants', 'manual'], ['food.restaurants', 'learned'], ['food.restaurants', 'learned']], [$this->stored($first), $this->stored($second), $this->stored($third)]);
    }

    public function test_the_three_things_a_choice_for_the_lines_ticked_does_are_told_apart_then_done_and_its_lines_listed(): void
    {
        // One label the dictionary knows; one nobody classified; one of which a line was classified by hand.
        [$known, $knownOther] = [$this->line($this->courant, 'CARREFOUR MARKET'), $this->line($this->courant, 'CARREFOUR MARKET')];
        [$plain, $plainOther] = [$this->line($this->courant, 'ZED BOUTIQUE'), $this->line($this->courant, 'ZED BOUTIQUE')];
        [$byHand, $learnt, $learntOther] = [$this->line($this->courant, 'ATELIER QUARTZ'), $this->line($this->courant, 'ATELIER QUARTZ'), $this->line($this->courant, 'ATELIER QUARTZ')];
        $byHand->categorise($this->common('food.restaurants'));
        $untouched = $this->line($this->courant, 'KIOSQUE VERT');
        $this->assertSame([['food.groceries', 'dictionary'], [null, null], ['food.restaurants', 'learned']], [$this->stored($knownOther), $this->stored($plainOther), $this->stored($learntOther)]);

        // One line of each label is ticked and classified in « Courses »: the other line the dictionary had classified
        // keeps the category; the other line nobody classified takes it; the line that had learnt « Restaurants »
        // reads two different choices and is left without a category.
        $told = ' 1 autre(s) opération(s) de même libellé prendront cette catégorie.'
            .' 1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées.'
            .' 1 autre(s) opération(s) de même libellé garderont leur catégorie : seule la provenance de leur classement changera.';
        $page = $this->register($this->alice)->set('selected', [$known->id, $plain->id, $learnt->id])->set('learnSelected', true)->set('bulkCategory', $this->common('food.groceries')->id)
            ->assertSee('3 opération(s) seront classée(s) en « Alimentation › Courses ».'.$told);
        $this->assertSame([['food.groceries', 'dictionary'], [null, null], ['food.restaurants', 'learned']], [$this->stored($known), $this->stored($plain), $this->stored($learnt)]);

        $page->call('categoriseSelected')->assertHasNoErrors()
            ->assertSet('notice', '3 opération(s) classée(s) en « Alimentation › Courses ».'
                .' 1 autre(s) opération(s) de même libellé ont pris cette catégorie.'
                .' 1 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.'
                .' 1 autre(s) opération(s) de même libellé ont gardé leur catégorie : seule la provenance de leur classement a changé.')
            ->assertSee('Voir les 6 opération(s) modifiée(s)');
        // Each line ticked is a choice made by hand.
        foreach ([$known, $plain, $learnt] as $ticked) {
            $this->assertSame(['food.groceries', 'manual'], $this->stored($ticked));
        }
        $this->assertSame([['food.groceries', 'learned'], ['food.groceries', 'learned'], [null, null]], [$this->stored($knownOther), $this->stored($plainOther), $this->stored($learntOther)]);
        // What was chosen by hand before stays.
        $this->assertSame(['food.restaurants', 'manual'], $this->stored($byHand));
        $this->assertSame([null, null], $this->stored($untouched));

        // The lines the choice changed — the three ticked and the three others —, and no other line.
        $changed = $this->register($this->alice, ['modifiees' => '1'])->assertSee('Seules les opérations modifiées par votre dernier classement sont listées.');
        $this->assertEqualsCanonicalizing(
            [$known->id, $knownOther->id, $plain->id, $plainOther->id, $learnt->id, $learntOther->id],
            $changed->viewData('lines')->pluck('id')->all(),
        );
    }

    public function test_lines_ticked_and_given_back_to_the_rules_are_told_and_done_as_such_and_not_as_choices_made_by_hand(): void
    {
        // A label of which one line was classified by hand, which the other followed; another of which two were.
        [$byHand, $followed] = [$this->line($this->courant, 'ZED BOUTIQUE'), $this->line($this->courant, 'ZED BOUTIQUE')];
        $byHand->categorise($this->common('food.restaurants'));
        [$first, $second] = [$this->line($this->courant, 'ATELIER QUARTZ'), $this->line($this->courant, 'ATELIER QUARTZ')];
        $first->categorise($this->common('food.groceries'));
        $second->categorise($this->common('food.groceries'));
        $this->assertSame([['food.restaurants', 'manual'], ['food.restaurants', 'learned']], [$this->stored($byHand), $this->stored($followed)]);
        $byHandToo = 'Chaque opération cochée devient un choix fait à la main.';

        // A category chosen for the lines ticked makes each of them a choice made by hand, and the page says so.
        $page = $this->register($this->alice)->set('selected', [$byHand->id])->set('learnSelected', true)->set('bulkCategory', $this->common('food.groceries')->id)->assertSee($byHandToo);

        // Given back to the rules, the only choice made by hand for the label is no more: the line is left without
        // a category, and so is the one that followed it. No choice is made by hand, and the page does not say one is.
        $page->set('bulkCategory', 'rules')
            ->assertSee('1 opération(s) seront rendue(s) aux règles automatiques. 1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées.')
            ->assertDontSee($byHandToo);
        $page->call('categoriseSelected')->assertHasNoErrors()
            ->assertSet('notice', '1 opération(s) rendue(s) aux règles automatiques. 1 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.');
        $this->assertSame([[null, null], [null, null]], [$this->stored($byHand), $this->stored($followed)]);

        // A line given back to the rules while another choice made by hand still teaches its label is classified by
        // them at once, in the same category: no other line changes, and that is said.
        $page->set('selected', [$first->id])->set('learnSelected', true)->set('bulkCategory', 'rules')
            ->assertSee('1 opération(s) seront rendue(s) aux règles automatiques. Aucune autre opération ne changera.')->assertDontSee($byHandToo);
        $page->call('categoriseSelected')->assertHasNoErrors()->assertSet('notice', '1 opération(s) rendue(s) aux règles automatiques.');
        $this->assertSame([['food.groceries', 'learned'], ['food.groceries', 'manual']], [$this->stored($first), $this->stored($second)]);
    }

    public function test_a_label_whose_key_is_a_single_zero_is_classified_like_any_other(): void
    {
        [$line, $other] = [$this->line($this->courant, '0'), $this->line($this->courant, '0')];
        $this->assertSame(['0', '0'], DB::table('transactions')->whereIn('id', [$line->id, $other->id])->pluck('label_key')->all());

        // The other line of the label follows, and is told to: the key « 0 » is a key like any other.
        $page = $this->register($this->alice)->set("categorySearch.{$line->id}", 'courses')
            ->assertSee('1 autre(s) opération(s) de même libellé prendront cette catégorie.');
        $page->call('pick', $line->id)->assertHasNoErrors()
            ->assertSet('notice', 'Opération classée en « Alimentation › Courses ». 1 autre(s) opération(s) de même libellé ont pris cette catégorie.');
        $this->assertSame([['food.groceries', 'manual'], ['food.groceries', 'learned']], [$this->stored($line), $this->stored($other)]);
    }

    public function test_the_lines_a_choice_changed_are_listed_to_their_reader_only(): void
    {
        $mine = $this->line($this->courant, 'ZED BOUTIQUE');
        $shared = $this->line($this->joint, 'ZED BOUTIQUE');

        // A session that names lines its member does not see lists none of them.
        session(['register.changed' => [$mine->id, $shared->id, 'x', ['y']]]);
        $this->assertSame([$shared->id], $this->register($this->bob, ['modifiees' => '1'])->assertDontSee('Courant Alice')->viewData('lines')->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$mine->id, $shared->id], $this->register($this->alice, ['modifiees' => '1'])->viewData('lines')->pluck('id')->all());
        // Nothing kept: nothing listed.
        session()->forget('register.changed');
        $this->assertSame(0, $this->register($this->alice, ['modifiees' => '1'])->viewData('lines')->total());
    }

    public function test_a_choice_that_changes_more_lines_than_the_register_lists_says_how_many_and_links_to_no_list(): void
    {
        // 5 001 lines of one label that nobody classified, on one account: one is chosen, the 5 000 others follow.
        $key = LabelKey::of('ZED BOUTIQUE');
        $rows = [];
        for ($n = 0; $n < 5001; $n++) {
            $rows[] = ['id' => (string) Str::uuid7(), 'account_id' => $this->courant->id, 'amount_cents' => -100 - $n, 'booked_on' => '2026-02-03',
                'label' => 'ZED BOUTIQUE', 'label_key' => $key, 'created_at' => '2026-02-03 10:00:00', 'updated_at' => '2026-02-03 10:00:00'];
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('transactions')->insert($chunk);
        }
        // What an earlier choice left to list.
        session(['register.changed' => [$rows[0]['id']]]);

        $page = $this->register($this->alice, ['libelle' => $key]);
        $chosen = $page->viewData('lines')->first()->id;
        $page->set('categorySearch.'.$chosen, 'courses')->assertSee('5000 autre(s) opération(s) de même libellé prendront cette catégorie.')
            ->call('pick', $chosen)->assertHasNoErrors()
            ->assertSet('notice', 'Opération classée en « Alimentation › Courses ». 5000 autre(s) opération(s) de même libellé ont pris cette catégorie.')
            // More lines than the register lists after a choice: the result gives the numbers, and no link to a list that would be empty.
            ->assertSet('changedCount', 0)
            ->assertDontSee('opération(s) modifiée(s)');
        $this->assertSame([], session('register.changed'));
        $this->assertSame(0, $this->register($this->alice, ['modifiees' => '1'])->viewData('lines')->total());
        $groceries = $this->common('food.groceries')->id;
        $this->assertSame(1, DB::table('transactions')->where('label_key', $key)->where('category_id', $groceries)->where('category_source', 'manual')->count());
        $this->assertSame(5000, DB::table('transactions')->where('label_key', $key)->where('category_id', $groceries)->where('category_source', 'learned')->count());
    }

    public function test_a_forged_request_makes_no_choice_that_was_not_told(): void
    {
        [$line, $other] = [$this->line($this->courant, 'ZED BOUTIQUE'), $this->line($this->courant, 'ZED BOUTIQUE', -2000)];
        $courses = $this->common('food.groceries');
        $restaurants = $this->common('food.restaurants');
        $ofBob = $this->line(Account::factory()->ownedBy($this->bob)->create(), 'ZED BOUTIQUE', -500, $this->bob);

        // A category clicked in the list while another was told: nothing is written, the one clicked is told.
        $page = $this->register($this->alice)->set("categorySearch.{$line->id}", 'cou');
        $page->set('learnSimilar', true)->call('categorise', $line->id, $restaurants->id)->assertHasErrors('register')
            ->assertSee('1 opération(s) seront classée(s) en « Alimentation › Restaurants et cafés ». 1 autre(s) opération(s) de même libellé prendront cette catégorie. Validez de nouveau pour l’enregistrer.')
            ->assertSet('categoryPicked', $restaurants->id);
        $this->assertSame([[null, null], [null, null]], [$this->stored($line), $this->stored($other)]);

        // The same click twice in one request, with no answer of the page in between: refused twice.
        $page = $this->register($this->alice);
        $click = ['method' => 'categorise', 'params' => [$line->id, $courses->id], 'path' => ''];
        $page->update(calls: [$click, $click]);
        $page->assertHasErrors('register');
        $this->assertSame([[null, null], [null, null]], [$this->stored($line), $this->stored($other)]);

        // The lines ticked: a category set and validated in one request was told by no answer of the page.
        $page = $this->register($this->alice)->set('selected', [$line->id])->set('learnSelected', true)->set('bulkCategory', $courses->id);
        $page->update(calls: [['method' => 'categoriseSelected', 'params' => [], 'path' => '']], updates: ['bulkCategory' => $restaurants->id]);
        $page->assertHasErrors('register')->assertSee('Validez de nouveau pour l’enregistrer.');
        $this->assertSame([null, null], $this->stored($line));

        // What the page told is not something a browser writes.
        try {
            $page->set('told', ['bulk' => ['for' => 'x', 'does' => [1, [0, 0, 0]]]]);
            $this->fail('The page let a browser write what it had told.');
        } catch (CannotUpdateLockedPropertyException) {
            $this->assertSame([null, null], $this->stored($line));
        }

        // A search, a category put forward or a line named by anything but what the page sends: nothing is chosen, and
        // nothing of a line its sender does not see is found.
        foreach ([['x'], 12, true, str_repeat('a', 5000)] as $forged) {
            $this->register($this->alice)->set("categorySearch.{$line->id}", $forged)->assertOk();
        }
        $this->register($this->alice)->set('categoryPicked', 'x')->call('pick', $line->id)->assertOk();
        $this->register($this->alice)->set("categorySearch.{$ofBob->id}", 'cou')->assertDontSee('Classer en');
        $this->register($this->alice)->call('pick', $ofBob->id)->assertNotFound();
        $this->register($this->alice)->set('learnSimilar', true)->call('categorise', $ofBob->id, $courses->id)->assertNotFound();
        $this->assertSame([[null, null], [null, null], [null, null]], [$this->stored($line), $this->stored($other), $this->stored($ofBob)]);
    }
}
