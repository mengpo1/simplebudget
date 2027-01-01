<?php

namespace Tests\Feature\Transactions;

use App\Enums\CategoryKind;
use App\Enums\TransactionNature;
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
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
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

    /**
     * A person classifies a line whose choice changes other lines of its label: the register writes nothing before
     * it has told what the choice does, then makes it as told.
     */
    private function classify(User $user, Transaction $line, Category $category, string $told): Testable
    {
        $before = $this->written();
        $page = $this->register($user)->call('categorise', $line->id, $category->id)->assertHasErrors('register')
            ->assertSee("1 opération(s) seront classée(s) en « {$category->path()} ». {$told} Validez de nouveau pour l’enregistrer.");
        $this->assertSame($before, $this->written());

        return $page->call('categorise', $line->id, $category->id)->assertHasNoErrors();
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
     * Two choices made by hand on the current account of Alice, each for money going one way (R-18): money spent
     * under « Krapotin Exemple » classified as income, money received under « Zorglub Exemple » classified as an
     * expense — a refund (R-19).
     */
    private function teachBothWays(): void
    {
        $spent = $this->line($this->alice, $this->courant, -1000, 'Krapotin Exemple');
        $spent->categorise($this->common('work.salary'));
        $received = $this->line($this->alice, $this->courant, 700, 'Zorglub Exemple');
        $received->categorise($this->common('food.groceries'));
        $this->assertSame([['Salaire', 'manual'], ['Courses', 'manual']], [$this->stored($spent), $this->stored($received)]);
    }

    /**
     * Alice enters a line on her current account and leaves its category to the rules. Nothing is said beforehand of
     * how it will count, and nothing is asked: it is validated once (DESIGN.md §4.2). It writes its own line, and
     * changes no other.
     *
     * @return array{0: Testable, 1: array{0: int, 1: ?string, 2: ?string, 3: TransactionNature}} the answer of the page, and the line as the database keeps it — its amount in whole cents with its sign, its category and the provenance of it — with how it counts for Alice (R-19)
     */
    private function leftToTheRules(string $type, string $amount, string $label): array
    {
        $before = $this->written()[0];
        $known = array_column($before, 'id');
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.type', $type)->set('entry.amount', $amount)->set('entry.label', $label)
            ->assertSet('entry.category', '')->assertDontSee('Sous une catégorie de')
            ->call('add')->assertHasNoErrors();
        $this->assertSame($before, array_values(array_filter($this->written()[0], fn (array $row) => in_array($row['id'], $known, true))));
        $row = DB::table('transactions')->whereNotIn('id', $known)->sole();
        $line = Transaction::query()->withNature()->findOrFail($row->id);

        return [$page, [$row->amount_cents, ...$this->stored($line), $line->nature()]];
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
        // A line dated after today is kept and counted nowhere before its day (AD-022), a removed line is no longer in
        // the register: neither is to categorise, for the counter as for the list.
        $future = $this->line($this->alice, $this->courant, -100, 'Zorglub à venir');
        DB::table('transactions')->where('id', $future->id)->update(['booked_on' => '2026-07-01']);
        $this->register($this->alice)->call('remove', $this->line($this->alice, $this->courant, -200, 'Zorglub supprimé')->id)->assertHasNoErrors();
        $this->assertSame([$withCounters(5, 1), ['Toutes']], $this->tabs($this->alice, '/transactions'));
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

        // A transfer Bob suspects between the joint account and an account of his own is his to confirm, not Alice's: she
        // sees one of its two lines — one more to categorise for her, two for him — and is asked nothing, on either page.
        Transfer::link($this->line($this->bob, $this->joint, -900, 'Vers le compte de Bob'), $this->line($this->bob, $this->bobCourant, 900, 'Depuis le compte joint'), false);
        $forAlice = ['Toutes', 'À catégoriser 4', 'Virements à confirmer', 'Charges fixes', 'Datées dans le futur'];
        $this->assertSame([$forAlice, ['Toutes']], $this->tabs($this->alice, '/transactions'));
        $this->assertSame([$forAlice, ['Virements à confirmer']], $this->tabs($this->alice, '/virements'));
        $this->assertSame([$withCounters(8, 2), ['Toutes']], $this->tabs($this->bob, '/transactions'));
        $this->assertSame([0, 2], array_map(fn (User $reader) => Livewire::actingAs($reader)->test(Transfers::class)->viewData('suspected')->count(), [$this->alice, $this->bob]));

        // A transfer somebody declared and of which they see no line any more — as after a change of household, here
        // written as such in the database — asks them nothing either: the page does not list it, the tab does not count it.
        $unseen = Transfer::link($this->line($this->bob, $this->bobCourant, -300, 'Krapotin parti'), $this->line($this->bob, $this->bobLivret, 300, 'Krapotin parti'), false);
        DB::table('transfers')->where('id', $unseen->id)->update(['created_by' => $this->alice->id]);
        $this->assertSame([$forAlice, ['Virements à confirmer']], $this->tabs($this->alice, '/virements'));
        $this->assertSame(0, Livewire::actingAs($this->alice)->test(Transfers::class)->viewData('suspected')->count());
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
        // A bound that is no amount filters nothing — the two lines are found —, and its chip says so; it is taken away like any other.
        $this->line($this->alice, $this->courant, -100, 'Zorglub un');
        $this->line($this->alice, $this->courant, -90000, 'Zorglub deux');
        $page = $this->register($this->alice, ['min' => 'abc', 'max' => '500']);
        $this->assertSame([[['min', 'Montant ≥ « abc » (illisible, ignoré)'], ['max', "Montant ≤ 500,00\u{00A0}€"]], ['Zorglub un']], [$page->viewData('chips'), $this->labels($page)]);
        $page->call('clearFilter', 'max');
        $this->assertSame([[['min', 'Montant ≥ « abc » (illisible, ignoré)']], ['Zorglub deux', 'Zorglub un']], [$page->viewData('chips'), $this->labels($page)]);
        $this->assertSame([], $page->call('clearFilter', 'min')->viewData('chips'));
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
        $this->line($this->alice, $this->courant, -100000, 'Mille euros');
        $this->line($this->alice, $this->courant, -100, 'Un euro');
        $this->line($this->alice, $this->courant, 0, 'Montant nul');

        // An amount finds the lines of exactly that amount, whichever way the money goes — and the labels that hold the text.
        $found = ['Courses du marché', 'Facture 45,90 de mars', 'Même montant sur le compte joint', 'Remboursement Zorglub'];
        $page = $this->register($this->alice, ['q' => '45,90'])->assertSee('4 opérations')->assertDontSee('Secret de Bob')->assertDontSee('Presque le même montant');
        $this->assertSame($found, $this->labels($page));
        $this->assertSame([['search', 'Recherche : 45,90']], $page->viewData('chips'));
        // Written another way, the same amount. With a dot or with a sign, no label holds the text; without its last
        // zero or between spaces, the label that holds « 45,90 » holds it too.
        $ofThatAmount = ['Courses du marché', 'Même montant sur le compte joint', 'Remboursement Zorglub'];
        foreach (['45.90' => $ofThatAmount, '-45,90' => $ofThatAmount, '45,9' => $found, ' 45,90 ' => $found] as $typed => $expected) {
            $this->assertSame($expected, $this->labels($this->register($this->alice, ['q' => $typed])), $typed);
        }
        $this->assertSame(['Courses du marché', 'Même montant sur le compte joint', 'Remboursement Zorglub'], $this->labels($this->register($this->alice, ['q' => '45.9'])));
        $this->assertSame(['Cent fois plus'], $this->labels($this->register($this->alice, ['q' => '4 590'])));
        // Copied from the screen, an amount comes with its « € » and its narrow spaces: it is still one.
        // The label is looked for with the text as typed: « 45,90 € » is in none. A « € » alone is no amount.
        foreach (["45,90\u{a0}€", '45,90 €', '45,90€'] as $typed) {
            $this->assertSame($ofThatAmount, $this->labels($this->register($this->alice, ['q' => $typed])), $typed);
        }
        $this->assertSame([], $this->labels($this->register($this->alice, ['q' => '€'])));
        $this->assertSame(['Cent fois plus'], $this->labels($this->register($this->alice, ['q' => "-4\u{202f}590,00\u{a0}€"])));
        $this->assertSame(['Mille euros'], $this->labels($this->register($this->alice, ['q' => '1000'])));
        // Zero is an amount: the line of nil amount, and no other — no label here holds a « 0 » alone.
        $this->assertSame(['Montant nul'], $this->labels($this->register($this->alice, ['q' => '0,00'])));
        // The address gives a text, never a number: « 1e3 » is no thousand euros, « true » no euro, and « 45.90 » keeps its zero.
        foreach (['1e3', 'true', '1E3', '0x64'] as $written) {
            $page = $this->register($this->alice, ['q' => $written]);
            $this->assertSame([[], [['search', 'Recherche : '.$written]]], [$this->labels($page), $page->viewData('chips')], $written);
        }
        $this->assertSame([['search', 'Recherche : 45.90']], $this->register($this->alice, ['q' => '45.90'])->viewData('chips'));
        $this->actingAs($this->alice)->get('/transactions?q=1e3')->assertOk()->assertSee('Recherche : 1e3')->assertSee('Aucune opération ne correspond.')->assertDontSee('Mille euros');
        // A text that is no amount is looked for in the labels alone, as before.
        $this->assertSame(['Courses du marché'], $this->labels($this->register($this->alice, ['q' => 'MARCHÉ'])));
        $this->assertSame([], $this->labels($this->register($this->alice, ['q' => '45,905'])));
        $this->assertSame([], $this->labels($this->register($this->alice, ['q' => '45,90 euros'])));
        // With the other filters, not instead of them.
        $this->assertSame(['Même montant sur le compte joint'], $this->labels($this->register($this->alice, ['q' => '45,90', 'compte' => $this->joint->id])));
        $this->assertSame(['Remboursement Zorglub'], $this->labels($this->register($this->alice, ['q' => '45,90', 'min' => '45,90', 'compte' => $this->livret->id])));

        // The removed lines and the lines dated after today are found by their amount where they are listed, and nowhere else.
        $this->register($this->alice)->call('remove', $this->line($this->alice, $this->courant, -777, 'Ligne supprimée')->id)->assertHasNoErrors();
        $future = $this->line($this->alice, $this->courant, -777, 'Ligne à venir');
        DB::table('transactions')->where('id', $future->id)->update(['booked_on' => '2026-07-01']);
        $this->line($this->alice, $this->courant, -777, 'Ligne ordinaire');
        $this->assertSame(['Ligne ordinaire', 'Ligne à venir'], $this->labels($this->register($this->alice, ['q' => '7,77'])));
        $this->assertSame(['Ligne supprimée'], $this->labels($this->register($this->alice, ['q' => '7,77', 'type' => 'deleted'])));
        $this->assertSame(['Ligne à venir'], $this->labels($this->register($this->alice, ['q' => '7,77', 'futur' => '1'])));
        $this->assertSame(['Ligne ordinaire'], $this->labels($this->register($this->alice, ['q' => '7,77', 'type' => 'expense'])));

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

        // An import that was cancelled says nothing any more of the line it only met: that line reads as typed in the
        // application alone. The line it created and that outlived it — its label was corrected, so the cancellation
        // left it — still comes from it, and never reads as typed in the application.
        $this->actingAs($this->alice);
        Import::query()->sole()->cancel();
        $this->assertSame(['cancelled', null], [Import::query()->sole()->status, DB::table('transactions')->where('id', $coffee->id)->value('deleted_at')]);
        $this->register($this->alice)->call('toggleDetail', $typed->id)->assertSee('Saisie dans l\'application, sans fichier importé.')
            ->assertDontSee('releve-fevrier.csv')->assertDontSee('PRLV LOYER IMPORT')
            ->call('toggleDetail', $coffee->id)
            ->assertSee('Importée le 15/06/2026, fichier « releve-fevrier.csv » — import annulé depuis, libellé de la banque : « CB CAFE IMPORT ».')
            ->assertDontSee('Saisie dans l\'application');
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

        // The detail offers a private category for a line of a private account, never for one of the joint account,
        // where every member reads the line (R-17): neither in the whole list, nor for what is typed to find one.
        $this->secret($this->alice, 'Projet secret');
        $offered = fn (Transaction $line, string $typed = '') => Str::between($this->register($this->alice)->call('toggleDetail', $line->id)->call('startCategorising', $line->id)
            ->set("categorySearch.{$line->id}", $typed)->html(), '<div class="chooser"', '<div class="actions">');
        $this->assertStringContainsString('Projet secret (privée)', $offered($private));
        $this->assertStringContainsString('Alimentation › Courses', $offered($shared));
        $this->assertStringNotContainsString('Projet secret', $offered($shared));
        $this->assertStringContainsString('Classer en « Projet secret »', $offered($private, 'secret'));
        $this->assertStringContainsString('Aucune catégorie utilisable ici ne correspond à « secret ».', $offered($shared, 'secret'));
        $this->assertStringNotContainsString('Projet secret', $offered($shared, 'secret'));

        // A line never leaves a private account for the joint one with the statement it came from: it does not move
        // between accounts seen by different people, so that no reader of a line lacks the right to read its origin.
        $this->register($this->alice)->call('startEditing', $private->id)->set('edit.account', $this->joint->id)->call('save')->assertHasErrors('edit.account');
        $this->assertSame($this->courant->id, DB::table('transactions')->where('id', $private->id)->value('account_id'));
    }

    public function test_a_statement_imported_again_is_named_by_the_lines_it_holds_until_it_is_cancelled(): void
    {
        // One line, which the bank gives with a reference of its own: imported again, it is a certain duplicate, and creates nothing.
        $this->actingAs($this->alice);
        $statement = function (string $filename): Import {
            $import = Import::start($this->courant, $filename, "Date;Libellé;Montant;Référence\r\n05/02/2026;CB CAFE IMPORT;-1,20;REF-SYNTH-0001\r\n");
            $import->read(new CsvProfile(
                delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ',
                dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant', referenceColumn: 'Référence', referenceIsUnique: true,
            ));
            $import->confirm();

            return $import;
        };
        $first = $statement('releve-fevrier.csv');
        $again = $statement('releve-fevrier-bis.csv');
        $coffee = Transaction::query()->where('label', 'CB CAFE IMPORT')->sole();
        $this->assertSame([['created'], ['duplicate']], array_map(fn (Import $import) => DB::table('import_rows')->where('import_id', $import->id)->pluck('outcome')->all(), [$first, $again]));

        // The line names the statement that created it, then the one that held it again.
        $this->inOrder($this->register($this->alice)->call('toggleDetail', $coffee->id), [
            'Origine', 'Importée le 15/06/2026, fichier « releve-fevrier.csv ».', 'Retrouvée dans un relevé importé le 15/06/2026, fichier « releve-fevrier-bis.csv ».',
        ])->assertDontSee('Saisie dans l\'application');
        // Cancelled, that second statement removes nothing — it created nothing — and says nothing any more of the line.
        $this->actingAs($this->alice);
        $again->cancel();
        $this->assertSame(1, DB::table('transactions')->whereNull('deleted_at')->count());
        $this->register($this->alice)->call('toggleDetail', $coffee->id)->assertSee('Importée le 15/06/2026, fichier « releve-fevrier.csv ».')
            ->assertDontSee('releve-fevrier-bis.csv')->assertDontSee('Retrouvée dans un relevé');
    }

    public function test_the_entry_form_is_folded_away_and_starts_on_the_usual_account(): void
    {
        // Folded: a button of the head of the page opens it; the address « saisir=1 » — the « + » of the bottom bar — too.
        $page = $this->register($this->alice)->assertDontSeeHtml('id="saisie"')->assertSeeHtml('wire:click="$set(\'entering\', \'1\')"')->assertDontSee('Nouvelle opération');
        $page->set('entering', '1')->assertSeeHtml('id="saisie"')->assertSee('Nouvelle opération')->assertSee('Catégorie (facultative)')
            // Open, it offers to close and no longer to open.
            ->assertDontSeeHtml('wire:click="$set(\'entering\', \'1\')"')->assertSeeHtml('wire:click="$set(\'entering\', \'\')"');
        $page->set('entering', '')->assertDontSeeHtml('id="saisie"');
        // Anything else in the address opens nothing, text that is not valid UTF-8 included.
        foreach (['%FF', '%C3%28', '2', 'oui'] as $written) {
            $this->actingAs($this->alice)->get('/transactions?saisir='.$written)->assertOk()->assertSee('Opérations')->assertDontSee('Nouvelle opération');
        }
        $this->actingAs($this->alice)->get('/transactions?saisir=1')->assertOk()->assertSee('Nouvelle opération');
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

    public function test_the_plus_of_the_bottom_bar_opens_the_form_over_the_register_as_it_was_filtered(): void
    {
        // Its link is the same on every page: the filters the register wrote in its address since come from the
        // address the browser was on (REC-008), and the address then says them.
        $register = route('transactions');
        $this->actingAs($this->alice)->get('/transactions?saisir=1', ['Referer' => $register.'?type=expense&q=pain&tri=amount'])
            ->assertRedirect($register.'?type=expense&q=pain&tri=amount&saisir=1');
        $this->actingAs($this->alice)->get('/transactions?type=expense&q=pain&tri=amount&saisir=1')->assertOk()
            ->assertSee('Nouvelle opération');
        $this->register($this->alice, ['type' => 'expense', 'q' => 'pain', 'tri' => 'amount', 'saisir' => '1'])
            ->assertSet('type', 'expense')->assertSet('search', 'pain')->assertSet('sort', 'amount')->assertSet('entering', '1');

        // Only what the register knows of its address is kept: the rest of the address it came from is not.
        $this->actingAs($this->alice)->get('/transactions?saisir=1', ['Referer' => $register.'?compte='.$this->livret->id.'&page=3&autre=x'])
            ->assertRedirect($register.'?compte='.$this->livret->id.'&saisir=1');
        // A forged Referer goes through the reading of any address: an account the reader does not see is named nowhere.
        $this->actingAs($this->alice)->get('/transactions?saisir=1', ['Referer' => $register.'?compte='.$this->bobCourant->id])
            ->assertRedirect($register.'?compte='.$this->bobCourant->id.'&saisir=1');
        $this->actingAs($this->alice)->get('/transactions?saisir=1&compte='.$this->bobCourant->id)->assertOk()->assertDontSee('Courant Bob');

        // Behind a proxy that ends TLS, the browser's https address is still this register's.
        $this->actingAs($this->alice)->get('/transactions?saisir=1', ['Referer' => 'https'.substr($register, strlen('http')).'?type=income'])
            ->assertRedirect($register.'?type=income&saisir=1');
        // A filter written as a list is no filter: the address says it as it came, the page reads nothing of it.
        $this->actingAs($this->alice)->get('/transactions?saisir=1', ['Referer' => $register.'?compte[]=x'])
            ->assertRedirect($register.'?compte%5B0%5D=x&saisir=1');
        $this->actingAs($this->alice)->get('/transactions?compte%5B0%5D=x&saisir=1')->assertOk()->assertSee('Nouvelle opération');

        // Nothing is taken from elsewhere: another page, another site (or the same name with another port, or as
        // the start of another), a register without filters, no Referer at all, an address that is not one.
        $host = parse_url($register, PHP_URL_HOST);
        foreach ([route('accounts').'?type=expense', 'https://ailleurs.example/transactions?type=expense', 'http://'.$host.':9/transactions?type=expense',
            'http://'.$host.'.ailleurs.example/transactions?type=expense', $register.'s?type=expense', $register, $register.'?saisir=1', $register.'?page=2', 'http:///?:', null] as $referer) {
            $this->actingAs($this->alice)->get('/transactions?saisir=1', $referer === null ? [] : ['Referer' => $referer])
                ->assertOk()->assertSee('Nouvelle opération');
        }
        // Nor when the address already names a filter, nor when it does not open the form.
        $this->actingAs($this->alice)->get('/transactions?saisir=1&type=income', ['Referer' => $register.'?type=expense'])->assertOk();
        $this->actingAs($this->alice)->get('/transactions', ['Referer' => $register.'?type=expense'])->assertOk()->assertDontSee('Nouvelle opération');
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
            ->assertSee('Ce qu\'il leur fera s\'affiche ici dès que le compte, le montant et le libellé sont saisis.', false)->assertDontSee('prendront cette catégorie')
            ->set('entry.amount', '8,40')->set('entry.label', 'Zorglub Exemple')
            ->assertSeeHtml('<strong>2 autre(s) opération(s) de même libellé prendront cette catégorie.</strong>')->assertDontSee('Ce qu\'il leur fera s\'affiche ici', false);
        // Saying it wrote nothing: not a line, not a category, not a version.
        $this->assertSame($before, $this->written());

        $page->call('add')->assertHasNoErrors()
            ->assertSee('Dépense enregistrée sur « Courant Alice », classée en « Alimentation › Courses ». 2 autre(s) opération(s) de même libellé ont pris cette catégorie.')
            ->assertSet('entry.category', '')->assertSet('entry.label', '');
        $entered = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('amount_cents', -840)->sole();
        $this->assertSame(['Courses', 'manual'], $this->stored($entered));
        $this->assertSame([['Courses', 'learned'], ['Courses', 'learned']], [$this->stored($sameAccount), $this->stored($otherPrivate)]);
        // Neither the joint account, nor money received, nor — whatever the rules — the line of Bob, which Alice does not see.
        $this->assertSame([[null, null], [null, null], [null, null]], [$this->stored($onJoint), $this->stored($received), $this->stored($ofBob)]);

        // Entered on the joint account, the same choice teaches the joint account: its line follows, and it alone —
        // the two private lines of Alice already follow, and the line of Bob is not hers to write nor to count.
        $page->set('entry.account', $this->joint->id)->set('entry.category', $groceries->id)->set('entry.amount', '3')->set('entry.label', 'Zorglub Exemple')
            ->assertSeeHtml('<strong>1 autre(s) opération(s) de même libellé prendront cette catégorie.</strong>')
            ->call('add')->assertHasNoErrors()
            ->assertSee('Dépense enregistrée sur « Compte joint », classée en « Alimentation › Courses ». 1 autre(s) opération(s) de même libellé ont pris cette catégorie.');
        $this->assertSame([['Courses', 'learned'], [null, null], [null, null]], [$this->stored($onJoint), $this->stored($received), $this->stored($ofBob)]);

        // A label nobody else carries: nothing follows, and the form says so before and after.
        $page->set('entry.account', $this->courant->id)->set('entry.category', $groceries->id)->set('entry.amount', '5')->set('entry.label', 'Krapotin Unique')
            ->assertSeeHtml('<strong>Aucune autre opération ne changera.</strong>')
            ->call('add')->assertHasNoErrors()->assertSee('Dépense enregistrée sur « Courant Alice », classée en « Alimentation › Courses ».')->assertDontSee('ont pris cette catégorie');
        // Money received takes a category the same way, and the form says « revenu ».
        $page->set('entry.type', 'income')->set('entry.category', $this->common('work.salary')->id)->set('entry.amount', '1 500')->set('entry.label', 'Salaire Exemple')
            ->assertSeeHtml('<strong>Aucune autre opération ne changera.</strong>')
            ->call('add')->assertHasNoErrors()->assertSee('Revenu enregistré sur « Courant Alice », classé en « Revenus d\'activité › Salaire ».');
        $this->assertSame(['Salaire', 'manual'], $this->stored(Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('amount_cents', 150000)->sole()));
        // Without a category, the rules classify the line, or leave it: the message names the category they gave, and where it comes from.
        $page->set('entry.type', 'expense')->set('entry.amount', '23,50')->set('entry.label', 'CARTE 02/06/26 CARREFOUR CITY')
            ->assertSee('Sans catégorie choisie')->call('add')->assertHasNoErrors()->assertSee('Dépense enregistrée sur « Courant Alice », classée en « Alimentation › Courses » (auto, dictionnaire).');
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
            ->set('entry.amount', '8,40')->set('entry.label', 'Zorglub Exemple')->assertSeeHtml('<strong>2 autre(s) opération(s) de même libellé prendront cette catégorie.</strong>');
        // What was announced is kept by the server: the browser cannot say for it that three were, nor that it warned of anything.
        foreach (['announced' => [3, 0, 0], 'announcedFor' => 'x', 'warned' => 'refund'] as $kept => $forged) {
            $this->assertThrows(fn () => $page->set($kept, $forged), CannotUpdateLockedPropertyException::class);
        }
        // A third line of the label arrives meanwhile — another window, another member: three would follow, two were said.
        $late = $this->line($this->alice, $this->courant, -3000, 'Zorglub Exemple');
        $before = $this->written();
        $page->call('add')->assertHasErrors('entry.category')
            ->assertSee('3 autre(s) opération(s) de même libellé prendront cette catégorie. Validez de nouveau pour l’enregistrer.')
            ->assertSeeHtml('<strong>3 autre(s) opération(s) de même libellé prendront cette catégorie.</strong>')
            ->assertSet('entry.label', 'Zorglub Exemple')->assertSet('entry.amount', '8,40')->assertSet('entry.category', $groceries->id);
        // Refused, the entry wrote nothing; validated again, it is done as it was said.
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors()->assertSee('3 autre(s) opération(s) de même libellé ont pris cette catégorie.');
        $this->assertSame(['Courses', 'learned'], $this->stored($late));

        // The same number said for another label is not this one said: a label typed and validated in one go — the
        // form had announced two lines for « Zorglub Exemple » — is announced first, then recorded.
        $this->line($this->alice, $this->courant, -10, 'Zorglub Autre');
        $this->line($this->alice, $this->courant, -20, 'Zorglub Autre');
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->livret->id)->set('entry.category', $groceries->id)
            ->set('entry.amount', '1')->set('entry.label', 'Zorglub Autre')->assertSeeHtml('<strong>2 autre(s) opération(s) de même libellé prendront cette catégorie.</strong>');
        // That is counted once for an entry, by recording it and undoing it: an answer of the page that changes nothing
        // of the entry — a refresh, a line ticked, a word searched — says it again without writing anything, even undone.
        $writes = [];
        DB::listen(function (QueryExecuted $query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });
        $page->call('$refresh')->set('selected', [$late->id])->set('search', 'Zorglub')->set('entry.amount', '2')
            ->assertSeeHtml('<strong>2 autre(s) opération(s) de même libellé prendront cette catégorie.</strong>');
        $this->assertSame([], $writes);
        // Another entry is counted anew — its label, here: the lines of « Zorglub Exemple » all carry « Courses » already.
        $page->set('entry.label', 'Zorglub Exemple')->assertSeeHtml('<strong>Aucune autre opération ne changera.</strong>');
        $this->assertNotSame([], $writes);
        $page->set('entry.label', 'Zorglub Autre')->set('entry.amount', '1');
        $before = $this->written();
        $page->update(calls: [['method' => 'add', 'params' => [], 'path' => '']], updates: ['entry.label' => 'Krapotin Exemple']);
        $page->assertHasErrors('entry.category')->assertSee('2 autre(s) opération(s) de même libellé prendront cette catégorie. Validez de nouveau pour l’enregistrer.');
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors()->assertSee('Dépense enregistrée sur « Livret Alice », classée en « Alimentation › Courses ». 2 autre(s) opération(s) de même libellé ont pris cette catégorie.');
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
            ->assertSee('S\'il change d\'autres opérations, ce sera dit à la validation, avant tout enregistrement.', false)
            ->assertDontSee('Ce qu\'il leur fera s\'affiche ici', false)->assertDontSee('prendront cette catégorie')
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
                ->set('entry.category', $forged)->assertDontSee('prendront cette catégorie')->call('add')->assertNotFound();
        }
        $this->assertSame($before, $this->written());

        // Nobody enters a line on an account they do not see, with a category or without.
        // The form says of such an account what it says of one that does not exist: nothing — not even that no line would follow.
        $this->line($this->alice, $this->courant, -500, 'Zorglub Exemple');
        $before = $this->written();
        foreach ([$this->courant->id, '00000000-0000-4000-8000-000000000000'] as $unseen) {
            $this->register($this->bob, ['saisir' => '1'])->set('entry.account', $unseen)->set('entry.category', $this->common('food.groceries')->id)
                ->set('entry.amount', '10')->set('entry.label', 'Zorglub Exemple')
                ->assertSet('announced', null)->assertSet('announcedFor', null)->assertSee('Ce qu\'il leur fera s\'affiche ici', false)
                ->assertDontSee('prendront cette catégorie')->assertDontSee('Aucune autre opération ne changera.')
                ->call('add')->assertHasErrors('entry.account');
        }
        $this->assertSame($before, $this->written());
    }

    public function test_what_a_choice_at_entry_does_to_the_other_lines_is_said_as_it_is(): void
    {
        $groceries = $this->common('food.groceries');
        $restaurants = $this->common('food.restaurants');
        // Alice classified one line of the label by hand; the two others learnt that choice (R-18).
        $chosen = $this->line($this->alice, $this->courant, -1000, 'Zorglub Exemple');
        $first = $this->line($this->alice, $this->courant, -2000, 'Zorglub Exemple');
        $second = $this->line($this->alice, $this->livret, -3000, 'Zorglub Exemple');
        $this->classify($this->alice, $chosen, $restaurants, '2 autre(s) opération(s) de même libellé prendront cette catégorie.');
        $this->assertSame([['Restaurants et cafés', 'manual'], ['Restaurants et cafés', 'learned'], ['Restaurants et cafés', 'learned']], [$this->stored($chosen), $this->stored($first), $this->stored($second)]);

        // Another category chosen at entry for the same label: two different choices made by hand teach nothing. By
        // R-18 no line takes « Courses », and the two that had learnt « Restaurants » lose it — the form says that,
        // and not that two lines follow.
        $before = $this->written();
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.category', $groceries->id)
            ->set('entry.amount', '8,40')->set('entry.label', 'Zorglub Exemple')
            ->assertSeeHtml('<strong>2 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées.</strong>')
            ->assertDontSee('prendront cette catégorie')->assertDontSee('Aucune autre opération ne changera.');
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors()
            ->assertSee('Dépense enregistrée sur « Courant Alice », classée en « Alimentation › Courses ». 2 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.')
            ->assertDontSee('ont pris cette catégorie');
        $this->assertSame([['Restaurants et cafés', 'manual'], [null, null], [null, null]], [$this->stored($chosen), $this->stored($first), $this->stored($second)]);

        // On the joint account, by Bob. The line of the joint account follows the choice made there. His private line had
        // learnt another choice of his: it now has two different choices to follow, and keeps none. One of each.
        $onJoint = $this->line($this->alice, $this->joint, -3000, 'Krapotin Exemple');
        $bobChosen = $this->line($this->bob, $this->bobCourant, -901, 'Krapotin Exemple');
        $bobLearnt = $this->line($this->bob, $this->bobCourant, -900, 'Krapotin Exemple');
        $this->classify($this->bob, $bobChosen, $restaurants, '1 autre(s) opération(s) de même libellé prendront cette catégorie.');
        $this->assertSame([[null, null], ['Restaurants et cafés', 'learned']], [$this->stored($onJoint), $this->stored($bobLearnt)]);
        $this->register($this->bob, ['saisir' => '1'])->set('entry.account', $this->joint->id)->set('entry.category', $groceries->id)
            ->set('entry.amount', '8,40')->set('entry.label', 'Krapotin Exemple')
            ->assertSeeHtml('<strong>1 autre(s) opération(s) de même libellé prendront cette catégorie. 1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées.</strong>')
            ->call('add')->assertHasNoErrors()
            ->assertSee('1 autre(s) opération(s) de même libellé ont pris cette catégorie. 1 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.');
        $this->assertSame([['Courses', 'learned'], ['Restaurants et cafés', 'manual'], [null, null]], [$this->stored($onJoint), $this->stored($bobChosen), $this->stored($bobLearnt)]);

        // A nil amount teaches nothing (R-18): entered with a category, no line follows it. A line that had learnt a
        // choice removed since is classified again all the same, and loses what it had learnt: that is what is said.
        $gone = $this->line($this->alice, $this->courant, -1000, 'Orphelin Exemple');
        $orphan = $this->line($this->alice, $this->courant, -2000, 'Orphelin Exemple');
        $this->classify($this->alice, $gone, $restaurants, '1 autre(s) opération(s) de même libellé prendront cette catégorie.')->call('remove', $gone->id)->assertHasNoErrors();
        $this->assertSame(['Restaurants et cafés', 'learned'], $this->stored($orphan));
        $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.category', $groceries->id)
            ->set('entry.amount', '0')->set('entry.label', 'Orphelin Exemple')
            ->assertSeeHtml('<strong>1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées.</strong>')
            ->call('add')->assertHasNoErrors()
            ->assertSee('Opération de montant nul enregistrée sur « Courant Alice », classée en « Alimentation › Courses ». 1 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.');
        $this->assertSame([null, null], $this->stored($orphan));
    }

    public function test_a_line_that_keeps_its_category_is_not_said_to_take_it(): void
    {
        $groceries = $this->common('food.groceries');
        $restaurants = $this->common('food.restaurants');
        // Two lines the dictionary classified under « Courses »: entered without a category, as the rules name them.
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id);
        foreach (['23,50', '11,20'] as $amount) {
            $page->set('entry.amount', $amount)->set('entry.label', 'CARTE 02/06/26 CARREFOUR CITY')->call('add')->assertHasNoErrors();
        }
        $byDictionary = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->whereIn('amount_cents', [-2350, -1120])->orderBy('amount_cents')->get();
        $this->assertSame([['Courses', 'dictionary'], ['Courses', 'dictionary']], $byDictionary->map(fn (Transaction $line) => $this->stored($line))->all());

        // The same category chosen by hand for that label: the two lines keep « Courses », and hold it from the choice
        // from now on (R-18). No category changes: the form does not say that two lines take it, nor that none changes.
        $before = $this->written();
        $page->set('entry.category', $groceries->id)->set('entry.amount', '8,40')->set('entry.label', 'CARTE 02/06/26 CARREFOUR CITY')
            ->assertSet('announced', [0, 0, 2])
            ->assertSeeHtml('<strong>2 autre(s) opération(s) de même libellé garderont leur catégorie : seule la provenance de leur classement changera.</strong>')
            ->assertDontSee('prendront cette catégorie')->assertDontSee('Aucune autre opération ne changera.');
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors()
            ->assertSee('Dépense enregistrée sur « Courant Alice », classée en « Alimentation › Courses ». 2 autre(s) opération(s) de même libellé ont gardé leur catégorie : seule la provenance de leur classement a changé.')
            ->assertDontSee('ont pris cette catégorie');
        $this->assertSame([['Courses', 'learned'], ['Courses', 'learned']], $byDictionary->map(fn (Transaction $line) => $this->stored($line))->all());

        // Another category chosen for the label: two different choices made by hand teach nothing, and where choices
        // were made the dictionary no longer speaks (R-18). The two lines lose « Courses » and take nothing: that is a
        // category that changes, and it is not said to be a provenance.
        $page->set('entry.category', $restaurants->id)->set('entry.amount', '30')->set('entry.label', 'CARTE 02/06/26 CARREFOUR CITY')
            ->assertSet('announced', [0, 2, 0])
            ->assertSeeHtml('<strong>2 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées.</strong>')
            ->assertDontSee('garderont leur catégorie')
            ->call('add')->assertHasNoErrors()
            ->assertSee('2 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.')->assertDontSee('ont gardé leur catégorie');
        $this->assertSame([[null, null], [null, null]], $byDictionary->map(fn (Transaction $line) => $this->stored($line))->all());
    }

    public function test_what_was_announced_is_announced_for_one_entry_and_no_other(): void
    {
        $groceries = $this->common('food.groceries');
        $spent = $this->line($this->alice, $this->courant, -1000, 'Krapotin Exemple');
        $received = $this->line($this->alice, $this->courant, 500, 'Krapotin Exemple');
        // An expense: the line of money spent would follow, and it alone — same label, same direction (R-18).
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.category', $groceries->id)
            ->set('entry.amount', '8,40')->set('entry.label', 'Krapotin Exemple')
            ->assertSeeHtml('<strong>1 autre(s) opération(s) de même libellé prendront cette catégorie.</strong>');
        // The type changed and the entry validated in one go: one line would take the category still, but another one —
        // and money received under a category of expenses is a refund (R-19), which the form had not said. Both are said first.
        $before = $this->written();
        $page->update(calls: [['method' => 'add', 'params' => [], 'path' => '']], updates: ['entry.type' => 'income']);
        $page->assertHasErrors('entry.category')
            ->assertSee('1 autre(s) opération(s) de même libellé prendront cette catégorie. Sous une catégorie de dépenses, de l’argent reçu compte comme un remboursement : il diminue les dépenses de cette catégorie, et n’est pas un revenu. Validez de nouveau pour l’enregistrer.');
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors()
            ->assertSee('Remboursement enregistré sur « Courant Alice », classé en « Alimentation › Courses ». 1 autre(s) opération(s) de même libellé ont pris cette catégorie.');
        $this->assertSame([[null, null], ['Courses', 'learned']], [$this->stored($spent), $this->stored($received)]);

        // The amount brought to nothing with the validation: a nil amount teaches nothing (R-18). One line was to take
        // the category, none does: what was said is no longer so, and that is said before anything is written.
        $unchanged = 'Aucune autre opération ne changera, contrairement à ce qui était annoncé. Validez de nouveau pour l’enregistrer.';
        $waiting = $this->line($this->alice, $this->courant, -500, 'Zorglub Nul');
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.category', $groceries->id)
            ->set('entry.amount', '5')->set('entry.label', 'Zorglub Nul')->assertSeeHtml('<strong>1 autre(s) opération(s) de même libellé prendront cette catégorie.</strong>');
        $before = $this->written();
        $page->update(calls: [['method' => 'add', 'params' => [], 'path' => '']], updates: ['entry.amount' => '0']);
        $page->assertHasErrors('entry.category')->assertSee($unchanged)->assertSeeHtml('<strong>Aucune autre opération ne changera.</strong>')->assertDontSee('prendront cette catégorie');
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors()->assertSee('Opération de montant nul enregistrée sur « Courant Alice », classée en « Alimentation › Courses ».')->assertDontSee('ont pris cette catégorie');
        $this->assertSame([null, null], $this->stored($waiting));

        // The line that was to take the category is classified by hand meanwhile — another window, another member —, or
        // removed: the number said falls to nothing. Said first, written once validated again, and never twice.
        foreach (['categorise', 'remove'] as $meanwhile) {
            $label = "Zorglub {$meanwhile}";
            $other = $this->line($this->alice, $this->courant, -600, $label);
            $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.category', $groceries->id)
                ->set('entry.amount', '6,50')->set('entry.label', $label)->assertSeeHtml('<strong>1 autre(s) opération(s) de même libellé prendront cette catégorie.</strong>');
            $this->register($this->alice)->call($meanwhile, ...($meanwhile === 'categorise' ? [$other->id, $this->common('food.restaurants')->id] : [$other->id]))->assertHasNoErrors();
            $before = $this->written();
            $page->call('add')->assertHasErrors('entry.category')->assertSee($unchanged)->assertSeeHtml('<strong>Aucune autre opération ne changera.</strong>');
            $this->assertSame($before, $this->written());
            $page->call('add')->assertHasNoErrors()->assertSee('Dépense enregistrée sur « Courant Alice », classée en « Alimentation › Courses ».')->assertDontSee('ont pris cette catégorie');
            $this->assertSame(1, DB::table('transactions')->where('label', $label)->where('amount_cents', -600)->where('category_source', $meanwhile === 'categorise' ? 'manual' : null)->count());
        }

        // Nothing was said, and nothing is to be said: a label nobody else carries, typed and validated in one go, is
        // recorded at once — no second validation is asked for what does not exist.
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.category', $groceries->id)->set('entry.amount', '4')
            ->assertSet('announced', null);
        $page->update(calls: [['method' => 'add', 'params' => [], 'path' => '']], updates: ['entry.label' => 'Krapotin Seul']);
        $page->assertHasNoErrors()->assertSee('Dépense enregistrée sur « Courant Alice », classée en « Alimentation › Courses ».');

        // A transfer takes no category: validated in one go with its type, it does not do what the form said of the
        // expense it was before. Said first, too.
        $kept = $this->line($this->alice, $this->courant, -900, 'Zorglub Virement');
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.category', $groceries->id)
            ->set('entry.amount', '9')->set('entry.label', 'Zorglub Virement')->assertSeeHtml('<strong>1 autre(s) opération(s) de même libellé prendront cette catégorie.</strong>');
        $before = $this->written();
        $page->update(calls: [['method' => 'add', 'params' => [], 'path' => '']], updates: ['entry.type' => 'transfer', 'entry.to' => $this->livret->id]);
        $page->assertHasErrors('entry.category')->assertSee($unchanged);
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors()->assertSee('Virement de « Courant Alice » vers « Livret Alice » enregistré.');
        $this->assertSame([null, null], $this->stored($kept));

        // « Aucune autre » was said, and a line of the label arrives meanwhile: said first, too.
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.category', $groceries->id)
            ->set('entry.amount', '2')->set('entry.label', 'Zorglub Tardif')->assertSeeHtml('<strong>Aucune autre opération ne changera.</strong>');
        $late = $this->line($this->alice, $this->courant, -700, 'Zorglub Tardif');
        $before = $this->written();
        $page->call('add')->assertHasErrors('entry.category')->assertSee('1 autre(s) opération(s) de même libellé prendront cette catégorie. Validez de nouveau pour l’enregistrer.');
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors();
        $this->assertSame(['Courses', 'learned'], $this->stored($late));

        // A form that announced nothing — it is not shown — records no choice that other lines would follow.
        $this->line($this->alice, $this->courant, -800, 'Zorglub Fermé');
        $closed = $this->register($this->alice)->set('entry.account', $this->courant->id)->set('entry.category', $groceries->id)->set('entry.amount', '3')->set('entry.label', 'Zorglub Fermé');
        $before = $this->written();
        $closed->call('add')->assertHasErrors('entry.category');
        $closed->call('add')->assertHasErrors('entry.category');
        $this->assertSame($before, $this->written());
    }

    public function test_two_members_of_a_joint_account_are_told_what_the_other_changed_meanwhile(): void
    {
        $groceries = $this->common('food.groceries');
        $restaurants = $this->common('food.restaurants');
        // Two lines of the label on the joint account, and one on a private account of Bob that Alice does not see.
        $first = $this->line($this->alice, $this->joint, -3500, 'Zorglub Exemple');
        $second = $this->line($this->bob, $this->joint, -1200, 'Zorglub Exemple');
        $ofBob = $this->line($this->bob, $this->bobCourant, -900, 'Zorglub Exemple');
        $alice = fn (): Testable => $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->joint->id)->set('entry.category', $groceries->id)
            ->set('entry.amount', '8,40')->set('entry.label', 'Zorglub Exemple');

        // Alice is told of the two lines she sees; meanwhile Bob enters a third one on the joint account. Three would
        // take the category, two were said: nothing is written, the three are said, and the entry is validated again.
        $page = $alice()->assertSeeHtml('<strong>2 autre(s) opération(s) de même libellé prendront cette catégorie.</strong>');
        $this->register($this->bob, ['saisir' => '1'])->set('entry.account', $this->joint->id)->set('entry.amount', '15')->set('entry.label', 'Zorglub Exemple')->call('add')->assertHasNoErrors();
        $third = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('amount_cents', -1500)->sole();
        $this->actingAs($this->alice);
        $before = $this->written();
        $page->call('add')->assertHasErrors('entry.category')
            ->assertSee('3 autre(s) opération(s) de même libellé prendront cette catégorie. Validez de nouveau pour l’enregistrer.');
        $this->assertSame($before, $this->written());
        // Bob gives the choice of his line back to nobody: he classifies it by hand, elsewhere. Said again, before anything is written.
        $this->classify($this->bob, $third, $restaurants, '3 autre(s) opération(s) de même libellé prendront cette catégorie.');
        $this->assertSame([['Restaurants et cafés', 'learned'], ['Restaurants et cafés', 'learned'], ['Restaurants et cafés', 'manual']], [$this->stored($first), $this->stored($second), $this->stored($third)]);
        // His private line learns the choice he made on the joint account (R-18).
        $this->assertSame(['Restaurants et cafés', 'learned'], $this->stored($ofBob));
        $this->actingAs($this->alice);
        $before = $this->written();
        $page->call('add')->assertHasErrors('entry.category')
            ->assertSee('2 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées. Validez de nouveau pour l’enregistrer.')
            ->assertDontSee('prendront cette catégorie');
        $this->assertSame($before, $this->written());
        // Validated once more, it is done as it was last said: two choices made by hand teach nothing (R-18).
        $page->call('add')->assertHasNoErrors()
            ->assertSee('Dépense enregistrée sur « Compte joint », classée en « Alimentation › Courses ». 2 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.');
        $this->assertSame([[null, null], [null, null], ['Restaurants et cafés', 'manual']], [$this->stored($first), $this->stored($second), $this->stored($third)]);
        // The private line of Bob was never counted for Alice — two lines said, then three, then two, of the three and
        // four that carry the label —, and her entry does not write it: it is not hers to see.
        $this->assertSame(['Restaurants et cafés', 'learned'], $this->stored($ofBob));
    }

    public function test_a_category_of_the_other_kind_at_entry_says_how_the_line_will_count(): void
    {
        $groceries = $this->common('food.groceries');
        $refund = 'Sous une catégorie de dépenses, de l’argent reçu compte comme un remboursement : il diminue les dépenses de cette catégorie, et n’est pas un revenu.';
        $less = 'Sous une catégorie de revenus, de l’argent dépensé diminue les revenus de cette catégorie, et n’est pas compté dans les dépenses.';

        // Of the kind of the entry, a category has nothing more to say.
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.amount', '7')->set('entry.label', 'Zorglub Exemple')
            ->set('entry.category', $groceries->id)->assertDontSee($refund)->assertDontSee($less);
        // The type changes and the category stays: money received under a category of expenses is a refund (R-19) —
        // said before the entry is validated, and by the message once it is.
        // The list of the categories is rebuilt whole with the type, so that the browser keeps showing the category
        // the form holds rather than the first of a list whose groups changed order.
        $page->assertSeeHtml('wire:key="entry-category-expense"');
        $page->set('entry.type', 'income')->assertSet('entry.category', $groceries->id)->assertSee($refund)->assertDontSee($less)
            ->assertSeeHtml('wire:key="entry-category-income"')->assertDontSeeHtml('wire:key="entry-category-expense"')
            ->call('add')->assertHasNoErrors()
            ->assertSee('Remboursement enregistré sur « Courant Alice », classé en « Alimentation › Courses ».')->assertDontSee('Revenu enregistré');
        // Left without a category, the next line of that label learns the one just chosen (R-18): nothing is asked
        // beforehand. Typed as an income, it is named by what it is, a refund, with the category it learnt, where that
        // one comes from, and how the line counts under it (R-19).
        $page->assertSet('entry.category', '')->set('entry.amount', '3')->set('entry.label', 'Zorglub Exemple')->assertDontSee($refund)
            ->call('add')->assertHasNoErrors()->assertDontSee('Revenu enregistré')
            ->assertSee('Remboursement enregistré sur « Courant Alice », classé en « Alimentation › Courses » (auto, d’après vos choix). '.$refund);
        $this->assertSame(['Courses', 'learned'], $this->stored(Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('amount_cents', 300)->sole()));
        // The reverse: money spent under a category of income makes that income smaller, and is no expense.
        $page->set('entry.type', 'expense')->set('entry.category', $this->common('work.salary')->id)->set('entry.amount', '10')->set('entry.label', 'Krapotin Exemple');
        // The form warns of this entry alone — the message of the line before still says what that one was.
        $note = Str::between($page->html(), 'id="entry-category-note"', '</p>');
        $this->assertStringContainsString(e($less), $note);
        $this->assertStringNotContainsString('remboursement', $note);
        $page->call('add')->assertHasNoErrors()
            ->assertSee('Revenu négatif enregistré sur « Courant Alice », classé en « Revenus d\'activité › Salaire ».')->assertDontSee('Dépense enregistrée');
        // Each of the two rows says what its sign does not.
        $rows = $this->register($this->alice)->html();
        $this->assertSame([2, 1], [substr_count($rows, '<span class="badge">Remboursement</span>'), substr_count($rows, '<span class="badge">Revenu</span>')]);
        // Closed, the form says nothing of a category left in the state of the page.
        $this->register($this->alice)->set('entry.type', 'income')->set('entry.category', $groceries->id)->assertDontSee($refund);
    }

    public function test_an_expense_that_learns_a_category_of_income_is_said_to_be_an_income_made_smaller(): void
    {
        $less = 'Sous une catégorie de revenus, de l’argent dépensé diminue les revenus de cette catégorie, et n’est pas compté dans les dépenses.';
        $this->teachBothWays();

        // Money spent under the label whose money spent was classified as income, typed as an expense and left to the
        // rules: it learns that choice, made for money going the same way (R-18), and so counts as income, which it
        // makes smaller (R-19). The message names the category learnt, where it comes from, and what the line is.
        [$page, $wrote] = $this->leftToTheRules('expense', '5', 'Krapotin Exemple');
        $said = 'Revenu négatif enregistré sur « Courant Alice », classé en « Revenus d\'activité › Salaire » (auto, d’après vos choix). '.$less;
        $page->assertSet('notice', $said)->assertSee($said)->assertDontSee('Dépense enregistrée');
        // 5 € spent are 500 cents out: the category changes how the line counts, never its amount nor its sign.
        $this->assertSame([-500, 'Salaire', 'learned', TransactionNature::Income], $wrote);
    }

    public function test_an_entry_learns_nothing_from_a_choice_made_for_money_going_the_other_way(): void
    {
        $this->teachBothWays();

        // Money received under the label taught for money spent: that choice teaches it nothing (R-18). Left without
        // a category, the line counts by its sign (R-19) — an income, said as such; no category is named, no provenance.
        [$page, $wrote] = $this->leftToTheRules('income', '6', 'Krapotin Exemple');
        $said = 'Revenu enregistré sur « Courant Alice ».';
        $page->assertSet('notice', $said)->assertSee($said)->assertDontSee('Revenu négatif enregistré')->assertDontSee('d’après vos choix');
        $this->assertSame([600, null, null, TransactionNature::Income], $wrote);

        // The reverse: money spent under the label taught for money received is not classified as the refund was. An expense.
        [$page, $wrote] = $this->leftToTheRules('expense', '4', 'Zorglub Exemple');
        $said = 'Dépense enregistrée sur « Courant Alice ».';
        $page->assertSet('notice', $said)->assertSee($said)->assertDontSee('Remboursement enregistré')->assertDontSee('d’après vos choix');
        $this->assertSame([-400, null, null, TransactionNature::Expense], $wrote);

        // Both labels were taught, each for the way its money went: entered that way, the same amounts of money learn.
        $this->assertSame([-600, 'Salaire', 'learned', TransactionNature::Income], $this->leftToTheRules('expense', '6', 'Krapotin Exemple')[1]);
        $this->assertSame([400, 'Courses', 'learned', TransactionNature::Expense], $this->leftToTheRules('income', '4', 'Zorglub Exemple')[1]);
    }

    public function test_an_entry_of_a_nil_amount_learns_nothing_and_is_said_to_be_nil(): void
    {
        $said = 'Opération de montant nul enregistrée sur « Courant Alice ».';
        $this->teachBothWays();

        // A nil amount follows nothing (R-18) and counts nowhere (R-19), whichever way it is typed and whatever its
        // label taught: it is left without a category, and said to be what it is — neither an expense nor an income.
        [$page, $wrote] = $this->leftToTheRules('expense', '0', 'Krapotin Exemple');
        $page->assertSet('notice', $said)->assertSee($said)->assertDontSee('Dépense enregistrée')->assertDontSee('Revenu négatif enregistré')->assertDontSee('d’après vos choix');
        $this->assertSame([0, null, null, TransactionNature::Nil], $wrote);

        [$page, $wrote] = $this->leftToTheRules('income', '0,00', 'Zorglub Exemple');
        $page->assertSet('notice', $said)->assertSee($said)->assertDontSee('Revenu enregistré')->assertDontSee('Remboursement enregistré')->assertDontSee('d’après vos choix');
        $this->assertSame([0, null, null, TransactionNature::Nil], $wrote);

        // Both labels were taught: typed the same way, an amount that is not nil learns.
        $this->assertSame([-1, 'Salaire', 'learned', TransactionNature::Income], $this->leftToTheRules('expense', '0,01', 'Krapotin Exemple')[1]);
        $this->assertSame([1, 'Courses', 'learned', TransactionNature::Expense], $this->leftToTheRules('income', '0,01', 'Zorglub Exemple')[1]);
    }

    public function test_a_line_never_counts_another_way_than_the_form_warned(): void
    {
        $groceries = $this->common('food.groceries');
        $salary = $this->common('work.salary');
        $refund = 'Sous une catégorie de dépenses, de l’argent reçu compte comme un remboursement : il diminue les dépenses de cette catégorie, et n’est pas un revenu.';
        $less = 'Sous une catégorie de revenus, de l’argent dépensé diminue les revenus de cette catégorie, et n’est pas compté dans les dépenses.';
        $again = ' Validez de nouveau pour l’enregistrer.';
        $stale = 'L’avertissement affiché sur la catégorie ne vaut plus pour cette saisie.'.$again;
        $entry = fn (string $type, Category $category, string $amount, string $label): Testable => $this->register($this->alice, ['saisir' => '1'])
            ->set('entry.type', $type)->set('entry.account', $this->courant->id)->set('entry.category', $category->id)->set('entry.amount', $amount)->set('entry.label', $label);
        $send = fn (Testable $page, array $updates) => $page->update(calls: [['method' => 'add', 'params' => [], 'path' => '']], updates: $updates);
        $before = $this->written();

        // The type changed and the entry validated in one go — in either direction —, or the category itself sent with
        // the validation: the form had warned of nothing. Nothing is written; it warns, and asks again.
        $page = $entry('expense', $groceries, '7', 'Zorglub Exemple')->assertDontSee($refund)->assertSet('warned', null);
        $send($page, ['entry.type' => 'income']);
        $page->assertHasErrors('entry.category')->assertSee($refund.$again)->assertSet('warned', 'refund');
        // In what the form says of the category, and beside the field.
        $this->inOrder($page, [$refund, $refund.$again]);
        $this->assertSame($before, $this->written());
        // The warning was shown: validated again, the entry is recorded — nothing more is asked, no box to tick.
        $page->call('add')->assertHasNoErrors()->assertSee('Remboursement enregistré sur « Courant Alice », classé en « Alimentation › Courses ».');

        $page = $entry('income', $salary, '10', 'Krapotin Exemple')->assertDontSee($less);
        $send($page, ['entry.type' => 'expense']);
        $page->assertHasErrors('entry.category')->assertSee($less.$again)->assertDontSee($refund);
        $page->call('add')->assertHasNoErrors()->assertSee('Revenu négatif enregistré sur « Courant Alice », classé en « Revenus d\'activité › Salaire ».');

        $page = $entry('expense', $groceries, '12', 'Zorglub Autre')->assertDontSee($less);
        $before = $this->written();
        $send($page, ['entry.category' => $salary->id]);
        $page->assertHasErrors('entry.category')->assertSee($less.$again);
        $this->assertSame($before, $this->written());

        // The warning shown no longer holds — the type came back with the validation: said first, as well.
        $page = $entry('income', $groceries, '5', 'Zorglub Retour')->assertSee($refund)->assertSet('warned', 'refund');
        $send($page, ['entry.type' => 'expense']);
        $page->assertHasErrors('entry.category')->assertSee($stale)->assertDontSee($refund)->assertSet('warned', null);
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors()->assertSee('Dépense enregistrée sur « Courant Alice », classée en « Alimentation › Courses ».');

        // What the form warned of is kept by the server: the browser cannot say for it that it warned.
        $page = $entry('expense', $groceries, '7', 'Zorglub Forgé');
        $this->assertThrows(fn () => $page->set('warned', 'refund'), CannotUpdateLockedPropertyException::class);
        // Fields that are no text — a forged request — read as empty ones: no type and no category warn of nothing, no
        // amount is one to come; all are refused as they were.
        $before = $this->written();
        foreach (['entry.type' => [['income'], null], 'entry.category' => [[$salary->id], null], 'entry.amount' => [['7'], 'refund']] as $field => [$forged, $warned]) {
            $entry('income', $groceries, '7', 'Zorglub Forgé')->set($field, $forged)->assertSet('warned', $warned)->call('add')->assertHasErrors($field);
        }
        // A type that is no type of entry is written nowhere in the page: the list of the categories is named by the
        // order of its groups, never by what the browser sent.
        $entry('income', $groceries, '7', 'Zorglub Forgé')->set('entry.type', 'incomes')->assertSeeHtml('wire:key="entry-category-expense"')->assertDontSeeHtml('entry-category-incomes');
        // A closed form warns of nothing: it never records a line that counts by the other kind.
        $closed = $this->register($this->alice)->set('entry.type', 'income')->set('entry.account', $this->courant->id)->set('entry.category', $groceries->id)
            ->set('entry.amount', '3')->set('entry.label', 'Zorglub Fermé')->assertDontSee($refund);
        $closed->call('add')->assertHasErrors('entry.category');
        $closed->call('add')->assertHasErrors('entry.category');
        $this->assertSame($before, $this->written());
    }

    public function test_nothing_is_taken_for_said_that_no_answer_of_the_page_showed(): void
    {
        $groceries = $this->common('food.groceries');
        $refund = 'Sous une catégorie de dépenses, de l’argent reçu compte comme un remboursement : il diminue les dépenses de cette catégorie, et n’est pas un revenu.';
        $again = ' Validez de nouveau pour l’enregistrer.';
        $add = ['method' => 'add', 'params' => [], 'path' => ''];
        // Money received under two labels: an expense entered under one of them leaves it alone, money received takes it along (R-18).
        $this->line($this->alice, $this->courant, 1500, 'Krapotin Exemple');
        $this->line($this->alice, $this->courant, 2500, 'Zorglub Exemple');
        $entry = fn (string $label): Testable => $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)
            ->set('entry.category', $groceries->id)->set('entry.amount', '7')->set('entry.label', $label)->assertSet('announced', [0, 0, 0])->assertSet('warned', null);
        $before = $this->written();

        // A forged request: the type changed and two validations in one go. The first is refused, and so is the second —
        // what the first found is said by the answer of the page, and not taken for said before that answer.
        $page = $entry('Krapotin Exemple');
        $page->update(calls: [$add, $add], updates: ['entry.type' => 'income']);
        $page->assertHasErrors('entry.category')->assertSee('1 autre(s) opération(s) de même libellé prendront cette catégorie. '.$refund.$again)
            ->assertSeeHtml('<strong>1 autre(s) opération(s) de même libellé prendront cette catégorie.</strong>')
            ->assertSet('announced', [1, 0, 0])->assertSet('warned', 'refund');
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors()
            ->assertSee('Remboursement enregistré sur « Courant Alice », classé en « Alimentation › Courses ». 1 autre(s) opération(s) de même libellé ont pris cette catégorie.');

        // Forged as well: a validation that asks for no rendering. It is answered without a page: nothing was shown, so
        // nothing is taken for said, and the next validation is refused in its turn — with a page, which says it all.
        $before = $this->written();
        $page = $entry('Zorglub Exemple');
        $page->update(calls: [$add + ['metadata' => ['renderless' => true]]], updates: ['entry.type' => 'income']);
        $this->assertArrayNotHasKey('html', $page->effects);
        $page->assertSet('entry.type', 'income')->assertSet('announced', [0, 0, 0])->assertSet('warned', null);
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasErrors('entry.category')->assertSee('1 autre(s) opération(s) de même libellé prendront cette catégorie. '.$refund.$again)
            ->assertSet('announced', [1, 0, 0])->assertSet('warned', 'refund');
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors()
            ->assertSee('Remboursement enregistré sur « Courant Alice », classé en « Alimentation › Courses ». 1 autre(s) opération(s) de même libellé ont pris cette catégorie.');
    }

    public function test_a_nil_amount_is_never_said_to_be_a_refund_nor_an_income_made_smaller(): void
    {
        $groceries = $this->common('food.groceries');
        $salary = $this->common('work.salary');
        $refund = 'Sous une catégorie de dépenses, de l’argent reçu compte comme un remboursement';
        $less = 'Sous une catégorie de revenus, de l’argent dépensé diminue les revenus';
        $stale = 'L’avertissement affiché sur la catégorie ne vaut plus pour cette saisie. Validez de nouveau pour l’enregistrer.';
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.type', 'income')->set('entry.category', $groceries->id);

        // No amount yet: the warning is that of an amount that counts. A nil one counts nowhere (R-19): no warning, in any
        // writing of nothing, and the entry is recorded as what it is.
        $page->assertSee($refund);
        foreach (['0', '0,00', '0.0', ' 0 '] as $nothing) {
            $page->set('entry.amount', $nothing)->assertDontSee($refund)->assertDontSee($less)->assertSet('warned', null);
        }
        $page->set('entry.label', 'Zorglub Nul')->call('add')->assertHasNoErrors()
            ->assertSee('Opération de montant nul enregistrée sur « Courant Alice », classée en « Alimentation › Courses ».')
            ->assertDontSee('Remboursement enregistré')->assertDontSee('Revenu enregistré');
        $page->set('entry.type', 'expense')->set('entry.category', $salary->id)->set('entry.amount', '0')->set('entry.label', 'Zorglub Nul')->assertDontSee($less)->assertDontSee($refund)
            ->call('add')->assertHasNoErrors()
            ->assertSee('Opération de montant nul enregistrée sur « Courant Alice », classée en « Revenus d\'activité › Salaire ».')
            ->assertDontSee('Revenu négatif enregistré')->assertDontSee('Dépense enregistrée');
        // Neither of the two lines is a refund, an income or an expense: they count in no total (R-19).
        $this->assertSame([TransactionNature::Nil, TransactionNature::Nil], Transaction::query()->withNature()->where('label', 'Zorglub Nul')->get()->map(fn (Transaction $line) => $line->nature())->all());

        // The warning shown for an amount to come does not hold for a nil one typed with the validation — and the reverse:
        // no warning shown for a nil amount, and one that counts typed with the validation. Said first, either way.
        $page = $this->register($this->alice, ['saisir' => '1'])->set('entry.account', $this->courant->id)->set('entry.type', 'income')->set('entry.category', $groceries->id)
            ->set('entry.label', 'Zorglub Rien')->assertSee($refund);
        $before = $this->written();
        $page->update(calls: [['method' => 'add', 'params' => [], 'path' => '']], updates: ['entry.amount' => '0,00']);
        $page->assertHasErrors('entry.category')->assertSee($stale)->assertDontSee($refund);
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors()->assertSee('Opération de montant nul enregistrée sur « Courant Alice », classée en « Alimentation › Courses ».');

        $page->set('entry.category', $groceries->id)->set('entry.amount', '0')->set('entry.label', 'Zorglub Rien')->assertDontSee($refund);
        $before = $this->written();
        $page->update(calls: [['method' => 'add', 'params' => [], 'path' => '']], updates: ['entry.amount' => '5']);
        $page->assertHasErrors('entry.category')->assertSee($refund)->assertSee('Validez de nouveau pour l’enregistrer.');
        $this->assertSame($before, $this->written());
        $page->call('add')->assertHasNoErrors()->assertSee('Remboursement enregistré sur « Courant Alice », classé en « Alimentation › Courses ».');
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

    public function test_the_register_says_when_it_is_not_up_to_date(): void
    {
        $user = User::factory()->create();
        $html = Livewire::actingAs($user)->test(Transactions::class)->html();

        // Offline, and while a search or a filter is under way: said by words, and only for what changes the list.
        $this->assertSame(1, substr_count($html, '<div wire:offline>'));
        $this->assertStringContainsString('Hors connexion.', $html);
        $this->assertMatchesRegularExpression('/wire:loading\.class\.delay="reading" wire:target="search, [^"]*showMonth[^"]*"/', $html);
        $this->assertStringContainsString('>Recherche…</span>', $html);
        $this->assertDoesNotMatchRegularExpression('/wire:target="[^"]*selected/', $html);
    }

    public function test_every_page_that_reads_or_acts_says_it_is_offline(): void
    {
        $user = User::factory()->create();

        foreach (['/', '/analyses', '/transactions/a-categoriser', '/comptes', '/sante', '/imports', '/virements', '/categories', '/charges', '/alertes', '/credits', '/patrimoine', '/foyer'] as $address) {
            $this->assertSame(1, substr_count((string) $this->actingAs($user)->get($address)->getContent(), '<div wire:offline>'), $address);
        }
    }
}
