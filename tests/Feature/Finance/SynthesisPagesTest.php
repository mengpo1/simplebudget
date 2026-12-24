<?php

namespace Tests\Feature\Finance;

use App\Enums\AccountType;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Finance\RegisterFilter;
use App\Livewire\Analyses;
use App\Livewire\Dashboard;
use App\Livewire\Transactions;
use App\Livewire\Transfers;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The dashboard and the analyses as their readers see them (docs/FINANCE.md R-19 to R-21; DF-021;
 * INV-16, INV-18): the figures shown, the three indicators kept apart, incomplete periods said so,
 * each figure leading to its lines, and nothing of anybody else.
 *
 * A synthetic register read on 10 March 2026. Expected amounts are worked out by hand from the
 * table in setUp(): they are the text a reader sees, thin spaces included.
 */
class SynthesisPagesTest extends TestCase
{
    use RefreshDatabase;

    private Household $household;

    private User $alice;

    private User $bob;

    private Account $checking;

    private Account $savings;

    private Account $joint;

    private Account $bobChecking;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00'));
        // A component under test checks texts in order as a page fetched over HTTP does: escaped like the views.
        Testable::macro('assertSeeInOrder', fn (array $texts, bool $escape = true) => $this->assertSeeHtmlInOrder($escape ? array_map(e(...), $texts) : $texts));

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        // Known at the end of 2025: 1 000,00, 5 000,00 of savings, 200,00 in common; 300,00 for Bob.
        $this->checking = Account::factory()->ownedBy($this->alice)->opening(100000, '2025-12-31')->create(['name' => 'Courant Alice']);
        $this->savings = Account::factory()->ownedBy($this->alice)->opening(500000, '2025-12-31')->create(['name' => 'Livret Alice', 'type' => AccountType::Savings]);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(20000, '2025-12-31')->create(['name' => 'Compte commun']);
        $this->bobChecking = Account::factory()->ownedBy($this->bob)->opening(30000, '2025-12-31')->create(['name' => 'Courant Bob']);

        // Made-up labels: the dictionary knows none of them, only the choices below categorise.
        $this->actingAs($this->alice);
        $this->line($this->checking, '2025-02-10', -5000, 'Opi', 'food.groceries');
        // February 2026: 2 000,00 received; 700,00 + 80,50 + 40,00 - 10,00 refunded = 810,50 spent.
        $this->line($this->checking, '2026-02-03', 200000, 'Opa', 'work.salary');
        $this->line($this->checking, '2026-02-04', -70000, 'Opb', 'housing.rent', fixed: true);
        $this->line($this->checking, '2026-02-10', -8050, 'Opc', 'food.groceries');
        $this->line($this->joint, '2026-02-12', -4000, 'Opd', 'food.groceries');
        $this->line($this->checking, '2026-02-20', 1000, 'Ope', 'food.groceries');
        Transfer::between($this->checking, $this->savings, 10000, CarbonImmutable::parse('2026-02-25'), 'Opt');
        // March 2026, in progress: 2 100,00 received; 700,00 + 25,75 = 725,75 spent.
        $this->line($this->checking, '2026-03-03', 210000, 'Opf', 'work.salary');
        $this->line($this->checking, '2026-03-04', -70000, 'Opg', 'housing.rent');
        $this->line($this->checking, '2026-03-05', -2575, 'Oph');

        $this->actingAs($this->bob);
        $this->line($this->bobChecking, '2026-02-15', -55555, 'Opz', 'leisure');
        $this->actingAs($this->alice);
    }

    private function line(Account $account, string $on, int $cents, string $label, ?string $code = null, bool $fixed = false): Transaction
    {
        $line = Transaction::factory()->on($account)->create(['booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
        $this->assertNull($line->category_id, "The label « {$label} » must not be known to the dictionary.");
        if ($code !== null) {
            $line->categorise($this->common($code));
        }
        if ($fixed) {
            $line->fixed_charge = true;
            $line->save();
        }

        return $line;
    }

    private function common(string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', $code)->sole();
    }

    /** An amount as the pages print it: "1 234,56 €". */
    private function euros(string $amount): string
    {
        return str_replace(' ', "\u{202F}", $amount)."\u{00A0}€";
    }

    /**
     * @param  array<string, string>  $query
     */
    private function dashboard(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Dashboard::class);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function analyses(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Analyses::class);
    }

    public function test_the_home_page_shows_the_month_in_progress_and_says_it_is_not_over(): void
    {
        $this->actingAs($this->alice)->get('/')
            ->assertOk()
            ->assertSee('<h1>Accueil</h1>', false)
            ->assertSee('Mars 2026')
            ->assertSee('Période incomplète')
            ->assertSee('La période n’est pas terminée : elle va jusqu’au 31/03/2026.')
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('2 100,00'), 'Dépenses effectuées', $this->euros('725,75'), 'Entrées de fonds', $this->euros('0,00')])
            // The three indicators, each under its own name: 2 100,00 - 725,75; the balances of today; no fixed charge marked.
            ->assertSeeInOrder(['Solde des flux', $this->euros('1 374,25'), 'Reste à vivre après charges fixes', 'incomplet', 'Liquidités disponibles au 10/03/2026', $this->euros('3 663,75')])
            ->assertSee('Compte commun ('.$this->euros('160,00').'), Courant Alice ('.$this->euros('3 503,75').')', false)
            ->assertSeeInOrder(['Logement', $this->euros('700,00'), '96,5', 'Non catégorisé', $this->euros('25,75'), '3,5'])
            ->assertSee('1 opération(s) sans catégorie')
            // The accounts of the reader, as before — in the page itself, after the menu, which names them too.
            ->assertSeeInOrder(['<main', 'Soldes de mes comptes'], false)->assertSeeInOrder(['<main', 'Livret Alice'], false)
            ->assertDontSee('Courant Bob')->assertDontSee('555,55')
            // Without the links the menu gives already (REC-008).
            ->assertDontSee('Saisir ou consulter des opérations') // harness:absent-on-purpose link removed from the home page as a duplicate of the menu (REC-008)
            ->assertDontSee('Gérer les comptes'); // harness:absent-on-purpose link removed from the home page as a duplicate of the menu (REC-008)
    }

    public function test_a_finished_month_gives_its_totals_and_three_distinct_indicators(): void
    {
        $page = $this->dashboard($this->alice, ['periode' => 'last-month'])
            ->assertSee('Février 2026')
            ->assertDontSee('Période incomplète')
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('2 000,00'), 'Dépenses effectuées', $this->euros('810,50')])
            // 2 000,00 - 810,50; 2 129,50 + 160,00 at the end of February; 2 000,00 - the rent marked as fixed.
            ->assertSeeInOrder(['Solde des flux', $this->euros('1 189,50'), 'Reste à vivre après charges fixes', $this->euros('1 300,00'), 'Liquidités disponibles au 28/02/2026', $this->euros('2 289,50')])
            ->assertSee('1 charge(s) fixe(s) payée(s)')
            ->assertSee('s\'il en manque, ce reste est surestimé', false)
            // The transfer to the savings is neither an expense nor funds leaving what Alice sees.
            ->assertSeeInOrder(['Sorties de fonds', $this->euros('0,00')])
            ->assertSeeInOrder(['Logement', $this->euros('700,00'), '86,4', 'Alimentation', $this->euros('110,50'), '13,6'])
            ->assertDontSee('sans catégorie');

        // Each figure leads to its lines: same days, same nature, same category.
        $food = $this->common('food')->id;
        $page->assertSeeHtml('/transactions?du=2026-02-01&amp;au=2026-02-28&amp;type=expense&amp;categorie='.$food)
            ->assertSeeHtml('/transactions?du=2026-02-01&amp;au=2026-02-28&amp;type=income')
            ->assertSeeHtml('/transactions?du=2026-02-01&amp;au=2026-02-28&amp;fixe=1');
        Livewire::actingAs($this->alice)->withQueryParams(['du' => '2026-02-01', 'au' => '2026-02-28', 'type' => 'expense', 'categorie' => $food])->test(Transactions::class)
            ->assertSee('Opc')->assertSee('Opd')->assertSee('Ope')->assertDontSee('Opb')->assertDontSee('Opa')->assertDontSee('Opi');

        // The year in progress, and the one before: older than the data.
        $page->set('period', 'this-year')->assertSee('2026')->assertSee('La période n’est pas terminée')
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('4 100,00'), 'Dépenses effectuées', $this->euros('1 536,25')]);
        $page->set('period', 'last-year')
            ->assertSee('Les données de « Courant Alice » commencent le 10/02/2025 : la période commence avant.')
            ->assertSee('Les données de « Compte commun » et « Livret Alice » commencent le 31/12/2025')
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('0,00'), 'Dépenses effectuées', $this->euros('50,00')]);
    }

    public function test_a_custom_period_and_a_choice_of_accounts(): void
    {
        $page = $this->dashboard($this->alice)->set('period', 'custom')
            ->assertSee('Choisissez le premier et le dernier jour de la période.')
            ->assertDontSee('Solde des flux');

        // The first half of February: the refund of the 20th is not in it. 700,00 + 80,50 + 40,00.
        $page->set('from', '2026-02-01')->set('to', '2026-02-15')->assertHasNoErrors()
            ->assertSee('Du 01/02/2026 au 15/02/2026')
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('820,50')]);
        $page->set('to', '2026-01-31')->assertHasErrors('period')->assertDontSee('Solde des flux');
        $page->set('to', '2026-02-31')->assertHasErrors('period')->assertDontSee('Solde des flux');

        // The joint account alone: 40,00 spent, 160,00 there, and no fixed charge marked on it.
        $page = $this->dashboard($this->alice, ['periode' => 'last-month'])->call('toggleAccount', $this->joint->id)
            ->assertSet('accounts', $this->joint->id)
            ->assertSee('1 compte(s) pris en compte.')
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('0,00'), 'Dépenses effectuées', $this->euros('40,00')])
            ->assertSeeInOrder(['Reste à vivre après charges fixes', 'incomplet', 'Liquidités disponibles au 28/02/2026', $this->euros('160,00')])
            ->assertSeeHtml('/transactions?compte='.$this->joint->id.'&amp;du=2026-02-01&amp;au=2026-02-28&amp;type=expense');
        // With the current account, the transfer to the savings leaves the perimeter: 100,00 of funds going out.
        $page->call('toggleAccount', $this->checking->id)
            ->assertSee('2 compte(s) pris en compte.')
            ->assertSeeInOrder(['Sorties de fonds', $this->euros('100,00')])
            ->assertSeeInOrder(['Solde des flux', $this->euros('1 089,50')]);
        $page->call('toggleAccount', $this->joint->id)->call('toggleAccount', $this->checking->id)->assertSet('accounts', '')
            ->assertSee('Aucun compte coché');

        // The savings alone: an account not counted as available gives no available cash, and says so.
        $this->dashboard($this->alice, ['periode' => 'last-month', 'comptes' => $this->savings->id])
            ->assertSeeInOrder(['Entrées de fonds', $this->euros('100,00'), 'Liquidités disponibles', 'aucun compte', 'retenu comme disponible']);
    }

    public function test_an_unknown_balance_and_an_archived_account_on_the_dashboard(): void
    {
        Account::factory()->ownedBy($this->alice)->opening(null, null)->create(['name' => 'Ancien compte']);

        $this->dashboard($this->alice, ['periode' => 'last-month'])
            ->assertSee('Période incomplète')->assertSee('« Ancien compte » n’a encore aucune donnée.')
            // Still 2 289,50, said to be partial: the unknown balance is not a zero.
            ->assertSeeInOrder(['Liquidités disponibles', $this->euros('2 289,50'), 'partiel', 'Ancien compte (solde inconnu)', 'Un solde inconnu n\'est pas compté pour zéro'], false);
        $this->dashboard($this->alice, ['periode' => 'last-month', 'comptes' => Account::query()->where('name', 'Ancien compte')->value('id')])
            ->assertSeeInOrder(['Liquidités disponibles', 'inconnu', 'Ancien compte (solde inconnu)']);

        // Archived, the joint account leaves the lists of the home page and keeps its place in the totals.
        $this->joint->forceFill(['archived_at' => now()])->save();
        $this->dashboard($this->alice, ['periode' => 'last-month'])
            ->assertDontSee('Compte commun')
            ->assertSee('comptes archivés compris')
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('810,50')])
            ->assertSeeInOrder(['Liquidités disponibles', $this->euros('2 289,50'), '1 compte(s) archivé(s)']);
    }

    public function test_the_dashboard_of_others_holds_nothing_of_alice(): void
    {
        $private = ['Courant Alice', 'Livret Alice', $this->euros('2 000,00'), $this->euros('810,50'), $this->euros('700,00'), 'Opb'];

        // Bob: the joint account and his own. 40,00 + 555,55; 160,00 + 300,00 - 555,55.
        $bob = $this->dashboard($this->bob, ['periode' => 'last-month'])
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('0,00'), 'Dépenses effectuées', $this->euros('595,55')])
            ->assertSeeInOrder(['Liquidités disponibles', '-'.$this->euros('95,55')])
            ->assertSeeInOrder(['Loisirs et vacances', $this->euros('555,55'), 'Alimentation', $this->euros('40,00')]);
        // Naming the accounts of Alice in the address ticks nothing: every account of Bob counts, and only his.
        $named = $this->dashboard($this->bob, ['periode' => 'last-month', 'comptes' => $this->checking->id.','.$this->savings->id])
            ->assertSee('Aucun compte coché')
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('595,55')]);
        $toggled = $this->dashboard($this->bob, ['periode' => 'last-month'])->call('toggleAccount', $this->checking->id)
            ->assertSee('Aucun compte coché')
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('595,55')]);
        foreach ([$bob, $named, $toggled] as $page) {
            foreach ($private as $text) {
                $page->assertDontSee($text);
            }
        }

        // A stranger and an administrator see no account, and no figure.
        $carol = User::factory()->inHousehold(Household::factory()->create())->create();
        foreach ([$carol, User::factory()->admin()->create()] as $reader) {
            foreach ([[], ['periode' => 'this-year', 'comptes' => $this->checking->id.','.$this->joint->id.','.$this->bobChecking->id]] as $query) {
                $page = $this->dashboard($reader, $query)->assertDontSee('Solde des flux')->assertDontSee('€')->assertDontSee('Compte commun');
                foreach ($private as $text) {
                    $page->assertDontSee($text);
                }
            }
            $this->actingAs($reader)->get('/')->assertOk()->assertSee('Aucun compte')->assertDontSee('Compte commun')->assertDontSee('Courant');
            $this->actingAs($reader)->get('/analyses?comptes='.$this->checking->id)->assertOk()->assertSee('Aucun compte à analyser')->assertDontSee('€')->assertDontSee('Courant');
        }
    }

    public function test_the_analyses_compare_the_month_in_progress_with_the_one_before(): void
    {
        $this->actingAs($this->alice)->get('/analyses')
            ->assertOk()
            ->assertSee('Mars 2026 comparé à février 2026')
            ->assertSee('Mars 2026 : période incomplète.')
            ->assertSee('La comparaison ne porte pas sur deux périodes complètes')
            ->assertDontSee('Février 2026 : période incomplète.')
            ->assertSeeInOrder(['Février 2026', 'Mars 2026 (incomplète)', 'Écart', 'Variation'])
            // Amount of each month, gap, change: 100,00 on 2 000,00; -84,75 on 810,50; 184,75 on 1 189,50.
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('2 000,00'), $this->euros('2 100,00'), $this->euros('100,00'), "+5,0\u{00A0}%"])
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('810,50'), $this->euros('725,75'), '-'.$this->euros('84,75'), "-10,5\u{00A0}%"])
            ->assertSeeInOrder(['Solde des flux', $this->euros('1 189,50'), $this->euros('1 374,25'), $this->euros('184,75'), "+15,5\u{00A0}%"])
            // By category, with sub-categories; nothing spent before means no percentage.
            ->assertSeeInOrder(['Dépenses par catégorie', 'Logement', $this->euros('700,00'), $this->euros('700,00'), $this->euros('0,00'), "0,0\u{00A0}%", 'Loyer et charges'])
            ->assertSeeInOrder(['Alimentation', $this->euros('110,50'), $this->euros('0,00'), '-'.$this->euros('110,50'), "-100,0\u{00A0}%", 'Courses'])
            ->assertSeeInOrder(['Non catégorisé', $this->euros('0,00'), $this->euros('25,75'), $this->euros('25,75'), '—', 'Revenus par catégorie'])
            ->assertSeeInOrder(['Revenus par catégorie', "Revenus d'activité", $this->euros('2 000,00'), $this->euros('2 100,00'), "+5,0\u{00A0}%", 'Salaire'], false)
            ->assertSeeInOrder(['Répartition des dépenses — mars 2026', 'Logement', '96,5', 'Non catégorisé', '3,5'])
            // Month by month: each column tells its amount and leads to its lines.
            ->assertSee('Février 2026 : '.$this->euros('810,50'))
            ->assertSee('Mars 2026 : '.$this->euros('725,75').' (mois non terminé)')
            ->assertSee('Février 2026 : '.$this->euros('2 000,00'))
            // Before the data of an account start, a month of nothing is not a month without expense: it is said so.
            ->assertSee('Avril 2025 : '.$this->euros('0,00').' (données incomplètes)')
            ->assertSee('Décembre 2025 : '.$this->euros('0,00').' (données incomplètes)')
            ->assertSee('Janvier 2026 : '.$this->euros('0,00'))
            ->assertDontSee('Janvier 2026 : '.$this->euros('0,00').' (')
            ->assertDontSee('Mars 2025 :') // the twelve months shown here start in April 2025
            ->assertSee('Montant partiel : mois non terminé, ou antérieur aux premières données')
            ->assertSeeHtml('/transactions?du=2026-02-01&amp;au=2026-02-28&amp;type=expense&amp;categorie='.$this->common('food')->id)
            ->assertSeeHtml('/transactions?du=2026-03-01&amp;au=2026-03-31&amp;type=expense&amp;categorie=none')
            ->assertDontSee('555,55')->assertDontSee('Courant Bob');
    }

    public function test_a_period_in_progress_is_compared_at_equal_dates(): void
    {
        // The 10th of March: nine days of March are over. Whole periods unless asked otherwise.
        // One gesture: a link that says up to which day the days are compared (AD-036).
        $this->analyses($this->alice)->assertSeeInOrder(['Période en cours', 'Périodes entières', 'À date égale, jusqu’au 09/03'])
            ->assertSeeHtml('/analyses?periode=2026-03&amp;date-egale=1')->assertDontSee('Comparaison à date égale.')
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('810,50'), $this->euros('725,75')]);

        // Asked: the first nine days of March beside the first nine of February — 2 000,00 received and the rent
        // of 700,00, nothing else yet. The dates are written; the day in progress is said to be left out.
        $this->analyses($this->alice, ['date-egale' => '1'])
            ->assertSee('Du 01/03/2026 au 09/03/2026 comparé à la période du 01/02/2026 au 09/02/2026')
            ->assertSeeInOrder(['Comparaison à date égale.', '9 jour(s) terminé(s) de la période en cours, du 01/03/2026 au 09/03/2026, comparé(s) à la même partie de la période de référence, du 01/02/2026 au 09/02/2026.', 'La journée en cours n\'est pas comptée'], false)
            ->assertDontSee('période incomplète')->assertDontSee('elle est prise en entier')
            ->assertSeeInOrder(['Du 01/02/2026 au 09/02/2026', 'Du 01/03/2026 au 09/03/2026', 'Écart', 'Variation'])
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('2 000,00'), $this->euros('2 100,00'), $this->euros('100,00'), "+5,0\u{00A0}%"])
            // 25,75 more on 700,00: 3,7 % (3,68); 74,25 more on 1 300,00: 5,7 % (5,71).
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('700,00'), $this->euros('725,75'), $this->euros('25,75'), "+3,7\u{00A0}%"])
            ->assertSeeInOrder(['Solde des flux', $this->euros('1 300,00'), $this->euros('1 374,25'), $this->euros('74,25'), "+5,7\u{00A0}%"])
            ->assertSeeInOrder(['Dépenses par catégorie', 'Logement', $this->euros('700,00'), $this->euros('700,00'), 'Non catégorisé', $this->euros('0,00'), $this->euros('25,75')])
            ->assertDontSee('Alimentation')
            // Each figure leads to the lines of the days compared, and the twelve months stay whole months.
            ->assertSeeHtml('/transactions?du=2026-02-01&amp;au=2026-02-09&amp;type=expense')
            ->assertSeeHtml('/transactions?du=2026-03-01&amp;au=2026-03-09&amp;type=expense')
            ->assertSee('Février 2026 : '.$this->euros('810,50'))
            ->assertSee('Mars 2026 : '.$this->euros('725,75').' (mois non terminé)');
        // The same nine days a year earlier: nothing was spent then.
        $this->analyses($this->alice, ['date-egale' => '1', 'reference' => 'year-before'])
            ->assertSee('Du 01/03/2026 au 09/03/2026 comparé à la période du 01/03/2025 au 09/03/2025')
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('0,00'), $this->euros('725,75'), $this->euros('725,75'), '—']);
        // The year so far beside the year before up to the same day: 50,00 spent on 10 February 2025; 810,50 + 725,75 in 2026.
        $this->analyses($this->alice, ['date-egale' => '1', 'par' => 'year'])
            ->assertSee('Du 01/01/2026 au 09/03/2026 comparé à la période du 01/01/2025 au 09/03/2025')
            ->assertSeeInOrder(['Comparaison à date égale.', '68 jour(s) terminé(s)'])
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('0,00'), $this->euros('4 100,00'), $this->euros('4 100,00'), '—'])
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('50,00'), $this->euros('1 536,25'), $this->euros('1 486,25')]);

        // A finished period is compared whole, whatever the address asks: there is nothing to cut.
        $this->analyses($this->alice, ['date-egale' => '1', 'periode' => '2026-02'])
            ->assertSee('Février 2026 comparé à janvier 2026')->assertDontSee('Comparaison à date égale.')->assertDontSee('À date égale')->assertDontSee('Période en cours')
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('0,00'), $this->euros('810,50')]);
        $this->analyses($this->alice, ['date-egale' => "\xff"])->assertOk()->assertSee('Mars 2026 comparé à février 2026');
        // Bob at equal dates: the joint account and his own, on which nothing moved in those nine days.
        $this->analyses($this->bob, ['date-egale' => '1'])->assertSee('Comparaison à date égale.')
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('0,00'), $this->euros('0,00')])
            ->assertDontSee('700,00')->assertDontSee('725,75')->assertDontSee('Courant Alice');
    }

    public function test_equal_dates_at_the_edges_of_a_month(): void
    {
        // The first day of a month: none of its days is over, the whole periods are compared and it is said.
        $this->travelTo(CarbonImmutable::parse('2026-04-01 09:00'));
        $this->analyses($this->alice, ['date-egale' => '1'])
            ->assertSee('Avril 2026 comparé à mars 2026')
            ->assertSee('Aucun jour de la période en cours n\'est encore terminé : la comparaison porte sur les périodes entières.', false)
            ->assertDontSee('Comparaison à date égale.')
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('725,75'), $this->euros('0,00')]);

        // The last day of March: thirty days are over; February has twenty-eight and is taken whole.
        $this->travelTo(CarbonImmutable::parse('2026-03-31 09:00'));
        $this->analyses($this->alice, ['date-egale' => '1'])
            ->assertSee('Du 01/03/2026 au 30/03/2026 comparé à février 2026')
            ->assertSeeInOrder(['Comparaison à date égale.', '30 jour(s) terminé(s)', 'La période de référence est plus courte (28 jours) : elle est prise en entier.'])
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('810,50'), $this->euros('725,75'), '-'.$this->euros('84,75')]);

        // The second day: one day over, beside the first day of the month before.
        $this->travelTo(CarbonImmutable::parse('2026-03-02 09:00'));
        $this->analyses($this->alice, ['date-egale' => '1'])
            ->assertSee('Du 01/03/2026 au 01/03/2026 comparé à la période du 01/02/2026 au 01/02/2026')
            ->assertSeeInOrder(['Comparaison à date égale.', '1 jour(s) terminé(s)'])
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('0,00'), $this->euros('0,00')]);
    }

    public function test_exceptional_expenses_are_shown_apart_and_stay_in_the_expenses(): void
    {
        // The purchase of 25,75 of March is said exceptional: still spent, and shown apart.
        $purchase = Transaction::query()->where('label', 'Oph')->sole();
        $purchase->exceptional = true;
        $purchase->save();

        $this->analyses($this->alice)
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('810,50'), $this->euros('725,75'), '-'.$this->euros('84,75')])
            ->assertSeeInOrder(['dont dépenses ordinaires', $this->euros('810,50'), $this->euros('700,00'), '-'.$this->euros('110,50')])
            ->assertSeeInOrder(['dont dépenses exceptionnelles', $this->euros('0,00'), $this->euros('25,75'), $this->euros('25,75'), '—', 'Entrées de fonds'])
            ->assertSeeInOrder(['Solde des flux', $this->euros('1 189,50'), $this->euros('1 374,25')])
            ->assertSeeHtml('/transactions?du=2026-03-01&amp;au=2026-03-31&amp;exceptionnelle=1');
        $listed = Livewire::actingAs($this->alice)->withQueryParams(['du' => '2026-03-01', 'au' => '2026-03-31', 'exceptionnelle' => '1'])->test(Transactions::class)->viewData('lines');
        $this->assertSame([$purchase->id], $listed->pluck('id')->all());
        $this->dashboard($this->alice)->assertSeeInOrder(['Dépenses exceptionnelles', $this->euros('25,75'), '1 opération(s)']);
    }

    public function test_a_month_beside_the_same_month_a_year_earlier_and_a_year_beside_another(): void
    {
        // February 2026 and February 2025, when only 50,00 of groceries are known — and not the whole month.
        $page = $this->analyses($this->alice, ['periode' => '2026-02', 'reference' => 'year-before'])
            ->assertSee('Février 2026 comparé à février 2025')
            ->assertSee('Février 2025 : période incomplète.')
            ->assertSee('Les données de « Courant Alice » commencent le 10/02/2025 : la période commence avant.')
            ->assertDontSee('Février 2026 : période incomplète.')
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('0,00'), $this->euros('2 000,00'), $this->euros('2 000,00'), '—'])
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('50,00'), $this->euros('810,50'), $this->euros('760,50'), "+1521,0\u{00A0}%"])
            ->assertSeeInOrder(['Alimentation', $this->euros('50,00'), $this->euros('110,50'), $this->euros('60,50'), "+121,0\u{00A0}%"]);

        // Any other month: the reference comes first, the month studied second. 810,50 - 725,75 on 725,75.
        $page->set('reference', '2026-03')->assertSee('Février 2026 comparé à mars 2026')
            ->assertSeeInOrder(['Mars 2026 (incomplète)', 'Février 2026', 'Dépenses effectuées', $this->euros('725,75'), $this->euros('810,50'), $this->euros('84,75'), "+11,7\u{00A0}%"]);
        // The month before, by default.
        $page->set('reference', '')->assertSee('Février 2026 comparé à janvier 2026')
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('0,00'), $this->euros('810,50'), $this->euros('810,50'), '—']);
        // A month written with a line break after it is not a month: the month before, as by default.
        $page->set('reference', "2026-03\n")->assertSee('Février 2026 comparé à janvier 2026')->assertDontSee('comparé à mars 2026');

        // Two years: a year is not compared with a month, the choices start again.
        $page->set('unit', 'year')->assertSet('studied', '')->assertSet('reference', '')
            ->assertSee('2026 comparé à 2025')
            ->assertSee('2026 : période incomplète.')->assertSee('2025 : période incomplète.')
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('0,00'), $this->euros('4 100,00'), '—'])
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('50,00'), $this->euros('1 536,25'), $this->euros('1 486,25'), "+2972,5\u{00A0}%"])
            // The twelve months of the year studied.
            ->assertSee('Janvier 2026 : '.$this->euros('0,00'))->assertSee('Mars 2026 : '.$this->euros('725,75').' (mois non terminé)')
            // A month to come has no amount: it is not drawn, and not said to be zero (R-21, R-28).
            ->assertSee('Décembre 2026 : à venir')->assertDontSee('Décembre 2026 : '.$this->euros('0,00'))
            ->assertDontSee('Décembre 2025 :');
        $page->set('studied', '2025')->assertSee('2025 comparé à 2024')
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('0,00'), $this->euros('50,00')]);

        // One account only.
        $this->analyses($this->alice, ['periode' => '2026-02', 'comptes' => $this->joint->id])
            ->assertSee('1 compte(s) pris en compte.')
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('0,00'), $this->euros('40,00')])
            ->assertSeeHtml('/transactions?compte='.$this->joint->id.'&amp;du=2026-02-01&amp;au=2026-02-28&amp;type=expense');
    }

    public function test_the_analyses_of_others_hold_nothing_of_alice_whatever_the_address_says(): void
    {
        $private = ['Courant Alice', 'Livret Alice', $this->euros('2 000,00'), $this->euros('810,50'), $this->euros('700,00'), $this->euros('725,75'), 'Logement'];

        // Bob in February: 40,00 on the joint account and 555,55 of his own.
        $pages = [
            $this->analyses($this->bob, ['periode' => '2026-02']),
            $this->analyses($this->bob, ['periode' => '2026-02', 'comptes' => $this->checking->id.','.$this->savings->id]),
            $this->analyses($this->bob, ['periode' => '2026-02'])->call('toggleAccount', $this->checking->id),
        ];
        foreach ($pages as $page) {
            $page->assertSee('Aucun compte coché')
                ->assertSeeInOrder(['Dépenses effectuées', $this->euros('0,00'), $this->euros('595,55')])
                ->assertSeeInOrder(['Loisirs et vacances', $this->euros('555,55'), 'Alimentation', $this->euros('40,00')])
                ->assertSee('Février 2026 : '.$this->euros('595,55'));
            foreach ($private as $text) {
                $page->assertDontSee($text);
            }
        }

        // Whatever is typed in the address is read as a choice or as nothing; never an error, never more data.
        foreach ([$this->alice, $this->bob] as $reader) {
            foreach ([
                ['par' => 'siècle', 'periode' => '2026-13', 'reference' => 'demain'],
                ['periode' => '0000-00', 'reference' => '99999-01', 'comptes' => 'tout,'.$this->checking->id.',,'],
                ['par' => 'year', 'periode' => '1899', 'reference' => '2200'],
                ['par' => "\xff", 'periode' => "\xc3\x28", 'reference' => "\xff\xfe", 'comptes' => "\xff"],
            ] as $query) {
                $this->analyses($reader, $query)->assertOk()->assertSee('comparé à');
            }
            $this->dashboard($reader, ['periode' => "\xff", 'du' => "\xc3\x28", 'au' => 'hier', 'comptes' => "\xff,abc"])->assertOk()->assertSee('Mars 2026');
            $this->dashboard($reader, ['periode' => 'custom', 'du' => '2026-02-30', 'au' => "\xff"])->assertOk()->assertDontSee('Solde des flux');
        }

        $this->app['auth']->forgetGuards();
        $this->get('/analyses')->assertRedirect('/login');
    }

    public function test_an_amount_at_the_limit_of_what_is_entered_breaks_no_page(): void
    {
        // The largest amount a form accepts, entered by another member on the joint account.
        $this->actingAs($this->bob);
        Transaction::factory()->on($this->joint)->create(['booked_on' => '2026-03-02', 'amount_cents' => -99999999999999999, 'label' => 'Opx']);
        Transaction::factory()->on($this->joint)->create(['booked_on' => '2026-02-02', 'amount_cents' => 99999999999999999, 'label' => 'Opy']);

        foreach ([$this->alice, $this->bob] as $reader) {
            // Whole numbers to the cent; no share, no change and no bar is made up from what cannot be computed exactly.
            $this->actingAs($reader)->get('/')->assertOk()->assertSee('<h1>Accueil</h1>', false)->assertSee('999'."\u{202F}".'999'."\u{202F}".'999');
            $this->actingAs($reader)->get('/?periode=last-month')->assertOk()->assertSee('Février 2026');
            $this->actingAs($reader)->get('/analyses')->assertOk()->assertSee('Mars 2026 comparé à février 2026');
            $this->actingAs($reader)->get('/analyses?par=year')->assertOk()->assertSee('2026 comparé à 2025');
        }
        // February: 2 000,00 and 999 999 999 999 999,99 received; no change is worked out from such a gap.
        $this->analyses($this->alice)->assertSeeInOrder(['Revenus encaissés', $this->euros('1 000 000 000 001 999,99'), $this->euros('2 100,00'), '—', 'Dépenses effectuées']);
    }

    public function test_each_figure_leads_to_exactly_the_lines_it_counts(): void
    {
        // February, more eventful: money sent to an account that is not tracked, money received from one,
        // and two marks of fixed charge on lines that then stop being expenses.
        $sent = $this->line($this->checking, '2026-02-21', -30000, 'Zversement', fixed: true);
        Transfer::ofSingleLeg($sent, confirmed: true);
        $received = $this->line($this->joint, '2026-02-22', 2000, 'Zrecu');
        Transfer::ofSingleLeg($received, confirmed: true);
        $givenBack = $this->line($this->checking, '2026-02-23', -5000, 'Zrendu', fixed: true);
        $givenBack->categorise($this->common('other-income'));

        $filters = ['du' => '2026-02-01', 'au' => '2026-02-28'];
        $listed = fn (User $reader, array $more) => Livewire::actingAs($reader)->withQueryParams($filters + $more)->test(Transactions::class)->viewData('lines');
        $sum = fn (User $reader, array $more) => [$listed($reader, $more)->count(), $listed($reader, $more)->sum('amount_cents')];

        // Income 2 000,00 - 50,00 given back; the only fixed charge left is the rent; 300,00 went out, 20,00 came in.
        $this->dashboard($this->alice, ['periode' => 'last-month'])
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('1 950,00'), 'Dépenses effectuées', $this->euros('810,50'), 'Entrées de fonds', $this->euros('20,00'), 'Sorties de fonds', $this->euros('300,00')])
            ->assertSeeInOrder(['Reste à vivre après charges fixes', $this->euros('1 250,00'), '1 charge(s) fixe(s) payée(s)', $this->euros('700,00')])
            ->assertSeeHtml('/transactions?du=2026-02-01&amp;au=2026-02-28&amp;type=funds_in')
            ->assertSeeHtml('/transactions?du=2026-02-01&amp;au=2026-02-28&amp;type=funds_out')
            ->assertDontSee('Autres catégories'); // harness:absent-on-purpose every category keeps its own row: none is ever gathered under such a name
        $totals = Analysis::totals(Period::month(2026, 2));

        // The register, asked through the links of the page, lists the lines of each figure and no other.
        $this->assertSame([4, $totals['expense']], $sum($this->alice, ['type' => 'expense']));
        $this->assertSame([2, $totals['income']], $sum($this->alice, ['type' => 'income']));
        $this->assertSame([1, $totals['funds_in']], $sum($this->alice, ['type' => 'funds_in']));
        $this->assertSame([1, $totals['funds_out']], $sum($this->alice, ['type' => 'funds_out']));
        $this->assertSame([1, $totals['fixed_charges']], $sum($this->alice, ['fixe' => '1']));
        $this->assertSame([[1, 2000], [1, -30000], [1, -70000]], [$sum($this->alice, ['type' => 'funds_in']), $sum($this->alice, ['type' => 'funds_out']), $sum($this->alice, ['fixe' => '1'])]);
        $this->assertSame(4, $listed($this->alice, ['type' => 'transfer'])->count(), 'Both lines of the transfer to the savings, and the two transfers of one line.');
        foreach (Analysis::byCategory(Period::month(2026, 2)) as $kind => $rows) {
            foreach ($rows as $row) {
                $this->assertSame([$row['count'], $row['total']], $sum($this->alice, ['type' => $kind, 'categorie' => $row['category']?->id ?? 'none']), $row['category']?->name ?? 'Non catégorisé');
            }
        }
        $this->assertSame($totals['uncategorised'], $listed($this->alice, ['categorie' => 'none'])->count());

        // With a narrower choice of accounts the same transfer changes side, on the page and in the register alike.
        foreach ([[$this->checking], [$this->savings], [$this->joint], [$this->checking, $this->joint]] as $accounts) {
            $ids = implode(',', array_map(fn (Account $account) => $account->id, $accounts));
            $narrow = Analysis::totals(Period::month(2026, 2), $accounts);
            $this->assertSame($narrow['funds_in'], $sum($this->alice, ['compte' => $ids, 'type' => 'funds_in'])[1]);
            $this->assertSame($narrow['funds_out'], $sum($this->alice, ['compte' => $ids, 'type' => 'funds_out'])[1]);
            $this->assertSame($narrow['expense'], $sum($this->alice, ['compte' => $ids, 'type' => 'expense'])[1]);
        }
        // The current account alone: 300,00 sent away and 100,00 to the savings.
        $this->assertSame([2, -40000], $sum($this->alice, ['compte' => $this->checking->id, 'type' => 'funds_out']));
        $this->assertSame([1, 10000], $sum($this->alice, ['compte' => $this->savings->id, 'type' => 'funds_in']));

        // Bob finds the 20,00 received on the joint account, and nothing of the accounts of Alice — even named.
        $this->assertSame([1, 2000], $sum($this->bob, ['type' => 'funds_in']));
        $this->assertSame([0, 0], $sum($this->bob, ['type' => 'funds_out']));
        $this->assertSame([0, 0], $sum($this->bob, ['compte' => $this->checking->id, 'type' => 'funds_out']));
        $this->assertSame([0, 0], $sum($this->bob, ['compte' => $this->checking->id.','.$this->savings->id, 'type' => 'funds_in']));

        // A mark that no longer counts comes off; a line that is no expense takes none.
        $register = Livewire::actingAs($this->alice)->test(Transactions::class);
        $register->call('markFixed', $sent->id, true)->assertHasErrors('register');
        $register->call('markFixed', $sent->id, false)->assertHasNoErrors();
        $register->set('selected', [$givenBack->id])->call('markSelectedFixed', false)->assertHasNoErrors();
        $this->assertSame([null, null], [$sent->refresh()->fixed_charge, $givenBack->refresh()->fixed_charge]);
        $register->call('markFixed', $sent->id, false)->assertHasErrors('register');
        // A refund marked as a fixed charge lowers them: 700,00 - 10,00, and what is left grows by as much.
        $refund = Transaction::query()->where('label', 'Ope')->sole();
        $register->call('markFixed', $refund->id, true)->assertHasNoErrors();
        $this->assertSame([-69000, 2, 126000], array_values(array_intersect_key(Analysis::totals(Period::month(2026, 2)), array_flip(['fixed_charges', 'fixed_count', 'left_after_fixed_charges']))));
        $this->assertSame([2, -69000], $sum($this->alice, ['fixe' => '1']));
    }

    public function test_shares_are_parts_of_what_is_above_zero(): void
    {
        // March: 700,00 of rent, 25,75 without category, and a category that got more back than it spent.
        $this->line($this->checking, '2026-03-06', 4000, 'Zavoir', 'food.groceries');

        $this->dashboard($this->alice)
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('685,75')])
            // 700,00 and 25,75 of 725,75: 96,5 % and 3,5 %. The category below zero has an amount and no share.
            ->assertSeeInOrder(['Logement', $this->euros('700,00'), '96,5', 'Non catégorisé', $this->euros('25,75'), '3,5', 'Alimentation', '-'.$this->euros('40,00'), '—']);
        $this->analyses($this->alice)
            ->assertSeeInOrder(['Répartition des dépenses — mars 2026', 'Logement', '96,5', 'Non catégorisé', '3,5', 'Alimentation', '-'.$this->euros('40,00'), '—']);

        // Nothing above zero: no share at all, and no error.
        $this->dashboard($this->alice, ['periode' => 'custom', 'du' => '2026-03-06', 'au' => '2026-03-06'])
            ->assertSeeInOrder(['Dépenses effectuées', '-'.$this->euros('40,00'), 'Alimentation', '-'.$this->euros('40,00'), '—']);
    }

    public function test_monthly_columns_draw_any_amounts(): void
    {
        $column = fn (string $label, int $amount) => ['label' => $label, 'year' => '2026', 'amount' => $amount, 'soft' => false, 'href' => '/transactions', 'title' => "{$label} : {$amount}"];
        $draw = fn (array $columns) => view('livewire.partials.columns', ['columns' => $columns, 'name' => 'Essai'])->render();

        // No column, and columns of nothing: an axis, no bar.
        $this->assertStringNotContainsString('<path', $draw([]));
        $this->assertStringNotContainsString('<path', $draw([$column('janv.', 0), $column('févr.', 0)]));
        // Amounts on both sides of zero: one bar each, the axis of zero between them, and ticks that are whole euros.
        $both = $draw([$column('janv.', 120000), $column('févr.', -30000), $column('mars', 0)]);
        $this->assertSame(2, substr_count($both, '<path'));
        $this->assertSame(1, substr_count($both, 'class="axis"'));
        $this->assertStringContainsString('>-500'."\u{00A0}".'€<', $both);
        $this->assertStringContainsString('>1'."\u{202F}".'500'."\u{00A0}".'€<', $both);
        // Only amounts below zero, and amounts at the limit of what is entered.
        $this->assertSame(2, substr_count($draw([$column('janv.', -100000), $column('févr.', -250000)]), '<path'));
        // An amount too small to show at this scale draws nothing; its figure is in the title and in the table.
        $this->assertSame(1, substr_count($draw([$column('janv.', -1), $column('févr.', -250000)]), '<path'));
        $this->assertSame(2, substr_count($draw([$column('janv.', 99999999999999999), $column('févr.', -99999999999999999)]), '<path'));
    }

    public function test_today_is_the_day_of_the_calendar_of_the_installation(): void
    {
        // Half past midnight in Paris on the 1st of April — still the 31st of March in universal time.
        $this->travelTo(CarbonImmutable::parse('2026-04-01 00:30', 'Europe/Paris'));
        $this->dashboard($this->alice)->assertSee('Avril 2026')->assertSee('La période n’est pas terminée : elle va jusqu’au 30/04/2026.');
        $this->dashboard($this->alice, ['periode' => 'last-month'])->assertSee('Mars 2026')->assertDontSee('Période incomplète')
            ->assertSeeInOrder(['Liquidités disponibles au 31/03/2026', $this->euros('3 663,75')]);
        $this->analyses($this->alice)->assertSee('Avril 2026 comparé à mars 2026')->assertDontSee('Mars 2026 : période incomplète.');
    }

    public function test_a_finished_month_is_compared_with_the_month_before_and_the_same_month_a_year_earlier(): void
    {
        // February 2026 (2 000,00 received, 810,50 spent) beside January 2026 (nothing) and February 2025 (50,00 spent,
        // when the joint account and the savings had no data yet: incomplete). Gaps: the month studied minus the other one.
        // From 50,00 to 810,50: +760,50, and +760,50 / 50,00 = +1521,0 %. From nothing, the gap and no variation.
        foreach ([['periode' => 'last-month'], ['periode' => '2026-02']] as $query) {
            $this->dashboard($this->alice, $query)
                ->assertSee('Février 2026')
                ->assertSeeInOrder([
                    'Revenus encaissés', $this->euros('2 000,00'),
                    '+'.$this->euros('2 000,00').' par rapport à janv. 2026 ('.$this->euros('0,00').')',
                    '+'.$this->euros('2 000,00').' par rapport à févr. 2025 ('.$this->euros('0,00').') — période incomplète',
                    'Dépenses effectuées', $this->euros('810,50'),
                    '+'.$this->euros('810,50').' par rapport à janv. 2026 ('.$this->euros('0,00').')',
                    '+'.$this->euros('760,50')." (+1521,0\u{00A0}%) par rapport à févr. 2025 (".$this->euros('50,00').') — période incomplète',
                    'Solde des flux',
                ])
                ->assertDontSee('— par rapport à')->assertDontSee('Mois en cours : les écarts');
        }
        // January 2026 beside December 2025, when the joint account and the savings start on the 31st: incomplete;
        // and beside January 2025, before any data. Nothing was received nor spent in any of them: a gap of zero, unsigned.
        $this->dashboard($this->alice, ['periode' => '2026-01'])
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('0,00').' par rapport à déc. 2025 ('.$this->euros('0,00').') — période incomplète', $this->euros('0,00').' par rapport à janv. 2025 ('.$this->euros('0,00').') — période incomplète'])
            ->assertDontSee('+'.$this->euros('0,00'))->assertDontSee('-'.$this->euros('0,00'));
        // On the joint account alone: 40,00 in February 2026, nothing in January, nor in February 2025.
        $this->dashboard($this->alice, ['periode' => '2026-02', 'comptes' => $this->joint->id])
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('40,00'), '+'.$this->euros('40,00').' par rapport à janv. 2026 ('.$this->euros('0,00').')', '+'.$this->euros('40,00').' par rapport à févr. 2025 ('.$this->euros('0,00').') — période incomplète'])
            ->assertDontSee($this->euros('50,00'))->assertDontSee('760,50');
        // Bob: 555,55 + 40,00 = 595,55 in February 2026, beside nothing — never the 50,00 Alice spent in February 2025 on her own account.
        $this->dashboard($this->bob, ['periode' => '2026-02'])
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('595,55'), '+'.$this->euros('595,55').' par rapport à janv. 2026 ('.$this->euros('0,00').')', '+'.$this->euros('595,55').' par rapport à févr. 2025 ('.$this->euros('0,00').') — période incomplète'])
            ->assertDontSee($this->euros('50,00'))->assertDontSee('1521,0')->assertDontSee('545,55');
        // March 2026, once over, beside February 2026: both months have all their data, nothing is said incomplete.
        // Received: 2 100,00 - 2 000,00 = +100,00, +5,0 %. Spent: 725,75 - 810,50 = -84,75, and 84,75 / 810,50 = 10,456 %: -10,5 %.
        $this->travelTo(CarbonImmutable::parse('2026-04-02 12:00'));
        $march = $this->dashboard($this->alice, ['periode' => '2026-03'])
            ->assertSeeInOrder([
                'Revenus encaissés', $this->euros('2 100,00'),
                '+'.$this->euros('100,00')." (+5,0\u{00A0}%) par rapport à févr. 2026 (".$this->euros('2 000,00').')',
                '+'.$this->euros('2 100,00').' par rapport à mars 2025 ('.$this->euros('0,00').') — période incomplète',
                'Dépenses effectuées', $this->euros('725,75'),
                '-'.$this->euros('84,75')." (-10,5\u{00A0}%) par rapport à févr. 2026 (".$this->euros('810,50').')',
                '+'.$this->euros('725,75').' par rapport à mars 2025 ('.$this->euros('0,00').') — période incomplète',
            ]);
        $this->assertStringNotContainsString('incomplète', Str::between($march->html(), 'Dépenses effectuées', 'par rapport à mars 2025'));
    }

    public function test_a_gap_too_large_to_be_exact_is_not_given_and_breaks_no_page(): void
    {
        // 47 incomes at the largest amount a form accepts in February 2026, 47 taken back in January: each month stays a
        // whole number of cents (47 × 999 999 999 999 999,99 = 46 999 999 999 999 999,53), their gap does not.
        $lines = Transaction::factory()->on($this->checking)->count(47)->create(['booked_on' => '2026-02-05', 'amount_cents' => 99999999999999999, 'label' => 'Opmax'])
            ->concat(Transaction::factory()->on($this->checking)->count(47)->create(['booked_on' => '2026-01-05', 'amount_cents' => -99999999999999999, 'label' => 'Opmax']));
        Transaction::query()->whereKey($lines->modelKeys())->update(['category_id' => $this->common('work.salary')->id, 'category_source' => 'manual']);
        $this->assertGreaterThan(PHP_INT_MAX, 2 * 4699999999999999953);

        // February: 46 999 999 999 999 999,53 + 2 000,00 received. Beside January, no gap and no variation; beside
        // February 2025, which received nothing, the gap is the whole amount, without a percentage.
        $this->dashboard($this->alice, ['periode' => '2026-02'])
            ->assertSeeInOrder([
                'Revenus encaissés', $this->euros('47 000 000 000 001 999,53'),
                '— par rapport à janv. 2026 (-'.$this->euros('46 999 999 999 999 999,53').')',
                '+'.$this->euros('47 000 000 000 001 999,53').' par rapport à févr. 2025 ('.$this->euros('0,00').') — période incomplète',
                'Dépenses effectuées',
            ]);
        $this->actingAs($this->alice)->get('/?periode=2026-02')->assertOk();
        // Bob sees none of it.
        $this->dashboard($this->bob, ['periode' => '2026-02'])->assertDontSee('999'."\u{202F}".'999')->assertDontSee('— par rapport à');
    }

    public function test_the_gaps_of_a_finished_month_are_those_of_the_analyses(): void
    {
        // A salary taken back in January 2026 (-30,00 of income) and, in April 2026, as much received and spent as in March:
        // 2 100,00, and 800,00 - 74,25 refunded = 725,75.
        $this->travelTo(CarbonImmutable::parse('2026-05-04 12:00'));
        $this->line($this->checking, '2026-01-20', -3000, 'Opj', 'work.salary');
        $this->line($this->checking, '2026-04-03', 210000, 'Opk', 'work.salary');
        $this->line($this->checking, '2026-04-08', -80000, 'Opl', 'food.groceries');
        $this->line($this->checking, '2026-04-15', 7425, 'Opm', 'food.groceries');

        // February beside January: 2 000,00 - (-30,00) = +2 030,00 received; as in the analyses (R-21), the variation is
        // worked out from the size of the reference: 2 030,00 / 30,00 = 67,666… = +6766,7 %.
        $this->dashboard($this->alice, ['periode' => '2026-02'])
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('2 000,00'), '+'.$this->euros('2 030,00')." (+6766,7\u{00A0}%) par rapport à janv. 2026 (-".$this->euros('30,00').')', 'Dépenses effectuées']);
        $this->analyses($this->alice, ['periode' => '2026-02'])
            ->assertSeeInOrder(['Revenus encaissés', '-'.$this->euros('30,00'), $this->euros('2 000,00'), $this->euros('2 030,00'), "+6766,7\u{00A0}%", 'Dépenses effectuées', $this->euros('0,00'), $this->euros('810,50'), $this->euros('810,50'), '—']);
        // April beside March: the same amounts, a gap of zero and a variation of zero, on the home page as in the analyses.
        $this->dashboard($this->alice, ['periode' => '2026-04'])
            ->assertSeeInOrder([
                'Revenus encaissés', $this->euros('2 100,00'), $this->euros('0,00')." (0,0\u{00A0}%) par rapport à mars 2026 (".$this->euros('2 100,00').')',
                'Dépenses effectuées', $this->euros('725,75'), $this->euros('0,00')." (0,0\u{00A0}%) par rapport à mars 2026 (".$this->euros('725,75').')',
            ]);
        $this->analyses($this->alice, ['periode' => '2026-04'])
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('2 100,00'), $this->euros('2 100,00'), $this->euros('0,00'), "0,0\u{00A0}%", 'Dépenses effectuées', $this->euros('725,75'), $this->euros('725,75'), $this->euros('0,00'), "0,0\u{00A0}%"]);
        // March beside February, in the analyses: the same -84,75 and -10,5 % as on the home page.
        $this->analyses($this->alice, ['periode' => '2026-03'])
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('810,50'), $this->euros('725,75'), '-'.$this->euros('84,75'), "-10,5\u{00A0}%"]);
        // Bob never reads Alice's January nor her April, alone or beside his own months.
        $this->dashboard($this->bob, ['periode' => '2026-02'])->assertDontSee('2 030,00')->assertDontSee('30,00');
        $this->dashboard($this->bob, ['periode' => '2026-04'])->assertDontSee('725,75')->assertDontSee('2'."\u{202F}".'100,00');
    }

    public function test_a_period_that_is_not_a_finished_month_is_compared_in_the_analyses(): void
    {
        // The month in progress, a year and a custom period: no variation, a way to the analyses, with the accounts ticked.
        $this->dashboard($this->alice)
            ->assertSeeInOrder(['Liquidités disponibles', 'Mois en cours : les écarts avec le mois précédent et avec le même mois un an plus tôt s\'affichent une fois le mois terminé.', 'comparer dans les analyses', 'À traiter'])
            ->assertDontSee('par rapport à');
        $this->dashboard($this->alice, ['periode' => 'last-year'])->assertSee('Écarts avec d\'autres périodes :', false)->assertDontSee('par rapport à')->assertDontSee('Mois en cours : les écarts');
        $this->dashboard($this->alice, ['periode' => 'custom', 'du' => '2026-02-01', 'au' => '2026-02-15'])->assertSee('Écarts avec d\'autres périodes :', false)->assertDontSee('par rapport à');
        $this->dashboard($this->alice, ['comptes' => $this->joint->id])->assertSeeHtml('href="'.route('analyses', ['comptes' => $this->joint->id]).'"');
    }

    public function test_a_custom_period_is_read_at_its_limits_or_refused_in_words(): void
    {
        $bounds = 'Choisissez une période comprise entre 1900 et 2199.';
        $invalid = 'Une période va d’un jour à un autre, tous deux valides.';
        $reversed = 'Une période finit le jour où elle commence, ou après.';
        // Refused, each in words and without any figure — never an error page.
        foreach ([
            [['0001-01-01', '0001-12-31'], $bounds], [['1899-12-31', '1900-01-01'], $bounds], [['2199-12-31', '2200-01-01'], $bounds],
            [['9999-12-31', '9999-12-31'], $bounds], [['2026-02-29', '2026-03-31'], $invalid], [['2026-02-01', '2026-13-01'], $invalid],
            [['2026-2-1', '2026-02-28'], $invalid], [['2026-02-01', 'demain'], $invalid],
            [['2026-03-01', '2026-02-28'], $reversed],
        ] as [[$from, $to], $refusal]) {
            $this->dashboard($this->alice, ['periode' => 'custom', 'du' => $from, 'au' => $to])
                ->assertHasErrors('period')->assertSee($refusal)->assertDontSee('Solde des flux')->assertDontSee('Dépenses sur douze mois');
            $this->actingAs($this->alice)->get(route('home', ['periode' => 'custom', 'du' => $from, 'au' => $to]))->assertOk()->assertSee($refusal);
        }
        // A day followed by a line break is not a day; over HTTP, the request trims it first: February.
        $this->dashboard($this->alice, ['periode' => 'custom', 'du' => '2026-02-01'."\n", 'au' => '2026-02-28'])->assertHasErrors('period')->assertSee($invalid);
        $this->actingAs($this->alice)->get(route('home', ['periode' => 'custom', 'du' => '2026-02-01'."\n", 'au' => '2026-02-28']))->assertOk()
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('810,50')]);
        // One day missing: nothing is computed yet, and nothing is refused.
        $this->dashboard($this->alice, ['periode' => 'custom', 'du' => '2026-02-01'])->assertHasNoErrors()->assertDontSee('Solde des flux');
        // The first and the last days that may be chosen, a single day, and the whole span: read, with the month to come said so.
        foreach ([['1900-01-01', '1900-01-31'], ['2199-12-01', '2199-12-31'], ['2026-02-10', '2026-02-10'], ['1900-01-01', '2199-12-31']] as [$from, $to]) {
            $this->dashboard($this->alice, ['periode' => 'custom', 'du' => $from, 'au' => $to])->assertHasNoErrors()->assertSee('Solde des flux')->assertSee('Dépenses sur douze mois');
            $this->actingAs($this->alice)->get(route('home', ['periode' => 'custom', 'du' => $from, 'au' => $to]))->assertOk();
        }
        // January 1900, a month that is over: beside December 1899 and January 1899, before any data.
        $this->dashboard($this->alice, ['periode' => 'custom', 'du' => '1900-01-01', 'au' => '1900-01-31'])
            ->assertSee('par rapport à déc. 1899')->assertSee('par rapport à janv. 1899');
        // All the days from 1900 to 2199: everything Alice sees: 2 000,00 + 2 100,00 = 4 100,00 received;
        // 50,00 + 810,50 + 725,75 = 1 586,25 spent.
        $this->dashboard($this->alice, ['periode' => 'custom', 'du' => '1900-01-01', 'au' => '2199-12-31'])
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('4 100,00'), 'Dépenses effectuées', $this->euros('1 586,25')])
            ->assertSeeInOrder(['Décembre 2199', 'à venir']);
        // A month written out of the years that may be shown is not a month: the month in progress.
        foreach (['1899-12', '2200-01', '0000-00', '2026-13', '2026-00'] as $month) {
            $this->dashboard($this->alice, ['periode' => $month])->assertSee('Mars 2026')->assertHasNoErrors();
        }
    }

    public function test_the_arrows_lead_from_one_month_to_the_next_and_never_beyond_the_month_in_progress(): void
    {
        $arrow = fn (string $name, array $query): string => '<a class="icon-btn" href="'.e(route('home', $query)).'" aria-label="'.$name.'">';

        // March 2026, in progress: back to February, nothing after it.
        $this->dashboard($this->alice)->assertSee('Mars 2026')
            ->assertSeeHtml($arrow('Mois précédent', ['periode' => '2026-02']))->assertDontSeeHtml('aria-label="Mois suivant"');
        // February 2026: January before, March after; the accounts ticked go along.
        $this->dashboard($this->alice, ['periode' => '2026-02', 'comptes' => $this->joint->id])->assertSee('Février 2026')
            ->assertSeeHtml($arrow('Mois précédent', ['periode' => '2026-01', 'comptes' => $this->joint->id]))
            ->assertSeeHtml($arrow('Mois suivant', ['periode' => '2026-03', 'comptes' => $this->joint->id]));
        // January: December of the year before.
        $this->dashboard($this->alice, ['periode' => '2026-01'])->assertSee('Janvier 2026')->assertSeeHtml($arrow('Mois précédent', ['periode' => '2025-12']));
        // A year or a custom period has no arrows; a month that does not exist is the month in progress.
        $this->dashboard($this->alice, ['periode' => 'last-year'])->assertDontSeeHtml('aria-label="Mois précédent"')->assertDontSeeHtml('aria-label="Mois suivant"');
        foreach (['2026-13', '2026-00', '1899-12', '2026-2', '26-02'] as $wrong) {
            $this->dashboard($this->alice, ['periode' => $wrong])->assertSee('Mars 2026')->assertSeeInOrder(['Dépenses effectuées', $this->euros('725,75')]);
        }
        // A month written with a line break after it is not a month.
        $this->dashboard($this->alice, ['periode' => "2026-02\n"])->assertSee('Mars 2026')->assertSeeHtml($arrow('Mois précédent', ['periode' => '2026-02']));
        // The first month that may be shown has no arrow back.
        $this->dashboard($this->alice, ['periode' => '1900-01'])->assertSee('Janvier 1900')
            ->assertDontSeeHtml('aria-label="Mois précédent"')->assertSeeHtml($arrow('Mois suivant', ['periode' => '1900-02']));
        // A custom period outside the years 1900 to 2199 is refused, and nothing is computed for it.
        foreach ([['0001-01-01', '0001-12-31'], ['1899-12-01', '1900-01-31'], ['2199-12-01', '2200-01-31']] as [$from, $to]) {
            $this->dashboard($this->alice, ['periode' => 'custom', 'du' => $from, 'au' => $to])
                ->assertHasErrors('period')->assertSee('Choisissez une période comprise entre 1900 et 2199.')->assertDontSee('Solde des flux');
            $this->actingAs($this->alice)->get('/?periode=custom&du='.$from.'&au='.$to)->assertOk()->assertSee('Choisissez une période comprise entre 1900 et 2199.');
        }
        // The page reached by the arrow, over HTTP: the figures of February.
        $this->actingAs($this->alice)->get('/?periode=2026-02')->assertOk()->assertSee('Février 2026')
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('2 000,00'), 'Dépenses effectuées', $this->euros('810,50')]);
    }

    public function test_twelve_months_of_expenses_beside_the_twelve_months_before(): void
    {
        // Data is known from 10/02/2025 (Courant Alice) and 31/12/2025 (the joint account and the savings). April 2024 to
        // January 2025 end before: no data, never 0,00. February 2025 to December 2025 begin before the data of an account:
        // partial. March 2026 is not over. Spent: 50,00 in February 2025; 810,50 in February 2026; 725,75 in March 2026.
        $partial = 'données incomplètes';
        $page = $this->dashboard($this->alice)
            ->assertSeeInOrder(['Dépenses sur douze mois', 'Avr. 2025 – mars 2026', 'Un an plus tôt : Avr. 2024 – mars 2025', 'Partiel :'])
            ->assertSeeInOrder([
                'Avril 2025', $this->euros('0,00'), $partial, 'aucune donnée',
                'Janvier 2026', $this->euros('0,00'), 'aucune donnée',
                'Février 2026', $this->euros('810,50'), $this->euros('50,00'), $partial,
                'Mars 2026', $this->euros('725,75'), 'mois non terminé', $this->euros('0,00'), $partial,
            ]);
        // January 2026 has all its data: no mention beside it.
        $page->assertSeeHtml('<td>Janvier 2026</td>');
        $this->assertStringNotContainsString($partial, Str::between($page->html(), '<td>Janvier 2026</td>', '<td>Février 2026</td>'));
        // Each amount leads to the expenses of its month, on the same accounts; a month without data leads nowhere.
        $page->assertSeeHtml('href="'.e(route('transactions', ['du' => '2026-02-01', 'au' => '2026-02-28', 'type' => 'expense'])).'"')
            ->assertSeeHtml('href="'.e(route('transactions', ['du' => '2025-02-01', 'au' => '2025-02-28', 'type' => 'expense'])).'"')
            ->assertDontSeeHtml('href="'.e(route('transactions', ['du' => '2025-01-01', 'au' => '2025-01-31', 'type' => 'expense'])).'"');
        // The chart reads what the analyses read, month by month.
        foreach (Analysis::months(CarbonImmutable::parse('2026-02-01'), CarbonImmutable::parse('2026-02-28'), null, CarbonImmutable::today()) as $month) {
            $this->assertSame([81050, null], [$month['expense'], $month['partial']]);
        }

        // A finished month: the twelve months that end with it.
        $this->dashboard($this->alice, ['periode' => '2026-02'])->assertSeeInOrder(['Mars 2025 – févr. 2026', 'Un an plus tôt : Mars 2024 – févr. 2025']);
        // The joint account alone: nothing known before 31/12/2025; 40,00 in February 2026.
        $this->dashboard($this->alice, ['comptes' => $this->joint->id])
            ->assertSeeInOrder(['Novembre 2025', 'aucune donnée', 'aucune donnée', 'Décembre 2025', $this->euros('0,00'), $partial, 'aucune donnée', 'Février 2026', $this->euros('40,00'), 'aucune donnée'])
            ->assertDontSee($this->euros('810,50'))->assertDontSee($this->euros('50,00'));
        // Bob: his account and the joint one, 595,55 in February 2026 — nothing of Alice's own account.
        $this->dashboard($this->bob)
            ->assertSeeInOrder(['Février 2026', $this->euros('595,55'), 'aucune donnée', 'Mars 2026', $this->euros('0,00'), 'mois non terminé'])
            ->assertDontSee($this->euros('810,50'))->assertDontSee($this->euros('725,75'))->assertDontSee($this->euros('50,00'));
        // The year in progress: April to December 2026 are still to come — no amount, no bar, no link, never 0,00.
        $year = $this->dashboard($this->alice, ['periode' => 'this-year'])
            ->assertSeeInOrder(['Mars 2026', $this->euros('725,75'), 'mois non terminé', 'Avril 2026', 'à venir', 'Décembre 2026', 'à venir']);
        $april = Str::before(Str::after($year->html(), '<td>Avril 2026</td>'), '</td>');
        $this->assertStringContainsString('à venir', $april);
        $this->assertStringNotContainsString('0,00', $april);
        $year->assertDontSeeHtml('href="'.e(route('transactions', ['du' => '2026-04-01', 'au' => '2026-04-30', 'type' => 'expense'])).'"')
            ->assertSeeHtml('<title>Avril 2026 : à venir ; ');
        // Its target in the chart is not a link.
        $this->assertStringEndsWith('<g><!--[if ENDBLOCK]><![endif]-->', rtrim(Str::before($year->html(), '<title>Avril 2026 : à venir ; ')));
    }

    public function test_what_waits_is_counted_like_the_pages_it_leads_to(): void
    {
        // Alice: « Oph » on her account, one line on the joint account, one on the savings; Bob: one on his. Then a
        // transfer suspected between Alice's account and the joint one, and another between her account and her savings.
        $this->line($this->joint, '2026-03-06', -1200, 'Opj');
        $this->line($this->savings, '2026-03-06', 300, 'Opk');
        $this->actingAs($this->bob);
        $this->line($this->bobChecking, '2026-03-06', -900, 'Opl');
        $this->actingAs($this->alice);
        Transfer::link($this->line($this->checking, '2026-03-07', -5000, 'Opm'), $this->line($this->joint, '2026-03-07', 5000, 'Opn'), false);
        Transfer::link($this->line($this->checking, '2026-03-08', -6000, 'Opo'), $this->line($this->savings, '2026-03-08', 6000, 'Opp'), false);

        $count = fn (int $count, string $name): string => '<span class="count'.($count > 0 ? ' hot' : '').'">'.$count.'</span>'.$name.'</a>';
        // Alice sees seven lines to categorise — Oph, Opj, Opk and the four lines of the transfers, which stay ordinary
        // lines while they are only suspected — and two suspected transfers.
        $alice = $this->dashboard($this->alice)
            ->assertSeeInOrder([$count(7, 'Opérations à catégoriser'), $count(0, 'Alertes ouvertes'), $count(2, 'Virements supposés'), $count(0, 'Imports à terminer')], false)
            ->assertSeeHtml('<a href="'.route('uncategorised').'">')->assertSeeHtml('<a href="'.route('transfers').'">');
        // Whatever the accounts ticked: the page they lead to shows them all.
        $this->dashboard($this->alice, ['comptes' => $this->joint->id])->assertSeeHtml($count(7, 'Opérations à catégoriser'))->assertSeeHtml($count(2, 'Virements supposés'))
            ->assertSee('quels que soient les comptes cochés');
        // The pages say the same: the register of the lines to categorise, and the suspected transfers.
        Livewire::actingAs($this->alice)->withQueryParams(['categorie' => 'none'])->test(Transactions::class)->assertSee('Oph')->assertSee('Opj')->assertSee('Opk')->assertSee('Opm')->assertSee('Opp')->assertDontSee('Opb')->assertDontSee('Opl');
        $this->assertSame(7, (new RegisterFilter(category: 'none'))->query()->reorder()->count());

        // Bob: his line, the one of the joint account and its leg of the transfer. No suspected transfer: one is read by
        // whoever made it, as on the page of the transfers, which lists none to him.
        $this->dashboard($this->bob)->assertSeeHtml($count(3, 'Opérations à catégoriser'))->assertSeeHtml($count(0, 'Virements supposés'));
        Livewire::actingAs($this->bob)->test(Transfers::class)->assertSee('Aucun virement supposé.')->assertDontSee('Opn');
        Livewire::actingAs($this->alice)->test(Transfers::class)->assertDontSee('Aucun virement supposé.')->assertSee('Opn')->assertSee('Opp');
        // Somebody else: nothing at all.
        $carol = User::factory()->inHousehold(Household::factory()->create())->create();
        $this->dashboard($carol)->assertDontSee('À traiter')->assertDontSee('Opérations à catégoriser');
        $alice->assertSeeHtml('<a href="'.route('imports').'#a-terminer">')->assertSeeHtml('<a href="'.route('alerts').'">');
    }
}
