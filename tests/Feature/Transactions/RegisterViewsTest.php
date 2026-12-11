<?php

namespace Tests\Feature\Transactions;

use App\Enums\CategoryKind;
use App\Imports\CsvProfile;
use App\Livewire\Transactions;
use App\Livewire\Transfers;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Import;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * UX-02 (DESIGN.md §4.1 and §7; docs/FINANCE.md R-17, R-18): what the register gained as a screen — its views
 * as tabs with their counters, the filters in force as chips taken away one by one, the months gone through one
 * by one, the search by label or by amount, the detail of a line with where it comes from, the entry form folded
 * away with its optional category and what R-18 says of it before the entry is validated, the bar of the
 * selection — and what none of it gives a reader: a line, a number or the name of a file of an account they do
 * not see. Every number expected here is counted by hand from the lines the test writes. Synthetic data only.
 */
class RegisterViewsTest extends TestCase
{
    use RefreshDatabase;

    private const NO_COUNTER = ['Toutes', 'À catégoriser', 'Virements à confirmer', 'Charges fixes', 'Datées dans le futur'];

    private Household $household;

    private User $alice;

    private User $bob;

    private Account $courant;

    private Account $livret;

    private Account $joint;

    private Account $bobCourant;

    private Account $bobLivret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create(['name' => 'Courant Alice']);
        $this->livret = Account::factory()->ownedBy($this->alice)->opening(0, '2026-01-01')->create(['name' => 'Livret Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2026-01-01')->create(['name' => 'Compte joint']);
        $this->bobCourant = Account::factory()->ownedBy($this->bob)->opening(0, '2026-01-01')->create(['name' => 'Courant Bob']);
        $this->bobLivret = Account::factory()->ownedBy($this->bob)->opening(0, '2026-01-01')->create(['name' => 'Livret Bob']);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function register(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Transactions::class);
    }

    private function line(User $author, Account $account, int $cents, string $label, string $on = '2026-03-10'): Transaction
    {
        $this->actingAs($author);

        return Transaction::factory()->on($account)->create(['amount_cents' => $cents, 'booked_on' => $on, 'label' => $label]);
    }

    private function common(string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', $code)->sole();
    }

    /** A category only its author sees. */
    private function secret(User $author, string $name): Category
    {
        $this->actingAs($author);
        $category = new Category(['name' => $name]);
        $category->forceFill(['user_id' => $author->id, 'kind' => CategoryKind::Expense])->save();

        return $category;
    }

    /**
     * The category and its provenance as the database keeps them, whoever may read the line.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function stored(Transaction $line): array
    {
        $row = DB::table('transactions')->where('id', $line->id)->sole();

        return [$row->category_id === null ? null : DB::table('categories')->where('id', $row->category_id)->value('name'), $row->category_source];
    }

    /**
     * Everything an entry may write, as it stands: every line with its category, and how many versions there are.
     *
     * @return array<int, mixed>
     */
    private function written(): array
    {
        return [
            DB::table('transactions')->orderBy('id')->get(['id', 'label', 'amount_cents', 'category_id', 'category_source', 'updated_at', 'deleted_at'])->map(fn (object $row) => (array) $row)->all(),
            DB::table('transaction_versions')->count(),
        ];
    }

    /**
     * @return list<string>
     */
    private function labels(Testable $page): array
    {
        return collect($page->viewData('lines')->items())->pluck('label')->sort()->values()->all();
    }

    /**
     * The tabs of a page as they read — the counter after the name when there is one — and the one that is current.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function tabs(User $reader, string $address): array
    {
        libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$this->actingAs($reader)->get($address)->assertOk()->getContent());
        libxml_clear_errors();
        [$said, $current] = [[], []];
        foreach ((new DOMXPath($document))->query('//main//nav[@aria-label="Vues du registre"]/a') ?: [] as $tab) {
            $this->assertInstanceOf(DOMElement::class, $tab);
            $said[] = $text = trim((string) preg_replace('/\s+/u', ' ', $tab->textContent));
            if ($tab->getAttribute('aria-current') === 'page') {
                $current[] = $text;
            }
        }

        return [$said, $current];
    }

    /**
     * @param  list<string>  $texts  as the page writes them, in this order
     */
    private function inOrder(Testable $page, array $texts): Testable
    {
        return $page->assertSeeHtmlInOrder(array_map(e(...), $texts));
    }

    /** A statement of two lines imported on an account by a person, and confirmed. */
    private function import(User $author, Account $account, string $filename): Import
    {
        $this->actingAs($author);
        $import = Import::start($account, $filename, "Date;Libellé;Montant\r\n02/02/2026;PRLV LOYER IMPORT;-700,00\r\n05/02/2026;CB CAFE IMPORT;-1,20\r\n");
        $import->read(new CsvProfile(
            delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ',
            dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant',
        ));
        $import->confirm();

        return $import;
    }

    public function test_the_tabs_lead_to_the_views_and_count_only_what_their_reader_sees(): void
    {
        // Nothing to categorise and nothing to confirm: five tabs, no counter.
        $this->assertSame([self::NO_COUNTER, ['Toutes']], $this->tabs($this->alice, '/transactions'));

        // Alice: two lines without category on her account and one on the joint account; the one she classified does not count.
        $this->line($this->alice, $this->courant, -1000, 'Zorglub un');
        $this->line($this->alice, $this->courant, -2000, 'Zorglub deux');
        $this->line($this->alice, $this->joint, -3000, 'Zorglub joint');
        $this->line($this->alice, $this->courant, -4000, 'Zorglub classé')->categorise($this->common('food.groceries'));
        // Bob: three on his private account.
        foreach ([1, 2, 3] as $number) {
            $this->line($this->bob, $this->bobCourant, -100 * $number, 'Krapotin '.$number);
        }
        // A transfer each of them suspects between two accounts of their own — two more lines without category for
        // each —, and one Alice confirmed: its lines take no category, and nothing is left to confirm for it.
        $suspected = Transfer::link($this->line($this->alice, $this->courant, -30000, 'Vers le livret'), $this->line($this->alice, $this->livret, 30000, 'Depuis le compte courant'), false);
        Transfer::link($this->line($this->alice, $this->courant, -5000, 'Épargne confirmée'), $this->line($this->alice, $this->livret, 5000, 'Épargne confirmée'), true);
        Transfer::link($this->line($this->bob, $this->bobCourant, -700, 'Vers le livret de Bob'), $this->line($this->bob, $this->bobLivret, 700, 'Depuis le compte de Bob'), false);

        // Alice: 2 + 1 + 2 = 5 to categorise, 1 to confirm. Bob: 1 (joint) + 3 + 2 = 6, and 1 — his own.
        $withCounters = fn (int $toCategorise, int $toConfirm) => ['Toutes', 'À catégoriser '.$toCategorise, 'Virements à confirmer '.$toConfirm, 'Charges fixes', 'Datées dans le futur'];
        $this->assertSame([$withCounters(5, 1), ['Toutes']], $this->tabs($this->alice, '/transactions'));
        $this->assertSame([$withCounters(6, 1), ['Toutes']], $this->tabs($this->bob, '/transactions'));
        // Each counter is the number of what its tab lists.
        $this->assertSame(5, $this->register($this->alice, ['categorie' => 'none'])->viewData('lines')->total());
        $this->assertSame(6, $this->register($this->bob, ['categorie' => 'none'])->viewData('lines')->total());
        foreach ([$this->alice, $this->bob] as $reader) {
            $this->assertSame(1, Livewire::actingAs($reader)->test(Transfers::class)->viewData('suspected')->count());
        }
        // The page of the transfers is one of the views: the same tabs, and its own as the current one.
        $this->assertSame([$withCounters(5, 1), ['Virements à confirmer 1']], $this->tabs($this->alice, '/virements'));
        // The other views are filters of the register, each at its address.
        $this->assertSame(['À catégoriser 5'], $this->tabs($this->alice, '/transactions?categorie=none')[1]);
        $this->assertSame(['Charges fixes'], $this->tabs($this->alice, '/transactions?fixe=1')[1]);
        $this->assertSame(['Datées dans le futur'], $this->tabs($this->alice, '/transactions?futur=1')[1]);

        // Somebody of another household reads nothing of it: no counter at all.
        $carol = User::factory()->inHousehold(Household::factory()->create())->create();
        $this->assertSame([self::NO_COUNTER, ['Toutes']], $this->tabs($carol, '/transactions'));
        $this->assertSame([self::NO_COUNTER, ['Virements à confirmer']], $this->tabs($carol, '/virements'));

        // Confirmed, the transfer of Alice leaves her nothing to confirm, and its two lines nothing to categorise: 3 left.
        $this->actingAs($this->alice);
        $suspected->confirm();
        $this->assertSame([['Toutes', 'À catégoriser 3', 'Virements à confirmer', 'Charges fixes', 'Datées dans le futur'], ['Toutes']], $this->tabs($this->alice, '/transactions'));
        // Nothing of that moved what Bob reads.
        $this->assertSame([$withCounters(6, 1), ['Toutes']], $this->tabs($this->bob, '/transactions'));
    }

    public function test_each_filter_in_force_is_a_chip_that_is_taken_away_alone(): void
    {
        $groceries = $this->common('food.groceries');
        $page = $this->register($this->alice, [
            'q' => ' zorglub ', 'du' => '2026-03-01', 'au' => '2026-03-31', 'compte' => $this->courant->id, 'type' => 'expense',
            'categorie' => $groceries->id, 'min' => '10', 'max' => '1 000,5', 'fixe' => '1', 'exceptionnelle' => '1',
        ]);

        $this->assertSame([
            ['search', 'Recherche : zorglub'], ['period', 'Mars 2026'], ['account', 'Compte : Courant Alice'], ['type', 'Dépenses'],
            ['category', 'Catégorie : Alimentation › Courses'], ['min', "Montant ≥ 10,00\u{00A0}€"], ['max', "Montant ≤ 1\u{202F}000,50\u{00A0}€"],
            ['fixed', 'Charges fixes'], ['exceptional', 'Dépenses exceptionnelles'],
        ], $page->viewData('chips'));
        // Each is a button that says what it takes away; the search is no filter of the panel: eight are counted there.
        $page->assertSeeHtml('aria-label="Retirer le filtre : Catégorie : Alimentation › Courses"')
            ->assertSeeHtml('<span class="count">8<span class="sr"> en vigueur</span></span>');
        $this->assertSame(9, substr_count($page->html(), 'wire:click="clearFilter('));

        // One chip takes one filter away, and leaves the others.
        $page->call('clearFilter', 'type')->assertSet('type', '')->assertSet('category', $groceries->id)->assertSet('search', ' zorglub ')->assertSet('from', '2026-03-01');
        $this->assertSame(['search', 'period', 'account', 'category', 'min', 'max', 'fixed', 'exceptional'], array_column($page->viewData('chips'), 0));
        // The period is one filter: both of its bounds go together.
        $page->call('clearFilter', 'period')->assertSet('from', '')->assertSet('to', '')->assertSet('account', $this->courant->id);
        $page->call('clearFilter', 'search')->assertSet('search', '')->assertSet('min', '10');
        $this->assertSame(['account', 'category', 'min', 'max', 'fixed', 'exceptional'], array_column($page->viewData('chips'), 0));
        // « Tout effacer » takes them all away.
        $page->call('clearFilters')->assertSet('account', '')->assertSet('min', '')->assertSet('fixed', '');
        $this->assertSame([], $page->viewData('chips'));
        $page->assertDontSeeHtml('wire:click="clearFilter(')->assertDontSee('Filtres actifs');

        // Only a filter is taken away this way: nothing else of the page is reset by a name the browser makes up.
        foreach (['selected', 'entry', 'detailId', 'announced', 'nothing'] as $forged) {
            $this->register($this->alice)->call('clearFilter', $forged)->assertNotFound();
        }

        // Other ways a period is said, and a bound that is no date is no filter: it has no chip.
        $this->assertSame([['period', 'Du 01/03/2026 au 15/04/2026']], $this->register($this->alice, ['du' => '2026-03-01', 'au' => '2026-04-15'])->viewData('chips'));
        $this->assertSame([['period', 'Depuis le 02/03/2026']], $this->register($this->alice, ['du' => '2026-03-02'])->viewData('chips'));
        $this->assertSame([['period', 'Jusqu’au 31/03/2026']], $this->register($this->alice, ['au' => '2026-03-31'])->viewData('chips'));
        $this->assertSame([], $this->register($this->alice, ['du' => '2026-02-30', 'au' => 'demain'])->viewData('chips'));
        $this->assertSame([['category', 'À catégoriser'], ['future', 'Datées dans le futur']], $this->register($this->alice, ['categorie' => 'none', 'futur' => '1'])->viewData('chips'));
    }

    public function test_a_chip_never_names_an_account_or_a_category_its_reader_does_not_see(): void
    {
        $secret = $this->secret($this->bob, 'Projet secret de Bob');
        $unknown = '00000000-0000-4000-8000-000000000000';

        // The account and the category of somebody else read exactly as ones that do not exist.
        foreach ([[$this->bobCourant->id, $secret->id], [$unknown, $unknown]] as [$account, $category]) {
            $page = $this->register($this->alice, ['compte' => $account, 'categorie' => $category]);
            $this->assertSame([['account', 'Compte inconnu'], ['category', 'Catégorie inconnue']], $page->viewData('chips'));
            $page->assertDontSee('Courant Bob')->assertDontSee('Projet secret de Bob')->assertSee('Aucune opération ne correspond.');
        }
        // Several accounts, as a synthesis asks for them: those the reader sees are counted, never the others.
        $this->assertSame([['account', '2 comptes']], $this->register($this->alice, ['compte' => implode(',', [$this->courant->id, $this->joint->id, $this->bobCourant->id])])->viewData('chips'));
        // Their owner reads their names.
        $this->assertSame([['account', 'Compte : Courant Bob'], ['category', 'Catégorie : Projet secret de Bob']], $this->register($this->bob, ['compte' => $this->bobCourant->id, 'categorie' => $secret->id])->viewData('chips'));
    }

    public function test_the_months_are_gone_through_one_by_one(): void
    {
        $this->line($this->alice, $this->courant, -100, 'Opération de mai', '2026-05-31');
        $this->line($this->alice, $this->courant, -200, 'Opération de juin', '2026-06-01');
        $this->line($this->alice, $this->courant, -300, 'Opération de février', '2026-02-28');

        // Without a period, every date is listed, and the month offered is the current one: June 2026.
        $page = $this->register($this->alice)->assertSee('Toutes les dates')->assertSeeHtml('aria-label="Afficher le mois : Juin 2026"');
        $this->assertSame(['Opération de février', 'Opération de juin', 'Opération de mai'], $this->labels($page));
        $page->call('showMonth')->assertSet('from', '2026-06-01')->assertSet('to', '2026-06-30')->assertSeeHtml('<strong>Juin 2026</strong>')->assertDontSee('Toutes les dates');
        $this->assertSame(['Opération de juin'], $this->labels($page));
        // From a whole month: the one before, the one after — whatever number the browser sends, one month at a time.
        $page->call('showMonth', -1)->assertSet('from', '2026-05-01')->assertSet('to', '2026-05-31');
        $this->assertSame(['Opération de mai'], $this->labels($page));
        $page->call('showMonth', -40)->assertSet('from', '2026-04-01')->assertSet('to', '2026-04-30');
        $this->assertSame([], $this->labels($page));
        $page->call('showMonth', 1)->call('showMonth', 12)->assertSet('from', '2026-06-01')->assertSet('to', '2026-06-30');

        // February is a whole month from its first to its last day, 28 in 2026: March comes next, January before.
        $this->register($this->alice, ['du' => '2026-02-01', 'au' => '2026-02-28'])->assertSeeHtml('<strong>Février 2026</strong>')
            ->call('showMonth', 1)->assertSet('from', '2026-03-01')->assertSet('to', '2026-03-31')
            ->call('showMonth', -1)->call('showMonth', -1)->assertSet('from', '2026-01-01')->assertSet('to', '2026-01-31');
        // A period that is no whole month says its bounds, and offers the month it starts in.
        $this->register($this->alice, ['du' => '2026-01-31', 'au' => '2026-03-02'])->assertSee('Du 31/01/2026 au 02/03/2026')->assertSeeHtml('aria-label="Afficher le mois : Janvier 2026"')
            ->call('showMonth', 1)->assertSet('from', '2026-01-01')->assertSet('to', '2026-01-31');
    }

    public function test_the_search_finds_a_line_by_its_label_or_by_its_amount(): void
    {
        $this->line($this->alice, $this->courant, -4590, 'Courses du marché');
        $this->line($this->alice, $this->livret, 4590, 'Remboursement Zorglub');
        $this->line($this->alice, $this->courant, -4591, 'Presque le même montant');
        $this->line($this->alice, $this->courant, -1200, 'Facture 45,90 de mars');
        $this->line($this->alice, $this->joint, -4590, 'Même montant sur le compte joint');
        $this->line($this->alice, $this->courant, -459000, 'Cent fois plus');
        $this->line($this->bob, $this->bobCourant, -4590, 'Secret de Bob');

        // An amount finds the lines of exactly that amount, whichever way the money goes — and the labels that hold the text.
        $found = ['Courses du marché', 'Facture 45,90 de mars', 'Même montant sur le compte joint', 'Remboursement Zorglub'];
        $page = $this->register($this->alice, ['q' => '45,90'])->assertSee('4 opérations')->assertDontSee('Secret de Bob')->assertDontSee('Presque le même montant');
        $this->assertSame($found, $this->labels($page));
        $this->assertSame([['search', 'Recherche : 45,90']], $page->viewData('chips'));
        // Written another way, the same amount: with a dot, without its last zero, with a sign. The label that holds « 45,90 » holds none of these.
        foreach (['45.90', '45,9', '-45,90', ' 45,90 '] as $typed) {
            $this->assertSame(['Courses du marché', 'Même montant sur le compte joint', 'Remboursement Zorglub'], array_values(array_diff($this->labels($this->register($this->alice, ['q' => $typed])), ['Facture 45,90 de mars'])), $typed);
        }
        $this->assertSame(['Courses du marché', 'Même montant sur le compte joint', 'Remboursement Zorglub'], $this->labels($this->register($this->alice, ['q' => '45.9'])));
        $this->assertSame(['Cent fois plus'], $this->labels($this->register($this->alice, ['q' => '4 590'])));
        // A text that is no amount is looked for in the labels alone, as before.
        $this->assertSame(['Courses du marché'], $this->labels($this->register($this->alice, ['q' => 'MARCHÉ'])));
        $this->assertSame([], $this->labels($this->register($this->alice, ['q' => '45,905'])));
        $this->assertSame([], $this->labels($this->register($this->alice, ['q' => '45,90 euros'])));
        // With the other filters, not instead of them.
        $this->assertSame(['Même montant sur le compte joint'], $this->labels($this->register($this->alice, ['q' => '45,90', 'compte' => $this->joint->id])));
        $this->assertSame(['Remboursement Zorglub'], $this->labels($this->register($this->alice, ['q' => '45,90', 'min' => '45,90', 'compte' => $this->livret->id])));

        // Nobody finds by its amount a line they do not see: Bob finds his and the joint one, Alice never his.
        $this->assertSame(['Même montant sur le compte joint', 'Secret de Bob'], $this->labels($this->register($this->bob, ['q' => '45,90'])));
        $this->assertSame([], $this->labels($this->register($this->alice, ['q' => '45,90', 'compte' => $this->bobCourant->id])));

        // The export of the register reads the search the same way: the same four lines, and no other.
        $file = $this->actingAs($this->alice)->post(route('exports.transactions'), ['format' => 'csv', 'q' => '45,90'])->assertOk()->streamedContent();
        foreach ($found as $label) {
            $this->assertStringContainsString($label, $file);
        }
        foreach (['Presque le même montant', 'Cent fois plus', 'Secret de Bob'] as $label) {
            $this->assertStringNotContainsString($label, $file);
        }
    }

    public function test_the_detail_of_a_line_says_its_whole_label_and_where_it_comes_from(): void
    {
        $long = 'PRLV SEPA SOCIETE EXEMPLE DES EAUX ET DE L ASSAINISSEMENT REF 2026 02 0001234 MANDAT ZORGLUB 77';
        $typed = $this->line($this->alice, $this->courant, -70000, $long, '2026-02-02');
        $shop = $this->line($this->alice, $this->courant, -2350, 'CARTE 02/02/26 CARREFOUR CITY', '2026-02-03');
        // A statement of two lines: the first is met again — same day, same amount —, the second is new.
        $this->import($this->alice, $this->courant, 'releve-fevrier.csv');
        $coffee = Transaction::query()->where('label', 'CB CAFE IMPORT')->sole();
        $this->assertSame(3, DB::table('transactions')->count());

        // A row says nothing of it: the detail is asked for, one line at a time.
        $page = $this->register($this->alice)->assertDontSee('Libellé en entier')->assertDontSee('Origine');
        $this->assertSame(3, substr_count($page->html(), 'aria-expanded="false"'));

        $this->inOrder($page->call('toggleDetail', $typed->id)->assertSet('detailId', $typed->id), [
            'Libellé en entier', $long, 'Date', '02/02/2026', 'Compte', 'Courant Alice', 'Nature', 'Dépense', 'Origine',
            'Saisie dans l\'application, sans fichier importé.',
            'Retrouvée dans un relevé importé le 15/06/2026, fichier « releve-fevrier.csv », libellé de la banque : « PRLV LOYER IMPORT ».',
            'Modifier', 'Supprimer', 'Fermer',
        ]);
        $this->assertSame([1, 2], [substr_count($page->html(), 'aria-expanded="true"'), substr_count($page->html(), 'aria-expanded="false"')]);

        // The line the import created says so; the label of the bank is said only where it differs from the label of the line.
        $page->call('toggleDetail', $coffee->id)->assertSet('detailId', $coffee->id)
            ->assertSee('Importée le 15/06/2026, fichier « releve-fevrier.csv ».')
            ->assertDontSee('Saisie dans l\'application')->assertDontSee('libellé de la banque')->assertDontSee('Retrouvée dans un relevé');
        $this->assertSame(1, substr_count($page->html(), 'Libellé en entier'));
        $coffee->label = 'Café du coin';
        $coffee->save();
        $page->call('$refresh')->assertSee('Importée le 15/06/2026, fichier « releve-fevrier.csv », libellé de la banque : « CB CAFE IMPORT ».');

        // The category of a line and where it comes from: here the dictionary, then a choice made in the detail.
        $this->inOrder($page->call('toggleDetail', $shop->id), ['Libellé en entier', 'Catégorie', 'auto, dictionnaire', 'Origine', 'Saisie dans l\'application, sans fichier importé.'])
            ->assertSeeHtml('<span class="hint">auto, dictionnaire</span>')->assertDontSee('fichier «');
        $page->call('categorise', $shop->id, $this->common('food.restaurants')->id)->assertHasNoErrors()->assertSet('detailId', $shop->id)->assertSee('choisie');
        $this->assertSame(['Restaurants et cafés', 'manual'], $this->stored($shop));
        // Asked again, the detail closes.
        $page->call('toggleDetail', $shop->id)->assertSet('detailId', null)->assertDontSee('Libellé en entier');

        // An import that was cancelled is no origin any more: the line it met reads as typed in the application alone.
        $this->actingAs($this->alice);
        Import::query()->sole()->cancel();
        $this->register($this->alice)->call('toggleDetail', $typed->id)->assertSee('Saisie dans l\'application, sans fichier importé.')
            ->assertDontSee('releve-fevrier.csv')->assertDontSee('PRLV LOYER IMPORT');
    }

    public function test_nobody_reads_the_detail_or_the_origin_of_a_line_they_do_not_see(): void
    {
        $this->import($this->alice, $this->courant, 'releve-prive-alice.csv');
        $this->import($this->alice, $this->joint, 'releve-joint.csv');
        $private = Transaction::query()->where('account_id', $this->courant->id)->where('label', 'CB CAFE IMPORT')->sole();
        $shared = Transaction::query()->where('account_id', $this->joint->id)->where('label', 'CB CAFE IMPORT')->sole();

        // A line of the joint account: Bob reads its detail, the file it comes from included — he sees that import.
        $this->register($this->bob)->call('toggleDetail', $shared->id)->assertSee('Importée le 15/06/2026, fichier « releve-joint.csv ».')
            ->assertDontSee('releve-prive-alice.csv');
        // A line of the private account of Alice: « not found », as for a line that does not exist.
        $this->register($this->bob)->call('toggleDetail', $private->id)->assertNotFound();
        $this->register($this->bob)->call('toggleDetail', '00000000-0000-4000-8000-000000000000')->assertNotFound();
        $this->register($this->bob)->call('toggleDetail', 'not-an-identifier')->assertNotFound();
        // Its identifier put in the state of the page by the browser shows nothing: no detail, no origin, no name of a file.
        $forged = $this->register($this->bob)->set('detailId', $private->id);
        $this->assertSame([null, []], [$forged->viewData('detail'), $forged->viewData('origin')]);
        $forged->assertDontSee('Libellé en entier')->assertDontSee('Origine')->assertDontSee('releve-prive-alice.csv')->assertDontSee('Courant Alice');
        $this->assertSame(0, substr_count($forged->html(), 'aria-expanded="true"'));

        // Alice reads both.
        $this->register($this->alice)->call('toggleDetail', $private->id)->assertSee('Importée le 15/06/2026, fichier « releve-prive-alice.csv ».')
            ->call('toggleDetail', $shared->id)->assertSee('Importée le 15/06/2026, fichier « releve-joint.csv ».')->assertDontSee('releve-prive-alice.csv');
    }

    public function test_the_entry_form_is_folded_away_and_starts_on_the_usual_account(): void
    {
        // Folded: a button of the head of the page opens it; the address « saisir=1 » — the « + » of the bottom bar — too.
        $page = $this->register($this->alice)->assertDontSeeHtml('id="saisie"')->assertSeeHtml('wire:click="$set(\'entering\', \'1\')"')->assertDontSee('Nouvelle opération');
        $page->set('entering', '1')->assertSeeHtml('id="saisie"')->assertSee('Nouvelle opération')->assertSee('Catégorie (facultative)')
            // Open, it offers to close and no longer to open.
            ->assertDontSeeHtml('wire:click="$set(\'entering\', \'1\')"')->assertSeeHtml('wire:click="$set(\'entering\', \'\')"');
        $page->set('entering', '')->assertDontSeeHtml('id="saisie"');
        // Several accounts in service and nothing entered yet: no account is guessed.
        $this->register($this->alice, ['saisir' => '1'])->assertSeeHtml('id="saisie"')->assertSet('entry.account', '')->assertSet('entry.on', '2026-06-15');

        // The account of the filter, when there is one.
        $this->register($this->alice, ['saisir' => '1', 'compte' => $this->livret->id])->assertSet('entry.account', $this->livret->id);
        // The account of the last entry of the session, afterwards: the form stays open, ready for the next line.
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->joint->id)->set('entry.amount', '12,50')->set('entry.label', 'Pain')
            ->call('add')->assertHasNoErrors()->assertSee('Dépense enregistrée sur « Compte joint ».')
            ->assertSet('entering', '1')->assertSet('entry.account', $this->joint->id)->assertSet('entry.amount', '')->assertSet('entry.label', '')->assertSet('entry.category', '');
        $this->register($this->alice, ['saisir' => '1'])->assertSet('entry.account', $this->joint->id);
        // Never an account that left service since, nor one of somebody else that the session would name.
        session(['register.account' => $this->bobCourant->id]);
        $this->register($this->alice, ['saisir' => '1'])->assertSet('entry.account', '');
        $this->joint->forceFill(['archived_at' => now()])->save();
        session(['register.account' => $this->joint->id]);
        $this->register($this->alice, ['saisir' => '1'])->assertSet('entry.account', '');

        // The only account in service of a person is the usual one.
        $this->register($this->bob->refresh(), ['saisir' => '1'])->assertSet('entry.account', '');
        $this->bobLivret->forceFill(['archived_at' => now()])->save();
        session()->forget('register.account');
        $this->register($this->bob, ['saisir' => '1'])->assertSet('entry.account', $this->bobCourant->id);
    }

    public function test_a_category_chosen_at_entry_is_a_choice_made_by_hand_announced_before_it_is_made(): void
    {
        $groceries = $this->common('food.groceries');
        // Lines of the label that nobody classified. By R-18, a choice made on a private account of Alice teaches her
        // private accounts alone, for money going the same way: the first two follow, and no other.
        $sameAccount = $this->line($this->alice, $this->courant, -1000, 'Zorglub Exemple');
        $otherPrivate = $this->line($this->alice, $this->livret, -2000, 'Zorglub Exemple');
        $onJoint = $this->line($this->alice, $this->joint, -3000, 'Zorglub Exemple');
        $received = $this->line($this->alice, $this->courant, 500, 'Zorglub Exemple');
        $ofBob = $this->line($this->bob, $this->bobCourant, -900, 'Zorglub Exemple');
        $before = $this->written();

        // Without a category the form says what happens; with one, what the choice is — and how many lines follow
        // as soon as the entry is whole.
        $page = $this->register($this->alice, ['saisir' => '1'])
            ->assertSee('Sans catégorie choisie, l\'opération est classée automatiquement d\'après son libellé, quand c\'est possible.', false)
            ->set('entry.account', $this->courant->id)->set('entry.category', $groceries->id)
            ->assertSee('Une catégorie choisie ici est un choix fait à la main')
            ->assertSee('Leur nombre s\'affiche ici dès que le compte, le montant et le libellé sont saisis.', false)->assertDontSee('la suivront')
            ->set('entry.amount', '8,40')->set('entry.label', 'Zorglub Exemple')
            ->assertSeeHtml('<strong>2 autre(s) opération(s) la suivront.</strong>')->assertDontSee('Leur nombre s\'affiche ici', false);
        // Saying it wrote nothing: not a line, not a category, not a version.
        $this->assertSame($before, $this->written());

        $page->call('add')->assertHasNoErrors()
            ->assertSee('Dépense enregistrée sur « Courant Alice », classée en « Alimentation › Courses ». 2 autre(s) opération(s) de même libellé ont suivi.')
            ->assertSet('entry.category', '')->assertSet('entry.label', '');
        $entered = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('amount_cents', -840)->sole();
        $this->assertSame(['Courses', 'manual'], $this->stored($entered));
        $this->assertSame([['Courses', 'learned'], ['Courses', 'learned']], [$this->stored($sameAccount), $this->stored($otherPrivate)]);
        // Neither the joint account, nor money received, nor — whatever the rules — the line of Bob, which Alice does not see.
        $this->assertSame([[null, null], [null, null], [null, null]], [$this->stored($onJoint), $this->stored($received), $this->stored($ofBob)]);

        // Entered on the joint account, the same choice teaches the joint account: its line follows, and it alone —
        // the two private lines of Alice already follow, and the line of Bob is not hers to write nor to count.
        $page->set('entry.account', $this->joint->id)->set('entry.category', $groceries->id)->set('entry.amount', '3')->set('entry.label', 'Zorglub Exemple')
            ->assertSeeHtml('<strong>1 autre(s) opération(s) la suivront.</strong>')
            ->call('add')->assertHasNoErrors()
            ->assertSee('Dépense enregistrée sur « Compte joint », classée en « Alimentation › Courses ». 1 autre(s) opération(s) de même libellé ont suivi.');
        $this->assertSame([['Courses', 'learned'], [null, null], [null, null]], [$this->stored($onJoint), $this->stored($received), $this->stored($ofBob)]);

        // A label nobody else carries: nothing follows, and the form says so before and after.
        $page->set('entry.account', $this->courant->id)->set('entry.category', $groceries->id)->set('entry.amount', '5')->set('entry.label', 'Krapotin Unique')
            ->assertSeeHtml('<strong>Aucune autre opération ne la suivra.</strong>')
            ->call('add')->assertHasNoErrors()->assertSee('Dépense enregistrée sur « Courant Alice », classée en « Alimentation › Courses ».')->assertDontSee('ont suivi');
        // Money received takes a category the same way, and the form says « revenu ».
        $page->set('entry.type', 'income')->set('entry.category', $this->common('work.salary')->id)->set('entry.amount', '1 500')->set('entry.label', 'Salaire Exemple')
            ->assertSeeHtml('<strong>Aucune autre opération ne la suivra.</strong>')
            ->call('add')->assertHasNoErrors()->assertSee('Revenu enregistré sur « Courant Alice », classé en « Revenus d\'activité › Salaire ».');
        $this->assertSame(['Salaire', 'manual'], $this->stored(Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('amount_cents', 150000)->sole()));
        // Without a category, nothing changed: the rules classify the line, or leave it.
        $page->set('entry.type', 'expense')->set('entry.amount', '23,50')->set('entry.label', 'CARTE 02/06/26 CARREFOUR CITY')
            ->assertSee('Sans catégorie choisie')->call('add')->assertHasNoErrors()->assertSee('Dépense enregistrée sur « Courant Alice ».');
        $this->assertSame(['Courses', 'dictionary'], $this->stored(Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('amount_cents', -2350)->sole()));
        // A transfer takes none: the field is not offered, and one left in the state of the page is not read.
        $page->set('entry.type', 'transfer')->assertDontSee('Catégorie (facultative)')->assertDontSeeHtml('id="entry-category-note"')
            ->set('entry.category', $groceries->id)->set('entry.to', $this->livret->id)->set('entry.amount', '40')->set('entry.label', 'Épargne')
            ->call('add')->assertHasNoErrors()->assertSee('Virement de « Courant Alice » vers « Livret Alice » enregistré.');
        $this->assertSame([[null, null], [null, null]], Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('label', 'Épargne')->get()->map(fn (Transaction $line) => $this->stored($line))->all());
    }

    public function test_the_number_of_lines_that_follow_is_never_other_than_the_one_announced(): void
    {
        $groceries = $this->common('food.groceries');
        $this->line($this->alice, $this->courant, -1000, 'Zorglub Exemple');
        $this->line($this->alice, $this->livret, -2000, 'Zorglub Exemple');
        $this->line($this->alice, $this->courant, -100, 'Krapotin Exemple');
        $this->line($this->alice, $this->livret, -200, 'Krapotin Exemple');

        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.category', $groceries->id)
            ->set('entry.amount', '8,40')->set('entry.label', 'Zorglub Exemple')->assertSeeHtml('<strong>2 autre(s) opération(s) la suivront.</strong>');
        // A third line of the label arrives meanwhile — another window, another member: three would follow, two were said.
        $late = $this->line($this->alice, $this->courant, -3000, 'Zorglub Exemple');
        $before = $this->written();
        $page->call('add')->assertHasErrors('entry.category')
            ->assertSee('3 autre(s) opération(s) de même libellé suivront cette catégorie. Validez de nouveau pour l’enregistrer.')
            ->assertSeeHtml('<strong>3 autre(s) opération(s) la suivront.</strong>')
            ->assertSet('entry.label', 'Zorglub Exemple')->assertSet('entry.amount', '8,40')->assertSet('entry.category', $groceries->id);
        // Refused, the entry wrote nothing; validated again, it is done as it was said.
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors()->assertSee('3 autre(s) opération(s) de même libellé ont suivi.');
        $this->assertSame(['Courses', 'learned'], $this->stored($late));

        // The same number said for another label is not this one said: a label typed and validated in one go — the
        // form had announced two lines for « Zorglub Exemple » — is announced first, then recorded.
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->livret->id)->set('entry.category', $groceries->id)
            ->set('entry.amount', '1')->set('entry.label', 'Zorglub Autre');
        $this->line($this->alice, $this->courant, -10, 'Zorglub Autre');
        $this->line($this->alice, $this->courant, -20, 'Zorglub Autre');
        $page->call('$refresh')->assertSeeHtml('<strong>2 autre(s) opération(s) la suivront.</strong>');
        $before = $this->written();
        $page->update(calls: [['method' => 'add', 'params' => [], 'path' => '']], updates: ['entry.label' => 'Krapotin Exemple']);
        $page->assertHasErrors('entry.category')->assertSee('2 autre(s) opération(s) de même libellé suivront cette catégorie. Validez de nouveau pour l’enregistrer.');
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors()->assertSee('Dépense enregistrée sur « Livret Alice », classée en « Alimentation › Courses ». 2 autre(s) opération(s) de même libellé ont suivi.');
        $this->assertSame(1, DB::table('transactions')->where('label', 'Krapotin Exemple')->where('category_source', 'manual')->count());
        $this->assertSame(2, DB::table('transactions')->where('label', 'Krapotin Exemple')->where('category_source', 'learned')->count());
        // The lines of « Zorglub Autre » were announced, never chosen: they are as they were.
        $this->assertSame(0, DB::table('transactions')->where('label', 'Zorglub Autre')->whereNotNull('category_id')->count());
    }

    public function test_a_category_the_account_cannot_take_is_refused_and_nothing_is_written(): void
    {
        $secret = $this->secret($this->alice, 'Projet secret');
        $ofBob = $this->secret($this->bob, 'Projet de Bob');
        $this->line($this->alice, $this->joint, -1000, 'Zorglub Exemple');
        $before = $this->written();

        // A private category is offered for a private account, not for the joint one — where every member reads the line (R-17).
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->assertSee('Projet secret (privée)')->assertDontSee('Projet de Bob');
        $page->set('entry.account', $this->joint->id)->assertDontSee('Projet secret (privée)');
        // Sent all the same, it is refused beside its field: no line, no follower, and nothing announced.
        $page->set('entry.category', $secret->id)->set('entry.amount', '10')->set('entry.label', 'Zorglub Exemple')
            ->assertSee('Leur nombre s\'affiche ici', false)->assertDontSee('la suivront')
            ->call('add')->assertHasErrors('entry.category');
        $this->assertSame($before, $this->written());
        // Changing the account takes back a category chosen for the one before.
        $page->set('entry.account', $this->courant->id)->set('entry.category', $secret->id)->assertSet('entry.category', $secret->id)
            ->set('entry.account', $this->joint->id)->assertSet('entry.category', '')->assertSee('Sans catégorie choisie');

        // The category of somebody else, one that does not exist, one that left service: « not found », and nothing written.
        $archived = $this->common('food.restaurants');
        $archived->forceFill(['archived_at' => now()])->save();
        foreach ([$ofBob->id, '00000000-0000-4000-8000-000000000000', 'not-an-identifier', $archived->id] as $forged) {
            $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.amount', '10')->set('entry.label', 'Zorglub Exemple')
                ->set('entry.category', $forged)->assertDontSee('la suivront')->call('add')->assertNotFound();
        }
        $this->assertSame($before, array_replace($this->written(), [0 => $before[0]]));
        $this->assertSame(1, DB::table('transactions')->count());

        // Nobody enters a line on an account they do not see, with a category or without.
        $this->register($this->bob, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.category', $this->common('food.groceries')->id)
            ->set('entry.amount', '10')->set('entry.label', 'Zorglub Exemple')->assertDontSee('la suivront')->call('add')->assertHasErrors('entry.account');
        $this->assertSame(1, DB::table('transactions')->count());
    }

    public function test_the_bar_of_the_selection_comes_with_the_ticked_lines(): void
    {
        $first = $this->line($this->alice, $this->courant, -1000, 'Zorglub un');
        $second = $this->line($this->alice, $this->courant, -2000, 'Zorglub deux');
        $ofBob = $this->line($this->bob, $this->bobCourant, -900, 'Secret de Bob');

        // Nothing ticked: no bar. The tick boxes of a narrow screen are folded away until asked for.
        $page = $this->register($this->alice)->assertDontSee('Actions sur la sélection')->assertDontSee('sélectionnée(s)')->assertDontSeeHtml('id="bulk-category"')
            ->assertSeeHtml('aria-label="Sélectionner des opérations"')->assertDontSeeHtml('>Tout cocher</button>')->assertSeeHtml('class="labelled register"');
        $page->set('selecting', true)->assertSeeHtml('class="labelled register selecting"')->assertSeeHtml('>Tout cocher</button>')->assertSeeHtml('>Annuler la sélection</button>');

        // One line, then two: the bar counts them and offers what is done with them.
        $page->set('selected', [$first->id])->assertSeeHtml('aria-label="Actions sur la sélection"')->assertSee('1 sélectionnée(s)')
            ->assertSeeHtml('id="bulk-category"')->assertSee('Catégoriser')->assertSee('Autres actions')->assertSee('Marquer charges fixes')->assertSee('Exporter les opérations cochées');
        $page->call('tickPage')->assertSee('2 sélectionnée(s)')->assertSeeHtml('name="ids" value="'.implode(',', $page->get('selected')).'"');
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $page->get('selected'));
        $this->assertNotContains($ofBob->id, $page->get('selected'));

        // Cancelled, nothing is ticked, the bar leaves and the tick boxes fold away again.
        $page->call('cancelSelection')->assertSet('selected', [])->assertSet('selecting', false)->assertDontSee('sélectionnée(s)')->assertDontSee('Exporter les opérations cochées');
        // Acting on the selection empties it: the bar leaves with it.
        $page->set('selected', [$first->id, $second->id])->set('bulkCategory', $this->common('food.groceries')->id)->call('categoriseSelected')->assertHasNoErrors()
            ->assertSet('selected', [])->assertDontSee('sélectionnée(s)');
        $this->assertSame([['Courses', 'manual'], ['Courses', 'manual']], [$this->stored($first), $this->stored($second)]);
    }

    public function test_a_row_is_one_line_with_three_things_to_act_on_and_keeps_what_the_rules_require(): void
    {
        $plain = $this->line($this->alice, $this->courant, -1000, 'Zorglub un');
        $future = $this->line($this->alice, $this->courant, -2000, 'Zorglub à venir', '2026-06-15');
        DB::table('transactions')->where('id', $future->id)->update(['booked_on' => '2026-07-01']);
        $refund = $this->line($this->alice, $this->courant, 700, 'Zorglub remboursé');
        $refund->categorise($this->common('food.groceries'));

        libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$this->actingAs($this->alice)->get('/transactions')->assertOk()->getContent());
        libxml_clear_errors();
        $page = new DOMXPath($document);
        $rows = $page->query('//table[contains(@class, "register")]/tbody/tr');
        $this->assertNotFalse($rows);
        $this->assertSame(3, $rows->length);
        foreach ($rows as $row) {
            // The tick box, the category and the detail: nothing else is acted on from a row.
            $this->assertSame(3, $page->query('.//a | .//button | .//input | .//select', $row)->length);
            $this->assertSame(7, $page->query('./td', $row)->length);
        }

        $register = $this->register($this->alice);
        // The count of the lines found is at the head of the list; no total of their amounts is (AD-030, Q3).
        $register->assertSeeHtml('<p class="found" role="status">3 opérations</p>')->assertDontSee('Total');
        // What the sign of the amount does not say stays on the row: an expense given back, a line not counted yet (AD-022).
        $register->assertSeeHtml('<span class="badge">Remboursement</span>')
            ->assertSee('datée dans le futur · non comptée avant le 01/07/2026');
        $this->assertSame(1, substr_count($register->html(), '>Remboursement</span>'));
        $this->assertSame(1, substr_count($register->html(), 'datée dans le futur · non comptée avant le'));
        // One line found is said in the singular.
        $this->register($this->alice, ['q' => 'remboursé'])->assertSeeHtml('<p class="found" role="status">1 opération</p>');
        $this->assertNotNull($plain->id);
    }
}
