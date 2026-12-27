<?php

namespace Tests\Feature\Categories;

use App\Finance\Analysis;
use App\Finance\Period;
use App\Livewire\Transactions;
use App\Livewire\Uncategorised;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A category chosen by hand that is of the other kind than the money of a line (docs/FINANCE.md R-19; AD-034):
 * from the line, for the lines ticked, for a group of the lines to classify. How each line will count — a refund,
 * an income made smaller, or nowhere for a nil amount — is told before the choice is validated, line by line and
 * never for a line it is not true of; a choice the page has not told that way writes nothing. The figures are
 * worked out by hand from the amounts of the lines. Synthetic data only.
 */
class CrossingWarningsTest extends TestCase
{
    use RefreshDatabase;

    private const AGAIN = 'Validez de nouveau pour l’enregistrer.';

    private const NO_LONGER = 'L’avertissement affiché sur la catégorie ne vaut plus pour ces opérations.';

    private Household $household;

    private User $alice;

    private User $bob;

    private Account $courant;

    private Account $joint;

    private Account $bobs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create(['name' => 'Courant Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2026-01-01')->create(['name' => 'Compte joint']);
        $this->bobs = Account::factory()->ownedBy($this->bob)->opening(0, '2026-01-01')->create(['name' => 'Courant Bob']);
    }

    /** What the page says of money received classified under expenses. */
    private static function refunds(int $lines): string
    {
        return "{$lines} entrée(s) d’argent : sous cette catégorie de dépenses, chacune compte comme un remboursement — elle diminue les dépenses de la catégorie, et n’est pas un revenu.";
    }

    /** What the page says of money paid classified under income. */
    private static function less(int $lines): string
    {
        return "{$lines} sortie(s) d’argent : sous cette catégorie de revenus, chacune diminue les revenus de la catégorie, et n’est pas comptée dans les dépenses.";
    }

    /** What the page says of the other lines that take a category of expenses, and are money received as the line they follow. */
    private static function alsoRefunds(int $lines): string
    {
        return "{$lines} autre(s) opération(s) de même libellé qui prennent cette catégorie sont des entrées d’argent : chacune compte comme un remboursement.";
    }

    /** What the page says of the other lines that take a category of income, and are money paid as the line they follow. */
    private static function alsoLess(int $lines): string
    {
        return "{$lines} autre(s) opération(s) de même libellé qui prennent cette catégorie sont des sorties d’argent : chacune diminue les revenus de la catégorie.";
    }

    /** What the page says of lines of a nil amount. */
    private static function nil(int $lines): string
    {
        return "{$lines} opération(s) de montant nul : un montant nul ne compte dans aucun total.";
    }

    private function common(string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', $code)->sole();
    }

    private function line(Account $account, string $label, int $cents, ?User $by = null): Transaction
    {
        $this->actingAs($by ?? $this->alice);

        return Transaction::factory()->on($account)->create(['label' => $label, 'amount_cents' => $cents, 'booked_on' => '2026-02-03']);
    }

    private function register(User $reader): Testable
    {
        return Livewire::actingAs($reader)->test(Transactions::class)->set('learnSimilar', true)->set('learnSelected', true);
    }

    private function queue(User $reader): Testable
    {
        return Livewire::actingAs($reader)->test(Uncategorised::class);
    }

    /** The name the queue gives a group: its direction and its label key, digested — written here as the page documents it. */
    private static function group(string $key, int $direction): string
    {
        return 'g'.substr(hash('sha256', $direction.'|'.$key), 0, 20);
    }

    /**
     * @return list<array{0: ?string, 1: ?string, 2: int}> for each line, as stored: the code of its category, where it comes from, and its amount
     */
    private function stored(Transaction ...$lines): array
    {
        return array_map(function (Transaction $line) {
            $row = DB::table('transactions')->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
                ->where('transactions.id', $line->id)->first(['categories.code', 'transactions.category_source', 'transactions.amount_cents']);

            return [$row->code, $row->category_source, $row->amount_cents];
        }, array_values($lines));
    }

    /** How many versions the histories of every line hold, and how many lines there are: nothing written leaves both as they were. */
    private function written(): array
    {
        return [DB::table('transaction_versions')->count(), DB::table('transactions')->count()];
    }

    /**
     * @return array{expense: array<string, int>, income: array<string, int>, totals: array{income: int, expense: int}} what a reader reads for February 2026: expenses and income by category, and the totals
     */
    private function figures(?User $reader = null): array
    {
        $this->actingAs($reader ?? $this->alice);
        $period = Period::month(2026, 2);
        $by = fn (string $kind): array => collect(Analysis::byCategory($period)[$kind])->mapWithKeys(fn (array $row) => [$row['category']?->name ?? '—' => $row['total']])->sortKeys()->all();

        return ['expense' => $by('expense'), 'income' => $by('income'), 'totals' => Arr::only(Analysis::totals($period), ['income', 'expense'])];
    }

    public function test_money_received_classified_under_expenses_from_its_line_is_told_to_be_a_refund_before_it_is_one(): void
    {
        $purchase = $this->line($this->courant, 'ZED BOUTIQUE', -5000);
        $purchase->categorise($this->common('shopping.clothing'));
        $refund = $this->line($this->courant, 'ZED BOUTIQUE', 1200);
        $alsoReceived = $this->line($this->courant, 'ZED BOUTIQUE', 300);
        // A choice made for money going out teaches nothing to money coming in (R-18): both count as income, by their sign.
        $this->assertSame([['shopping.clothing', 'manual', -5000], [null, null, 1200], [null, null, 300]], $this->stored($purchase, $refund, $alsoReceived));
        $this->assertSame(['expense' => ['Shopping' => -5000], 'income' => ['—' => 1500], 'totals' => ['income' => 1500, 'expense' => -5000]], $this->figures());
        $written = $this->written();

        // Typed in the search of the line: the category put forward is told with what it does to the other line of
        // the label, and with how the line will count. Nothing is written yet.
        $page = $this->register($this->alice)->set("categorySearch.{$refund->id}", 'habillement')
            ->assertSee('Classer en « Shopping › Habillement »')
            ->assertSee('1 autre(s) opération(s) de même libellé prendront cette catégorie.')
            ->assertSee(self::refunds(1).' '.self::alsoRefunds(1))
            ->assertDontSee('sortie(s) d’argent')->assertDontSee('de montant nul');
        $this->assertSame($written, $this->written());

        // « Entrée »: told, it is made at once — no second question — and the result says how the line counts.
        $page->call('pick', $refund->id)->assertHasNoErrors()
            ->assertSet('notice', 'Opération classée en « Shopping › Habillement ». 1 autre(s) opération(s) de même libellé ont pris cette catégorie. '.self::refunds(1).' '.self::alsoRefunds(1));
        $this->assertSame([['shopping.clothing', 'manual', -5000], ['shopping.clothing', 'manual', 1200], ['shopping.clothing', 'learned', 300]], $this->stored($purchase, $refund, $alsoReceived));
        // 5000 spent, 1200 and 300 given back: 3500 of expenses under « Shopping », and no income any more.
        $this->assertSame(['expense' => ['Shopping' => -3500], 'income' => [], 'totals' => ['income' => 0, 'expense' => -3500]], $this->figures());
    }

    public function test_money_paid_classified_under_income_from_its_line_is_told_to_make_that_income_smaller(): void
    {
        $paid = $this->line($this->courant, 'ATELIER QUARTZ', 90000);
        $paid->categorise($this->common('work.salary'));
        $takenBack = $this->line($this->courant, 'ATELIER QUARTZ', -4000);
        $alsoTakenBack = $this->line($this->courant, 'ATELIER QUARTZ', -1500);
        // A choice made for money coming in teaches nothing to money going out (R-18): both count as expenses, by their sign.
        $this->assertSame([['work.salary', 'manual', 90000], [null, null, -4000], [null, null, -1500]], $this->stored($paid, $takenBack, $alsoTakenBack));
        $this->assertSame(['expense' => ['—' => -5500], 'income' => ['Revenus d\'activité' => 90000], 'totals' => ['income' => 90000, 'expense' => -5500]], $this->figures());
        $written = $this->written();

        $page = $this->register($this->alice)->set("categorySearch.{$takenBack->id}", 'salaire')
            ->assertSee('Classer en « Revenus d\'activité › Salaire »')
            ->assertSee('1 autre(s) opération(s) de même libellé prendront cette catégorie.')
            ->assertSee(self::less(1).' '.self::alsoLess(1))
            ->assertDontSee('entrée(s) d’argent')->assertDontSee('des entrées d’argent')->assertDontSee('de montant nul');
        $this->assertSame($written, $this->written());

        $page->call('pick', $takenBack->id)->assertHasNoErrors()
            ->assertSet('notice', 'Opération classée en « Revenus d\'activité › Salaire ». 1 autre(s) opération(s) de même libellé ont pris cette catégorie. '.self::less(1).' '.self::alsoLess(1));
        $this->assertSame([['work.salary', 'manual', 90000], ['work.salary', 'manual', -4000], ['work.salary', 'learned', -1500]], $this->stored($paid, $takenBack, $alsoTakenBack));
        // 90000 received, 4000 and 1500 given back: 84500 of income, and no expense.
        $this->assertSame(['expense' => [], 'income' => ['Revenus d\'activité' => 84500], 'totals' => ['income' => 84500, 'expense' => 0]], $this->figures());
    }

    public function test_a_category_of_the_other_kind_clicked_without_having_been_told_writes_nothing_and_is_told_first(): void
    {
        $refund = $this->line($this->courant, 'ZED BOUTIQUE', 1200);
        $clothing = $this->common('shopping.clothing');
        $written = $this->written();

        // Clicked in the whole list: the page had told nothing of that category. Nothing is written; the chooser stays
        // open on it, with how the line will count.
        $page = $this->register($this->alice)->call('startCategorising', $refund->id)->set('learnSimilar', true)->assertDontSee('entrée(s) d’argent')
            ->set('learnSimilar', true)->call('categorise', $refund->id, $clothing->id)->assertHasErrors('register')
            ->assertSee('1 opération(s) seront classée(s) en « Shopping › Habillement ». Aucune autre opération ne changera. '.self::refunds(1).' '.self::AGAIN)
            ->assertSet('categoryPicked', $clothing->id)->assertSet('notice', null);
        $this->assertSame([[null, null, 1200]], $this->stored($refund));
        $this->assertSame($written, $this->written());
        $this->assertSame(['expense' => [], 'income' => ['—' => 1200], 'totals' => ['income' => 1200, 'expense' => 0]], $this->figures());

        // Validated again, it is made as told.
        $page->set('learnSimilar', true)->call('categorise', $refund->id, $clothing->id)->assertHasNoErrors()
            ->assertSet('notice', 'Opération classée en « Shopping › Habillement ». '.self::refunds(1));
        $this->assertSame([['shopping.clothing', 'manual', 1200]], $this->stored($refund));
        // A refund without any expense: the expenses of the category are 1200 above nothing, and there is no income.
        $this->assertSame(['expense' => ['Shopping' => 1200], 'income' => [], 'totals' => ['income' => 0, 'expense' => 1200]], $this->figures());

        // A category of the kind of the line, clicked the same way, has nothing to tell and is made at once.
        $plain = $this->line($this->courant, 'KIOSQUE VERT', -700);
        $this->register($this->alice)->call('startCategorising', $plain->id)->set('learnSimilar', true)->set('learnSimilar', true)->call('categorise', $plain->id, $clothing->id)->assertHasNoErrors()
            ->assertSet('notice', 'Opération classée en « Shopping › Habillement ».');
    }

    public function test_the_warning_is_drawn_and_checked_while_the_line_is_being_corrected_or_split(): void
    {
        // The search of the row stays while the form that corrects the line is open: what it puts forward is drawn
        // with its warning — once —, and only then is it chosen.
        $received = $this->line($this->courant, 'ZED BOUTIQUE', 1200);
        $page = $this->register($this->alice)->call('startEditing', $received->id)->set("categorySearch.{$received->id}", 'habillement')
            ->assertSee('Classer en « Shopping › Habillement »')->assertSee(self::refunds(1));
        $this->assertSame(1, substr_count($page->html(), 'Classer en «'));
        $this->assertSame([[null, null, 1200]], $this->stored($received));
        $page->call('pick', $received->id)->assertHasNoErrors()->assertSet('notice', 'Opération classée en « Shopping › Habillement ». '.self::refunds(1));
        $this->assertSame([['shopping.clothing', 'manual', 1200]], $this->stored($received));

        // The same while a common expense is being split between the members.
        $paid = $this->line($this->joint, 'ATELIER QUARTZ', -4000);
        $page = $this->register($this->alice)->call('startSplitting', $paid->id)->assertHasNoErrors()->set("categorySearch.{$paid->id}", 'salaire')
            ->assertSee('Classer en « Revenus d\'activité › Salaire »')->assertSee(self::less(1));
        $this->assertSame(1, substr_count($page->html(), 'Classer en «'));
        $page->call('pick', $paid->id)->assertHasNoErrors()->assertSet('notice', 'Opération classée en « Revenus d\'activité › Salaire ». '.self::less(1));
        $this->assertSame([['work.salary', 'manual', -4000]], $this->stored($paid));

        // And in the detail of a line, where the chooser was already drawn: once.
        $other = $this->line($this->courant, 'KIOSQUE VERT', 300);
        $page = $this->register($this->alice)->call('toggleDetail', $other->id)->set("categorySearch.{$other->id}", 'habillement')->assertSee(self::refunds(1));
        $this->assertSame(1, substr_count($page->html(), 'Classer en «'));
    }

    public function test_lines_ticked_that_go_different_ways_are_each_told_for_what_they_become(): void
    {
        $out = $this->line($this->courant, 'ZED BOUTIQUE', -5000);
        $in = $this->line($this->courant, 'ZED BOUTIQUE', 700);
        $otherIn = $this->line($this->courant, 'KIOSQUE VERT', 250);
        $nil = $this->line($this->courant, 'ATELIER QUARTZ', 0);
        // Not ticked: money received under the label of a line ticked, which will follow; money paid under that label, which will not.
        $follows = $this->line($this->courant, 'KIOSQUE VERT', 90);
        $stays = $this->line($this->courant, 'KIOSQUE VERT', -60);
        // 700 + 250 + 90 received, 5000 + 60 paid; the nil amount counts nowhere.
        $this->assertSame(['expense' => ['—' => -5060], 'income' => ['—' => 1040], 'totals' => ['income' => 1040, 'expense' => -5060]], $this->figures());
        // Whatever the categories, each line counts once: income and expenses add up to the six amounts, −4020.
        $this->assertSame(-4020, array_sum($this->figures()['totals']));
        $written = $this->written();

        // Four lines ticked for a category of expenses: two are money received, one is of a nil amount; the expense is
        // not said to be anything else than what it is. The line that follows is money received too, and is told apart.
        $counted = self::refunds(2).' '.self::alsoRefunds(1).' '.self::nil(1);
        $page = $this->register($this->alice)->set('selected', [$out->id, $in->id, $otherIn->id, $nil->id])->set('learnSelected', true)->set('bulkCategory', $this->common('food.groceries')->id)
            ->assertSee('4 opération(s) seront classée(s) en « Alimentation › Courses ». 1 autre(s) opération(s) de même libellé prendront cette catégorie.')
            ->assertSee($counted)
            ->assertDontSee('sortie(s) d’argent')->assertDontSee('3 entrée(s) d’argent')->assertDontSee('4 entrée(s) d’argent')->assertDontSee('2 autre(s) opération(s)');
        $this->assertSame($written, $this->written());

        $page->call('categoriseSelected')->assertHasNoErrors()
            ->assertSet('notice', '4 opération(s) classée(s) en « Alimentation › Courses ». 1 autre(s) opération(s) de même libellé ont pris cette catégorie. '.$counted);
        $this->assertSame(
            [['food.groceries', 'manual', -5000], ['food.groceries', 'manual', 700], ['food.groceries', 'manual', 250], ['food.groceries', 'manual', 0], ['food.groceries', 'learned', 90], [null, null, -60]],
            $this->stored($out, $in, $otherIn, $nil, $follows, $stays),
        );
        // 5000 spent, 700 + 250 + 90 given back: 3960 under « Alimentation »; the 60 paid stay an expense without a
        // category. The sum of income and expenses is what it was: 1040 − 5060 = 0 − 4020.
        $this->assertSame(['expense' => ['Alimentation' => -3960, '—' => -60], 'income' => [], 'totals' => ['income' => 0, 'expense' => -4020]], $this->figures());
        $this->assertSame(-4020, array_sum($this->figures()['totals']));

        // The same lines under a category of income: the expense now makes that income smaller, the money received is
        // income like any other — the line that follows too, of which no warning is given —, the nil amount still
        // counts nowhere.
        $counted = self::less(1).' '.self::nil(1);
        $page = $this->register($this->alice)->set('selected', [$out->id, $in->id, $otherIn->id, $nil->id])->set('learnSelected', true)->set('bulkCategory', $this->common('other-income.sales')->id)
            ->assertSee('1 autre(s) opération(s) de même libellé prendront cette catégorie.')
            ->assertSee($counted)->assertDontSee('entrée(s) d’argent')->assertDontSee('qui prennent cette catégorie');
        $page->call('categoriseSelected')->assertHasNoErrors()->assertSet('notice', fn (string $notice) => str_ends_with($notice, '1 autre(s) opération(s) de même libellé ont pris cette catégorie. '.$counted));
        $this->assertSame(
            [['other-income.sales', 'manual', -5000], ['other-income.sales', 'manual', 700], ['other-income.sales', 'manual', 250], ['other-income.sales', 'manual', 0], ['other-income.sales', 'learned', 90], [null, null, -60]],
            $this->stored($out, $in, $otherIn, $nil, $follows, $stays),
        );
        // 700 + 250 + 90 received, 5000 taken back: −3960 of income under « Autres revenus ».
        $this->assertSame(['expense' => ['—' => -60], 'income' => ['Autres revenus' => -3960], 'totals' => ['income' => -3960, 'expense' => -60]], $this->figures());
        $this->assertSame(-4020, array_sum($this->figures()['totals']));
    }

    public function test_a_group_of_the_queue_classified_under_the_other_kind_is_told_how_its_lines_will_count(): void
    {
        $bought = $this->line($this->courant, 'CARREFOUR MARKET', -8000);
        [$in, $otherIn] = [$this->line($this->courant, 'ZED BOUTIQUE', 700), $this->line($this->courant, 'ZED BOUTIQUE', 300)];
        $out = $this->line($this->courant, 'ZED BOUTIQUE', -1000);
        $this->assertSame([['food.groceries', 'dictionary', -8000]], $this->stored($bought));
        $this->assertSame(['expense' => ['Alimentation' => -8000, '—' => -1000], 'income' => ['—' => 1000], 'totals' => ['income' => 1000, 'expense' => -9000]], $this->figures());
        [$received, $paid] = [self::group('ZED BOUTIQUE', 1), self::group('ZED BOUTIQUE', -1)];
        $written = $this->written();

        // The group of money received, under a category of expenses: told under the group, and of that group only.
        $page = $this->queue($this->alice)->assertDontSee('entrée(s) d’argent')
            ->set("picked.{$received}", $this->common('food.groceries')->id)
            ->assertSee('2 opération(s) seront classée(s) en « Alimentation › Courses ». Aucune autre opération ne changera.')
            ->assertSee(self::refunds(2))->assertDontSee('qui prennent cette catégorie')->assertDontSee('sortie(s) d’argent');
        $this->assertSame([$received => self::refunds(2), $paid => ''], collect($page->viewData('listed'))->pluck('counted', 'name')->all());
        $this->assertSame($written, $this->written());

        $page->call('classify', 'ZED BOUTIQUE', 1)->assertHasNoErrors()
            ->assertSet('notice', '2 opération(s) classée(s) en « Alimentation › Courses ». '.self::refunds(2));
        $this->assertSame([['food.groceries', 'manual', 700], ['food.groceries', 'manual', 300], [null, null, -1000]], $this->stored($in, $otherIn, $out));
        // 8000 spent, 700 + 300 given back: 7000 under « Alimentation ».
        $this->assertSame(['expense' => ['Alimentation' => -7000, '—' => -1000], 'income' => [], 'totals' => ['income' => 0, 'expense' => -8000]], $this->figures());

        // The group of money paid, under a category of income.
        $page->set("picked.{$paid}", $this->common('work.salary')->id)
            ->assertSee('1 opération(s) seront classée(s) en « Revenus d\'activité › Salaire ». Aucune autre opération ne changera.')
            ->assertSee(self::less(1));
        // Under the group that is left, what is told is of that group: the refunds are those of the result above.
        $this->assertSame([$paid => self::less(1)], collect($page->viewData('listed'))->pluck('counted', 'name')->all());
        $page->call('classify', 'ZED BOUTIQUE', -1)->assertHasNoErrors()
            ->assertSet('notice', '1 opération(s) classée(s) en « Revenus d\'activité › Salaire ». '.self::less(1));
        $this->assertSame([['work.salary', 'manual', -1000]], $this->stored($out));
        // The 1000 paid now make the income smaller, and are no expense: −1000 − 7000 is still −8000.
        $this->assertSame(['expense' => ['Alimentation' => -7000], 'income' => ['Revenus d\'activité' => -1000], 'totals' => ['income' => -1000, 'expense' => -7000]], $this->figures());
    }

    public function test_a_nil_amount_is_told_to_count_nowhere_and_never_to_be_a_refund_or_an_income_made_smaller(): void
    {
        [$first, $second, $third] = [$this->line($this->courant, 'ZED BOUTIQUE', 0), $this->line($this->courant, 'ATELIER QUARTZ', 0), $this->line($this->courant, 'KIOSQUE VERT', 0)];
        $nothing = ['expense' => [], 'income' => [], 'totals' => ['income' => 0, 'expense' => 0]];
        $this->assertSame($nothing, $this->figures());

        // From its line, under a category of expenses: told first, then made.
        $page = $this->register($this->alice)->call('startCategorising', $first->id)->set('learnSimilar', true)->set('learnSimilar', true)->call('categorise', $first->id, $this->common('food.groceries')->id)->assertHasErrors('register')
            ->assertSee('1 opération(s) seront classée(s) en « Alimentation › Courses ». Aucune autre opération ne changera. '.self::nil(1).' '.self::AGAIN)
            ->assertDontSee('compte comme un remboursement')->assertDontSee('diminue les revenus');
        $this->assertSame([[null, null, 0]], $this->stored($first));
        $page->set('learnSimilar', true)->call('categorise', $first->id, $this->common('food.groceries')->id)->assertHasNoErrors()
            ->assertSet('notice', 'Opération classée en « Alimentation › Courses ». '.self::nil(1));

        // Ticked, under a category of income.
        $this->register($this->alice)->set('selected', [$second->id])->set('learnSelected', true)->set('bulkCategory', $this->common('work.salary')->id)
            ->assertSee(self::nil(1))->assertDontSee('compte comme un remboursement')->assertDontSee('diminue les revenus')
            ->call('categoriseSelected')->assertHasNoErrors()
            ->assertSet('notice', '1 opération(s) classée(s) en « Revenus d\'activité › Salaire ». '.self::nil(1));

        // From the queue, where lines of a nil amount are a group of their own.
        $group = self::group('KIOSQUE VERT', 0);
        $this->queue($this->alice)->set("picked.{$group}", $this->common('food.groceries')->id)
            ->assertSee(self::nil(1))->assertDontSee('compte comme un remboursement')
            ->call('classify', 'KIOSQUE VERT', 0)->assertHasNoErrors()
            ->assertSet('notice', '1 opération(s) classée(s) en « Alimentation › Courses ». '.self::nil(1));

        $this->assertSame([['food.groceries', 'manual', 0], ['work.salary', 'manual', 0], ['food.groceries', 'manual', 0]], $this->stored($first, $second, $third));
        // Classified, they still count nowhere.
        $this->assertSame($nothing, $this->figures());
    }

    public function test_a_warning_that_no_longer_holds_or_was_not_shown_is_told_again_before_anything_is_written(): void
    {
        $clothing = $this->common('shopping.clothing');

        // From its line. Told as a refund; meanwhile its amount is corrected, and it is money paid: the warning shown
        // no longer holds. Nothing is written, the page says so, and the choice is validated again.
        $line = $this->line($this->courant, 'ZED BOUTIQUE', 1200);
        $page = $this->register($this->alice)->set("categorySearch.{$line->id}", 'habillement')->assertSee(self::refunds(1));
        $this->actingAs($this->alice);
        $line->refresh()->update(['amount_cents' => -1200]);
        $written = $this->written();
        $page->call('pick', $line->id)->assertHasErrors('register')
            ->assertSee('1 opération(s) seront classée(s) en « Shopping › Habillement ». Aucune autre opération ne changera. '.self::NO_LONGER.' '.self::AGAIN)
            ->assertSet('notice', null);
        $this->assertSame([[null, null, -1200]], $this->stored($line));
        $this->assertSame($written, $this->written());
        $page->set('learnSimilar', true)->call('categorise', $line->id, $clothing->id)->assertHasNoErrors()->assertSet('notice', 'Opération classée en « Shopping › Habillement ».');
        $this->assertSame([['shopping.clothing', 'manual', -1200]], $this->stored($line));

        // The lines ticked. Told without any warning; meanwhile the amount becomes money received: a warning that was
        // not shown is shown first.
        $ticked = $this->line($this->courant, 'ATELIER QUARTZ', -800);
        $page = $this->register($this->alice)->set('selected', [$ticked->id])->set('learnSelected', true)->set('bulkCategory', $clothing->id)
            ->assertSee('1 opération(s) seront classée(s) en « Shopping › Habillement ». Aucune autre opération ne changera.')->assertDontSee('entrée(s) d’argent');
        $this->actingAs($this->alice);
        $ticked->refresh()->update(['amount_cents' => 800]);
        $written = $this->written();
        $page->call('categoriseSelected')->assertHasErrors('register')
            ->assertSee('1 opération(s) seront classée(s) en « Shopping › Habillement ». Aucune autre opération ne changera. '.self::refunds(1).' '.self::AGAIN);
        $this->assertSame([[null, null, 800]], $this->stored($ticked));
        $this->assertSame($written, $this->written());
        $page->call('categoriseSelected')->assertHasNoErrors()->assertSet('notice', '1 opération(s) classée(s) en « Shopping › Habillement ». '.self::refunds(1));
        $this->assertSame([['shopping.clothing', 'manual', 800]], $this->stored($ticked));

        // A group of the queue. Told for two lines of money received; meanwhile one becomes money paid and leaves the
        // group: what was told is no longer what the choice does.
        [$one, $two] = [$this->line($this->courant, 'KIOSQUE VERT', 500), $this->line($this->courant, 'KIOSQUE VERT', 400)];
        $group = self::group('KIOSQUE VERT', 1);
        $page = $this->queue($this->alice)->set("picked.{$group}", $clothing->id)->assertSee(self::refunds(2));
        $this->actingAs($this->alice);
        $two->refresh()->update(['amount_cents' => -400]);
        $written = $this->written();
        $page->call('classify', 'KIOSQUE VERT', 1)->assertHasErrors(["group.{$group}"])
            ->assertSee('1 opération(s) seront classée(s) en « Shopping › Habillement ». Aucune autre opération ne changera. '.self::refunds(1).' '.self::AGAIN);
        $this->assertSame([[null, null, 500], [null, null, -400]], $this->stored($one, $two));
        $this->assertSame($written, $this->written());
        $page->call('classify', 'KIOSQUE VERT', 1)->assertHasNoErrors()->assertSet('notice', '1 opération(s) classée(s) en « Shopping › Habillement ». '.self::refunds(1));
        $this->assertSame([['shopping.clothing', 'manual', 500], [null, null, -400]], $this->stored($one, $two));
    }

    public function test_a_forged_request_or_two_validations_in_one_request_make_no_choice_whose_warning_was_not_shown(): void
    {
        $clothing = $this->common('shopping.clothing');
        $sport = $this->common('leisure.sport');
        $refund = $this->line($this->courant, 'ZED BOUTIQUE', 1200);
        $ticked = $this->line($this->courant, 'ATELIER QUARTZ', 800);
        $grouped = $this->line($this->courant, 'KIOSQUE VERT', 500);
        $group = self::group('KIOSQUE VERT', 1);
        $untouched = [[null, null, 1200], [null, null, 800], [null, null, 500]];
        $written = $this->written();

        // The same click twice in one request, with no answer of the page in between: the first refusal is no
        // proof that the warning was shown, and the second click is refused as the first.
        $page = $this->register($this->alice);
        $click = ['method' => 'categorise', 'params' => [$refund->id, $clothing->id], 'path' => ''];
        $page->update(calls: [$click, $click]);
        $page->assertHasErrors('register')->assertSee(self::refunds(1).' '.self::AGAIN);
        $this->assertSame($untouched, $this->stored($refund, $ticked, $grouped));

        // A warning shown for one category of expenses is not one shown for another.
        $page = $this->register($this->alice)->set("categorySearch.{$refund->id}", 'habillement')->assertSee(self::refunds(1));
        $page->set('learnSimilar', true)->call('categorise', $refund->id, $sport->id)->assertHasErrors('register')
            ->assertSee('1 opération(s) seront classée(s) en « Loisirs et vacances › Sport ». Aucune autre opération ne changera. '.self::refunds(1).' '.self::AGAIN);
        $this->assertSame($untouched, $this->stored($refund, $ticked, $grouped));

        // The lines ticked: a category set and validated in one request was told by no answer of the page — once, or twice in one go.
        $validate = ['method' => 'categoriseSelected', 'params' => [], 'path' => ''];
        $page = $this->register($this->alice)->set('selected', [$ticked->id])->set('learnSelected', true);
        $page->update(calls: [$validate], updates: ['bulkCategory' => $clothing->id]);
        $page->assertHasErrors('register')->assertSee(self::refunds(1).' '.self::AGAIN);
        $page = $this->register($this->alice)->set('selected', [$ticked->id])->set('learnSelected', true);
        $page->update(calls: [$validate, $validate], updates: ['bulkCategory' => $clothing->id]);
        $page->assertHasErrors('register');
        $this->assertSame($untouched, $this->stored($refund, $ticked, $grouped));

        // A group of the queue, the same way.
        $classify = ['method' => 'classify', 'params' => ['KIOSQUE VERT', 1], 'path' => ''];
        $page = $this->queue($this->alice);
        $page->update(calls: [$classify], updates: ["picked.{$group}" => $clothing->id]);
        $page->assertHasErrors(["group.{$group}"])->assertSee(self::refunds(1).' '.self::AGAIN);
        $page = $this->queue($this->alice);
        $page->update(calls: [$classify, $classify], updates: ["picked.{$group}" => $clothing->id]);
        $page->assertHasErrors(["group.{$group}"]);
        $this->assertSame($untouched, $this->stored($refund, $ticked, $grouped));

        // What a page told — that no line counts otherwise than its amount says — is not something a browser writes.
        $for = hash('sha256', $ticked->id.'|'.$clothing->id);
        foreach ([[$this->register($this->alice)->set('selected', [$ticked->id])->set('learnSelected', true)->set('bulkCategory', $clothing->id), 'bulk'], [$this->queue($this->alice)->set("picked.{$group}", $clothing->id), "group:{$group}"]] as [$page, $place]) {
            try {
                $page->set('told', [$place => ['for' => $for, 'does' => [1, [0, 0, 0], [0, 0, 0]]]]);
                $this->fail('The page let a browser write what it had told.');
            } catch (CannotUpdateLockedPropertyException) {
                // Refused, as expected.
            }
        }

        // Nothing of all that wrote anything: no category, no version, no figure.
        $this->assertSame($untouched, $this->stored($refund, $ticked, $grouped));
        $this->assertSame($written, $this->written());
        $this->assertSame(['expense' => [], 'income' => ['—' => 2500], 'totals' => ['income' => 2500, 'expense' => 0]], $this->figures());
    }

    public function test_what_is_told_counts_the_lines_its_reader_sees_and_no_other(): void
    {
        $groceries = $this->common('food.groceries');
        // Money received under one label: one line of Alice's, one of the joint account, three of Bob's private
        // account — one of them of a nil amount.
        $alices = $this->line($this->courant, 'ZED BOUTIQUE', 700);
        $shared = $this->line($this->joint, 'ZED BOUTIQUE', 400, $this->bob);
        $bobs = [$this->line($this->bobs, 'ZED BOUTIQUE', 111, $this->bob), $this->line($this->bobs, 'ZED BOUTIQUE', 222, $this->bob), $this->line($this->bobs, 'ZED BOUTIQUE', 0, $this->bob)];
        // What Bob reads: 400 on the joint account, 111 + 222 on his own. What Alice reads: 700 + 400.
        $this->assertSame(['expense' => [], 'income' => ['—' => 733], 'totals' => ['income' => 733, 'expense' => 0]], $this->figures($this->bob));
        $this->assertSame(['expense' => [], 'income' => ['—' => 1100], 'totals' => ['income' => 1100, 'expense' => 0]], $this->figures());

        // The queue of Alice: her group holds two lines, 700 + 400 — nothing of the three lines of Bob, and no group
        // for his line of a nil amount.
        $group = self::group('ZED BOUTIQUE', 1);
        $queue = $this->queue($this->alice);
        $listed = collect($queue->viewData('listed'))->keyBy('name');
        $this->assertSame([$group], $listed->keys()->all());
        $this->assertSame([2, 1100], [$listed[$group]['lines'], $listed[$group]['cents']]);

        // A line of the joint account is among the lines chosen. Alice is told of the two lines she sees and of nothing
        // else, and nothing is written in the register of Bob's private account: nobody changes the register of anybody else.
        $queue->set("picked.{$group}", $groceries->id)
            ->assertSee('2 opération(s) seront classée(s) en « Alimentation › Courses ». Aucune autre opération ne changera.')
            ->assertSee(self::refunds(2))->assertDontSee('qui prennent cette catégorie')->assertDontSee('de montant nul')->assertDontSee('Courant Bob');
        $queue->call('classify', 'ZED BOUTIQUE', 1)->assertHasNoErrors()
            ->assertSet('notice', '2 opération(s) classée(s) en « Alimentation › Courses ». '.self::refunds(2))
            ->assertDontSee('Courant Bob');
        $this->assertSame([['food.groceries', 'manual', 700], ['food.groceries', 'manual', 400]], $this->stored($alices, $shared));
        $this->assertSame([[null, null, 111], [null, null, 222], [null, null, 0]], $this->stored(...$bobs));
        // For Alice, 700 + 400 given back. For Bob, the 400 of the joint account are given back; his 111 + 222 are income as before.
        $this->assertSame(['expense' => ['Alimentation' => 1100], 'income' => [], 'totals' => ['income' => 0, 'expense' => 1100]], $this->figures());
        $this->assertSame(['expense' => ['Alimentation' => 400], 'income' => ['—' => 333], 'totals' => ['income' => 333, 'expense' => 400]], $this->figures($this->bob));

        // The lines ticked in the register, with lines of Bob's private account named by a forged request: they are not
        // found, not counted, and nothing is told of them. Chosen on a private account alone, the category teaches
        // nothing to the joint account (R-18) and nothing is told of it.
        $private = $this->line($this->courant, 'KIOSQUE VERT', 50);
        $sharedToo = $this->line($this->joint, 'KIOSQUE VERT', 60, $this->bob);
        $hidden = [$this->line($this->bobs, 'KIOSQUE VERT', 70, $this->bob), $this->line($this->bobs, 'KIOSQUE VERT', 0, $this->bob)];
        $written = $this->written();
        $page = $this->register($this->alice)->set('selected', [$private->id, $hidden[0]->id, $hidden[1]->id])->set('learnSelected', true)->set('bulkCategory', $groceries->id)
            ->assertSee('1 opération(s) seront classée(s) en « Alimentation › Courses ». Aucune autre opération ne changera.')
            ->assertSee(self::refunds(1))->assertDontSee('qui prennent cette catégorie')->assertDontSee('de montant nul')->assertDontSee('Courant Bob');
        $this->assertSame($written, $this->written());
        $page->call('categoriseSelected')->assertHasNoErrors()
            ->assertSet('notice', '1 opération(s) classée(s) en « Alimentation › Courses ». '.self::refunds(1));
        $this->assertSame([['food.groceries', 'manual', 50], [null, null, 60], [null, null, 70], [null, null, 0]], $this->stored($private, $sharedToo, ...$hidden));
        // One line was written, and one version: that of Alice's line.
        $this->assertSame([$written[0] + 1, $written[1]], $this->written());

        // A line of Bob's private account is no line for Alice: classified from the register, it is not found, and
        // nothing is told of how it would count.
        $this->register($this->alice)->set('learnSimilar', true)->call('categorise', $hidden[0]->id, $groceries->id)->assertNotFound();
        $this->register($this->alice)->set("categorySearch.{$hidden[0]->id}", 'courses')->assertDontSee('entrée(s) d’argent')->assertDontSee('Classer en');
        $this->assertSame([[null, null, 70], [null, null, 0]], $this->stored(...$hidden));

        // From the line of the joint account: Alice's own line of 50 already holds that category, nothing else changes
        // for her, and Bob's private lines are neither counted nor written.
        $page = $this->register($this->alice)->set("categorySearch.{$sharedToo->id}", 'courses')
            ->assertSee('Aucune autre opération ne changera.')->assertSee(self::refunds(1))->assertDontSee('qui prennent cette catégorie');
        $page->call('pick', $sharedToo->id)->assertHasNoErrors()->assertSet('notice', 'Opération classée en « Alimentation › Courses ». '.self::refunds(1));
        $this->assertSame([['food.groceries', 'manual', 50], ['food.groceries', 'manual', 60], [null, null, 70], [null, null, 0]], $this->stored($private, $sharedToo, ...$hidden));
        // Bob: 400 + 60 given back on the joint account; 111 + 222 + 70 of income on his own.
        $this->assertSame(['expense' => ['Alimentation' => 460], 'income' => ['—' => 403], 'totals' => ['income' => 403, 'expense' => 460]], $this->figures($this->bob));
    }
}
->set('learnSimilar', true)