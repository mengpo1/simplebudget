<?php

namespace Tests\Feature\Interface;

use App\Livewire\Admin\Users;
use App\Livewire\Categories;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * UX-01 (DESIGN.md §2, §5.2, §7.5): the frame every page of a signed-in person is shown in — one way past the
 * navigation, one main heading, named regions, a menu of eleven entries in three groups, a bottom bar for the
 * narrow screens, the result of an action where the reader is — and what the frame gives to nobody: a page
 * they may not open. The labels, their order and the addresses expected here are written out, not read from
 * the views.
 */
class LayoutTest extends TestCase
{
    use RefreshDatabase;

    private const MENU = '//aside[@id="menu"]//nav[@aria-label="Navigation principale"]';

    private const BAR = '//nav[@aria-label="Accès rapides"]';

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = User::factory()->create(['name' => 'Alice Martin']);
    }

    private function page(User $reader, string $address): DOMXPath
    {
        return $this->read((string) $this->actingAs($reader)->get($address)->assertOk()->getContent());
    }

    private function read(string $html): DOMXPath
    {
        // libxml knows nothing of the elements of HTML 5: what it says of them says nothing of the page.
        libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    private function one(DOMXPath $page, string $path): DOMElement
    {
        $found = $page->query($path);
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

    /** Where a link leads, without the name of the server. */
    private function target(string $address): string
    {
        $fragment = parse_url($address, PHP_URL_FRAGMENT);

        return (parse_url($address, PHP_URL_PATH) ?: '/').(is_string($fragment) ? '#'.$fragment : '');
    }

    /**
     * The links found, in the order of the page: what each says and where it leads.
     *
     * @return list<array{string, string}>
     */
    private function links(DOMXPath $page, string $path): array
    {
        $links = [];
        foreach ($page->query($path) ?: [] as $link) {
            $this->assertInstanceOf(DOMElement::class, $link);
            $links[] = [$this->said($link), $this->target($link->getAttribute('href'))];
        }

        return $links;
    }

    /**
     * Every page a member opens: its address, its title, its main heading, what is marked as the current place —
     * and, on the two pages that have them, the view of the register that is shown.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4?: string}>
     */
    public static function pages(): array
    {
        return [
            'home' => ['/', 'Accueil', 'Accueil', 'Accueil'],
            'register' => ['/transactions', 'Opérations', 'Opérations', 'Opérations', 'Toutes'],
            // The page of the transfers is a view of the register (DESIGN.md §2): its place in the menu is « Opérations ».
            'transfers' => ['/virements', 'Virements', 'Virements', 'Opérations', 'Virements à confirmer'],
            'imports' => ['/imports', 'Importer', 'Importer', 'Importer'],
            'analyses' => ['/analyses', 'Analyses', 'Analyses', 'Analyses'],
            'recurrences' => ['/charges', 'Charges et abonnements', 'Charges et abonnements', 'Charges et abonnements'],
            'health' => ['/sante', 'Santé et remboursements', 'Santé et remboursements', 'Santé'],
            'loans' => ['/credits', 'Crédits', 'Crédits', 'Crédits'],
            'wealth' => ['/patrimoine', 'Patrimoine', 'Patrimoine', 'Patrimoine'],
            'accounts' => ['/comptes', 'Gestion des comptes', 'Gestion des comptes', 'Gestion des comptes'],
            'categories' => ['/categories', 'Catégories', 'Catégories', 'Catégories'],
            'household' => ['/foyer', 'Foyer', 'Foyer', 'Foyer'],
            'alerts' => ['/alertes', 'Alertes', 'Alertes', 'Alertes : aucune à traiter'],
            'exports' => ['/exports', 'Exports', 'Exports', 'Exports'],
            'security' => ['/profil/securite', 'Sécurité', 'Sécurité du compte', 'Sécurité'],
        ];
    }

    #[DataProvider('pages')]
    public function test_a_page_names_itself_and_is_read_in_the_same_frame(string $address, string $title, string $heading, string $current, ?string $view = null): void
    {
        $page = $this->page($this->member, $address);

        $this->assertSame('fr', $this->one($page, '/html')->getAttribute('lang'));
        $this->assertSame($title.' — SimpleBudget', $this->said($this->one($page, '/html/head/title')));
        // One main heading, in the one main region — the only heading of that rank on the page.
        $this->assertSame($heading, $this->said($this->one($page, '//h1')));
        $this->assertSame('contenu', $this->one($page, '//main[.//h1]')->getAttribute('id'));
        $this->assertSame(1, $page->query('//main')->length);
        // The first thing the keyboard reaches leads past the navigation, to that region.
        $first = $this->one($page, '(//body//*[self::a or self::button or self::input[not(@type="hidden")] or self::select or self::textarea or @tabindex="0"])[1]');
        $this->assertSame(['a', 'Aller au contenu', '#contenu'], [$first->nodeName, $this->said($first), $first->getAttribute('href')]);
        // The regions are named, and the page says once what the application is.
        $navigations = [];
        foreach ($page->query('//nav') ?: [] as $navigation) {
            $this->assertInstanceOf(DOMElement::class, $navigation);
            $navigations[] = $navigation->getAttribute('aria-label');
        }
        $this->assertSame($view === null ? ['Navigation principale', 'Accès rapides'] : ['Navigation principale', 'Vues du registre', 'Accès rapides'], $navigations);
        $this->assertSame(1, $page->query('//header')->length);
        $this->assertSame(1, $page->query('//footer')->length);
        // The current place is said, not only coloured — and nothing else claims to be it.
        $marked = [];
        foreach ($page->query('//*[@aria-current]') ?: [] as $place) {
            $this->assertInstanceOf(DOMElement::class, $place);
            $this->assertSame('page', $place->getAttribute('aria-current'));
            $marked[$this->said($place)] = true;
        }
        $this->assertSame($view === null ? [$current] : [$current, $view], array_keys($marked));
    }

    public function test_the_menu_has_eleven_entries_in_three_groups_and_keeps_transfers_within_reach(): void
    {
        $page = $this->page($this->member, '/exports');

        $this->assertSame(
            [['Accueil', '/'], ['Opérations', '/transactions'], ['Importer', '/imports'], ['Analyses', '/analyses']],
            $this->links($page, self::MENU.'/ul[1]//a'),
        );
        $this->assertSame('Suivis', $this->said($this->one($page, '//*[@id="nav-suivis"]')));
        $this->assertSame(
            [['Charges et abonnements', '/charges'], ['Santé', '/sante'], ['Crédits', '/credits'], ['Patrimoine', '/patrimoine']],
            $this->links($page, self::MENU.'/ul[@aria-labelledby="nav-suivis"]//a'),
        );
        $this->assertSame('Organisation', $this->said($this->one($page, '//*[@id="nav-organisation"]')));
        $this->assertSame(
            [['Gestion des comptes', '/comptes'], ['Catégories', '/categories'], ['Foyer', '/foyer']],
            $this->links($page, self::MENU.'/ul[@aria-labelledby="nav-organisation"]//a'),
        );
        // The eleven entries and no other link: « Virements » is no entry (DESIGN.md §2). Its page keeps its address
        // and is reached from the register, of which it is a view, as is the page of the lines to categorise
        // (DESIGN.md §4.2) — the same tabs stand on the three pages.
        $this->assertSame(11, $page->query(self::MENU.'/ul//a')->length);
        $this->assertNotContains('/virements', array_column($this->links($page, self::MENU.'//a'), 1));
        foreach (['/transactions', '/transactions/a-categoriser', '/virements'] as $address) {
            $this->assertSame(
                [['Toutes', '/transactions'], ['À catégoriser', '/transactions/a-categoriser'], ['Virements à confirmer', '/virements'], ['Charges fixes', '/transactions?fixe=1'], ['Datées dans le futur', '/transactions?futur=1']],
                array_map(
                    fn (DOMElement $tab) => [$this->said($tab), $this->target($tab->getAttribute('href')).(($asked = parse_url($tab->getAttribute('href'), PHP_URL_QUERY)) ? '?'.$asked : '')],
                    iterator_to_array($this->page($this->member, $address)->query('//main//nav[@aria-label="Vues du registre"]/a') ?: []),
                ),
            );
        }
        // One menu at every width: below the width of the side column it is the panel the bottom bar opens.
        $this->assertTrue($this->one($page, '//aside[@id="menu"]')->hasAttribute('popover'));
    }

    public function test_the_bottom_bar_gives_three_places_one_action_and_the_rest_of_the_menu(): void
    {
        $page = $this->page($this->member, '/exports');

        $this->assertSame(
            [['Accueil', '/'], ['Opérations', '/transactions'], ['Saisir une opération', '/transactions'], ['Analyses', '/analyses']],
            $this->links($page, self::BAR.'/a'),
        );
        // « Saisir » asks the register for its entry form, by the address.
        $this->assertSame('saisir=1', parse_url($this->one($page, self::BAR.'/a[@aria-label="Saisir une opération"]')->getAttribute('href'), PHP_URL_QUERY));
        $more = $this->one($page, self::BAR.'/button');
        $this->assertSame(['Plus', 'button', 'menu'], [$this->said($more), $more->getAttribute('type'), $more->getAttribute('popovertarget')]);
        // What the bar already gives is marked in the menu, for the panel not to say it twice.
        $this->assertSame(['Accueil', 'Opérations', 'Analyses'], array_column($this->links($page, self::MENU.'//li[@class="in-bar"]/a'), 0));
        // That address shows the entry form of the register, which is there once an account is — and folded away
        // otherwise, behind the button of the head of the page.
        Account::factory()->ownedBy($this->member)->create();
        $this->assertSame('form', $this->one($this->page($this->member, '/transactions?saisir=1'), '//*[@id="saisie"]')->nodeName);
        $register = $this->page($this->member, '/transactions');
        $this->assertSame(0, $register->query('//*[@id="saisie"]')->length);
        $this->assertSame('Saisir', $this->said($this->one($register, '//main//div[contains(@class, "page-head")]//button')));
        // That button is the wide screen's: below 1 024 px the « + » of the bar is the way to enter (REC-008). And
        // « Importer » is the menu's only, at every width.
        $this->assertSame('actions wide-only', $this->one($register, '//main//div[contains(@class, "page-head")]/div')->getAttribute('class'));
        $this->assertSame(0, $register->query('//main//a[contains(@href, "/imports")]')->length);
    }

    public function test_what_concerns_the_person_is_in_their_menu_and_administration_only_for_an_administrator(): void
    {
        // The same links in the menu of the person (wide screen) and at the end of the panel (narrow screen).
        $places = ['//div[@id="compte"]', '//aside[@id="menu"]//div[@class="narrow-only"]'];
        $own = [['Exports', '/exports'], ['Sécurité', '/profil/securite']];

        $page = $this->page($this->member, '/categories');
        $opener = $this->one($page, '//header//button[@popovertarget="compte"]');
        $this->assertSame('button', $opener->getAttribute('type'));
        $this->assertStringContainsString('Alice Martin', $this->said($opener));
        $this->assertTrue($this->one($page, '//div[@id="compte"]')->hasAttribute('popover'));
        foreach ($places as $place) {
            $this->assertSame($own, $this->links($page, $place.'//a'));
            // Signing out stays a form that is sent, with its token: never a link.
            $form = $this->one($page, $place.'//form');
            $this->assertSame(['POST', '/logout'], [$form->getAttribute('method'), $this->target($form->getAttribute('action'))]);
            $this->assertSame('Se déconnecter', $this->said($this->one($page, $place.'//form//button[@type="submit"]')));
            $this->assertNotSame('', $this->one($page, $place.'//form//input[@name="_token"]')->getAttribute('value'));
        }

        $page = $this->page(User::factory()->admin()->create(), '/categories');
        foreach ($places as $place) {
            $this->assertSame([...$own, ['Administration', '/administration/utilisateurs']], $this->links($page, $place.'//a'));
        }
        // A link only shows the way: the page still refuses whoever is not an administrator.
        $this->actingAs($this->member)->get('/administration/utilisateurs')->assertForbidden();
    }

    public function test_the_header_searches_the_register_from_every_page_but_the_register(): void
    {
        $account = Account::factory()->ownedBy($this->member)->create();
        Transaction::factory()->on($account)->create(['label' => 'Librairie Martin']);
        Transaction::factory()->on($account)->create(['label' => 'Garage Durand']);

        $page = $this->page($this->member, '/exports');
        $form = $this->one($page, '//header//form[@role="search"]');
        $this->assertSame(['GET', '/transactions'], [$form->getAttribute('method'), $this->target($form->getAttribute('action'))]);
        $field = $this->one($page, '//header//form[@role="search"]//input');
        $this->assertSame(['q', 'search'], [$field->getAttribute('name'), $field->getAttribute('type')]);
        $this->assertSame('Rechercher une opération par son libellé ou son montant', $this->said($this->one($page, '//label[@for="'.$field->getAttribute('id').'"]')));
        // What is typed there is the search of the register, which lists what matches and nothing else.
        $this->actingAs($this->member)->get('/transactions?q=Librairie')->assertOk()->assertSee('Librairie Martin')->assertDontSee('Garage Durand');
        // One search field on a screen: the register keeps its own.
        $this->assertSame(0, $this->page($this->member, '/transactions')->query('//form[@role="search"]')->length);
    }

    public function test_the_menu_counts_what_is_left_to_categorise_and_shows_no_counter_when_nothing_is(): void
    {
        $counters = '//*[contains(concat(" ", @class, " "), " count ") or contains(concat(" ", @class, " "), " dot ")]';
        $this->assertSame(0, $this->page($this->member, '/exports')->query($counters)->length);

        Transaction::factory()->on(Account::factory()->ownedBy($this->member)->create())->count(2)->create();

        $page = $this->page($this->member, '/exports');
        $this->assertSame(2, $page->query($counters)->length);
        $this->assertSame('Opérations 2 à catégoriser', $this->said($this->one($page, self::MENU.'//li[@class="in-bar"]/a[contains(@href, "/transactions")]')));
        $this->assertSame('Opérations 2 à catégoriser', $this->said($this->one($page, self::BAR.'/a[2]')));
    }

    public function test_the_address_of_the_stylesheet_carries_the_date_of_the_file(): void
    {
        $address = fn () => $this->one($this->page($this->member, '/'), '//link[@rel="stylesheet"]')->getAttribute('href');

        // A new file is a new address: a browser never dresses the pages of a version with the styles of another.
        $this->assertStringEndsWith('/css/app.css?v='.filemtime(public_path('css/app.css')), $address());

        // A damaged installation, without the file: the pages are still served — error pages among them.
        $this->app->usePublicPath(sys_get_temp_dir().'/simplebudget-no-public-folder');
        $this->assertStringEndsWith('/css/app.css?v=0', $address());
    }

    public function test_the_sign_in_page_carries_no_navigation(): void
    {
        $page = $this->read((string) $this->get('/login')->assertOk()->getContent());

        $this->assertSame('SimpleBudget', $this->said($this->one($page, '//main[@id="contenu"]/h1')));
        $this->assertSame(0, $page->query('//nav | //aside | //header | //a[@class="skip"]')->length);
    }

    /** @return array<string, array{string}> */
    public static function pagesWithActions(): array
    {
        return [
            'register' => ['/transactions'], 'transfers' => ['/virements'], 'imports' => ['/imports'], 'recurrences' => ['/charges'], 'health' => ['/sante'],
            'loans' => ['/credits'], 'wealth' => ['/patrimoine'], 'accounts' => ['/comptes'], 'categories' => ['/categories'], 'household' => ['/foyer'],
            'alerts' => ['/alertes'],
        ];
    }

    #[DataProvider('pagesWithActions')]
    public function test_a_page_with_actions_has_one_region_for_their_result_before_anything_happens(string $address): void
    {
        $page = $this->page($this->member, $address);
        $region = $this->one($page, '//main//div[@class="result"]');

        // Two zones, there from the start and empty: what comes into a zone that was already there is announced.
        // One interrupts, the other waits; neither is inside the other, which would say a refusal twice.
        $zones = $page->query('./div', $region);
        $this->assertSame(['alert', 'status'], array_map(fn ($zone) => $zone->getAttribute('role'), iterator_to_array($zones)));
        $this->assertSame(['', false], [$this->said($region), $region->hasAttribute('role')]);
        $this->assertSame(0, $page->query('.//*[@role]//*[@role]', $region)->length);
    }

    public function test_the_result_of_an_action_is_said_in_that_region_and_goes_when_closed(): void
    {
        $page = Livewire::actingAs($this->member)->test(Categories::class)
            ->set('entry', ['name' => 'Jardinage', 'kind' => 'expense', 'parent' => '', 'sharing' => 'private'])
            ->call('add')->assertHasNoErrors();

        $shown = $this->read($page->html());
        $message = $this->one($shown, '//div[@class="result"]/div[@role="status"]/p[@class="msg success"]');
        $this->assertSame('Catégorie privée « Jardinage » créée.', $this->said($this->one($shown, '//div[@class="result"]/div[@role="status"]/p/span')));
        $this->assertSame('', $this->said($this->one($shown, '//div[@class="result"]/div[@role="alert"]')));
        // Said by a pictogram and by words, and closed by a button that has a name.
        $this->assertSame(2, $shown->query('//div[@class="result"]//p//*[local-name()="svg"][@aria-hidden="true"]')->length);
        $close = $this->one($shown, '//div[@class="result"]//p/button');
        $this->assertSame(['button', 'Fermer ce message', "\$set('notice', '')"], [$close->getAttribute('type'), $this->said($close), $close->getAttribute('wire:click')]);
        $this->assertSame($message, $close->parentNode);

        // What the button asks for: the message goes, the region stays.
        $closed = $this->read($page->set('notice', '')->html());
        $this->assertSame('', $this->said($this->one($closed, '//div[@class="result"]/div[@role="status"]')));
    }

    public function test_the_administration_says_its_results_in_the_same_region(): void
    {
        $admin = User::factory()->admin()->create();
        $page = $this->page($admin, '/administration/utilisateurs');

        $region = $this->one($page, '//main//div[@class="result"]');
        $this->assertSame(['alert', 'status'], array_map(fn ($zone) => $zone->getAttribute('role'), iterator_to_array($page->query('./div', $region))));
        // Empty before anything happens: no word, and no frame of a message waiting for its words either.
        $this->assertSame(['', 0], [$this->said($region), $page->query('./div/*', $region)->length]);

        // A temporary password is more than a sentence: it waits in the zone that does not interrupt, and no
        // button closes it — shown once, it leaves with the next action.
        $reset = Livewire::actingAs($admin)->test(Users::class)->call('resetPassword', $this->member->id);
        $shown = $this->read($reset->html());
        $message = $this->one($shown, '//div[@class="result"]/div[@role="status"]/div[@class="msg success"]');
        $this->assertSame($reset->get('temporaryPassword'), $this->said($this->one($shown, '//div[@class="result"]/div[@role="status"]//code')));
        $this->assertStringContainsString('Mot de passe provisoire de '.$this->member->username, $this->said($message));
        $this->assertSame(0, $shown->query('.//button', $message)->length);
        $this->assertSame('', $this->said($this->one($shown, '//div[@class="result"]/div[@role="alert"]')));

        // What the administration refuses interrupts, and the password shown before it is gone.
        $refused = $this->read($reset->call('disable', $admin->id)->assertHasErrors('users')->html());
        $refusal = $this->one($refused, '//div[@class="result"]/div[@role="alert"]/p[@class="msg error"]');
        $this->assertSame('Vous ne pouvez pas désactiver votre propre compte.', $this->said($refusal));
        $this->assertSame(['', 0], [$this->said($status = $this->one($refused, '//div[@class="result"]/div[@role="status"]')), $refused->query('./*', $status)->length]);
    }

    public function test_a_refusal_of_the_page_interrupts_in_the_same_region(): void
    {
        $html = $this->blade('<x-result message="Fait." error="Impossible." />');

        $page = $this->read((string) $html);
        $refusal = $this->one($page, '//div[@class="result"]/div[@role="alert"]/p');
        $this->assertSame(['msg error', 'Impossible.'], [$refusal->getAttribute('class'), $this->said($refusal)]);
        $this->assertSame('Fait.', $this->said($this->one($page, '//div[@class="result"]/div[@role="status"]/p[@class="msg success"]/span')));
        // The refusal is not inside the zone that waits: it would be said twice.
        $this->assertSame(0, $page->query('//*[@role="status"]//*[@role="alert"] | //*[@role="alert"]//*[@role="status"]')->length);
    }
}
