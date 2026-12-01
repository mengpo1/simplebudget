<?php

namespace Tests\Feature\Finance;

use App\Enums\AccountType;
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
            ->assertSee('Tableau de bord')
            ->assertSee('Mars 2026')
            ->assertSee('Période incomplète')
            ->assertSee('La période n’est pas terminée : elle va jusqu’au 31/03/2026.')
            ->assertSeeInOrder(['Revenus encaissés', $this->euros('2 100,00'), 'Dépenses effectuées', $this->euros('725,75'), 'Entrées de fonds', $this->euros('0,00')])
            // The three indicators, each under its own name: 2 100,00 - 725,75; the balances of today; no fixed charge marked.
            ->assertSeeInOrder(['Solde des flux', $this->euros('1 374,25'), 'Liquidités disponibles au 10/03/2026', $this->euros('3 663,75'), 'Reste à vivre après charges fixes', 'incomplet'])
            ->assertSee('Compte commun ('.$this->euros('160,00').'), Courant Alice ('.$this->euros('3 503,75').')', false)
            ->assertSeeInOrder(['Logement', $this->euros('700,00'), '96,5', 'Non catégorisé', $this->euros('25,75'), '3,5'])
            ->assertSee('1 opération(s) sans catégorie')
            // The accounts of the reader, as before.
            ->assertSee('Mes comptes')->assertSee('Livret Alice')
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
            ->assertSee('1 charge(s) fixe(s) marquée(s)')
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
            ->assertSee('Avril 2025 : '.$this->euros('0,00'))
            ->assertDontSee('Mars 2025 :')
            ->assertSee('Mois non terminé : montant provisoire')
            ->assertSeeHtml('/transactions?du=2026-02-01&amp;au=2026-02-28&amp;type=expense&amp;categorie='.$this->common('food')->id)
            ->assertSeeHtml('/transactions?du=2026-03-01&amp;au=2026-03-31&amp;type=expense&amp;categorie=none')
            ->assertDontSee('555,55')->assertDontSee('Courant Bob');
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
}
