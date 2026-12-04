<?php

namespace Tests\Feature\Households;

use App\Categories\Categorizer;
use App\Enums\AlertState;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Health\Coverage;
use App\Models\Account;
use App\Models\Alert;
use App\Models\Category;
use App\Models\Household;
use App\Models\Reimbursement;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use App\Recurring\Detector;
use Illuminate\Support\Facades\DB;

/**
 * AD-024 (A4), R-17: the private lines of a person who changes household named common categories
 * of the household left, which that person no longer sees. They name from now on the same entry of
 * the initial nomenclature where the person is, or a private copy of what has no such entry — and
 * nothing of it shows to anybody else.
 */
class CategoryCarryOverTest extends HouseholdCase
{
    /** A sub-category a person keeps for themselves, under a category they see. */
    private function privateSub(User $owner, string $name, Category $parent): Category
    {
        $id = (new Category)->newUniqueId();
        DB::table('categories')->insert([
            'id' => $id, 'user_id' => $owner->id, 'parent_id' => $parent->id, 'kind' => 'expense', 'name' => $name,
            'created_at' => '2026-01-03 10:00:00', 'updated_at' => '2026-01-03 10:00:00',
        ]);

        return Category::withoutGlobalScope(VisibleToCurrentUser::class)->findOrFail($id);
    }

    /**
     * Category and where it came from, for each line as the database holds it.
     *
     * @param  list<Transaction>  $lines
     * @return list<array{0: ?string, 1: ?string}>
     */
    private function categories(array $lines): array
    {
        return array_map(function (Transaction $line) {
            $row = DB::table('transactions')->where('id', $line->id)->sole();

            return [$row->category_id, $row->category_source];
        }, $lines);
    }

    /**
     * The rows of a table, without the category they name.
     *
     * @return list<array<string, mixed>>
     */
    private function withoutCategory(string $table, callable $only): array
    {
        return array_map(fn (array $row) => array_diff_key($row, ['category_id' => true]), $this->rows($table, $only));
    }

    /**
     * What a person keeps for themselves outside the initial nomenclature: name => category it is under, day it left service.
     *
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    private function madeFor(User $user): array
    {
        return DB::table('categories')->where('user_id', $user->id)->whereNull('code')->orderBy('name')->get()
            ->mapWithKeys(fn (object $category) => [$category->name => [$category->parent_id, $category->archived_at]])->all();
    }

    /**
     * What a person reads of one of their health expenses: paid, refunded, left to pay.
     *
     * @return array{0: int, 1: int, 2: int}|null nothing when it is no health expense for them
     */
    private function health(User $reader, Transaction $expense): ?array
    {
        $this->signIn($reader);
        $row = collect(Coverage::of(Period::year(2026))['rows'])->first(fn (array $row) => $row['line']->id === $expense->id);

        return $row === null ? null : [$row['paid'], $row['refunded'], $row['remaining']];
    }

    /**
     * What a person reads of 2026 over a perimeter — everything they see, unless accounts are given:
     * the totals, then expenses and income by category, each with its sum, its number of lines, and
     * the same for what is under it.
     *
     * @param  list<Account>|null  $accounts
     * @return array{totals: array<string, ?int>, expense: list<array<int, mixed>>, income: list<array<int, mixed>>}
     */
    private function analysis(User $reader, ?array $accounts = null): array
    {
        $this->signIn($reader);
        $byCategory = Analysis::byCategory(Period::year(2026), $accounts);
        $named = fn (array $rows): array => array_map(fn (array $row) => [$row['category']?->name, $row['total'], $row['count']], $rows);
        $tree = fn (string $kind): array => array_map(fn (array $row) => [...$named([$row])[0], $named($row['subs'])], $byCategory[$kind]);

        return ['totals' => Analysis::totals(Period::year(2026), $accounts), 'expense' => $tree('expense'), 'income' => $tree('income')];
    }

    /**
     * The balance today of each account a person sees, by name.
     *
     * @return array<string, ?int>
     */
    private function balances(User $reader): array
    {
        $this->signIn($reader);
        $balances = Account::query()->get()->mapWithKeys(fn (Account $account) => [$account->name => $account->balanceOn()])->all();
        ksort($balances);

        return $balances;
    }

    public function test_private_lines_name_the_same_entries_of_the_nomenclature_in_the_household_joined(): void
    {
        // Chosen by hand; learned from that choice; named by the dictionary; chosen, then removed; income.
        $chosen = $this->line($this->bob, $this->bobCourant, '2026-05-03', -4200, 'CARTE ZORGLUB', $this->common('leisure.outings'));
        $learned = $this->line($this->bob, $this->bobCourant, '2026-05-10', -1800, 'CARTE ZORGLUB');
        $named = $this->line($this->bob, $this->bobLivret, '2026-05-12', -5600, 'CARTE MONOPRIX');
        $removed = $this->line($this->bob, $this->bobCourant, '2026-05-14', -900, 'CARTE CHEZ LULU', $this->common('food.restaurants'));
        $removed->delete();
        $income = $this->line($this->bob, $this->bobCourant, '2026-05-28', 210000, 'VIR SALAIRE MAI');
        // On the joint account, and on Alice's own: nothing of his alone.
        $shared = $this->line($this->bob, $this->joint, '2026-05-04', -3000, 'CARTE ZORGLUB', $this->common('leisure.outings'));
        $hers = $this->line($this->alice, $this->aliceCourant, '2026-05-06', -2500, 'CARTE MONOPRIX');
        $his = [$chosen, $learned, $named, $removed, $income];
        $this->assertSame([
            [$this->common('leisure.outings')->id, 'manual'], [$this->common('leisure.outings')->id, 'learned'], [$this->common('food.groceries')->id, 'dictionary'],
            [$this->common('food.restaurants')->id, 'manual'], [$this->common('work.salary')->id, 'dictionary'],
        ], $this->categories($his));

        $private = [$this->bobCourant->id, $this->bobLivret->id];
        $ofBob = fn ($rows) => $rows->whereIn('account_id', $private);
        $others = fn ($rows) => $rows->whereNotIn('account_id', $private);
        $lines = $this->withoutCategory('transactions', $ofBob);
        $versions = $this->withoutCategory('transaction_versions', $ofBob);
        $history = fn (Transaction $line): array => DB::table('transaction_versions')->where('transaction_id', $line->id)->orderBy('id')->pluck('category_id')->all();
        $this->assertSame([null, $this->common('leisure.outings')->id], $history($chosen));
        $untouched = fn (): array => [$this->rows('categories'), $this->rows('transactions', $others), $this->rows('transaction_versions', $others)];
        $before = $untouched();

        $this->travel(5)->minutes();
        $this->move($this->bob, $this->durand)->assertHasNoErrors();

        // Each names the same entry among the common categories of the household joined, and came from where it came.
        $outings = $this->common('leisure.outings', $this->durand)->id;
        $this->assertSame([
            [$outings, 'manual'], [$outings, 'learned'], [$this->common('food.groceries', $this->durand)->id, 'dictionary'],
            [$this->common('food.restaurants', $this->durand)->id, 'manual'], [$this->common('work.salary', $this->durand)->id, 'dictionary'],
        ], $this->categories($his));
        // Nothing else of these lines moved — not the day they last changed —, and their history has no version
        // more, no other author: what it said of the category, it says of the same entry.
        $this->assertSame($lines, $this->withoutCategory('transactions', $ofBob));
        $this->assertSame($versions, $this->withoutCategory('transaction_versions', $ofBob));
        $this->assertSame([null, $outings], $history($chosen));
        $this->assertSame([$this->common('food.groceries', $this->durand)->id], $history($named));
        $this->assertSame([null, $this->common('food.restaurants', $this->durand)->id, $this->common('food.restaurants', $this->durand)->id], $history($removed));
        // No category was written, made or copied anywhere, and no line of anybody else: the joint line Bob
        // had classified keeps the category of its household, and Alice's own line hers.
        $this->assertSame($before, $untouched());
        $this->assertSame(0, DB::table('categories')->where('user_id', $this->bob->id)->count());
        $this->assertSame([[$this->common('leisure.outings')->id, 'manual'], [$this->common('food.groceries')->id, 'dictionary']], $this->categories([$shared, $hers]));

        // Bob reads his lines classified as before, and what he chose by hand goes on teaching his own accounts…
        $this->signIn($this->bob);
        $this->assertSame('Loisirs et vacances › Sorties et culture', Transaction::query()->findOrFail($learned->id)->category?->path());
        $this->assertSame(0, Categorizer::recompute());
        $next = $this->line($this->bob, $this->bobLivret, '2026-06-02', -1000, 'CARTE ZORGLUB');
        $this->assertSame([[$outings, 'learned']], $this->categories([$next]));
        // …and those alone: nothing of it reaches the joint account of the household he joined.
        $theirs = $this->line($this->carol, $this->durandJoint, '2026-06-03', -1000, 'CARTE ZORGLUB');
        $this->assertSame([[null, null]], $this->categories([$theirs]));
    }

    public function test_a_person_left_without_household_finds_them_among_their_own_categories(): void
    {
        $chosen = $this->line($this->bob, $this->bobCourant, '2026-05-03', -4200, 'CARTE ZORGLUB', $this->common('leisure.outings'));
        $named = $this->line($this->bob, $this->bobLivret, '2026-05-12', -5600, 'CARTE MONOPRIX');
        // A health expense of his own, 80,00, of which 50,00 came back.
        $doctor = $this->line($this->bob, $this->bobCourant, '2026-04-08', -8000, 'CARTE CABINET LEROY', $this->common('health.care'));
        $refund = $this->line($this->bob, $this->bobLivret, '2026-04-22', 5000, 'VIR CPAM PARIS');
        $this->signIn($this->bob);
        Reimbursement::attach($doctor, $refund, 5000);
        $this->assertSame([8000, 5000, 3000], $this->health($this->bob, $doctor));
        $relations = $this->rows('reimbursements');
        $common = fn (): array => $this->rows('categories', fn ($category) => $category->whereNotNull('household_id'));
        $before = $common();

        $this->move($this->bob, null)->assertHasNoErrors();

        // The initial nomenclature, once, for him alone — 16 categories and 44 sub-categories — and nothing more.
        $this->assertSame(60, DB::table('categories')->where('user_id', $this->bob->id)->count());
        $this->assertSame([], $this->madeFor($this->bob));
        // The refund had taken the category of the expense it was set against (R-29): it follows it.
        $this->assertSame([
            [$this->own($this->bob, 'leisure.outings')->id, 'manual'], [$this->own($this->bob, 'food.groceries')->id, 'dictionary'],
            [$this->own($this->bob, 'health.care')->id, 'manual'], [$this->own($this->bob, 'health.care')->id, 'manual'],
        ], $this->categories([$chosen, $named, $doctor, $refund]));
        $this->assertSame($before, $common());
        // His health expense is one still, with what is left to pay of it; the relation between his two lines holds.
        $this->assertSame([8000, 5000, 3000], $this->health($this->bob, $doctor));
        $this->assertSame($relations, $this->rows('reimbursements'));
        $this->signIn($this->bob);
        $this->assertSame(0, Categorizer::recompute());

        // He joins another household: his own categories are still his, and his lines keep them.
        $lines = $this->rows('transactions');
        $versions = $this->rows('transaction_versions');
        $this->move($this->bob, $this->durand)->assertHasNoErrors();

        $this->assertSame($lines, $this->rows('transactions'));
        $this->assertSame($versions, $this->rows('transaction_versions'));
        $this->assertSame(60, DB::table('categories')->where('user_id', $this->bob->id)->count());
        $this->assertSame($before, $common());
        $this->assertSame([8000, 5000, 3000], $this->health($this->bob, $doctor));
    }

    public function test_what_a_household_made_for_itself_is_copied_for_the_person_alone(): void
    {
        // The Martin household made « Bricolage » and, under it, « Jardin »; « Ostéopathie » under Santé; a
        // category since archived; and one that nothing of Bob names. The Durand household has its own « Bricolage ».
        $diy = $this->custom($this->martin, 'Bricolage');
        $garden = $this->custom($this->martin, 'Jardin', $diy);
        $osteopathy = $this->custom($this->martin, 'Ostéopathie', $this->common('health'));
        $club = $this->custom($this->martin, 'Ancien club');
        $this->custom($this->martin, 'Inutilisée');
        $namesake = $this->custom($this->durand, 'Bricolage');
        // Bob keeps two sub-categories for himself: one under a category of the nomenclature, one under « Bricolage ».
        $bike = $this->privateSub($this->bob, 'Vélo', $this->common('transport'));
        $tools = $this->privateSub($this->bob, 'Outils', $diy);

        $plants = $this->line($this->bob, $this->bobCourant, '2026-05-02', -3500, 'CARTE PEPINIERE DU LAC', $garden);
        $session = $this->line($this->bob, $this->bobCourant, '2026-05-06', -6000, 'CARTE CABINET OSTEO', $osteopathy);
        $fee = $this->line($this->bob, $this->bobCourant, '2026-01-20', -1200, 'CARTE CLUB DES AMIS', $club);
        $tyre = $this->line($this->bob, $this->bobCourant, '2026-05-09', -4000, 'CARTE CYCLES DUPONT', $bike);
        $drill = $this->line($this->bob, $this->bobLivret, '2026-05-11', -2300, 'CARTE QUINCAILLERIE', $tools);
        DB::table('categories')->where('id', $club->id)->update(['archived_at' => '2026-02-01 09:00:00']);
        // 60,00 of osteopathy, of which 20,00 came back on his savings.
        $refund = $this->line($this->bob, $this->bobLivret, '2026-05-20', 2000, 'VIR REMBOURSEMENT OSTEO');
        $this->signIn($this->bob);
        Reimbursement::attach($session, $refund, 2000);
        $this->assertSame([6000, 2000, 4000], $this->health($this->bob, $session));
        $common = fn (): array => $this->rows('categories', fn ($category) => $category->whereNotNull('household_id'));
        $before = $common();

        $this->move($this->bob, $this->durand)->assertHasNoErrors();

        // One copy of each category his data names, and of « Bricolage » that two of them are under: his alone,
        // under the same entry where he is, in service or not as it was. Nothing of « Inutilisée ».
        $copy = fn (string $name): string => DB::table('categories')->where('user_id', $this->bob->id)->where('name', $name)->sole()->id;
        $this->assertSame([
            'Ancien club' => [null, '2026-02-01 09:00:00'],
            'Bricolage' => [null, null],
            'Jardin' => [$copy('Bricolage'), null],
            'Ostéopathie' => [$this->common('health', $this->durand)->id, null],
            'Outils' => [$copy('Bricolage'), null],
            'Vélo' => [$this->common('transport', $this->durand)->id, null],
        ], $this->madeFor($this->bob));
        $this->assertSame(6, DB::table('categories')->where('user_id', $this->bob->id)->count());
        $this->assertSame(['expense'], DB::table('categories')->where('user_id', $this->bob->id)->distinct()->pluck('kind')->all());
        // His two sub-categories are the rows they were; the four others are new ones.
        $this->assertSame([$bike->id, $tools->id], [$copy('Vélo'), $copy('Outils')]);
        $this->assertSame([], array_values(array_intersect([$diy->id, $garden->id, $osteopathy->id, $club->id], array_map($copy, ['Bricolage', 'Jardin', 'Ostéopathie', 'Ancien club']))));
        $this->assertSame([
            [$copy('Jardin'), 'manual'], [$copy('Ostéopathie'), 'manual'], [$copy('Ancien club'), 'manual'], [$bike->id, 'manual'], [$tools->id, 'manual'],
        ], $this->categories([$plants, $session, $fee, $tyre, $drill]));
        // Two categories that bear the same name are not one: the « Bricolage » of the household joined got nothing,
        // no category of either household was written, and none was made common.
        $this->assertSame($before, $common());
        $this->assertSame(0, DB::table('categories')->where('parent_id', $namesake->id)->count());
        $this->assertSame(0, DB::table('transactions')->where('category_id', $namesake->id)->count());
        // Osteopathy is a health expense still, 40,00 left to pay; and Bob reads his categories by their names.
        $this->assertSame([6000, 2000, 4000], $this->health($this->bob, $session));
        $this->signIn($this->bob);
        $paths = fn (): array => Transaction::query()->whereKey([$plants->id, $session->id, $fee->id, $tyre->id, $drill->id])->orderBy('booked_on')->get()
            ->map(fn (Transaction $line) => $line->category?->path())->all();
        $this->assertSame(['Ancien club', 'Bricolage › Jardin', 'Santé › Ostéopathie', 'Transports › Vélo', 'Bricolage › Outils'], $paths());

        // He then leaves for no household: his copies stay, and those that were under a common category go under his own.
        $this->move($this->bob, null)->assertHasNoErrors();

        $this->assertSame([
            'Ancien club' => [null, '2026-02-01 09:00:00'],
            'Bricolage' => [null, null],
            'Jardin' => [$copy('Bricolage'), null],
            'Ostéopathie' => [$this->own($this->bob, 'health')->id, null],
            'Outils' => [$copy('Bricolage'), null],
            'Vélo' => [$this->own($this->bob, 'transport')->id, null],
        ], $this->madeFor($this->bob));
        $this->assertSame(66, DB::table('categories')->where('user_id', $this->bob->id)->count());
        $this->assertSame($before, $common());
        $this->assertSame([6000, 2000, 4000], $this->health($this->bob, $session));
        $this->signIn($this->bob);
        $this->assertSame(['Ancien club', 'Bricolage › Jardin', 'Santé › Ostéopathie', 'Transports › Vélo', 'Bricolage › Outils'], $paths());
    }

    public function test_an_alert_a_person_answered_is_not_raised_again_under_another_category(): void
    {
        // Food on his own account: 300,00 in February, 320,00 in March, 280,00 in April — median 300,00 —, then 500,00 in May.
        $groceries = $this->common('food.groceries');
        foreach ([['2026-02-10', -30000, 'ZQAA'], ['2026-03-10', -25000, 'ZQAB'], ['2026-03-20', -7000, 'ZQAC'], ['2026-04-10', -28000, 'ZQAD'], ['2026-05-05', -50000, 'ZQAE']] as [$day, $cents, $label]) {
            $this->line($this->bob, $this->bobCourant, $day, $cents, $label, $groceries);
        }
        $this->signIn($this->bob);
        Detector::refreshVisible(all: true);
        $alert = Alert::query()->sole();
        $this->assertSame(['category_increase', $this->common('food')->id, -50000], [$alert->type->value, $alert->category_id, $alert->amount_cents]);
        $alert->decide(AlertState::Handled);
        $answered = $this->rows('alerts')[0];

        $this->travel(5)->minutes();
        $this->move($this->bob, $this->durand)->assertHasNoErrors();
        $this->signIn($this->bob);
        Detector::refreshVisible();

        // The same alert, answered as it was, about the same month of the same entry where he is.
        $food = $this->common('food', $this->durand)->id;
        $this->assertSame(
            [array_merge($answered, ['category_id' => $food, 'fingerprint' => 'category:'.$this->bobCourant->id.':'.$food.':2026-05'])],
            $this->rows('alerts'),
        );
        $this->assertSame($alert->id, Alert::query()->sole()->id);
        $this->assertSame('Alimentation', Alert::query()->sole()->category?->name);
    }

    /**
     * AD-025 (A2), LOT-08: how long a change of household takes tells the administrator who makes it
     * something of the private data it carries over, and must tell as little as can be. Categories
     * are carried over by one statement for each table, however many of them the data names, and
     * alerts are only walked for the categories that alerts name: what the database is asked does
     * not grow with the number of categories.
     */
    public function test_the_number_of_categories_named_does_not_change_how_much_the_database_is_asked(): void
    {
        $statements = null;
        DB::listen(function () use (&$statements): void {
            if ($statements !== null) {
                $statements++;
            }
        });
        // How many statements the request of the administrator runs, from the page to its answer.
        $asked = function (User $user, ?Household $to) use (&$statements): int {
            $statements = 0;
            $this->move($user, $to)->assertHasNoErrors();
            [$count, $statements] = [$statements, null];

            return $count;
        };

        // Bob has one line of his own, in one common category: he is moved to the Durand household, then back.
        $lines = [$this->line($this->bob, $this->bobCourant, '2026-05-03', -4200, 'Opa', $this->common('leisure.outings'))];
        $one = $asked($this->bob, $this->durand);
        $this->assertSame([[$this->common('leisure.outings', $this->durand)->id, 'manual']], $this->categories($lines));
        $this->move($this->bob, $this->martin)->assertHasNoErrors();

        // Four lines more, in four other categories — one on his other account, one an income —, and the same move.
        $lines[] = $this->line($this->bob, $this->bobCourant, '2026-05-04', -1500, 'Opb', $this->common('food.groceries'));
        $lines[] = $this->line($this->bob, $this->bobLivret, '2026-05-05', -2300, 'Opc', $this->common('food.restaurants'));
        $lines[] = $this->line($this->bob, $this->bobCourant, '2026-05-06', -6000, 'Opd', $this->common('health.care'));
        $lines[] = $this->line($this->bob, $this->bobCourant, '2026-05-28', 210000, 'Ope', $this->common('work.salary'));
        $five = $asked($this->bob, $this->durand);

        // Each of the five was carried over to the same entry of the household joined, with each of its versions…
        $carried = array_map(fn (string $code) => $this->common($code, $this->durand)->id, ['leisure.outings', 'food.groceries', 'food.restaurants', 'health.care', 'work.salary']);
        $this->assertSame(array_map(fn (string $id) => [$id, 'manual'], $carried), $this->categories($lines));
        $this->assertSame(
            array_map(fn (string $id) => [null, $id], $carried),
            array_map(fn (Transaction $line) => DB::table('transaction_versions')->where('transaction_id', $line->id)->orderBy('id')->pluck('category_id')->all(), $lines),
        );
        // …by as many statements as one line in one category was: one for each table, not one for each category.
        $this->assertSame($one, $five);
    }

    public function test_the_totals_and_the_balances_of_everybody_are_the_same_across_a_change_of_household(): void
    {
        // What the Martin household made for itself, beside the nomenclature.
        $garden = $this->custom($this->martin, 'Jardin');
        // Bob, on his own account — 2 000,00 at the end of 2025 —: a salary of 2 500,00, groceries of 45,00 of which
        // 10,00 came back, and 30,00 for the garden, each in a common category of the household he is about to leave.
        $this->line($this->bob, $this->bobCourant, '2026-05-28', 250000, 'Opa', $this->common('work.salary'));
        $this->line($this->bob, $this->bobCourant, '2026-05-03', -4500, 'Opb', $this->common('food.groceries'));
        $this->line($this->bob, $this->bobCourant, '2026-05-12', 1000, 'Opc', $this->common('food.groceries'));
        $this->line($this->bob, $this->bobCourant, '2026-05-15', -3000, 'Opd', $garden);
        // On the joint account — 1 000,00 —: 20,00 for the garden written by Bob, 15,00 of groceries by Alice. On Alice's
        // own — nothing at the end of 2025 —: a salary of 1 800,00 and 25,00 of groceries.
        $this->line($this->bob, $this->joint, '2026-05-04', -2000, 'Ope', $garden);
        $this->line($this->alice, $this->joint, '2026-05-05', -1500, 'Opf', $this->common('food.groceries'));
        $this->line($this->alice, $this->aliceCourant, '2026-05-27', 180000, 'Opg', $this->common('work.salary'));
        $this->line($this->alice, $this->aliceCourant, '2026-05-06', -2500, 'Oph', $this->common('food.groceries'));

        // Totals written by hand: what entered, what left, and their sum; nothing else is known of these lines.
        $totals = fn (int $income, int $expense, int $balance): array => [
            'income' => $income, 'expense' => $expense, 'funds_in' => 0, 'funds_out' => 0, 'adjustments' => 0, 'flow_balance' => $balance,
            'fixed_charges' => 0, 'fixed_count' => 0, 'left_after_fixed_charges' => null, 'exceptional' => 0, 'exceptional_count' => 0,
            'subscriptions' => 0, 'subscription_count' => 0, 'uncategorised' => 0,
        ];
        // Bob's own accounts: 2 500,00 of income; 45,00 − 10,00 + 30,00 = 65,00 of expenses — the groceries 35,00 on two
        // lines, the garden 30,00 —; 2 435,00 more than at the end of 2025.
        $his = [
            'totals' => $totals(250000, -6500, 243500),
            'expense' => [['Alimentation', -3500, 2, [['Courses', -3500, 2]]], ['Jardin', -3000, 1, [[null, -3000, 1]]]],
            'income' => [['Revenus d\'activité', 250000, 1, [['Salaire', 250000, 1]]]],
        ];
        // With the joint account, while he sees it: 35,00 more of expenses — 20,00 for the garden, 15,00 of groceries.
        $withJoint = [
            'totals' => $totals(250000, -10000, 240000),
            'expense' => [['Alimentation', -5000, 3, [['Courses', -5000, 3]]], ['Jardin', -5000, 2, [[null, -5000, 2]]]],
            'income' => $his['income'],
        ];
        // Alice: 1 800,00 of income; 25,00 + 15,00 of groceries and the 20,00 of the garden. Chloé: the joint account alone.
        $hers = [
            'totals' => $totals(180000, -6000, 174000),
            'expense' => [['Alimentation', -4000, 2, [['Courses', -4000, 2]]], ['Jardin', -2000, 1, [[null, -2000, 1]]]],
            'income' => [['Revenus d\'activité', 180000, 1, [['Salaire', 180000, 1]]]],
        ];
        $chloes = [
            'totals' => $totals(0, -3500, -3500),
            'expense' => [['Jardin', -2000, 1, [[null, -2000, 1]]], ['Alimentation', -1500, 1, [['Courses', -1500, 1]]]],
            'income' => [],
        ];
        $nothing = ['totals' => $totals(0, 0, 0), 'expense' => [], 'income' => []];
        // Balances: 2 000,00 + 2 435,00 for Bob; 1 000,00 − 35,00 in common; 1 800,00 − 25,00 for Alice.
        $own = [$this->bobCourant, $this->bobLivret];
        $remaining = fn (): array => [
            [$this->analysis($this->alice), $this->balances($this->alice)],
            [$this->analysis($this->chloe), $this->balances($this->chloe)],
        ];
        $expected = [
            [$hers, ['Compte commun' => 96500, 'Courant Alice' => 177500, 'Épargne commune' => 0]],
            [$chloes, ['Compte commun' => 96500, 'Épargne commune' => 0]],
        ];

        $this->assertSame([$his, $withJoint], [$this->analysis($this->bob, $own), $this->analysis($this->bob)]);
        $this->assertSame(['Compte commun' => 96500, 'Courant Bob' => 443500, 'Livret Bob' => 0, 'Épargne commune' => 0], $this->balances($this->bob));
        $this->assertSame($expected, $remaining());
        $this->assertSame([$nothing, ['Commun Durand' => 0]], [$this->analysis($this->carol), $this->balances($this->carol)]);

        // Straight from one household to the other.
        $this->travel(5)->minutes();
        $this->move($this->bob, $this->durand)->assertHasNoErrors();

        // His own accounts read as before, to the cent and to the line — the garden under his own copy of « Jardin » —;
        // and they are all he has of lines: the joint account of the household joined holds none.
        $this->assertSame([$his, $his], [$this->analysis($this->bob, $own), $this->analysis($this->bob)]);
        $this->assertSame(['Commun Durand' => 0, 'Courant Bob' => 443500, 'Livret Bob' => 0], $this->balances($this->bob));
        $this->assertSame(
            [[$this->martin->id, null], [null, $this->bob->id]],
            DB::table('categories')->where('name', 'Jardin')->orderByRaw('user_id nulls first')->get()->map(fn (object $category) => [$category->household_id, $category->user_id])->all(),
        );
        // Those who stay read what they read, his line of the joint account included; and who he joins reads nothing of his.
        $this->assertSame($expected, $remaining());
        $this->assertSame([$nothing, ['Commun Durand' => 0]], [$this->analysis($this->carol), $this->balances($this->carol)]);
    }
}
