<?php

namespace Tests\Feature\Categories;

use App\Enums\CategoryKind;
use App\Livewire\Categories;
use App\Models\Category;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * UX-03 (DESIGN.md §4.5 and §5.2; docs/FINANCE.md R-17): the page « Catégories » as it is laid out — expenses and
 * incomes apart, each sub-category in the list of its category, sharing and state said by a badge, the creation
 * folded away at the head of the page, a refusal under its field — and what the page gives of the private
 * categories of somebody else: nothing, archived or not, listed or counted. The names, their places and the
 * words expected here are written out from the initial categories and from what the test creates, not read
 * from the views. Synthetic data only.
 */
class CategoriesScreenTest extends TestCase
{
    use RefreshDatabase;

    private const PARTS = '//section[contains(concat(" ", @class, " "), " categories ")]';

    private Household $household;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
    }

    private function page(User $reader): Testable
    {
        return Livewire::actingAs($reader)->test(Categories::class);
    }

    private function common(string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', $code)->sole();
    }

    /** A category of expenses only its author sees. */
    private function secret(User $author, string $name): Category
    {
        $this->actingAs($author);
        $category = new Category(['name' => $name]);
        $category->forceFill(['user_id' => $author->id, 'kind' => CategoryKind::Expense])->save();

        return $category;
    }

    private function read(Testable $page): DOMXPath
    {
        // libxml knows nothing of the elements of HTML 5: what it says of them says nothing of the page.
        libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$page->html());
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    private function one(DOMXPath $page, string $path, ?DOMNode $within = null): DOMElement
    {
        $found = $page->query($path, $within);
        $this->assertNotFalse($found);
        $this->assertSame(1, $found->length, $path);
        $this->assertInstanceOf(DOMElement::class, $element = $found->item(0));

        return $element;
    }

    /** What a screen reader says of an element: its label when it has one, its text otherwise. */
    private function said(DOMElement $element): string
    {
        return $element->getAttribute('aria-label') ?: trim((string) preg_replace('/\s+/u', ' ', $element->textContent));
    }

    /**
     * The texts of the elements found, in the order of the page.
     *
     * @return list<string>
     */
    private function texts(DOMXPath $page, string $path, ?DOMNode $within = null): array
    {
        $texts = [];
        foreach ($page->query($path, $within) ?: [] as $element) {
            $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $element->textContent));
        }

        return $texts;
    }

    /** Where the row of a category is, by its name, among the two parts of the page. No name of these tests holds a double quote. */
    private function rowOf(string $name): string
    {
        return self::PARTS.'//div[@class="entry"][span[@class="name"][normalize-space()="'.$name.'"]]';
    }

    private function row(DOMXPath $page, string $name): DOMElement
    {
        return $this->one($page, $this->rowOf($name));
    }

    /** How many rows carry that name: none for a category the page does not list. */
    private function rows(DOMXPath $page, string $name): int
    {
        $found = $page->query($this->rowOf($name));
        $this->assertNotFalse($found);

        return $found->length;
    }

    /**
     * The badges of the row of a category.
     *
     * @return list<string>
     */
    private function badges(DOMXPath $page, string $name): array
    {
        return $this->texts($page, './span[@class="marks"]/span[@class="badge"]', $this->row($page, $name));
    }

    /**
     * What the row of a category offers: for each button its words, its name, what it asks of the page and what it asks first.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private function actions(DOMXPath $page, string $name, string $categoryId): array
    {
        $actions = [];
        foreach ($page->query('.//button[@type="button"]', $this->row($page, $name)) ?: [] as $button) {
            $this->assertInstanceOf(DOMElement::class, $button);
            $actions[] = [trim($button->textContent), $button->getAttribute('aria-label'), $button->getAttribute('wire:click'), $button->getAttribute('wire:confirm')];
        }
        // The name is now the sole link to the register filtered by this exact category.
        $link = $this->one($page, './span[@class="name"]/a', $this->row($page, $name));
        $this->assertSame([$name, route('transactions', ['categorie' => $categoryId])], [trim($link->textContent), $link->getAttribute('href')]);
        // No other controls than the original buttons and the category link.
        $this->assertSame(count($actions) + 1, $page->query('.//button | .//a | .//input | .//select', $this->row($page, $name))->length);

        return $actions;
    }

    public function test_expenses_and_incomes_are_two_parts_and_a_sub_category_is_in_the_list_of_its_category(): void
    {
        // A private income of the first level, and a private sub-category under a common category of expenses.
        $page = $this->page($this->alice)
            ->set('entry', ['name' => 'Cours particuliers', 'kind' => 'income', 'parent' => '', 'sharing' => 'private'])->call('add')->assertHasNoErrors()
            ->set('entry', ['name' => 'Marché', 'kind' => 'expense', 'parent' => $this->common('food')->id, 'sharing' => 'private'])->call('add')->assertHasNoErrors();
        $read = $this->read($page);

        // Two parts under their headings, expenses first; every row of the page is in one of them.
        $this->assertSame(['Dépenses', 'Revenus'], $this->texts($read, self::PARTS.'/h2'));
        $expenses = $this->one($read, self::PARTS.'[h2="Dépenses"]');
        $incomes = $this->one($read, self::PARTS.'[h2="Revenus"]');
        $this->assertSame(['Catégories de dépenses', 'Catégories de revenus'], [$this->one($read, './ul', $expenses)->getAttribute('aria-label'), $this->one($read, './ul', $incomes)->getAttribute('aria-label')]);
        $everywhere = $read->query('//div[@class="entry"]')->length;
        $this->assertGreaterThan(0, $everywhere);
        $this->assertSame($everywhere, $read->query('.//div[@class="entry"]', $expenses)->length + $read->query('.//div[@class="entry"]', $incomes)->length);

        // The first level of each part: what a household starts with, and the income just created — no expense among the incomes, and the reverse.
        $first = './ul/li/div[@class="entry"]/span[@class="name"]';
        $this->assertEqualsCanonicalizing(
            ['Logement', 'Alimentation', 'Transports', 'Santé', 'Abonnements et télécoms', 'Loisirs et vacances', 'Shopping', 'Enfants et famille', 'Impôts et taxes', 'Banque et assurances', 'Divers'],
            $this->texts($read, $first, $expenses),
        );
        $this->assertEqualsCanonicalizing(
            ["Revenus d'activité", 'Allocations et aides', 'Pensions et retraites', 'Revenus du patrimoine', 'Autres revenus', 'Cours particuliers'],
            $this->texts($read, $first, $incomes),
        );

        // A sub-category is a row of the list its category carries, named after it — and of no other list.
        $under = fn (DOMElement $part, string $name): array => $this->texts($read, './ul/li[div[@class="entry"]/span[@class="name"]="'.$name.'"]/ul[@aria-label="Sous-catégories de '.$name.'"]/li/div[@class="entry"]/span[@class="name"]', $part);
        $this->assertEqualsCanonicalizing(['Courses', 'Restaurants et cafés', 'Repas au travail et cantine', 'Marché'], $under($expenses, 'Alimentation'));
        $this->assertEqualsCanonicalizing(['Salaire', 'Activité indépendante'], $under($incomes, "Revenus d'activité"));
        $this->assertSame([], $under($incomes, 'Alimentation'));
        foreach (['Courses', 'Marché', 'Salaire'] as $name) {
            $this->assertSame('li', $this->row($read, $name)->parentNode?->nodeName);
            $this->assertSame(2, $read->query('ancestor::ul', $this->row($read, $name))->length, $name.' is two lists deep: there is no third level.');
        }
        // A category without sub-category carries no list, and no list is deeper than the second level.
        $this->assertSame(0, $read->query('./ul/li[div[@class="entry"]/span[@class="name"]="Pensions et retraites"]/ul', $incomes)->length);
        $this->assertSame(0, $read->query(self::PARTS.'//ul//ul//ul')->length);

        // The name of a sub-category is its name and nothing else: what sets it back is the list, not spaces nor an arrow.
        $this->assertSame('Courses', $this->one($read, './span[@class="name"]', $this->row($read, 'Courses'))->textContent);
        // The private sub-category is told from the common category above it.
        $this->assertSame([['Commune'], ['Privée'], ['Privée']], [$this->badges($read, 'Alimentation'), $this->badges($read, 'Marché'), $this->badges($read, 'Cours particuliers')]);
    }

    public function test_a_row_says_sharing_and_state_by_badges_and_offers_what_can_be_done_with_the_category(): void
    {
        $own = $this->secret($this->alice, 'Projet perso');
        $food = $this->common('food');
        $groceries = $this->common('food.groceries');

        $page = $this->page($this->alice);
        $read = $this->read($page);
        $this->assertSame([['Commune'], ['Commune'], ['Privée']], [$this->badges($read, 'Alimentation'), $this->badges($read, 'Courses'), $this->badges($read, 'Projet perso')]);

        // In service: renamed or archived. Each button names its category, and archiving asks first, in the words it always had.
        $this->assertSame([
            ['Renommer', 'Renommer « Alimentation »', "startRenaming('{$food->id}')", ''],
            ['Archiver', 'Archiver « Alimentation »', "archive('{$food->id}')", 'Archiver « Alimentation » et ses sous-catégories ? Les opérations qui la portent la gardent.'],
        ], $this->actions($read, 'Alimentation', $food->id));
        $this->assertSame([
            ['Renommer', 'Renommer « Courses »', "startRenaming('{$groceries->id}')", ''],
            ['Archiver', 'Archiver « Courses »', "archive('{$groceries->id}')", 'Archiver « Courses » ? Les opérations qui la portent la gardent.'],
        ], $this->actions($read, 'Courses', $groceries->id));

        // Archived: out of the page until asked for. Then a badge says it, beside the one of its sharing, and the one action brings it back.
        $page->call('archive', $own->id)->assertHasNoErrors()->assertSee('Montrer aussi les 1 catégorie(s) archivée(s)');
        $this->assertSame([0, 1], [$this->rows($this->read($page), 'Projet perso'), $this->rows($this->read($page), 'Alimentation')]);
        $read = $this->read($page->set('showArchived', true));
        $this->assertSame(['Privée', 'Archivée'], $this->badges($read, 'Projet perso'));
        $this->assertSame([['Remettre en service', 'Remettre en service « Projet perso »', "bringBack('{$own->id}')", '']], $this->actions($read, 'Projet perso', $own->id));
        $this->assertSame(['Commune'], $this->badges($read, 'Alimentation'));

        // Brought back by that action: in service again, nothing archived is left to show.
        $page->call('bringBack', $own->id)->assertHasNoErrors()->assertDontSee('archivée(s)');
        $this->assertSame(['Privée'], $this->badges($this->read($page), 'Projet perso'));
        $this->assertNull($own->fresh()?->archived_at);

        // A person without household has nothing to share: every badge says « Privée ».
        $alone = $this->read($this->page(User::factory()->create()));
        $this->assertSame(['Privée'], array_values(array_unique($this->texts($alone, self::PARTS.'//span[@class="badge"]'))));
    }

    public function test_the_creation_is_folded_away_at_the_head_of_the_page_and_a_refusal_is_under_its_field(): void
    {
        $page = $this->page($this->alice);
        $read = $this->read($page);

        // One fold, closed, before the two parts. Its summary opens it, and the page leaves it as the reader set it.
        $fold = $this->one($read, '//details');
        $this->assertSame([false, true], [$fold->hasAttribute('open'), $fold->hasAttribute('wire:ignore.self')]);
        $this->assertSame('Nouvelle catégorie', $this->said($this->one($read, './*[1][self::summary]', $fold)));
        $this->assertSame(2, $read->query('//details/following::section')->length);
        $this->assertSame(0, $read->query('//details/preceding::section')->length);
        $form = $this->one($read, './form[@*[name()="wire:submit"]="add"]', $fold);
        foreach (['category-name' => 'Nom', 'category-kind' => 'Genre', 'category-parent' => 'Sous-catégorie de', 'category-sharing' => 'Partage'] as $id => $label) {
            $this->assertSame($label, $this->said($this->one($read, './/label[@for="'.$id.'"]', $form)));
            $this->assertFalse($this->one($read, './/*[@id="'.$id.'"]', $form)->hasAttribute('aria-invalid'));
        }
        $this->assertSame('Créer', $this->said($this->one($read, './/button[@type="submit"]', $form)));
        $this->assertSame(0, $read->query('//p[@class="error"]')->length);

        // A name left empty: said once, under the field of the name and tied to it.
        $read = $this->read($page->set('entry.name', '   ')->call('add')->assertHasErrors('entry.name'));
        $name = $this->one($read, '//*[@id="category-name"]');
        $refusal = $this->one($read, '//p[@class="error"]');
        $this->assertSame(['true', 'category-name-error'], [$name->getAttribute('aria-invalid'), $name->getAttribute('aria-describedby')]);
        $this->assertSame(['category-name-error', 'alert', 'Donnez un nom à la catégorie.'], [$refusal->getAttribute('id'), $refusal->getAttribute('role'), $this->said($refusal)]);
        $this->assertTrue($refusal->parentNode?->isSameNode($name->parentNode));

        // A category of the other kind above it: said under that field, and the name is no longer marked.
        $read = $this->read($page->set('entry', ['name' => 'Autre', 'kind' => 'income', 'parent' => $this->common('food')->id, 'sharing' => 'common'])->call('add')->assertHasErrors('entry.parent'));
        $parent = $this->one($read, '//*[@id="category-parent"]');
        $refusal = $this->one($read, '//p[@class="error"]');
        $this->assertSame(['true', 'category-parent-error'], [$parent->getAttribute('aria-invalid'), $parent->getAttribute('aria-describedby')]);
        $this->assertSame(['category-parent-error', 'alert', 'Choisissez une catégorie en service du même genre.'], [$refusal->getAttribute('id'), $refusal->getAttribute('role'), $this->said($refusal)]);
        $this->assertTrue($refusal->parentNode?->isSameNode($parent->parentNode));
        $this->assertFalse($this->one($read, '//*[@id="category-name"]')->hasAttribute('aria-invalid'));

        // A name already taken while renaming: the field is in the row of the category, where its list is, and the refusal is in the same form.
        $groceries = $this->common('food.groceries');
        $read = $this->read($page->call('startRenaming', $groceries->id)->set('newName', 'Restaurants et cafés')->call('rename')->assertHasErrors('newName'));
        $renaming = $this->one($read, self::PARTS.'//form[@*[name()="wire:submit"]="rename"]');
        $this->assertSame('Sous-catégories de Alimentation', $this->one($read, 'ancestor::ul[1]', $renaming)->getAttribute('aria-label'));
        $field = $this->one($read, './input', $renaming);
        $refusal = $this->one($read, '//p[@class="error"]');
        $this->assertSame(['Nouveau nom de « Courses »', 'newName', 'true', 'category-rename-error'], [$field->getAttribute('aria-label'), $field->getAttribute('wire:model'), $field->getAttribute('aria-invalid'), $field->getAttribute('aria-describedby')]);
        $this->assertSame(['category-rename-error', 'alert', 'Une catégorie en service porte déjà ce nom à cet endroit.'], [$refusal->getAttribute('id'), $refusal->getAttribute('role'), $this->said($refusal)]);
        $this->assertTrue($refusal->parentNode?->isSameNode($renaming));
        $this->assertSame([['submit', 'Renommer', ''], ['button', 'Annuler', "\$set('renamingId', null)"]], array_map(
            fn (DOMNode $button) => $button instanceof DOMElement ? [$button->getAttribute('type'), $this->said($button), $button->getAttribute('wire:click')] : [],
            iterator_to_array($read->query('./button', $renaming) ?: []),
        ));
        $this->assertSame('Courses', $groceries->fresh()?->name);

        // Given up: the row is back as it was, and the refusal is gone with the field.
        $read = $this->read($page->set('renamingId', null));
        $this->assertSame(['Commune'], $this->badges($read, 'Courses'));
        $this->assertSame([0, 0], [$read->query('//p[@class="error"]')->length, $read->query(self::PARTS.'//form')->length]);
    }

    public function test_the_page_is_laid_out_by_the_stylesheet_alone(): void
    {
        $own = $this->secret($this->alice, 'Projet perso');

        // As it opens, with an archived category shown, with a refusal, and while a category is renamed.
        $page = $this->page($this->alice);
        $states = [$page->html()];
        $states[] = $page->call('archive', $own->id)->set('showArchived', true)->assertSee('Projet perso')->html();
        $states[] = $page->set('entry.name', '')->call('add')->assertHasErrors('entry.name')->html();
        $states[] = $page->call('startRenaming', $this->common('food')->id)->assertSet('newName', 'Alimentation')->html();

        foreach ($states as $state => $html) {
            $this->assertStringContainsString('class="entry"', $html);
            $this->assertStringNotContainsString('style=', $html, 'No inline style: state '.$state);
        }
    }

    public function test_the_private_categories_of_somebody_else_are_neither_listed_nor_counted_archived_or_not(): void
    {
        // Alice: a private category in service, a private one archived, and a common one archived.
        $this->secret($this->alice, 'Projet secret');
        $old = $this->secret($this->alice, 'Ancien projet');
        $this->page($this->alice)->call('archive', $old->id)->assertHasNoErrors()->call('archive', $this->common('pension')->id)->assertHasNoErrors();

        // Hers are hers: one listed, and two archived ones counted — the private one and the common one.
        $alice = $this->page($this->alice)->assertSee('Projet secret')->assertDontSee('Ancien projet')->assertDontSee('Pensions et retraites')
            ->assertSee('Montrer aussi les 2 catégorie(s) archivée(s)');
        $read = $this->read($alice->set('showArchived', true));
        $this->assertSame([['Privée'], ['Privée', 'Archivée'], ['Commune', 'Archivée']], [$this->badges($read, 'Projet secret'), $this->badges($read, 'Ancien projet'), $this->badges($read, 'Pensions et retraites')]);

        // Bob, of the same household: the common archived one is his too, and it is the only one counted. Neither private
        // category has a row, in service or archived, nor a place among the categories a new one may be put under.
        $bob = $this->page($this->bob)->assertSee('Alimentation')->assertDontSee('Projet secret')->assertDontSee('Ancien projet')
            ->assertSee('Montrer aussi les 1 catégorie(s) archivée(s)')->assertDontSee('Montrer aussi les 2 catégorie(s) archivée(s)');
        $read = $this->read($bob->set('showArchived', true)->assertDontSee('Projet secret')->assertDontSee('Ancien projet'));
        $this->assertSame(['Commune', 'Archivée'], $this->badges($read, 'Pensions et retraites'));
        $this->assertSame(0, $read->query(self::PARTS.'//span[@class="badge"][.="Privée"]')->length);
        $this->assertSame(1, $read->query(self::PARTS.'//span[@class="badge"][.="Archivée"]')->length);
        $this->assertSame(0, $read->query('//select[@id="category-parent"]/option[contains(., "(privée)")]')->length);

        // Somebody of another household, somebody without household and an administrator: nothing archived is theirs, so
        // nothing is counted and nothing can be asked for; the names appear nowhere.
        $elsewhere = User::factory()->inHousehold(Household::factory()->create())->create();
        foreach ([$elsewhere, User::factory()->create(), User::factory()->admin()->create()] as $other) {
            $page = $this->page($other)->assertSee('Alimentation')->assertSee('Pensions et retraites')->assertDontSee('archivée(s)');
            $read = $this->read($page->set('showArchived', true)->assertDontSee('Projet secret')->assertDontSee('Ancien projet')->assertDontSee('archivée(s)'));
            $this->assertSame(0, $read->query('//input[@type="checkbox"]')->length);
            $this->assertSame(0, $read->query(self::PARTS.'//span[@class="badge"][.="Archivée"]')->length);
        }
    }
}
