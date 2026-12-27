<?php

namespace Tests\Feature\Categories;

use App\Finance\Analysis;
use App\Finance\Period;
use App\Livewire\Categories;
use App\Livewire\Transactions;
use App\Livewire\Uncategorised;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * What becomes of the lines of an archived category (docs/FINANCE.md R-17, R-18; AD-034): archiving changes none
 * of them, the rules take the category from none and replace it only by one in service, a line the rules decide
 * keeps it when it is given back to them, a choice made by hand is still taken back, and the category is given to
 * no new line. Amounts, categories, provenances, histories and figures are read after each step. Synthetic data
 * only.
 */
class ArchivedCategoriesTest extends TestCase
{
    use RefreshDatabase;

    private Household $household;

    private User $alice;

    private User $bob;

    private Account $courant;

    private Account $joint;

    protected function setUp(): void
    {
        parent::setUp();

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(100000, '2026-01-01')->create(['name' => 'Courant Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2026-01-01')->create(['name' => 'Compte joint']);
    }

    private function common(string $code): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', $this->household->id)->where('code', $code)->sole();
    }

    /** What the page says of choices made by hand that are taken back although their category is archived. */
    private static function lost(int $lines): string
    {
        return "{$lines} opération(s) classée(s) à la main sous une catégorie archivée : ce choix retiré, cette catégorie ne pourra plus leur être donnée tant qu’elle n’est pas remise en service.";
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

    /** Archives a category as a member does it, on the screen of the categories. */
    private function archive(string $code): void
    {
        Livewire::actingAs($this->alice)->test(Categories::class)->call('archive', $this->common($code)->id)->assertHasNoErrors();
        $this->assertNotNull($this->common($code)->archived_at);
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

    /**
     * @return list<int> how many versions the history of each line holds
     */
    private function history(Transaction ...$lines): array
    {
        return array_map(fn (Transaction $line) => DB::table('transaction_versions')->where('transaction_id', $line->id)->count(), array_values($lines));
    }

    /**
     * @return array{0: array<string, int>, 1: array{income: int, expense: int}} what Alice reads for February 2026: the expenses by category, and the totals
     */
    private function figures(): array
    {
        $this->actingAs($this->alice);
        $byCategory = collect(Analysis::byCategory(Period::month(2026, 2))['expense'])->mapWithKeys(fn (array $row) => [$row['category']?->name ?? '—' => $row['total']])->all();
        ksort($byCategory);

        return [$byCategory, Arr::only(Analysis::totals(Period::month(2026, 2)), ['income', 'expense'])];
    }

    /**
     * Three expenses of Alice's private account: one classified by hand, one that learnt its category from it, one
     * the dictionary classified.
     *
     * @return array{0: Transaction, 1: Transaction, 2: Transaction}
     */
    private function scene(): array
    {
        $manual = $this->line($this->courant, 'ATELIER QUARTZ', -2500);
        $learned = $this->line($this->courant, 'ATELIER QUARTZ', -1500);
        $dictionary = $this->line($this->courant, 'CARREFOUR MARKET', -4100);
        $manual->categorise($this->common('leisure.outings'));
        $this->assertSame([['leisure.outings', 'manual', -2500], ['leisure.outings', 'learned', -1500], ['food.groceries', 'dictionary', -4100]], $this->stored($manual, $learned, $dictionary));
        // 2500 + 1500 under « Loisirs et vacances », 4100 under « Alimentation »: 8100 of expenses, no income.
        $this->assertSame([['Alimentation' => -4100, 'Loisirs et vacances' => -4000], ['income' => 0, 'expense' => -8100]], $this->figures());

        return [$manual, $learned, $dictionary];
    }

    public function test_archiving_a_category_changes_no_line_whatever_gave_it_and_no_figure(): void
    {
        [$manual, $learned, $dictionary] = $this->scene();
        $history = $this->history($manual, $learned, $dictionary);

        $this->archive('leisure.outings');
        $this->archive('food.groceries');

        // A choice made by hand, a category learnt, a category of the dictionary: each line keeps its category, its
        // provenance and its amount, and nothing is added to its history.
        $this->assertSame([['leisure.outings', 'manual', -2500], ['leisure.outings', 'learned', -1500], ['food.groceries', 'dictionary', -4100]], $this->stored($manual, $learned, $dictionary));
        $this->assertSame($history, $this->history($manual, $learned, $dictionary));
        $this->assertSame([['Alimentation' => -4100, 'Loisirs et vacances' => -4000], ['income' => 0, 'expense' => -8100]], $this->figures());
        // The register still shows them under their category.
        $this->register($this->alice)->assertSee('Loisirs et vacances › Sorties et culture')->assertSee('Alimentation › Courses');
    }

    public function test_the_rules_worked_out_again_take_an_archived_category_from_no_line(): void
    {
        [$manual, $learned, $dictionary] = $this->scene();
        $this->archive('leisure.outings');
        $this->archive('food.groceries');
        $history = $this->history($manual, $learned, $dictionary);

        // On request, for every line: no category in service is named for these labels, and nothing changes.
        $this->register($this->alice)->call('recategorise')->assertHasNoErrors()->assertSet('notice', 'Aucune opération à classer automatiquement.');

        $this->assertSame([['leisure.outings', 'manual', -2500], ['leisure.outings', 'learned', -1500], ['food.groceries', 'dictionary', -4100]], $this->stored($manual, $learned, $dictionary));
        $this->assertSame($history, $this->history($manual, $learned, $dictionary));
        $this->assertSame([['Alimentation' => -4100, 'Loisirs et vacances' => -4000], ['income' => 0, 'expense' => -8100]], $this->figures());
    }

    public function test_the_rules_replace_an_archived_category_by_one_in_service_that_they_name(): void
    {
        [$manual, $learned, $dictionary] = $this->scene();
        $this->archive('leisure.outings');
        $this->archive('food.groceries');

        // The choice made by hand for the label now names « Cadeaux », in service: the line that had learnt the
        // archived category follows it (R-18).
        $this->actingAs($this->alice);
        $manual->refresh()->categorise($this->common('shopping.gifts'));
        $this->assertSame([['shopping.gifts', 'manual', -2500], ['shopping.gifts', 'learned', -1500]], $this->stored($manual, $learned));

        // A choice made by hand for the label the dictionary knew, in a category in service: the line that held the
        // archived category from the dictionary learns it.
        $other = $this->line($this->courant, 'CARREFOUR MARKET', -900);
        $this->assertSame([[null, null, -900]], $this->stored($other));
        $other->categorise($this->common('food.restaurants'));
        $this->assertSame([['food.restaurants', 'manual', -900], ['food.restaurants', 'learned', -4100]], $this->stored($other, $dictionary));

        // 4100 + 900 under « Alimentation », 2500 + 1500 under « Shopping »: the amounts are those of the lines.
        $this->assertSame([['Alimentation' => -5000, 'Shopping' => -4000], ['income' => 0, 'expense' => -9000]], $this->figures());
    }

    public function test_a_line_the_rules_classified_keeps_its_archived_category_when_it_is_given_back_to_them(): void
    {
        [$manual, $learned, $dictionary] = $this->scene();
        $this->archive('leisure.outings');
        $this->archive('food.groceries');
        $history = $this->history($manual, $learned, $dictionary);
        $page = $this->register($this->alice);

        // One line at a time: the rules already decide these lines, and name no category in service for them.
        $page->set('learnSimilar', true)->call('categorise', $learned->id, 'rules')->assertHasNoErrors()->assertSet('notice', 'Catégorie rendue aux règles automatiques.');
        $page->set('learnSimilar', true)->call('categorise', $dictionary->id, 'rules')->assertHasNoErrors()->assertSet('notice', 'Catégorie rendue aux règles automatiques.');
        $this->assertSame([['leisure.outings', 'manual', -2500], ['leisure.outings', 'learned', -1500], ['food.groceries', 'dictionary', -4100]], $this->stored($manual, $learned, $dictionary));
        $this->assertSame($history, $this->history($manual, $learned, $dictionary));

        // The lines ticked: told first, then done — nothing changes either.
        $page->set('selected', [$learned->id, $dictionary->id])->set('learnSelected', true)->set('bulkCategory', 'rules')
            ->assertSee('2 opération(s) seront rendue(s) aux règles automatiques. Aucune autre opération ne changera.')
            ->call('categoriseSelected')->assertHasNoErrors()->assertSet('notice', '2 opération(s) rendue(s) aux règles automatiques.');
        $this->assertSame([['leisure.outings', 'manual', -2500], ['leisure.outings', 'learned', -1500], ['food.groceries', 'dictionary', -4100]], $this->stored($manual, $learned, $dictionary));
        $this->assertSame($history, $this->history($manual, $learned, $dictionary));
        $this->assertSame([['Alimentation' => -4100, 'Loisirs et vacances' => -4000], ['income' => 0, 'expense' => -8100]], $this->figures());
    }

    public function test_a_line_given_back_to_the_rules_takes_the_category_in_service_they_name_in_place_of_its_archived_one(): void
    {
        [, , $dictionary] = $this->scene();
        $this->archive('food.groceries');
        // Bob classifies by hand, on the joint account, a line of the label: his choice teaches Alice's private
        // account, where nothing is written until she asks (R-18).
        $ofBob = $this->line($this->joint, 'CARREFOUR MARKET', -600, $this->bob);
        $ofBob->categorise($this->common('food.restaurants'));
        $this->assertSame([['food.restaurants', 'manual', -600], ['food.groceries', 'dictionary', -4100]], $this->stored($ofBob, $dictionary));
        [$history] = $this->history($dictionary);

        $this->register($this->alice)->set('learnSimilar', true)->call('categorise', $dictionary->id, 'rules')->assertHasNoErrors()->assertSet('notice', 'Catégorie rendue aux règles automatiques.');

        $this->assertSame([['food.restaurants', 'learned', -4100]], $this->stored($dictionary));
        // One change, one version.
        $this->assertSame([$history + 1], $this->history($dictionary));
    }

    public function test_a_choice_made_by_hand_is_taken_back_although_its_category_is_archived(): void
    {
        [$manual, $learned] = $this->scene();
        $this->archive('leisure.outings');
        [$historyOfManual, $historyOfLearned] = $this->history($manual, $learned);

        // The chooser of the line offers it. Taken back, the choice cannot be made again while the category is
        // archived: that is told first, and nothing is written.
        $page = $this->register($this->alice)->call('startCategorising', $manual->id)->set('learnSimilar', true)->assertSee('Rendre le choix aux règles automatiques')
            ->assertDontSee('sous une catégorie archivée')
            ->set('learnSimilar', true)->call('categorise', $manual->id, 'rules')->assertHasErrors('register')
            ->assertSee('1 opération(s) seront rendue(s) aux règles automatiques. Aucune autre opération ne changera. '.self::lost(1).' Validez de nouveau pour l’enregistrer.');
        $this->assertSame([['leisure.outings', 'manual', -2500], ['leisure.outings', 'learned', -1500]], $this->stored($manual, $learned));
        $this->assertSame([$historyOfManual, $historyOfLearned], $this->history($manual, $learned));

        // Validated again: the choice is taken back, the rules name nothing in service for the label, and the line is
        // left without a category. The line that had learnt the archived category keeps it.
        $page->set('learnSimilar', true)->call('categorise', $manual->id, 'rules')->assertHasNoErrors()->assertSet('notice', 'Catégorie rendue aux règles automatiques. '.self::lost(1));

        $this->assertSame([[null, null, -2500], ['leisure.outings', 'learned', -1500]], $this->stored($manual, $learned));
        $this->assertSame([$historyOfManual + 1, $historyOfLearned], $this->history($manual, $learned));
        // The line without a category still counts as an expense, by its sign (R-19): the total does not move.
        $this->assertSame([['Alimentation' => -4100, 'Loisirs et vacances' => -1500, '—' => -2500], ['income' => 0, 'expense' => -8100]], $this->figures());
    }

    public function test_taking_back_a_choice_of_an_archived_category_tells_what_it_does_to_the_other_lines_first(): void
    {
        [$manual, $learned] = $this->scene();
        $this->archive('leisure.outings');
        // A second choice by hand for the label, in a category in service: two answers, the line that followed keeps
        // its archived category.
        $second = $this->line($this->courant, 'ATELIER QUARTZ', -700);
        $second->categorise($this->common('shopping.gifts'));
        $this->assertSame([['leisure.outings', 'manual', -2500], ['leisure.outings', 'learned', -1500], ['shopping.gifts', 'manual', -700]], $this->stored($manual, $learned, $second));

        // The first choice taken back, « Cadeaux » is the only one left: the line that followed will follow it. That
        // is told before anything is written, and validated again.
        $page = $this->register($this->alice)->call('startCategorising', $manual->id)->set('learnSimilar', true)->set('learnSimilar', true)->call('categorise', $manual->id, 'rules')->assertHasErrors('register')
            ->assertSee('1 opération(s) seront rendue(s) aux règles automatiques. 1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées. '.self::lost(1).' Validez de nouveau pour l’enregistrer.');
        $this->assertSame([['leisure.outings', 'manual', -2500], ['leisure.outings', 'learned', -1500], ['shopping.gifts', 'manual', -700]], $this->stored($manual, $learned, $second));

        $page->set('learnSimilar', true)->call('categorise', $manual->id, 'rules')->assertHasNoErrors()
            ->assertSet('notice', 'Catégorie rendue aux règles automatiques. 1 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées. '.self::lost(1));
        $this->assertSame([['shopping.gifts', 'learned', -2500], ['shopping.gifts', 'learned', -1500], ['shopping.gifts', 'manual', -700]], $this->stored($manual, $learned, $second));
        // 2500 + 1500 + 700 under « Shopping ».
        $this->assertSame([['Alimentation' => -4100, 'Shopping' => -4700], ['income' => 0, 'expense' => -8800]], $this->figures());
    }

    public function test_lines_ticked_given_back_to_the_rules_are_told_which_of_them_lose_an_archived_category(): void
    {
        [$manual, $learned, $dictionary] = $this->scene();
        $this->archive('leisure.outings');
        $history = $this->history($manual, $learned, $dictionary);

        // A choice made by hand and a category learnt, both of the archived category, and a line of the dictionary:
        // only the choice made by hand is lost, and it is the only line counted.
        $page = $this->register($this->alice)->set('selected', [$manual->id, $learned->id, $dictionary->id])->set('learnSelected', true)->set('bulkCategory', 'rules')
            ->assertSee('3 opération(s) seront rendue(s) aux règles automatiques. Aucune autre opération ne changera.')
            ->assertSee(self::lost(1))->assertDontSee('2 opération(s) classée(s) à la main');
        $this->assertSame($history, $this->history($manual, $learned, $dictionary));

        $page->call('categoriseSelected')->assertHasNoErrors()->assertSet('notice', '3 opération(s) rendue(s) aux règles automatiques. '.self::lost(1));
        $this->assertSame([[null, null, -2500], ['leisure.outings', 'learned', -1500], ['food.groceries', 'dictionary', -4100]], $this->stored($manual, $learned, $dictionary));
        $this->assertSame([$history[0] + 1, $history[1], $history[2]], $this->history($manual, $learned, $dictionary));
        // 2500 without a category, 1500 still under « Loisirs et vacances », 4100 under « Alimentation »: 8100 as before.
        $this->assertSame([['Alimentation' => -4100, 'Loisirs et vacances' => -1500, '—' => -2500], ['income' => 0, 'expense' => -8100]], $this->figures());

        // A choice made by hand of a category in service is taken back at once, as before: there is nothing to tell.
        $other = $this->line($this->courant, 'KIOSQUE VERT', -300);
        $other->categorise($this->common('shopping.gifts'));
        $this->register($this->alice)->set('learnSimilar', true)->call('categorise', $other->id, 'rules')->assertHasNoErrors()->assertSet('notice', 'Catégorie rendue aux règles automatiques.');
        $this->assertSame([[null, null, -300]], $this->stored($other));
    }

    public function test_an_archived_category_is_given_to_no_new_line_and_can_no_longer_be_chosen(): void
    {
        $this->scene();
        $this->archive('leisure.outings');
        $this->archive('food.groceries');
        $outings = $this->common('leisure.outings');

        // By the rules: new lines of the same labels take nothing — what was learnt and what the dictionary names are archived.
        $newLearnt = $this->line($this->courant, 'ATELIER QUARTZ', -300);
        $newKnown = $this->line($this->courant, 'CARREFOUR MARKET', -200);
        $this->assertSame([[null, null, -300], [null, null, -200]], $this->stored($newLearnt, $newKnown));

        // By hand: neither list offers it.
        $page = $this->register($this->alice);
        $offered = $page->viewData('choices')->flatten()->pluck('id')->all();
        $this->assertNotContains($outings->id, $offered);
        $this->assertContains($this->common('leisure.sport')->id, $offered);
        $queue = Livewire::actingAs($this->alice)->test(Uncategorised::class);
        $this->assertNotContains($outings->id, $queue->viewData('categories')->pluck('id')->all());

        // A request that names it all the same finds nothing, from the chooser of a line, the lines ticked or the
        // entry form; the queue reads it as no category chosen.
        $lines = DB::table('transactions')->count();
        $this->register($this->alice)->set('learnSimilar', true)->call('categorise', $newLearnt->id, $outings->id)->assertNotFound();
        $this->register($this->alice)->set('selected', [$newLearnt->id])->set('learnSelected', true)->set('bulkCategory', $outings->id)->call('categoriseSelected')->assertNotFound();
        $this->register($this->alice)->set('entering', '1')
            ->set('entry', ['type' => 'expense', 'on' => '2026-02-03', 'account' => $this->courant->id, 'to' => '', 'amount' => '12,00', 'label' => 'ATELIER QUARTZ', 'category' => $outings->id])
            ->call('add')->assertNotFound();
        $group = 'g'.substr(hash('sha256', '-1|ATELIER QUARTZ'), 0, 20);
        $queue->set("picked.{$group}", $outings->id)->call('classify', 'ATELIER QUARTZ', -1)->assertHasErrors("group.{$group}")
            ->assertSee('Choisissez la catégorie à donner à ces opérations.');

        // Nor do the rules of the model let it through.
        $this->actingAs($this->alice);
        $this->assertFalse($newLearnt->mayTake($outings));
        try {
            Transaction::choose([$newLearnt], $outings);
            $this->fail('An archived category was given to a line.');
        } catch (DomainException) {
            // Refused, as expected.
        }

        $this->assertSame($lines, DB::table('transactions')->count());
        $this->assertSame([[null, null, -300], [null, null, -200]], $this->stored($newLearnt, $newKnown));
    }
}
