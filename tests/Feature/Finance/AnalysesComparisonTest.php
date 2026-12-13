<?php

namespace Tests\Feature\Finance;

use App\Livewire\Analyses;
use App\Livewire\Dashboard;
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
}
