<?php

namespace Tests\Feature\Categories;

use App\Categories\Categorizer;
use App\Categories\Nomenclature;
use App\Enums\CategoryKind;
use App\Enums\TransactionKind;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Categories and the category of a line (docs/FINANCE.md R-17, R-18): who sees which category, which
 * line may take which, and what a line gets without anybody choosing. Synthetic data only.
 */
class CategorizationTest extends TestCase
{
    use RefreshDatabase;

    private Household $household;

    private User $alice;

    private User $bob;

    /** Of another household. */
    private User $carol;

    private Account $alicePrivate;

    private Account $aliceOther;

    private Account $bobPrivate;

    private Account $joint;

    private Account $carolPrivate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create();
        $this->bob = User::factory()->inHousehold($this->household)->create();
        $this->carol = User::factory()->inHousehold(Household::factory()->create())->create();
        $this->alicePrivate = Account::factory()->ownedBy($this->alice)->create();
        $this->aliceOther = Account::factory()->ownedBy($this->alice)->create();
        $this->bobPrivate = Account::factory()->ownedBy($this->bob)->create();
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->create();
        $this->carolPrivate = Account::factory()->ownedBy($this->carol)->create();
        $this->actingAs($this->alice);
    }

    /** The common category of a household — the one of these tests by default — that came from this entry of the nomenclature. */
    private function common(string $code, ?Household $household = null): Category
    {
        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->where('household_id', ($household ?? $this->household)->id)->where('code', $code)->sole();
    }

    private function privateCategory(User $owner, string $name, CategoryKind $kind = CategoryKind::Expense, ?Category $parent = null): Category
    {
        $category = new Category(['name' => $name]);
        $category->user_id = $owner->id;
        $category->kind = $kind;
        $category->parent_id = $parent?->id;
        $category->save();

        return $category;
    }

    private function line(Account $account, string $label, int $cents = -1000): Transaction
    {
        return Transaction::factory()->on($account)->create(['label' => $label, 'amount_cents' => $cents]);
    }

    /**
     * @return array{0: ?string, 1: ?string} the code — or the name — of the category of the line as stored, and its source
     */
    private function stored(Transaction $line): array
    {
        $row = DB::table('transactions')->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->where('transactions.id', $line->id)->first(['categories.code', 'categories.name', 'transactions.category_source']);

        return [$row->code ?? $row->name, $row->category_source];
    }

    private function refusal(callable $attempt): ?string
    {
        try {
            $attempt();
        } catch (DomainException $refusal) {
            return $refusal::class;
        }

        return null;
    }

    public function test_a_household_and_a_person_without_household_receive_the_initial_categories(): void
    {
        $entries = Nomenclature::entries();
        $all = fn () => Category::withoutGlobalScope(VisibleToCurrentUser::class);

        // The household: every entry, common, none private; its members have nothing of their own.
        $this->assertSame(count($entries), $all()->where('household_id', $this->household->id)->count());
        $this->assertSame(0, $all()->whereIn('user_id', [$this->alice->id, $this->bob->id])->count());
        // 11 categories of expenses and 5 of income at the first level, as the nomenclature says.
        $this->assertSame(
            ['expense' => 11, 'income' => 5],
            $all()->where('household_id', $this->household->id)->whereNull('parent_id')->get()->countBy(fn (Category $category) => $category->kind->value)->sortKeys()->all(),
        );
        $groceries = $this->common('food.groceries');
        $this->assertSame(['Alimentation › Courses', CategoryKind::Expense, $this->common('food')->id], [$groceries->path(), $groceries->kind, $groceries->parent_id]);

        // A person without household: the same entries, private.
        $dave = User::factory()->create();
        $this->assertSame(count($entries), $all()->where('user_id', $dave->id)->count());
        // Given twice, they are there once; and what a household renamed keeps its name.
        $groceries->update(['name' => 'Courses alimentaires']);
        Category::seedFor($this->household);
        Category::seedFor($dave);
        $this->assertSame(2 * count($entries), $all()->whereIn('household_id', [$this->household->id])->orWhere('user_id', $dave->id)->count());
        $this->assertSame('Courses alimentaires', $this->common('food.groceries')->name);
    }

    public function test_a_category_is_seen_by_its_household_or_by_its_owner_only(): void
    {
        $secret = $this->privateCategory($this->alice, 'Projet secret');
        $common = $this->common('food');
        $elsewhere = $this->common('food', $this->carol->household);

        // Alice: the common categories of her household and her own private one.
        $this->assertSame(count(Nomenclature::entries()) + 1, Category::query()->count());
        $this->assertNotNull(Category::query()->find($secret->id));
        $this->assertNull(Category::query()->find($elsewhere->id));

        // Bob, of the same household: the common ones, not what Alice keeps private.
        $this->actingAs($this->bob);
        $this->assertSame(count(Nomenclature::entries()), Category::query()->count());
        $this->assertNotNull(Category::query()->find($common->id));
        $this->assertNull(Category::query()->find($secret->id));
        $this->assertSame(0, Category::query()->where('name', 'Projet secret')->count());

        // Carol, of another household: neither.
        $this->actingAs($this->carol);
        $this->assertNull(Category::query()->find($common->id));
        $this->assertNull(Category::query()->find($secret->id));
        $this->assertSame([$this->carol->household_id], Category::query()->distinct()->pluck('household_id')->all());

        // Nobody signed in: nothing.
        Auth::logout();
        $this->assertSame(0, Category::query()->count());
    }

    public function test_two_levels_one_kind_and_a_category_keeps_its_place(): void
    {
        $food = $this->common('food');
        $groceries = $this->common('food.groceries');
        $salary = $this->common('work');
        $new = function (array $attributes) {
            $category = new Category(['name' => $attributes['name'] ?? 'Essai']);
            $category->forceFill($attributes + ['kind' => CategoryKind::Expense, 'household_id' => $this->household->id]);
            $category->save();

            return $category;
        };

        $sub = $new(['parent_id' => $food->id, 'name' => 'Marché']);
        $this->assertSame('Alimentation › Marché', $sub->fresh()->path());
        // Not under a sub-category, not under a category of the other kind, not without a name.
        $this->assertSame(DomainException::class, $this->refusal(fn () => $new(['parent_id' => $groceries->id])));
        $this->assertSame(DomainException::class, $this->refusal(fn () => $new(['parent_id' => $salary->id])));
        $this->assertSame(DomainException::class, $this->refusal(fn () => $new(['name' => '  '])));

        // A private sub-category under a common category of one's household: yes. Under a category of
        // another household, or a common one under a private one: no.
        $mine = $this->privateCategory($this->alice, 'Thé', parent: $food);
        $this->assertSame('Alimentation › Thé', $mine->fresh()->path());
        $this->assertSame(DomainException::class, $this->refusal(fn () => $this->privateCategory($this->alice, 'Thé', parent: $this->common('food', $this->carol->household))));
        $private = $this->privateCategory($this->alice, 'Privée');
        $this->assertSame(DomainException::class, $this->refusal(fn () => $new(['parent_id' => $private->id])));

        // Its kind, its owner and its place never change; it is archived, never erased.
        foreach (['kind' => CategoryKind::Income, 'household_id' => $this->carol->household_id, 'parent_id' => $this->common('housing')->id] as $attribute => $value) {
            $this->assertSame(DomainException::class, $this->refusal(fn () => $sub->fresh()->forceFill([$attribute => $value])->save()), $attribute);
        }
        $this->assertSame(DomainException::class, $this->refusal(fn () => $sub->delete()));
        $sub->update(['name' => 'Marché du dimanche']);
        $this->assertSame('Marché du dimanche', $sub->fresh()->name);
    }

    public function test_a_line_takes_only_a_category_that_everyone_who_sees_its_account_sees(): void
    {
        $common = $this->common('food.groceries');
        $mine = $this->privateCategory($this->alice, 'Projet secret');
        $bobs = $this->privateCategory($this->bob, 'À Bob');
        $onJoint = $this->line($this->joint, 'Librairie Exemple');
        $onPrivate = $this->line($this->alicePrivate, 'Librairie Exemple');

        // On the joint account: a common category of its household, nothing private.
        $onJoint->categorise($common);
        $this->assertSame(['food.groceries', 'manual'], $this->stored($onJoint));
        $this->assertSame(DomainException::class, $this->refusal(fn () => $onJoint->categorise($mine)));
        // On a private account: the common ones and those of its owner; not those of anybody else.
        $onPrivate->categorise($mine);
        $this->assertSame(['Projet secret', 'manual'], $this->stored($onPrivate));
        $onPrivate->categorise($common);
        $this->assertSame(DomainException::class, $this->refusal(fn () => $onPrivate->categorise($bobs)));
        $this->assertSame(DomainException::class, $this->refusal(fn () => $onPrivate->categorise($this->common('food.groceries', $this->carol->household))));
        // An archived category is no longer a choice; the lines that carry it keep it.
        $common->forceFill(['archived_at' => now()])->save();
        $this->assertSame(DomainException::class, $this->refusal(fn () => $this->line($this->joint, 'Autre')->categorise($common->fresh())));
        $this->assertSame(['food.groceries', 'manual'], $this->stored($onJoint));
        $this->assertSame(['food.groceries', 'manual'], $this->stored($onPrivate));

        // An adjustment has no category.
        $adjustment = new Transaction(['amount_cents' => 500, 'booked_on' => '2026-02-01', 'label' => 'Ajustement']);
        $adjustment->account_id = $this->alicePrivate->id;
        $adjustment->kind = TransactionKind::Adjustment;
        $adjustment->save();
        $this->assertSame([null, null], $this->stored($adjustment));
        $this->assertSame(DomainException::class, $this->refusal(fn () => $adjustment->categorise($this->common('misc.other'))));

        // For Bob, the line Alice put in her private category has none: he does not see that category.
        $this->actingAs($this->alice);
        $onPrivate->categorise($mine);
        $this->assertSame('Projet secret', Transaction::query()->with('category')->find($onPrivate->id)->category->name);
        $this->assertSame(1, Category::query()->where('name', 'Projet secret')->count());
        $this->actingAs($this->bob);
        $this->assertNull(Transaction::query()->find($onPrivate->id), 'The line is on a private account of Alice.');
    }

    public function test_a_new_line_follows_the_dictionary_then_unanimous_choices(): void
    {
        // The dictionary: one word, one entry of the nomenclature. A word of income names nothing for money going out.
        $this->assertSame(['food.groceries', 'dictionary'], $this->stored($this->line($this->alicePrivate, 'CARTE 02/02/26 CARREFOUR CITY CB*1234')));
        $this->assertSame(['work.salary', 'dictionary'], $this->stored($this->line($this->alicePrivate, 'VIR SEPA SALAIRE EXEMPLE SA', 250000)));
        $this->assertSame([null, null], $this->stored($this->line($this->alicePrivate, 'VIR SEPA SALAIRE EXEMPLE SA', -250000)));
        $this->assertSame([null, null], $this->stored($this->line($this->alicePrivate, 'CARTE 02/02/26 LIBRAIRIE EXEMPLE')));
        // The dictionary never decides that money coming in is a refund: the word of an expense names nothing for it.
        $this->assertSame([null, null], $this->stored($this->line($this->alicePrivate, 'AVOIR 05/02/26 CARREFOUR CITY CB*1234', 1500)));
        $this->assertSame([null, null], $this->stored($this->line($this->alicePrivate, 'VIR SEPA LOYER RECU M EXEMPLE', 70000)));

        // A choice made by hand: the other lines of that label nobody chose follow, and so do new ones.
        $first = $this->line($this->alicePrivate, 'CARTE 03/02/26 LIBRAIRIE EXEMPLE CB*1234');
        $second = $this->line($this->alicePrivate, 'CARTE 09/02/26 LIBRAIRIE EXEMPLE CB*1234');
        $books = $this->common('leisure.outings');
        $this->assertSame(2, $first->categorise($books), 'The line of the 2nd and the line of the 9th followed.');
        $this->assertSame(['leisure.outings', 'manual'], $this->stored($first));
        $this->assertSame(['leisure.outings', 'learned'], $this->stored($second));
        $this->assertSame(['leisure.outings', 'learned'], $this->stored($this->line($this->alicePrivate, 'CARTE 12/02/26 LIBRAIRIE EXEMPLE')));
        // Money coming back from that shop has the same label key, but goes the other way: nothing decides
        // alone that it is a refund. Once a person says so, the next ones follow.
        $refund = $this->line($this->alicePrivate, 'AVOIR 13/02/26 LIBRAIRIE EXEMPLE CB*1234', 1500);
        $this->assertSame([null, null], $this->stored($refund));
        $this->assertSame(0, $refund->categorise($books), 'No purchase follows a choice made for a refund.');
        $nextRefund = $this->line($this->alicePrivate, 'AVOIR 20/02/26 LIBRAIRIE EXEMPLE', 800);
        $this->assertSame(['leisure.outings', 'learned'], $this->stored($nextRefund));
        $this->assertSame(1, $refund->categorise(null));
        $this->assertSame([[null, null], [null, null]], [$this->stored($refund), $this->stored($nextRefund)]);
        // The same for a person one pays and is paid by: what was received tells nothing of what is sent.
        $this->line($this->alicePrivate, 'VIR SEPA RECU DE ZDUPONT', 50000)->categorise($this->common('other-income'));
        $this->assertSame([null, null], $this->stored($this->line($this->alicePrivate, 'VIR SEPA EMIS VERS ZDUPONT', -30000)));
        $this->assertSame(['other-income', 'learned'], $this->stored($this->line($this->alicePrivate, 'VIR SEPA RECU DE ZDUPONT', 2500)));
        // A line of zero goes neither way: it follows nothing.
        $this->assertSame([null, null], $this->stored($this->line($this->alicePrivate, 'VIR SEPA RECU DE ZDUPONT', 0)));

        // A second choice that says otherwise: nothing is sure any more, the lines nobody chose have no category.
        $second->categorise($this->common('shopping.gifts'));
        $this->assertSame(['shopping.gifts', 'manual'], $this->stored($second));
        $this->assertSame(['leisure.outings', 'manual'], $this->stored($first), 'A choice made by hand is never replaced.');
        $third = $this->line($this->alicePrivate, 'CARTE 14/02/26 LIBRAIRIE EXEMPLE');
        $this->assertSame([null, null], $this->stored($third));
        // The dictionary does not decide between two choices either.
        $shop = $this->line($this->alicePrivate, 'CARTE 02/02/26 CARREFOUR MARKET');
        $other = $this->line($this->alicePrivate, 'CARTE 03/02/26 CARREFOUR MARKET');
        $shop->categorise($this->common('food.restaurants'));
        $other->categorise($this->common('shopping.gifts'));
        $this->assertSame([null, null], $this->stored($this->line($this->alicePrivate, 'CARTE 04/02/26 CARREFOUR MARKET')));

        // The choices agree again: the lines follow again.
        $second->categorise($books);
        $this->assertSame(['leisure.outings', 'learned'], $this->stored($third));
        // Giving a choice back to the rules: the line is categorised like any other.
        $first->categorise(null);
        $this->assertSame(['leisure.outings', 'learned'], $this->stored($first));
        $second->categorise(null);
        $this->assertSame([[null, null], [null, null]], [$this->stored($first), $this->stored($second)], 'No choice is left for that label.');
    }

    public function test_what_is_chosen_on_a_private_account_teaches_nobody_else(): void
    {
        $books = $this->common('leisure.outings');
        $gifts = $this->common('shopping.gifts');

        // Alice chooses on her private account: her other private account follows, not the joint account, not Bob.
        $this->line($this->alicePrivate, 'LIBRAIRIE EXEMPLE')->categorise($books);
        $this->assertSame(['leisure.outings', 'learned'], $this->stored($this->line($this->aliceOther, 'LIBRAIRIE EXEMPLE')));
        $this->assertSame([null, null], $this->stored($this->line($this->joint, 'LIBRAIRIE EXEMPLE')));
        $this->actingAs($this->bob);
        $bobsLine = $this->line($this->bobPrivate, 'LIBRAIRIE EXEMPLE');
        $this->assertSame([null, null], $this->stored($bobsLine));

        // Bob chooses on the joint account: the joint account follows, and the private accounts of its members
        // — each for the lines they see: Bob's own at once, those of Alice when she next acts.
        $alices = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('account_id', $this->alicePrivate->id)->sole();
        $this->actingAs($this->alice);
        $fleuriste = $this->line($this->alicePrivate, 'FLEURISTE EXEMPLE');
        $this->actingAs($this->bob);
        $bobsFlowers = $this->line($this->bobPrivate, 'FLEURISTE EXEMPLE');
        $this->line($this->joint, 'FLEURISTE EXEMPLE')->categorise($gifts);
        $this->assertSame(['shopping.gifts', 'learned'], $this->stored($this->line($this->joint, 'FLEURISTE EXEMPLE')));
        $this->assertSame(['shopping.gifts', 'learned'], $this->stored($bobsFlowers));
        $this->assertSame([null, null], $this->stored($fleuriste), 'Bob writes nothing in the register of Alice.');
        $this->assertSame(['leisure.outings', 'manual'], $this->stored($alices));
        $this->actingAs($this->alice);
        $this->assertSame(1, Categorizer::recompute());
        $this->assertSame(['shopping.gifts', 'learned'], $this->stored($fleuriste));

        // Another household learns nothing from this one.
        $this->actingAs($this->carol);
        $this->assertSame([null, null], $this->stored($this->line($this->carolPrivate, 'FLEURISTE EXEMPLE')));
        $this->assertSame(0, Categorizer::recompute());

        // A private choice and a joint choice that differ: the private account of Alice has two answers,
        // the joint account one.
        $this->actingAs($this->alice);
        $this->line($this->alicePrivate, 'FLEURISTE EXEMPLE')->categorise($books);
        $this->assertSame([null, null], $this->stored($this->line($this->alicePrivate, 'FLEURISTE EXEMPLE')));
        $this->assertSame(['shopping.gifts', 'learned'], $this->stored($this->line($this->joint, 'FLEURISTE EXEMPLE')));
        // And a private category chosen for a private line goes nowhere else.
        $secret = $this->privateCategory($this->alice, 'Projet secret');
        $this->line($this->alicePrivate, 'ARTISAN EXEMPLE')->categorise($secret);
        $this->assertSame(['Projet secret', 'learned'], $this->stored($this->line($this->aliceOther, 'ARTISAN EXEMPLE')));
        $this->assertSame([null, null], $this->stored($this->line($this->joint, 'ARTISAN EXEMPLE')));
    }

    public function test_every_change_of_category_leaves_a_version(): void
    {
        $first = $this->line($this->alicePrivate, 'LIBRAIRIE EXEMPLE');
        $second = $this->line($this->alicePrivate, 'LIBRAIRIE EXEMPLE');
        $books = $this->common('leisure.outings');
        $first->categorise($books);
        $first->fresh()->forceFill(['fixed_charge' => true])->save();

        $history = fn (Transaction $line) => DB::table('transaction_versions')->where('transaction_id', $line->id)->orderBy('id')
            ->get()->map(fn (object $version) => [$version->action, $version->user_id, $version->category_id, $version->category_source, $version->fixed_charge])->all();
        // The mark of fixed charge is what a person said: nothing (null) until somebody says yes or no.
        $this->assertSame([
            ['created', $this->alice->id, null, null, null],
            ['updated', $this->alice->id, $books->id, 'manual', null],
            ['updated', $this->alice->id, $books->id, 'manual', true],
        ], $history($first));
        // The line that followed has its version too, by the person whose choice it follows.
        $this->assertSame([
            ['created', $this->alice->id, null, null, null],
            ['updated', $this->alice->id, $books->id, 'learned', null],
        ], $history($second));
        // A line created with a category has it in its first version.
        $shop = $this->line($this->alicePrivate, 'CARREFOUR CITY');
        $this->assertSame([['created', $this->alice->id, $this->common('food.groceries')->id, 'dictionary', null]], $history($shop));
    }

    public function test_a_choice_made_on_a_private_account_writes_nothing_on_a_joint_account(): void
    {
        // On the joint account, a line follows a choice of Bob; he then removes the line he had chosen for.
        // What followed keeps its category, and now follows nothing.
        $this->actingAs($this->bob);
        $chosen = $this->line($this->joint, 'CARTE 03/02/26 LIBRAIRIE EXEMPLE');
        $followed = $this->line($this->joint, 'CARTE 09/02/26 LIBRAIRIE EXEMPLE');
        $chosen->categorise($this->common('leisure.outings'));
        $chosen->delete();
        $this->assertSame(['leisure.outings', 'learned'], $this->stored($followed));
        $bobsOwn = $this->line($this->bobPrivate, 'CARTE 10/02/26 LIBRAIRIE EXEMPLE');
        $versions = fn (Transaction $line) => DB::table('transaction_versions')->where('transaction_id', $line->id)->orderBy('id')->pluck('user_id')->all();
        $before = [$versions($followed), $versions($bobsOwn)];

        // Alice chooses, on her private account, a private category for the same shop: her other private
        // account follows; the joint account is not looked at — no category moves there, and no version
        // tells Bob that she chose something somewhere.
        $this->actingAs($this->alice);
        $elsewhere = $this->line($this->aliceOther, 'CARTE 12/02/26 LIBRAIRIE EXEMPLE');
        $this->assertSame(1, $this->line($this->alicePrivate, 'CARTE 11/02/26 LIBRAIRIE EXEMPLE')->categorise($this->privateCategory($this->alice, 'Projet secret')));
        $this->assertSame(['Projet secret', 'learned'], $this->stored($elsewhere));
        $this->assertSame(['leisure.outings', 'learned'], $this->stored($followed));
        $this->assertSame($before, [$versions($followed), $versions($bobsOwn)]);
        $this->assertSame(0, DB::table('transaction_versions')->where('user_id', $this->alice->id)
            ->whereIn('transaction_id', DB::table('transactions')->whereIn('account_id', [$this->joint->id, $this->bobPrivate->id])->select('id'))->count());

        // The same holds when she gives a choice back to the rules, and for several lines at once.
        $this->assertSame(1, Transaction::query()->where('label', 'CARTE 11/02/26 LIBRAIRIE EXEMPLE')->sole()->categorise(null));
        Transaction::choose([$this->line($this->alicePrivate, 'CARTE 13/02/26 LIBRAIRIE EXEMPLE'), $this->line($this->aliceOther, 'CARTE 14/02/26 PAPETERIE EXEMPLE')], $this->common('shopping.gifts'));
        $this->assertSame(['leisure.outings', 'learned'], $this->stored($followed));
        $this->assertSame($before, [$versions($followed), $versions($bobsOwn)]);

        // A choice made on the joint account does reach it — the stale line follows the new choice — and
        // her own private lines; never the private lines of Bob.
        $this->line($this->joint, 'CARTE 15/02/26 LIBRAIRIE EXEMPLE')->categorise($this->common('shopping.gifts'));
        $this->assertSame(['shopping.gifts', 'learned'], $this->stored($followed));
        $this->assertSame($before[1], $versions($bobsOwn));
        // Asked for by her, the rules run on every account she sees, the joint one included: that tells nothing private.
        $this->actingAs($this->bob);
        $this->line($this->joint, 'CARTE 16/02/26 CARREFOUR CITY');
        DB::table('transactions')->where('label', 'CARTE 16/02/26 CARREFOUR CITY')->update(['category_id' => null, 'category_source' => null]);
        $this->actingAs($this->alice);
        $this->assertGreaterThanOrEqual(1, Categorizer::recompute());
        $this->assertSame(['food.groceries', 'dictionary'], $this->stored(Transaction::query()->where('label', 'CARTE 16/02/26 CARREFOUR CITY')->sole()));
    }

    public function test_archiving_a_category_takes_it_away_from_no_line(): void
    {
        $shop = $this->line($this->alicePrivate, 'CARTE 02/02/26 CARREFOUR CITY', -4100);
        $chosen = $this->line($this->alicePrivate, 'CARTE 03/02/26 LIBRAIRIE EXEMPLE', -2500);
        $followed = $this->line($this->alicePrivate, 'CARTE 09/02/26 LIBRAIRIE EXEMPLE', -1500);
        $chosen->categorise($this->common('leisure.outings'));
        $state = fn () => [$this->stored($shop), $this->stored($chosen), $this->stored($followed)];
        $this->assertSame([['food.groceries', 'dictionary'], ['leisure.outings', 'manual'], ['leisure.outings', 'learned']], $state());
        $sums = fn () => collect(Analysis::byCategory(Period::month(2026, 2))['expense'])->mapWithKeys(fn (array $row) => [$row['category']?->name ?? '—' => $row['total']])->all();
        $this->assertSame(['Alimentation' => -4100, 'Loisirs et vacances' => -4000], $sums());

        // Both categories are archived; the rules run again, on request and after another choice of the same label.
        foreach (['food.groceries', 'leisure.outings'] as $code) {
            $this->common($code)->forceFill(['archived_at' => now()])->save();
        }
        $this->assertSame(0, Categorizer::recompute());
        $this->assertSame([['food.groceries', 'dictionary'], ['leisure.outings', 'manual'], ['leisure.outings', 'learned']], $state());
        $this->assertSame(['Alimentation' => -4100, 'Loisirs et vacances' => -4000], $sums());

        // What is archived is no longer given: new lines of the same labels stay without category.
        $newShop = $this->line($this->alicePrivate, 'CARTE 20/02/26 CARREFOUR CITY', -100);
        $newBooks = $this->line($this->alicePrivate, 'CARTE 21/02/26 LIBRAIRIE EXEMPLE', -100);
        $this->assertSame([[null, null], [null, null]], [$this->stored($newShop), $this->stored($newBooks)]);
        $this->assertSame(0, Categorizer::recompute());
        $this->assertSame([['food.groceries', 'dictionary'], ['leisure.outings', 'manual'], ['leisure.outings', 'learned']], $state());

        // Another choice by hand for the same label, in a category in service: two answers now, and the
        // lines that followed keep the archived category rather than lose it.
        $newBooks->categorise($this->common('shopping.gifts'));
        $this->assertSame(['leisure.outings', 'learned'], $this->stored($followed));
        // Once every choice names the category in service, what followed follows it.
        $chosen->refresh()->categorise($this->common('shopping.gifts'));
        $this->assertSame(['shopping.gifts', 'learned'], $this->stored($followed));

        // Brought back, a category is given again.
        $this->common('food.groceries')->forceFill(['archived_at' => null])->save();
        $this->assertSame(1, Categorizer::recompute());
        $this->assertSame(['food.groceries', 'dictionary'], $this->stored($newShop));
    }

    public function test_the_lines_of_a_confirmed_transfer_have_no_category_that_counts(): void
    {
        // Entered as a transfer under a label the dictionary knows: neither line is an expense of housing.
        Transfer::between($this->alicePrivate, $this->aliceOther, 50000, CarbonImmutable::parse('2026-02-05'), 'Loyer du garage');
        $leg = Transaction::query()->where('account_id', $this->alicePrivate->id)->where('amount_cents', -50000)->sole();
        $rent = $this->line($this->alicePrivate, 'PRLV LOYER EXEMPLE', -70000);

        $this->assertSame(['housing.rent', 'dictionary'], $this->stored($rent));
        $this->assertFalse($leg->mayTake($this->common('housing.rent')));
        $this->assertSame(DomainException::class, $this->refusal(fn () => $leg->categorise($this->common('food.groceries'))));
        $housing = collect(Analysis::byCategory(Period::month(2026, 2))['expense'])->sole();
        $this->assertSame(['Logement', -70000, 1], [$housing['category']->name, $housing['total'], $housing['count']]);
        $this->assertSame([0, -70000, 0], [Analysis::totals(Period::month(2026, 2))['uncategorised'], Analysis::totals(Period::month(2026, 2))['expense'], Analysis::totals(Period::month(2026, 2))['funds_out']]);

        // The rules leave these lines alone, whatever they held before the transfer.
        $versions = DB::table('transaction_versions')->count();
        DB::table('transactions')->where('id', $leg->id)->update(['category_id' => null, 'category_source' => null]);
        $this->assertSame(0, Categorizer::recompute());
        $this->assertSame([null, null], $this->stored($leg));
        $this->assertSame($versions, DB::table('transaction_versions')->count());
    }
}
