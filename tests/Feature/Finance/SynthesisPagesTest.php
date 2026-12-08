<?php

namespace Tests\Feature\Finance;

use App\Enums\AccountType;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Livewire\Analyses;
use App\Livewire\Dashboard;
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
            ->assertSeeInOrder(['Solde des flux', $this->euros('1 374,25'), 'Liquidités disponibles au 10/03/2026', $this->euros('3 663,75'), 'Reste à vivre après charges fixes', 'incomplet'])
            ->assertSee('Compte commun ('.$this->euros('160,00').'), Courant Alice ('.$this->euros('3 503,75').')', false)
            ->assertSeeInOrder(['Logement', $this->euros('700,00'), '96,5', 'Non catégorisé', $this->euros('25,75'), '3,5'])
            ->assertSee('1 opération(s) sans catégorie')
            // The accounts of the reader, as before — in the page itself, after the menu, which names them too.
            ->assertSeeInOrder(['<main', 'Mes comptes'], false)->assertSeeInOrder(['<main', 'Livret Alice'], false)
            ->assertDontSee('Courant Bob')->assertDontSee('555,55');
    }

    public function test_a_finished_month_gives_its_totals_and_three_distinct_indicators(): void
    {
        $page = $this->dashboard($this->alice, ['periode' => 'last-month'])
            ->assertSee('Février 2026')
            ->assertDontSee('Période incomplète')
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('2 000,00'), 'Dépenses effectuées', $this->euros('810,50')])
            // 2 000,00 - 810,50; 2 129,50 + 160,00 at the end of February; 2 000,00 - the rent marked as fixed.
            ->assertSeeInOrder(['Solde des flux', $this->euros('1 189,50'), 'Liquidités disponibles au 28/02/2026', $this->euros('2 289,50'), 'Reste à vivre après charges fixes', $this->euros('1 300,00')])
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
            ->assertSeeInOrder(['Liquidités disponibles au 28/02/2026', $this->euros('160,00'), 'Reste à vivre après charges fixes', 'incomplet'])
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
            ->assertDontSee('Mars 2025 :') // harness:absent-on-purpose a month's name is computed, never written in a view: the twelve months shown here start in April 2025
            ->assertSee('Montant partiel : mois non terminé, ou antérieur aux premières données')
            ->assertSeeHtml('/transactions?du=2026-02-01&amp;au=2026-02-28&amp;type=expense&amp;categorie='.$this->common('food')->id)
            ->assertSeeHtml('/transactions?du=2026-03-01&amp;au=2026-03-31&amp;type=expense&amp;categorie=none')
            ->assertDontSee('555,55')->assertDontSee('Courant Bob');
    }

    public function test_a_period_in_progress_is_compared_at_equal_dates(): void
    {
        // The 10th of March: nine days of March are over. Whole periods unless asked otherwise.
        $this->analyses($this->alice)->assertSee('comparer à date égale')->assertDontSee('Comparaison à date égale.')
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
            ->assertSee('Février 2026 comparé à janvier 2026')->assertDontSee('Comparaison à date égale.')->assertDontSee('comparer à date égale')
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

        // Two years: a year is not compared with a month, the choices start again.
        $page->set('unit', 'year')->assertSet('studied', '')->assertSet('reference', '')
            ->assertSee('2026 comparé à 2025')
            ->assertSee('2026 : période incomplète.')->assertSee('2025 : période incomplète.')
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('0,00'), $this->euros('4 100,00'), '—'])
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('50,00'), $this->euros('1 536,25'), $this->euros('1 486,25'), "+2972,5\u{00A0}%"])
            // The twelve months of the year studied.
            ->assertSee('Janvier 2026 : '.$this->euros('0,00'))->assertSee('Décembre 2026 : '.$this->euros('0,00').' (mois non terminé)')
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
}
