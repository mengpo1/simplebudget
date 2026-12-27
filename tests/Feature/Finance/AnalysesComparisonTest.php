<?php

namespace Tests\Feature\Finance;

use App\Livewire\Analyses;
use App\Livewire\Dashboard;
use App\Livewire\Transactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The comparisons of the analyses (docs/FINANCE.md R-19 to R-21, R-28; AD-036): the controls, the table of gaps sorted
 * by gap, the months without data, and amounts too large to be compared or drawn exactly.
 *
 * Expected amounts are worked out by hand from the lines each test writes: they are the text a reader sees.
 */
class AnalysesComparisonTest extends TestCase
{
    use RefreshDatabase;

    /** The largest amount a form accepts, in cents: 999 999 999 999 999,99. */
    private const LARGEST = 99999999999999999;

    private Household $household;

    private User $alice;

    private User $bob;

    private Account $checking;

    private Account $joint;

    private Account $bobChecking;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00'));
        Testable::macro('assertSeeInOrder', fn (array $texts, bool $escape = true) => $this->assertSeeHtmlInOrder($escape ? array_map(e(...), $texts) : $texts));

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        // Every account known from the first of January 2025: months before are months without data.
        $this->checking = Account::factory()->ownedBy($this->alice)->opening(100000, '2024-12-31')->create(['name' => 'Courant Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2024-12-31')->create(['name' => 'Compte commun']);
        $this->bobChecking = Account::factory()->ownedBy($this->bob)->opening(0, '2024-12-31')->create(['name' => 'Courant Bob']);
        $this->actingAs($this->alice);
    }

    /**
     * $count lines of $cents on $on, all in the category $code when given (a person's choice).
     */
    private function lines(Account $account, string $on, int $cents, string $label, ?string $code = null, int $count = 1): void
    {
        $lines = Transaction::factory()->on($account)->count($count)->create(['booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
        if ($code !== null) {
            Transaction::query()->withoutGlobalScope(VisibleToCurrentUser::class)->whereKey($lines->modelKeys())
                ->update(['category_id' => $this->common($code)->id, 'category_source' => 'manual']);
        }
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
    private function analyses(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Analyses::class);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function dashboard(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Dashboard::class);
    }

    public function test_a_gap_too_large_to_be_exact_is_not_given_in_the_analyses_and_breaks_no_page(): void
    {
        // 47 salaries at the largest amount in February 2026, 47 taken back in January: each month is a whole number of
        // cents (47 × 999 999 999 999 999,99 = 46 999 999 999 999 999,53), the gap between them is not (it exceeds
        // 9 223 372 036 854 775 807 cents). A second category, with an ordinary gap, follows it.
        $this->lines($this->checking, '2026-02-05', self::LARGEST, 'Opmax', 'work.salary', 47);
        $this->lines($this->checking, '2026-01-05', -self::LARGEST, 'Opmax', 'work.salary', 47);
        $this->lines($this->checking, '2026-02-06', 5000, 'Opa', 'pension');
        $this->assertGreaterThan(PHP_INT_MAX, 2 * 4699999999999999953);

        $this->get('/analyses?periode=2026-02')->assertOk();
        $this->analyses($this->alice, ['periode' => '2026-02'])
            ->assertSeeInOrder([
                'Revenus encaissés', '-'.$this->euros('46 999 999 999 999 999,53'), $this->euros('47 000 000 000 000 049,53'), 'non calculable', '—',
                'Revenus par catégorie',
                'Revenus d\'activité', '-'.$this->euros('46 999 999 999 999 999,53'), $this->euros('46 999 999 999 999 999,53'), 'non calculable', '—',
                'Salaire', '-'.$this->euros('46 999 999 999 999 999,53'), $this->euros('46 999 999 999 999 999,53'), 'non calculable', '—',
                'Pensions et retraites', $this->euros('0,00'), $this->euros('50,00'), '+'.$this->euros('50,00'), '—',
            ])
            ->assertSee('Écart non calculable')
            ->assertSee('variation non calculée (—) si la référence vaut zéro ou l\'écart trop grand', false)
            ->assertSee('Graphique indisponible');
        // Bob sees none of it.
        $this->analyses($this->bob, ['periode' => '2026-02'])->assertDontSee('999'."\u{202F}".'999')->assertDontSee('non calculable');
    }

    public function test_a_chart_of_amounts_too_large_to_be_drawn_exactly_gives_way_to_its_table(): void
    {
        // January 2026: 47 refunds at the largest amount (spent: -46 999 999 999 999 999,53); February: 47 expenses as large.
        // The range of the chart exceeds the integers: no chart, the table gives both months, nothing breaks.
        $this->lines($this->checking, '2026-01-05', self::LARGEST, 'Opmax', 'food.groceries', 47);
        $this->lines($this->checking, '2026-02-05', -self::LARGEST, 'Opmax', 'food.groceries', 47);

        $this->get('/?periode=2026-02')->assertOk();
        $this->dashboard($this->alice, ['periode' => '2026-02'])
            ->assertSee('Graphique indisponible')
            ->assertSeeInOrder(['Janvier 2026', '-'.$this->euros('46 999 999 999 999 999,53'), 'Février 2026', $this->euros('46 999 999 999 999 999,53')]);
        $this->get('/analyses?periode=2026-02')->assertOk();
        $this->analyses($this->alice, ['periode' => '2026-02'])->assertSee('Graphique indisponible');
    }

    public function test_a_chart_of_large_but_drawable_amounts_is_drawn(): void
    {
        // 11 expenses at the largest amount: 10 999 999 999 999 999,89 spent in February, under the bound of the chart
        // (a eighth of the largest integer, 11 529 215 046 068 469,75): drawn, with its link.
        $this->lines($this->checking, '2026-02-05', -self::LARGEST, 'Opmax', 'food.groceries', 11);

        $this->dashboard($this->alice, ['periode' => '2026-02'])
            ->assertDontSee('Graphique indisponible')
            ->assertSee('Février 2026 : '.$this->euros('10 999 999 999 999 999,89'));
        $this->analyses($this->alice, ['periode' => '2026-02'])->assertDontSee('Graphique indisponible');
    }

    /**
     * January and February 2026, by hand (amounts spent, refunds deducted):
     *   Alimentation   — Courses 200,00 - 20,00 refunded = 180,00, then 260,00; Restaurants et cafés 0,00, then 40,00
     *   Impôts et taxes 100,00, then 130,00 · Shopping 30,00, then 60,00 · Logement 700,00 twice · Transports 100,00 twice
     *   Loisirs et vacances 50,00, then nothing · without a category 0,00, then 25,00
     *   Received: Salaire 2 000,00, then 2 100,00; a pension taken back in January (-30,00), then 40,00.
     */
    private function twoMonths(): void
    {
        foreach ([
            ['2026-01-05', -20000, 'food.groceries'], ['2026-01-06', 2000, 'food.groceries'], ['2026-01-07', -10000, 'transport.fuel'],
            ['2026-01-08', -5000, 'leisure'], ['2026-01-09', -3000, 'shopping.clothing'], ['2026-01-10', -70000, 'housing.rent'],
            ['2026-01-11', -10000, 'taxes.income'], ['2026-01-12', 200000, 'work.salary'], ['2026-01-13', -3000, 'pension'],
            ['2026-02-05', -26000, 'food.groceries'], ['2026-02-06', -4000, 'food.restaurants'], ['2026-02-07', -10000, 'transport.fuel'],
            ['2026-02-09', -6000, 'shopping.clothing'], ['2026-02-10', -70000, 'housing.rent'], ['2026-02-11', -13000, 'taxes.income'],
            ['2026-02-12', 210000, 'work.salary'], ['2026-02-13', 4000, 'pension'], ['2026-02-14', -2500, null],
        ] as $at => [$on, $cents, $code]) {
            $this->lines($this->checking, $on, $cents, 'Opn'.$at, $code);
        }
    }

    /**
     * Every link to the register on a page lists lines that add up to the amount it is written on (R-21: each figure
     * leads to its lines). Links written on a name (the split of the expenses) are not amounts, and are left out.
     * Returns how many amounts were followed.
     */
    private function linksAddUp(Testable $page, User $reader): int
    {
        preg_match_all("#<a href=\"[^\"]*?(/transactions\?[^\"]+)\">(-?[0-9\u{202F}]+,[0-9]{2}\u{00A0}€)</a>#u", $page->html(), $links, PREG_SET_ORDER);
        foreach ($links as [, $href, $text]) {
            parse_str((string) parse_url(html_entity_decode($href), PHP_URL_QUERY), $query);
            $lines = Livewire::actingAs($reader)->withQueryParams($query)->test(Transactions::class)->viewData('lines');
            $this->assertLessThanOrEqual($lines->perPage(), $lines->total(), 'One page of lines is enough to add them up.');
            $shown = (int) str_replace([',', "\u{202F}", "\u{00A0}", '€'], '', $text);
            // Expenses and funds going out are written as amounts spent; the register keeps signed amounts.
            $spent = in_array($query['type'] ?? 'expense', ['expense', 'funds_out'], true);
            $this->assertSame($shown, $spent ? -$lines->sum('amount_cents') : $lines->sum('amount_cents'), $href);
        }

        return count($links);
    }

    public function test_the_categories_are_sorted_by_gap_and_each_amount_leads_to_its_lines(): void
    {
        $this->twoMonths();
        // An archived category keeps its lines and its place in the analyses.
        $this->common('leisure')->forceFill(['archived_at' => now()])->save();

        $page = $this->analyses($this->alice, ['periode' => '2026-02'])
            ->assertSeeInOrder([
                'Revenus encaissés', $this->euros('1 970,00'), $this->euros('2 140,00'), '+'.$this->euros('170,00'), "+8,6\u{00A0}%",
                'Dépenses effectuées', $this->euros('1 160,00'), $this->euros('1 315,00'), '+'.$this->euros('155,00'), "+13,4\u{00A0}%",
            ])
            // The largest rise first, sub-categories by gap within their category, equal gaps by name, the largest fall last.
            ->assertSeeInOrder([
                'Dépenses par catégorie', 'Triées par écart, de la plus forte hausse à la plus forte baisse',
                'Alimentation', $this->euros('180,00'), $this->euros('300,00'), '+'.$this->euros('120,00'), "+66,7\u{00A0}%",
                'Courses', $this->euros('180,00'), $this->euros('260,00'), '+'.$this->euros('80,00'), "+44,4\u{00A0}%",
                'Restaurants et cafés', $this->euros('0,00'), $this->euros('40,00'), '+'.$this->euros('40,00'), '—',
                'Impôts et taxes', $this->euros('100,00'), $this->euros('130,00'), '+'.$this->euros('30,00'), "+30,0\u{00A0}%",
                'Shopping', $this->euros('30,00'), $this->euros('60,00'), '+'.$this->euros('30,00'), "+100,0\u{00A0}%",
                'Non catégorisé', $this->euros('0,00'), $this->euros('25,00'), '+'.$this->euros('25,00'), '—',
                'Logement', $this->euros('700,00'), $this->euros('700,00'), $this->euros('0,00'), "0,0\u{00A0}%",
                'Transports', $this->euros('100,00'), $this->euros('100,00'), $this->euros('0,00'), "0,0\u{00A0}%",
                'Loisirs et vacances', $this->euros('50,00'), $this->euros('0,00'), '-'.$this->euros('50,00'), "-100,0\u{00A0}%",
                'Revenus par catégorie',
                // A negative reference: the variation is taken on its size, 70,00 / 30,00 = 233,3 %.
                'Revenus d\'activité', $this->euros('2 000,00'), $this->euros('2 100,00'), '+'.$this->euros('100,00'), "+5,0\u{00A0}%",
                'Pensions et retraites', '-'.$this->euros('30,00'), $this->euros('40,00'), '+'.$this->euros('70,00'), "+233,3\u{00A0}%",
            ])
            // A gap is no list of lines: written, never a link.
            ->assertSeeHtml('<td class="amount">+'.$this->euros('120,00').'</td>')
            ->assertSeeHtml('<td class="amount">-'.$this->euros('50,00').'</td>')
            ->assertSeeHtml('/transactions?du=2026-02-01&amp;au=2026-02-28&amp;type=expense&amp;categorie=none')
            ->assertSeeHtml('<a href="'.e(route('transactions', ['du' => '2026-02-01', 'au' => '2026-02-28', 'type' => 'expense', 'categorie' => $this->common('food')->id])).'">Alimentation</a>');
        // Each to lines that add up to its amount: 6 totals, 7 categories and 6 sub-categories of expenses, 2 categories
        // and 1 sub-category of income, twice each; 12 months, their expenses and their income: 68.
        $this->assertSame(2 * (6 + 7 + 6 + 2 + 1) + 12 * 2, $this->linksAddUp($page, $this->alice));

        // The same month a year earlier holds nothing: every category is a rise from zero, without a percentage, by gap.
        $this->analyses($this->alice, ['periode' => '2026-02', 'reference' => 'year-before'])
            ->assertSeeInOrder(['Dépenses par catégorie', 'Logement', '+'.$this->euros('700,00'), 'Alimentation', '+'.$this->euros('300,00'), 'Impôts et taxes', '+'.$this->euros('130,00'), 'Transports', '+'.$this->euros('100,00'), 'Shopping', '+'.$this->euros('60,00'), 'Non catégorisé', '+'.$this->euros('25,00'), 'Revenus par catégorie'])
            ->assertDontSee('Loisirs et vacances');
    }

    public function test_the_gap_orders_and_not_the_weight(): void
    {
        // The heavier lines fall or barely rise, the lighter ones rise most: ordered by weight, they would come first.
        // Groceries 300,00 -> 250,00 (-50,00), restaurants 10,00 -> 50,00 (+40,00): food 310,00 -> 300,00 (-10,00).
        // Salary 2 000,00 -> 2 010,00 (+10,00), pension 10,00 -> 150,00 (+140,00, +1400,0 %).
        foreach ([
            ['2026-01-05', -30000, 'food.groceries'], ['2026-01-06', -1000, 'food.restaurants'], ['2026-01-12', 200000, 'work.salary'], ['2026-01-13', 1000, 'pension'],
            ['2026-02-05', -25000, 'food.groceries'], ['2026-02-06', -5000, 'food.restaurants'], ['2026-02-12', 201000, 'work.salary'], ['2026-02-13', 15000, 'pension'],
        ] as $at => [$on, $cents, $code]) {
            $this->lines($this->checking, $on, $cents, 'Opw'.$at, $code);
        }

        $this->analyses($this->alice, ['periode' => '2026-02'])
            ->assertSeeInOrder([
                'Revenus encaissés', $this->euros('2 010,00'), $this->euros('2 160,00'), '+'.$this->euros('150,00'), "+7,5\u{00A0}%",
                'Dépenses effectuées', $this->euros('310,00'), $this->euros('300,00'), '-'.$this->euros('10,00'), "-3,2\u{00A0}%",
            ])
            ->assertSeeInOrder([
                'Dépenses par catégorie', 'Alimentation', $this->euros('310,00'), $this->euros('300,00'), '-'.$this->euros('10,00'), "-3,2\u{00A0}%",
                'Restaurants et cafés', $this->euros('10,00'), $this->euros('50,00'), '+'.$this->euros('40,00'), "+400,0\u{00A0}%",
                'Courses', $this->euros('300,00'), $this->euros('250,00'), '-'.$this->euros('50,00'), "-16,7\u{00A0}%",
                'Revenus par catégorie',
                'Pensions et retraites', $this->euros('10,00'), $this->euros('150,00'), '+'.$this->euros('140,00'), "+1400,0\u{00A0}%",
                'Revenus d\'activité', $this->euros('2 000,00'), $this->euros('2 010,00'), '+'.$this->euros('10,00'), "+0,5\u{00A0}%",
            ]);
    }

    public function test_the_controls_keep_the_address_and_change_one_thing_each(): void
    {
        $joint = $this->joint->id;
        // February 2026 beside February 2025, on the joint account: the arrows keep the reference, the accounts and
        // equal dates, whatever month they lead to; March 2026 is the month in progress, nothing beyond.
        $this->analyses($this->alice, ['periode' => '2026-02', 'reference' => 'year-before', 'date-egale' => '1', 'comptes' => $joint])
            ->assertSeeInOrder(['Février 2026', 'Mois', 'Année', 'Comparer février 2026 à', 'Janvier 2026', 'Février 2025'])
            ->assertSeeHtml('href="'.e(route('analyses', ['periode' => '2026-01', 'reference' => 'year-before', 'date-egale' => '1', 'comptes' => $joint])).'" aria-label="Mois précédent"')
            ->assertSeeHtml('href="'.e(route('analyses', ['periode' => '2026-03', 'reference' => 'year-before', 'date-egale' => '1', 'comptes' => $joint])).'" aria-label="Mois suivant"')
            // The reference: the month before or the same month a year earlier, the one shown marked as such.
            ->assertSeeHtml('<a href="'.e(route('analyses', ['periode' => '2026-02', 'date-egale' => '1', 'comptes' => $joint])).'" >Janvier 2026</a>')
            ->assertSeeHtml('<a href="'.e(route('analyses', ['periode' => '2026-02', 'reference' => 'year-before', 'date-egale' => '1', 'comptes' => $joint])).'"  aria-current="page" >Février 2025</a>')
            // The tab of the unit shown is this very page; a year: the year in progress, the reference and the period
            // start again; the accounts stay. The panel of the other choices stays as the person leaves it.
            ->assertSeeHtml('<a href="'.e(route('analyses', ['periode' => '2026-02', 'reference' => 'year-before', 'date-egale' => '1', 'comptes' => $joint])).'"  aria-current="page" >Mois</a>')
            ->assertSeeHtml('<details class="dash-choose" wire:ignore.self')
            ->assertSeeHtml('<a href="'.e(route('analyses', ['par' => 'year', 'date-egale' => '1', 'comptes' => $joint])).'" >Année</a>')
            // February is over: nothing to compare at equal dates.
            ->assertDontSee('Période en cours')->assertDontSee('À date égale');
        $this->analyses($this->alice, ['periode' => '2026-03'])->assertSee('Mois précédent')->assertDontSee('Mois suivant');

        // Any other month chosen as reference is shown beside the two, and the arrows do not carry it.
        $this->analyses($this->alice, ['periode' => '2026-02', 'reference' => '2025-06'])
            ->assertSeeInOrder(['Comparer février 2026 à', 'Janvier 2026', 'Février 2025', 'Juin 2025', 'Février 2026 comparé à juin 2025'])
            ->assertSeeHtml('aria-current="page" >Juin 2025</a>')
            ->assertSeeHtml('href="'.e(route('analyses', ['periode' => '2026-01'])).'" aria-label="Mois précédent"');

        // Across a new year: January 2026 beside December 2025 or January 2025, December one arrow away.
        $this->analyses($this->alice, ['periode' => '2026-01'])
            ->assertSeeInOrder(['Comparer janvier 2026 à', 'Décembre 2025', 'Janvier 2025', 'Janvier 2026 comparé à décembre 2025'])
            ->assertSeeHtml('href="'.e(route('analyses', ['periode' => '2025-12'])).'" aria-label="Mois précédent"');
        // Years: the year before only, the arrows from year to year; the oldest month reachable has no way back.
        $this->analyses($this->alice, ['par' => 'year', 'periode' => '2025'])
            ->assertSeeInOrder(['2025', 'Comparer 2025 à', '2024', '2025 comparé à 2024'])
            // In years, « Année » is this very page and « Mois » leads back to the month in progress.
            ->assertSeeHtml('<a href="'.e(route('analyses')).'" >Mois</a>')
            ->assertSeeHtml('<a href="'.e(route('analyses', ['par' => 'year', 'periode' => '2025'])).'"  aria-current="page" >Année</a>')
            ->assertSeeHtml('href="'.e(route('analyses', ['par' => 'year', 'periode' => '2024'])).'" aria-label="Année précédente"')
            ->assertSeeHtml('href="'.e(route('analyses', ['par' => 'year', 'periode' => '2026'])).'" aria-label="Année suivante"');
        $this->analyses($this->alice, ['periode' => '1900-01'])->assertSee('Janvier 1900 comparé à décembre 1899')->assertDontSee('Mois précédent');

        // The month in progress: whole periods by default, equal dates one link away, which says up to which day.
        $this->analyses($this->alice)
            ->assertSeeInOrder(['Mars 2026', 'Comparer mars 2026 à', 'Février 2026', 'Mars 2025', 'Période en cours', 'Périodes entières', 'À date égale, jusqu’au 09/03', 'Mars 2026 comparé à février 2026'])
            ->assertSeeHtml('href="'.e(route('analyses', ['periode' => '2026-03', 'date-egale' => '1'])).'" >À date égale');
        $this->analyses($this->alice, ['date-egale' => '1'])
            ->assertSeeHtml('<a href="'.e(route('analyses', ['periode' => '2026-03'])).'" >Périodes entières</a>')
            ->assertSee('Du 01/03/2026 au 09/03/2026 comparé à la période du 01/02/2026 au 09/02/2026');
    }

    public function test_months_without_data_or_to_come_are_never_zero(): void
    {
        // Every account is known from 31 December 2024. In 2024: eleven months without any data, then December, known
        // from its last day only. In 2025, May holds nothing at all: a real zero. In 2026: two months, March in
        // progress, nine to come.
        $this->lines($this->checking, '2025-04-10', -4200, 'Opo', 'food.groceries');
        $this->twoMonths();

        $this->analyses($this->alice, ['par' => 'year', 'periode' => '2024'])
            ->assertSee('Janvier 2024 : aucune donnée')->assertSee('Novembre 2024 : aucune donnée')
            ->assertSee('Décembre 2024 : '.$this->euros('0,00').' (données incomplètes)')
            ->assertSee('Sans colonne : mois sans aucune donnée, ou à venir — ce n\'est pas un montant nul.', false)
            ->assertSeeInOrder(['Voir les chiffres', 'Janvier 2024', 'aucune donnée', 'aucune donnée', 'Décembre 2024', '(données incomplètes)', $this->euros('0,00'), $this->euros('0,00')])
            ->assertDontSeeHtml('du=2024-01-01&amp;au=2024-01-31');
        $this->analyses($this->alice, ['par' => 'year', 'periode' => '2025'])
            ->assertSee('Avril 2025 : '.$this->euros('42,00'))->assertSee('Mai 2025 : '.$this->euros('0,00'))
            ->assertDontSee('aucune donnée')->assertDontSee('Sans colonne')
            ->assertSeeHtml('/transactions?du=2025-05-01&amp;au=2025-05-31&amp;type=expense');
        $this->analyses($this->alice, ['par' => 'year'])
            ->assertSee('Février 2026 : '.$this->euros('1 315,00'))->assertSee('Mars 2026 : '.$this->euros('0,00').' (mois non terminé)')
            ->assertSee('Avril 2026 : à venir')->assertSee('Décembre 2026 : à venir')
            ->assertSeeInOrder(['Voir les chiffres', 'Mars 2026', '(mois non terminé)', $this->euros('0,00'), 'Avril 2026', 'à venir', 'à venir'])
            ->assertDontSee('Avril 2026 : '.$this->euros('0,00'));
        // Twelve months ending with February 2026: March 2025 to February 2026, all known.
        $this->analyses($this->alice, ['periode' => '2026-02'])->assertSee('Mars 2025 : '.$this->euros('0,00'))->assertDontSee('Février 2025 :')->assertDontSee('Sans colonne');
    }

    public function test_equal_dates_in_a_leap_year(): void
    {
        // Lines are written once their day has come (R-28).
        $this->travelTo(CarbonImmutable::parse('2028-03-01 10:00'));
        $this->lines($this->checking, '2027-02-28', -1000, 'Opp', 'food.groceries');
        $this->lines($this->checking, '2027-03-01', -2000, 'Opq', 'food.groceries');
        $this->lines($this->checking, '2028-02-29', -4000, 'Opr', 'food.groceries');
        $this->lines($this->checking, '2028-03-01', -8000, 'Ops', 'food.groceries');

        // The first of March 2028: January and February are over, the 29th included; in 2027, the year is cut on the
        // 28th of February, its last day. The day in progress is not counted: 10,00 then 40,00.
        $this->analyses($this->alice, ['par' => 'year', 'date-egale' => '1'])
            ->assertSee('À date égale, jusqu’au 29/02')
            ->assertSee('Du 01/01/2028 au 29/02/2028 comparé à la période du 01/01/2027 au 28/02/2027')
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('10,00'), $this->euros('40,00'), '+'.$this->euros('30,00'), "+300,0\u{00A0}%"]);
        // Whole years by default: 30,00 and 120,00.
        $this->analyses($this->alice, ['par' => 'year'])->assertSeeInOrder(['Dépenses effectuées', $this->euros('30,00'), $this->euros('120,00')]);
        // The month: its first day, none of its days is over — whole months, and it is said.
        $this->analyses($this->alice, ['date-egale' => '1'])
            ->assertSee('Aucun jour de la période en cours n\'est encore terminé : la comparaison porte sur les périodes entières.', false)
            ->assertSee('Mars 2028 comparé à février 2028')->assertSee('À date égale</a>', false);

        // The 29th of February 2028: twenty-eight days over, beside the twenty-eight days of February 2027 — the whole month.
        $this->travelTo(CarbonImmutable::parse('2028-02-29 10:00'));
        $this->analyses($this->alice, ['date-egale' => '1', 'reference' => 'year-before'])
            ->assertSee('Du 01/02/2028 au 28/02/2028 comparé à février 2027')->assertDontSee('plus courte')
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('10,00'), $this->euros('0,00'), '-'.$this->euros('10,00'), "-100,0\u{00A0}%"]);
    }

    public function test_the_analyses_of_others_name_nothing_of_alice(): void
    {
        // Alice spends on her own account and on the joint one; Bob sees the joint account and his own.
        $this->twoMonths();
        $this->lines($this->joint, '2026-02-15', -1500, 'Opj', 'food.groceries');
        $this->lines($this->bobChecking, '2026-02-16', -900, 'Opb', 'leisure');

        // Even when the address names Alice's account, Bob compares only what he sees, and no link carries it.
        $page = $this->analyses($this->bob, ['periode' => '2026-02', 'comptes' => $this->checking->id])
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('0,00'), $this->euros('24,00'), '+'.$this->euros('24,00')])
            ->assertSeeInOrder(['Dépenses par catégorie', 'Alimentation', $this->euros('0,00'), $this->euros('15,00'), 'Loisirs et vacances', $this->euros('0,00'), $this->euros('9,00'), 'Revenus par catégorie'])
            ->assertDontSee('Courant Alice')->assertDontSee('1 315,00')->assertDontSee('Impôts et taxes')->assertDontSee('Pensions')
            // The address Bob typed stays his; no link of the page passes it on.
            ->assertDontSeeHtml('comptes='.$this->checking->id)->assertDontSeeHtml('compte='.$this->checking->id);
        $this->linksAddUp($page, $this->bob);
        // His own account beside hers in the address: his figures alone, and only his account passed on.
        $this->analyses($this->bob, ['periode' => '2026-02', 'comptes' => $this->bobChecking->id.','.$this->checking->id])
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('0,00'), $this->euros('9,00')])
            ->assertDontSee('Alimentation')->assertDontSee('Courant Alice')
            ->assertSeeHtml('comptes='.$this->bobChecking->id.'"')->assertDontSeeHtml('%2C'.$this->checking->id)->assertDontSeeHtml(','.$this->checking->id.'"');
        // Alice's private account, known since the end of 2019, does not make Bob's 2024 known: still months without data.
        $older = Account::factory()->ownedBy($this->alice)->opening(5000, '2019-12-31')->create(['name' => 'Livret Alice']);
        $this->lines($older, '2024-03-05', -7700, 'Opv', 'leisure');
        $this->analyses($this->bob, ['par' => 'year', 'periode' => '2024'])
            ->assertSee('Mars 2024 : aucune donnée')->assertDontSee('77,00')->assertDontSee('Livret Alice');
        $this->analyses($this->alice, ['par' => 'year', 'periode' => '2024'])->assertSee('Mars 2024 : '.$this->euros('77,00'));
        // Alice, on the joint account alone, sees the same 15,00 and nothing of Bob's.
        $this->analyses($this->alice, ['periode' => '2026-02', 'comptes' => $this->joint->id])
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('0,00'), $this->euros('15,00')])
            ->assertDontSee('Loisirs et vacances')->assertDontSee('Courant Bob');
    }

    public function test_gaps_too_large_to_be_exact_come_first_or_last(): void
    {
        // Enfants et famille: 47 expenses at the largest amount in January, as many refunds in February — spent
        // 46 999 999 999 999 999,53, then as much given back: a fall beyond the integers. Impôts et taxes: the other way
        // round, a rise beyond them. Between them, an ordinary rise of 10,00 and an ordinary fall of 50,00.
        $this->lines($this->checking, '2026-01-05', -self::LARGEST, 'Opmax', 'family.childcare', 47);
        $this->lines($this->checking, '2026-02-05', self::LARGEST, 'Opmax', 'family.childcare', 47);
        $this->lines($this->checking, '2026-01-05', self::LARGEST, 'Opmax', 'taxes.income', 47);
        $this->lines($this->checking, '2026-02-05', -self::LARGEST, 'Opmax', 'taxes.income', 47);
        $this->lines($this->checking, '2026-01-06', -5000, 'Opa', 'leisure');
        $this->lines($this->checking, '2026-02-06', -1000, 'Opb', 'food.groceries');
        $largest = $this->euros('46 999 999 999 999 999,53');

        $this->analyses($this->alice, ['periode' => '2026-02'])
            // The totals stay exact: 50,00 spent in January, 10,00 in February.
            ->assertSeeInOrder(['Dépenses effectuées', $this->euros('50,00'), $this->euros('10,00'), '-'.$this->euros('40,00'), "-80,0\u{00A0}%"])
            ->assertSeeInOrder([
                'Dépenses par catégorie',
                'Impôts et taxes', '-'.$largest, $largest, 'non calculable', '—',
                'Alimentation', $this->euros('0,00'), $this->euros('10,00'), '+'.$this->euros('10,00'),
                'Loisirs et vacances', $this->euros('50,00'), $this->euros('0,00'), '-'.$this->euros('50,00'),
                'Enfants et famille', $largest, '-'.$largest, 'non calculable', '—',
                'Écart non calculable',
                'Revenus par catégorie',
            ]);
    }
}
