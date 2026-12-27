<?php

namespace Tests\Feature\Categories;

use App\Categories\Choice;
use App\Imports\CsvProfile;
use App\Livewire\Transactions;
use App\Livewire\Uncategorised;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Import;
use App\Models\Transaction;
use App\Models\User;
use App\Recurring\Detector;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Tests\Concerns\RunsAnotherProcess;
use Tests\TestCase;
use Throwable;

/**
 * UX-03 (docs/DECISIONS.md AD-034; docs/FINANCE.md R-18; DESIGN.md §4.2): the screens on which a category is chosen
 * by hand — a line of the register, the lines ticked, a group of the lines to classify — while another member
 * classifies lines of the same label at that very moment, in a second process and on a connection of its own.
 *
 * What a screen tells before a choice is validated is counted by making the choice and undoing it; what it
 * writes is held first, in the order everybody follows (Categorizer::hold()). A screen waits for nobody longer
 * than a quarter of a second (Choice::writing(), Choice::trying()): behind a member who holds the lines it tells
 * nothing yet, or writes nothing and asks to validate again. What another member committed between what a screen
 * told and what it validates is told first, and nothing is written meanwhile. A choice made on a private account
 * holds nothing anybody else sees. And no choice of a category changes an amount, a date, a label or an account.
 *
 * Synthetic, read on 15 June 2026: two members of a household, their joint account and the private account of
 * one of them, with lines of two labels that nobody classified.
 *
 * Everything is committed for real — two processes and two database connections must see it —, hence no
 * testing trait: the dedicated test database is emptied before and after each test.
 */
class ConcurrentScreensTest extends TestCase
{
    use RunsAnotherProcess;

    /** What each line is worth, when and where, as recorded: no choice of a category changes any of it. */
    private const RECORDED = [
        'zorglub 1' => [-3500, '2026-03-01', 'Zorglub Exemple', 'Compte joint'],
        'krapotin 1' => [-2000, '2026-03-02', 'Krapotin Exemple', 'Compte joint'],
        'zorglub 2' => [-1200, '2026-03-03', 'Zorglub Exemple', 'Compte joint'],
        'krapotin 2' => [-2100, '2026-03-04', 'Krapotin Exemple', 'Compte joint'],
        'zorglub 3' => [-800, '2026-03-05', 'Zorglub Exemple', 'Compte joint'],
        'private 1' => [-500, '2026-03-06', 'Zorglub Exemple', 'Courant Bob'],
        'private 2' => [-650, '2026-03-07', 'Zorglub Exemple', 'Courant Bob'],
    ];

    private const COURSES = 'Alimentation › Courses';

    private const SAID_LATER = 'Ce que fera ce choix sera dit à la validation, avant tout enregistrement.';

    private const NO_LONGER = 'Ces opérations ne sont plus à catégoriser : rien n’a été enregistré.';

    private User $alice;

    private User $bob;

    private Account $joint;

    private Account $bobs;

    /** @var array<string, Transaction> */
    private array $lines = [];

    private Category $groceries;

    private Category $restaurants;

    /** The label key of the lines « Zorglub Exemple », as stored, and the name the page of the lines to classify gives their group. */
    private string $key;

    private string $group;

    protected function setUp(): void
    {
        parent::setUp();
        // Without it these tests fail: a test that did not run is never shown as passed.
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'These tests need the pcntl and posix extensions to run two processes.');

        $this->artisan('db:wipe')->assertSuccessful();
        $this->artisan('migrate')->assertSuccessful();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));

        $household = Household::factory()->create(['name' => 'Foyer concurrent']);
        $this->alice = User::factory()->inHousehold($household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($household)->create(['name' => 'Bob Martin']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(0, '2026-01-01')->create(['name' => 'Compte joint']);
        $this->bobs = Account::factory()->ownedBy($this->bob)->opening(0, '2026-01-01')->create(['name' => 'Courant Bob']);
        foreach (self::RECORDED as $name => [$cents, $on, $label, $account]) {
            Auth::setUser($account === 'Compte joint' ? $this->alice : $this->bob);
            $this->lines[$name] = Transaction::factory()->on($account === 'Compte joint' ? $this->joint : $this->bobs)->create(['booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
        }
        $this->groceries = Category::query()->where('code', 'food.groceries')->sole();
        $this->restaurants = Category::query()->where('code', 'food.restaurants')->sole();
        // The state accounts rest in once their pages were read: their recurring expenses are worked out.
        Auth::setUser($this->alice);
        Detector::refresh($this->joint);
        Auth::setUser($this->bob);
        Detector::refresh($this->bobs);
        Auth::forgetUser();

        $this->key = (string) DB::table('transactions')->where('id', $this->lines['zorglub 1']->id)->value('label_key');
        // The name of a group, as the page documents it: its direction and its label key, digested.
        $this->group = 'g'.substr(hash('sha256', '-1|'.$this->key), 0, 20);
        $this->assertSame(array_fill_keys(array_keys(self::RECORDED), [null, null]), $this->classified());
        $this->assertSame(self::RECORDED, $this->recorded());
    }

    protected function tearDown(): void
    {
        // Nothing of what was committed is left behind: the following test classes start again from
        // an empty database, rebuilt by their own trait or by their own call to the migrations.
        $this->artisan('db:wipe');
        RefreshDatabaseState::$migrated = false;

        parent::tearDown();
    }

    /**
     * The name of the category of each line and where it came from, as the database holds them.
     *
     * @return array<string, array{?string, ?string}>
     */
    private function classified(): array
    {
        $names = DB::table('categories')->pluck('name', 'id');
        $rows = DB::table('transactions')->get(['id', 'category_id', 'category_source'])->keyBy('id');

        return array_map(fn (Transaction $line) => [$names[$rows[$line->id]->category_id] ?? null, $rows[$line->id]->category_source], $this->lines);
    }

    /**
     * What each line is worth, when and where, as the database holds them now — of the lines that are still there.
     *
     * @return array<string, array{int, string, string, string}>
     */
    private function recorded(): array
    {
        $accounts = DB::table('accounts')->pluck('name', 'id');
        $rows = DB::table('transactions')->whereNull('deleted_at')->get(['id', 'amount_cents', 'booked_on', 'label', 'account_id'])->keyBy('id');

        return array_map(fn (Transaction $line) => [(int) $rows[$line->id]->amount_cents, (string) $rows[$line->id]->booked_on, (string) $rows[$line->id]->label, (string) $accounts[$rows[$line->id]->account_id]], $this->lines);
    }

    /** No amount, date, label or account moved, no line was added or removed, and no transaction is left open. */
    private function assertOnlyCategoriesChanged(int $lines = 7): void
    {
        $this->assertSame(self::RECORDED, array_intersect_key($this->recorded(), self::RECORDED));
        $this->assertSame($lines, DB::table('transactions')->whereNull('deleted_at')->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    private function queue(): Testable
    {
        return Livewire::actingAs($this->alice)->test(Uncategorised::class);
    }

    private function register(): Testable
    {
        return Livewire::actingAs($this->alice)->test(Transactions::class)->set('learnSimilar', true)->set('learnSelected', true);
    }

    /** Bob classifies the second line of the label by hand, as the register does it. */
    private function bobChoosesRestaurants(): void
    {
        Transaction::query()->findOrFail($this->lines['zorglub 2']->id)->categorise(Category::query()->findOrFail($this->restaurants->id));
    }

    /**
     * Starts a second process in which Bob does this, standing still once he wrote his first line until another
     * connection waits for a lock — a screen of Alice, behind the lines he holds —, then for that long again.
     */
    private function bobHolds(callable $work, float $thenFor): int
    {
        return $this->elsewhere(function () use ($work, $thenFor): void {
            Auth::setUser(User::query()->findOrFail($this->bob->id));
            $stood = false;
            DB::listen(function (QueryExecuted $query) use (&$stood, $thenFor): void {
                if (! $stood && str_starts_with($query->sql, 'update "transactions"')) {
                    $stood = true;
                    if (! $this->anotherWaits()) {
                        throw new RuntimeException('Nobody ever waited for Bob. '.$this->others());
                    }
                    usleep((int) ($thenFor * 1_000_000));
                }
            });
            $work();
        });
    }

    /**
     * Makes what Bob does land between what a screen of Alice read and what it holds: a second process in which
     * Bob does this once the screen has begun to validate a choice — it has read its lines, and holds nothing
     * yet —, while the screen stands still there until he is done.
     *
     * @param  ?string  $outcome  set to how it ended for Bob
     */
    private function bobDoesWhileTheScreenValidates(callable $work, ?string &$outcome): void
    {
        $pid = $this->elsewhere(function () use ($work): void {
            Auth::setUser(User::query()->findOrFail($this->bob->id));
            $until = microtime(true) + 10;
            do {
                DB::statement('select pg_stat_clear_snapshot()');
                // The screen opens no transaction before the one in which it validates, and stands still in it.
                $began = DB::selectOne("select count(*) as n from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid() and state = 'idle in transaction'")->n;
                usleep(20000);
            } while ($began === 0 && microtime(true) < $until);
            if ($began === 0) {
                throw new RuntimeException('The screen never began to validate. '.$this->others());
            }
            $work();
        });
        DB::listen(function (QueryExecuted $query) use ($pid, &$outcome): void {
            if ($outcome === null && str_starts_with($query->sql, 'set local lock_timeout')) {
                $outcome = $this->outcome($pid);
            }
        });
    }

    /**
     * What a screen of Alice does once Bob holds his line: how it ended for the screen, how it ended for Bob,
     * and how long the screen took.
     *
     * @return array{?Throwable, string, float}
     */
    private function meanwhile(int $pid, string $held, callable $work): array
    {
        $thrown = null;
        $seconds = 0.0;
        try {
            $this->assertTrue($this->isHeld('transactions', $this->lines[$held]->id), 'Bob never held his line.');
            $started = microtime(true);
            try {
                $work();
            } catch (Throwable $caught) {
                $thrown = $caught;
            }
            $seconds = microtime(true) - $started;
        } finally {
            $outcome = $this->outcome($pid);
        }
        $this->assertNull($thrown, 'The screen failed: '.($thrown === null ? '' : $thrown::class.': '.$thrown->getMessage()));

        return [$thrown, $outcome, $seconds];
    }

    /** What Bob alone did: his line under « Restaurants et cafés » by hand, and the lines of the label he sees following it (R-18). */
    private function assertOnlyTheChoiceOfBobIsThere(): void
    {
        $this->assertSame([
            'zorglub 1' => ['Restaurants et cafés', 'learned'], 'krapotin 1' => [null, null], 'zorglub 2' => ['Restaurants et cafés', 'manual'], 'krapotin 2' => [null, null],
            'zorglub 3' => ['Restaurants et cafés', 'learned'], 'private 1' => ['Restaurants et cafés', 'learned'], 'private 2' => ['Restaurants et cafés', 'learned'],
        ], $this->classified());
        // One version per line at its creation, and one for each of the five lines of the label Bob sees.
        $this->assertSame(7 + 5, DB::table('transaction_versions')->count());
        $this->assertOnlyCategoriesChanged();
    }

    public function test_what_a_group_would_do_is_not_told_while_a_member_classifies_one_of_its_lines_and_neither_is_given_up(): void
    {
        $page = $this->queue()->assertSee('3 opérations')->assertDontSee(self::SAID_LATER);
        // Bob holds the lines of the label, and goes on only once the announcement of Alice waits behind him — then
        // stands still 850 ms more: longer than an announcement waits for anybody.
        $pid = $this->bobHolds(fn () => $this->bobChoosesRestaurants(), thenFor: 0.85);
        [, $outcome, $seconds] = $this->meanwhile($pid, 'zorglub 2', fn () => $page->set("picked.{$this->group}", $this->groceries->id));

        // The page of Alice answered well before Bob was done, said that it would tell later, and wrote nothing.
        $this->assertSame('done', $outcome);
        $this->assertGreaterThan(0.25, $seconds, 'The announcement did not wait for the lines.');
        $this->assertLessThan(0.85, $seconds, 'The announcement waited until Bob was done.');
        $page->assertSee(self::SAID_LATER)->assertDontSee('seront classée(s)')->assertHasNoErrors();
        $this->assertOnlyTheChoiceOfBobIsThere();

        // The lines Bob classified, and those that followed, are no longer to classify: said, and nothing is written.
        $before = $this->committed();
        $page->call('classify', $this->key, -1)->assertHasErrors('queue')->assertSee(self::NO_LONGER)->assertSet('notice', null);
        $this->assertSame($before, $this->committed());
    }

    public function test_a_group_validated_while_a_member_holds_its_lines_gives_way_and_writes_nothing(): void
    {
        $page = $this->queue()->set("picked.{$this->group}", $this->groceries->id)
            ->assertSee('3 opération(s) seront classée(s) en « '.self::COURSES.' ». Aucune autre opération ne changera.');
        $pid = $this->bobHolds(fn () => $this->bobChoosesRestaurants(), thenFor: 0.85);
        [, $outcome, $seconds] = $this->meanwhile($pid, 'zorglub 2', fn () => $page->call('classify', $this->key, -1));

        // The group gave way after a quarter of a second, well before Bob was done: nothing of it is written.
        $this->assertSame('done', $outcome);
        $this->assertGreaterThan(0.25, $seconds, 'The group did not wait for the lines.');
        $this->assertLessThan(0.85, $seconds, 'The group waited until Bob was done.');
        $page->assertHasErrors("group.{$this->group}")->assertSee(Choice::GAVE_WAY)->assertSet('notice', null)->assertSet('changedCount', 0);
        $this->assertOnlyTheChoiceOfBobIsThere();

        $before = $this->committed();
        $page->call('classify', $this->key, -1)->assertHasErrors('queue')->assertSee(self::NO_LONGER);
        $this->assertSame($before, $this->committed());
    }

    public function test_a_line_and_the_lines_ticked_validated_while_a_member_holds_them_give_way_then_tell_what_they_do_now(): void
    {
        $line = $this->register()->set("categorySearch.{$this->lines['zorglub 1']->id}", 'courses')
            ->assertSee('2 autre(s) opération(s) de même libellé prendront cette catégorie.');
        $ticked = $this->register()->set('selected', [$this->lines['zorglub 3']->id, $this->lines['krapotin 1']->id])->set('learnSelected', true)->set('bulkCategory', $this->groceries->id)
            ->assertSee('2 opération(s) seront classée(s) en « '.self::COURSES.' ». 3 autre(s) opération(s) de même libellé prendront cette catégorie.');
        // Bob holds the lines of the label for two seconds once somebody waits behind him: both screens of Alice
        // give way meanwhile, one after the other.
        $pid = $this->bobHolds(fn () => $this->bobChoosesRestaurants(), thenFor: 2.0);
        [, $outcome, $seconds] = $this->meanwhile($pid, 'zorglub 2', function () use ($line, $ticked): void {
            $line->call('pick', $this->lines['zorglub 1']->id);
            $ticked->call('categoriseSelected');
        });

        $this->assertSame('done', $outcome);
        $this->assertGreaterThan(0.5, $seconds, 'The screens did not wait for the lines.');
        $this->assertLessThan(2.0, $seconds, 'The screens waited until Bob was done.');
        $line->assertHasErrors('register')->assertSee(Choice::GAVE_WAY);
        $ticked->assertHasErrors('register')->assertSee(Choice::GAVE_WAY);
        $this->assertOnlyTheChoiceOfBobIsThere();

        // What was told is no longer what the choices do, now that Bob made another choice by hand for the label:
        // each says so first, and writes nothing.
        $before = $this->committed();
        $line->call('pick', $this->lines['zorglub 1']->id)->assertHasErrors('register')
            ->assertSee('1 opération(s) seront classée(s) en « '.self::COURSES.' ». 1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées. Validez de nouveau pour l’enregistrer.');
        $ticked->call('categoriseSelected')->assertHasErrors('register')
            ->assertSee('2 opération(s) seront classée(s) en « '.self::COURSES.' ». 1 autre(s) opération(s) de même libellé prendront cette catégorie. 1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées. Validez de nouveau pour l’enregistrer.');
        $this->assertSame($before, $this->committed());

        // Validated again, the lines ticked are classified as told: two choices made by hand for the label that
        // differ teach nothing (R-18), and the line that had followed Bob's is left without a category.
        $ticked->call('categoriseSelected')->assertHasNoErrors()
            ->assertSee('2 opération(s) classée(s) en « '.self::COURSES.' ». 1 autre(s) opération(s) de même libellé ont pris cette catégorie. 1 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.');
        $this->assertSame([
            'zorglub 1' => [null, null], 'krapotin 1' => ['Courses', 'manual'], 'zorglub 2' => ['Restaurants et cafés', 'manual'], 'krapotin 2' => ['Courses', 'learned'],
            'zorglub 3' => ['Courses', 'manual'], 'private 1' => ['Restaurants et cafés', 'learned'], 'private 2' => ['Restaurants et cafés', 'learned'],
        ], $this->classified());
        $this->assertOnlyCategoriesChanged();
    }

    public function test_a_member_classifying_a_line_waits_for_a_group_being_classified_for_long_and_neither_is_given_up(): void
    {
        $page = $this->queue()->set("picked.{$this->group}", $this->groceries->id)
            ->assertSee('3 opération(s) seront classée(s) en « '.self::COURSES.' ». Aucune autre opération ne changera.');
        // Bob starts once the group, validated for real, holds the account, and so the lines of the label, which it
        // held first: he asks for those lines, and waits.
        $pid = $this->elsewhere(function (): void {
            Auth::setUser(User::query()->findOrFail($this->bob->id));
            if (! $this->isHeld('accounts', $this->joint->id)) {
                throw new RuntimeException('The group never held the account. '.$this->others());
            }
            $this->bobChoosesRestaurants();
        });
        // The group stands still once it wrote its first line, until Bob waits behind it, then 850 ms more.
        $held = false;
        DB::listen(function (QueryExecuted $query) use (&$held): void {
            if (! $held && str_starts_with($query->sql, 'update "transactions"')) {
                $held = true;
                if (! $this->anotherWaits()) {
                    throw new RuntimeException('Bob never waited for the group. '.$this->others());
                }
                usleep(850_000);
            }
        });

        $thrown = null;
        try {
            try {
                $page->call('classify', $this->key, -1);
            } catch (Throwable $caught) {
                $thrown = $caught;
            }
        } finally {
            $outcome = $this->outcome($pid);
        }

        // The group is classified as told, without giving way; Bob, who waited, then made his choice: the line is
        // his, by hand, and the two others stay where the group put them — choices made by hand never follow.
        $this->assertTrue($held, 'The group never wrote a line.');
        $this->assertNull($thrown, 'The page of the group failed: '.($thrown === null ? '' : $thrown::class.': '.$thrown->getMessage()));
        $this->assertSame('done', $outcome);
        $page->assertHasNoErrors()->assertSet('notice', '3 opération(s) classée(s) en « '.self::COURSES.' ».')->assertSet('changedCount', 3);
        $this->assertSame([
            'zorglub 1' => ['Courses', 'manual'], 'krapotin 1' => [null, null], 'zorglub 2' => ['Restaurants et cafés', 'manual'], 'krapotin 2' => [null, null],
            'zorglub 3' => ['Courses', 'manual'], 'private 1' => [null, null], 'private 2' => [null, null],
        ], $this->classified());
        // One version per line at its creation, three for the group, one for the line of Bob.
        $this->assertSame(7 + 3 + 1, DB::table('transaction_versions')->count());
        $this->assertOnlyCategoriesChanged();
    }

    public function test_a_line_another_member_classifies_while_its_group_is_validated_is_not_classified_again_unsaid(): void
    {
        $page = $this->queue()->set("picked.{$this->group}", $this->groceries->id)
            ->assertSee('3 opération(s) seront classée(s) en « '.self::COURSES.' ». Aucune autre opération ne changera.');
        // The choice of Bob lands once the page has read the lines of the group, before it holds them.
        $outcome = null;
        $this->bobDoesWhileTheScreenValidates(fn () => $this->bobChoosesRestaurants(), $outcome);

        // The lines of the group are lines without a category: they are no longer. Nothing of the group is written —
        // the choice Bob made by hand stays his, and the lines that followed it keep what they learnt.
        $page->call('classify', $this->key, -1)->assertHasErrors("group.{$this->group}")->assertSee(Choice::MOVED)->assertSet('notice', null);
        $this->assertSame('done', $outcome);
        $this->assertOnlyTheChoiceOfBobIsThere();

        $before = $this->committed();
        $page->call('classify', $this->key, -1)->assertHasErrors('queue')->assertSee(self::NO_LONGER);
        $this->assertSame($before, $this->committed());
    }

    public function test_what_another_member_chose_between_what_a_line_was_told_and_its_validation_is_told_first(): void
    {
        $id = $this->lines['zorglub 1']->id;
        $page = $this->register()->set("categorySearch.{$id}", 'courses')->assertSee('2 autre(s) opération(s) de même libellé prendront cette catégorie.');
        $outcome = null;
        $this->bobDoesWhileTheScreenValidates(fn () => $this->bobChoosesRestaurants(), $outcome);

        // Two lines would have taken the category; now that Bob chose another one by hand for the label, the line
        // that followed his would lose it (R-18). Said first, and nothing is written.
        $page->call('pick', $id)->assertHasErrors('register')
            ->assertSee('1 opération(s) seront classée(s) en « '.self::COURSES.' ». 1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées. Validez de nouveau pour l’enregistrer.');
        $this->assertSame('done', $outcome);
        $this->assertOnlyTheChoiceOfBobIsThere();

        // Validated again, it is made as told. Nothing of it is written on the private account of Bob, which Alice
        // does not see — not even a version.
        $page->call('pick', $id)->assertHasNoErrors()
            ->assertSee('Opération classée en « '.self::COURSES.' ». 1 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.');
        $this->assertSame([
            'zorglub 1' => ['Courses', 'manual'], 'krapotin 1' => [null, null], 'zorglub 2' => ['Restaurants et cafés', 'manual'], 'krapotin 2' => [null, null],
            'zorglub 3' => [null, null], 'private 1' => ['Restaurants et cafés', 'learned'], 'private 2' => ['Restaurants et cafés', 'learned'],
        ], $this->classified());
        $this->assertSame(7 + 5 + 2, DB::table('transaction_versions')->count());
        $this->assertSame(0, DB::table('transaction_versions')->where('user_id', $this->alice->id)->whereIn('transaction_id', [$this->lines['private 1']->id, $this->lines['private 2']->id])->count());
        $this->assertOnlyCategoriesChanged();
    }

    public function test_what_another_member_chose_between_what_the_lines_ticked_were_told_and_their_validation_is_told_first(): void
    {
        $page = $this->register()->set('selected', [$this->lines['zorglub 1']->id, $this->lines['krapotin 1']->id])->set('learnSelected', true)->set('bulkCategory', $this->groceries->id)
            ->assertSee('2 opération(s) seront classée(s) en « '.self::COURSES.' ». 3 autre(s) opération(s) de même libellé prendront cette catégorie.');
        $outcome = null;
        $this->bobDoesWhileTheScreenValidates(fn () => $this->bobChoosesRestaurants(), $outcome);

        $page->call('categoriseSelected')->assertHasErrors('register')
            ->assertSee('2 opération(s) seront classée(s) en « '.self::COURSES.' ». 1 autre(s) opération(s) de même libellé prendront cette catégorie. 1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées. Validez de nouveau pour l’enregistrer.');
        $this->assertSame('done', $outcome);
        $this->assertOnlyTheChoiceOfBobIsThere();

        $page->call('categoriseSelected')->assertHasNoErrors()
            ->assertSee('2 opération(s) classée(s) en « '.self::COURSES.' ». 1 autre(s) opération(s) de même libellé ont pris cette catégorie. 1 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.');
        $this->assertSame([
            'zorglub 1' => ['Courses', 'manual'], 'krapotin 1' => ['Courses', 'manual'], 'zorglub 2' => ['Restaurants et cafés', 'manual'], 'krapotin 2' => ['Courses', 'learned'],
            'zorglub 3' => [null, null], 'private 1' => ['Restaurants et cafés', 'learned'], 'private 2' => ['Restaurants et cafés', 'learned'],
        ], $this->classified());
        $this->assertOnlyCategoriesChanged();
    }

    public function test_a_choice_made_on_a_private_account_holds_nothing_another_member_sees_and_tells_them_nothing(): void
    {
        // Bob classifies a line of his private account, of a label the joint account has lines of too, and stands
        // still a second and a half once his line is written: his choice writes nothing on the joint account
        // (R-18), and holds nothing there either.
        $pid = $this->elsewhere(function (): void {
            Auth::setUser(User::query()->findOrFail($this->bob->id));
            $stood = false;
            DB::listen(function (QueryExecuted $query) use (&$stood): void {
                if (! $stood && str_starts_with($query->sql, 'update "transactions"')) {
                    $stood = true;
                    usleep(1_500_000);
                }
            });
            Transaction::query()->findOrFail($this->lines['private 1']->id)->categorise(Category::query()->findOrFail($this->restaurants->id));
        });

        $thrown = null;
        $stillHeld = false;
        try {
            $this->assertTrue($this->isHeld('transactions', $this->lines['private 1']->id), 'Bob never held his line.');
            try {
                // Meanwhile Alice reads the lines to classify, is told what her choice does, and makes it — as if
                // Bob were doing nothing: the group is the three lines she sees, − 55,00 € in all.
                $page = $this->queue()->assertSee('3 opérations')->assertSee('55,00')->assertDontSee('Courant Bob')
                    ->set("picked.{$this->group}", $this->groceries->id)
                    ->assertSee('3 opération(s) seront classée(s) en « '.self::COURSES.' ». Aucune autre opération ne changera.')->assertDontSee(self::SAID_LATER);
                $page->call('classify', $this->key, -1)->assertHasNoErrors()->assertSet('notice', '3 opération(s) classée(s) en « '.self::COURSES.' ».')->assertDontSee(Choice::GAVE_WAY);
                $stillHeld = $this->isHeld('transactions', $this->lines['private 1']->id);
            } catch (Throwable $caught) {
                $thrown = $caught;
            }
        } finally {
            $outcome = $this->outcome($pid);
        }

        $this->assertNull($thrown, 'The page of Alice failed: '.($thrown === null ? '' : $thrown::class.': '.$thrown->getMessage()));
        $this->assertTrue($stillHeld, 'Bob was done before Alice: the test did not show that she did not wait for him.');
        $this->assertSame('done', $outcome);
        // The choice of Bob wrote his line; the other line of his account reads, once he goes on, two choices made by
        // hand for the label that differ — his, and the one Alice just made on the joint account —, and learns none.
        $this->assertSame([
            'zorglub 1' => ['Courses', 'manual'], 'krapotin 1' => [null, null], 'zorglub 2' => ['Courses', 'manual'], 'krapotin 2' => [null, null],
            'zorglub 3' => ['Courses', 'manual'], 'private 1' => ['Restaurants et cafés', 'manual'], 'private 2' => [null, null],
        ], $this->classified());
        // Nothing of Bob on the lines of the joint account, nothing of Alice on those of his account: not a version.
        $joint = array_map(fn (string $name) => $this->lines[$name]->id, ['zorglub 1', 'zorglub 2', 'zorglub 3', 'krapotin 1', 'krapotin 2']);
        $this->assertSame(0, DB::table('transaction_versions')->where('user_id', $this->bob->id)->whereIn('transaction_id', $joint)->count());
        $this->assertSame(0, DB::table('transaction_versions')->where('user_id', $this->alice->id)->whereNotIn('transaction_id', $joint)->count());
        $this->assertSame(7 + 3 + 1, DB::table('transaction_versions')->count());
        $this->assertOnlyCategoriesChanged();
    }

    public function test_a_group_gives_way_to_an_import_being_cancelled_that_takes_the_same_rows_the_other_way_round(): void
    {
        // A statement of the joint account that Alice imported: a line of the label, and another.
        Auth::setUser($this->alice);
        $import = Import::start(Account::query()->findOrFail($this->joint->id), 'releve.csv', "Date;Libellé;Montant\r\n02/04/2026;Zorglub Exemple;-9,90\r\n03/04/2026;Autre Exemple;-1,00\r\n");
        $import->read(new CsvProfile(
            delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ',
            dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant',
        ));
        $import->confirm();
        Auth::forgetUser();
        $this->assertSame(9, DB::table('transactions')->whereNull('deleted_at')->count());

        // The group now holds four lines: − 35,00, − 12,00, − 8,00 and − 9,90, that is − 64,90 € in all.
        $page = $this->queue()->assertSee('4 opérations')->assertSee('64,90')->set("picked.{$this->group}", $this->groceries->id)
            ->assertSee('4 opération(s) seront classée(s) en « '.self::COURSES.' ». Aucune autre opération ne changera.');

        // Alice cancels the import in another window: the cancellation holds the account, then asks for the lines
        // of the import — the other way round (AD-034, residual). It stands still once it holds the account, until
        // the group, which holds the lines, waits for that account: each then holds what the other asks for.
        $pid = $this->elsewhere(function () use ($import): void {
            Auth::setUser(User::query()->findOrFail($this->alice->id));
            $stood = false;
            DB::listen(function (QueryExecuted $query) use (&$stood): void {
                if (! $stood && str_starts_with($query->sql, 'select * from "accounts"') && str_ends_with($query->sql, 'for update')) {
                    $stood = true;
                    if (! $this->anotherWaits()) {
                        throw new RuntimeException('The group never waited for the account. '.$this->others());
                    }
                }
            });
            Import::query()->findOrFail($import->id)->cancel();
        });

        $thrown = null;
        $seconds = 0.0;
        try {
            $this->assertTrue($this->isHeld('accounts', $this->joint->id), 'The cancellation never held the account.');
            $started = microtime(true);
            try {
                $page->call('classify', $this->key, -1);
            } catch (Throwable $caught) {
                $thrown = $caught;
            }
            $seconds = microtime(true) - $started;
        } finally {
            $outcome = $this->outcome($pid);
        }

        // The group gave way after a quarter of a second — well before the second the database takes to give one of
        // the two up —, wrote nothing, and the cancellation went through: the two lines of the import are removed.
        $this->assertNull($thrown, 'The page of the group failed: '.($thrown === null ? '' : $thrown::class.': '.$thrown->getMessage()));
        $this->assertSame('done', $outcome);
        $this->assertGreaterThan(0.25, $seconds, 'The group did not wait for the account.');
        $this->assertLessThan(0.9, $seconds, 'The group waited until the database gave one of the two up.');
        $page->assertHasErrors("group.{$this->group}")->assertSee(Choice::GAVE_WAY)->assertSet('notice', null);
        $this->assertSame(array_fill_keys(array_keys(self::RECORDED), [null, null]), $this->classified());
        $this->assertSame([2, 'cancelled'], [DB::table('transactions')->whereNotNull('deleted_at')->count(), DB::table('imports')->where('id', $import->id)->value('status')]);
        $this->assertOnlyCategoriesChanged();

        // Read again, the group is the three lines that are left — − 55,00 € —, tells what it does, and does it.
        $page->call('$refresh')->assertSee('3 opération(s) seront classée(s) en « '.self::COURSES.' ». Aucune autre opération ne changera.')->assertSee('55,00');
        $page->call('classify', $this->key, -1)->assertHasNoErrors()->assertSet('notice', '3 opération(s) classée(s) en « '.self::COURSES.' ».');
        $this->assertSame([
            'zorglub 1' => ['Courses', 'manual'], 'krapotin 1' => [null, null], 'zorglub 2' => ['Courses', 'manual'], 'krapotin 2' => [null, null],
            'zorglub 3' => ['Courses', 'manual'], 'private 1' => [null, null], 'private 2' => [null, null],
        ], $this->classified());
        $this->assertOnlyCategoriesChanged();
    }
}
->set('learnSimilar', true)