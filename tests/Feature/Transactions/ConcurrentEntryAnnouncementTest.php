<?php

namespace Tests\Feature\Transactions;

use App\Livewire\Transactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use App\Recurring\Detector;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Tests\Concerns\RunsAnotherProcess;
use Tests\TestCase;
use Throwable;

/**
 * UX-02 (C06) and UX-03 (docs/DECISIONS.md AD-034; docs/FINANCE.md R-18): the entry form says what a category
 * chosen in it would do to the other lines of the label by recording the entry and undoing it (Choice::trying()),
 * then records it for real (Transactions::add()). Both hold what any choice holds, in the order everybody
 * follows (Categorizer::hold()): the lines of the label, then their accounts and the one of the entry — before
 * anything is written. A member who classifies one of those lines at that very moment holds them the same way:
 * whoever comes second waits for the first, and the database gives neither up.
 *
 * The form waits for nobody for long (Choice::writing()): behind a member who holds the lines it writes nothing
 * and says so — the announcement by saying nothing yet, the entry by asking to be validated again.
 *
 * Synthetic, read on 15 June 2026: two members of a household, their joint account whose recurring expenses
 * were worked out, and two lines of one label on it — − 35,00 and − 12,00 — that nobody classified.
 *
 * Everything is committed for real — two processes and two database connections must see it —, hence no
 * testing trait: the dedicated test database is emptied before and after each test, and built again by whoever
 * needs it next.
 */
class ConcurrentEntryAnnouncementTest extends TestCase
{
    use RunsAnotherProcess;

    private const LABEL = 'Zorglub Exemple';

    /** What the form says of a complete entry of which nothing could be said yet. */
    private const SAID_LATER = 'S\'il change d\'autres opérations, ce sera dit à la validation, avant tout enregistrement.';

    /** What the form says of an entry that gave way to what somebody else was writing. */
    private const GAVE_WAY = 'Quelqu’un d’autre modifie en ce moment ce compte ou des opérations de même libellé : rien n’a été enregistré. Validez de nouveau.';

    private User $alice;

    private User $bob;

    private Account $joint;

    private Transaction $first;

    private Transaction $second;

    private Category $groceries;

    private Category $restaurants;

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
        Auth::setUser($this->alice);
        $this->first = Transaction::factory()->on($this->joint)->create(['booked_on' => '2026-03-01', 'amount_cents' => -3500, 'label' => self::LABEL]);
        $this->second = Transaction::factory()->on($this->joint)->create(['booked_on' => '2026-03-02', 'amount_cents' => -1200, 'label' => self::LABEL]);
        $this->groceries = Category::query()->where('code', 'food.groceries')->sole();
        $this->restaurants = Category::query()->where('code', 'food.restaurants')->sole();
        // The state an account rests in once its pages were read: its recurring expenses are worked out.
        Detector::refresh($this->joint);
        Auth::forgetUser();
        $this->assertSame(['2026-06-15', [null, null], [null, null]], [DB::table('accounts')->where('id', $this->joint->id)->value('detected_on'), $this->classified($this->first), $this->classified($this->second)]);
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
     * The name of the category of a line and where it came from, as the database holds them.
     *
     * @return array{?string, ?string}
     */
    private function classified(Transaction $line): array
    {
        $row = DB::table('transactions')->where('id', $line->id)->sole();

        return [$row->category_id === null ? null : DB::table('categories')->where('id', $row->category_id)->value('name'), $row->category_source];
    }

    /** The entry form of Alice, open on the joint account, with a category and an amount: only its label is missing. */
    private function entry(): Testable
    {
        return Livewire::actingAs($this->alice)->withQueryParams(['saisir' => '1'])->test(Transactions::class)
            ->set('entry.account', $this->joint->id)->set('entry.category', $this->groceries->id)->set('entry.amount', '8,40')
            ->assertSet('announced', null);
    }

    /**
     * Starts a second process in which Bob classifies the first line by hand, as the register does it
     * (Transaction::categorise()): he holds the lines of the label, then the account, then writes.
     *
     * @param  bool  $afterTheAccountIsHeld  Bob starts once another connection holds the account — the form, which held the lines of the label first —, and so comes to wait for those lines
     * @param  bool  $onceTheLineIsAwaited  Bob writes his line, then stands still until another connection waits for a lock — the form, behind the lines he holds
     * @param  float  $thenFor  and then for that many seconds again
     * @return int the process started
     */
    private function bobClassifies(bool $afterTheAccountIsHeld = false, bool $onceTheLineIsAwaited = false, float $thenFor = 0.0): int
    {
        $pid = $this->elsewhere(function () use ($afterTheAccountIsHeld, $onceTheLineIsAwaited, $thenFor): void {
            Auth::setUser(User::query()->findOrFail($this->bob->id));
            if ($afterTheAccountIsHeld && ! $this->isHeld('accounts', $this->joint->id)) {
                throw new RuntimeException('The form never held the account. '.$this->others());
            }
            $held = false;
            DB::listen(function (QueryExecuted $query) use (&$held, $onceTheLineIsAwaited, $thenFor): void {
                if ($onceTheLineIsAwaited && ! $held && str_starts_with($query->sql, 'update "transactions"')) {
                    $held = true;
                    if (! $this->anotherWaits()) {
                        throw new RuntimeException('The form never waited for the line. '.$this->others());
                    }
                    usleep((int) ($thenFor * 1_000_000));
                }
            });
            Transaction::query()->findOrFail($this->first->id)->categorise(Category::query()->findOrFail($this->restaurants->id));
        });
        $this->assertGreaterThan(0, $pid, 'The second process was not started.');

        return $pid;
    }

    /**
     * The form stands still once it holds everything it writes — the first time it writes the account —, until Bob
     * waits behind it, then for that many seconds again.
     *
     * @param  bool  $held  set once the form stood still
     */
    private function theFormStandsStillUntilBobWaits(bool &$held, float $thenFor = 0.0): void
    {
        DB::listen(function (QueryExecuted $query) use (&$held, $thenFor): void {
            if (! $held && str_starts_with($query->sql, 'update "accounts" set "detected_on"')) {
                $held = true;
                if (! $this->anotherWaits()) {
                    throw new RuntimeException('Bob never waited for the form. '.$this->others());
                }
                usleep((int) ($thenFor * 1_000_000));
            }
        });
    }

    /**
     * What Bob did is whole, and nothing of the form of Alice is there: his line under « Restaurants et cafés » by
     * hand, the other line of the label following it (R-18), and no third line. Then the entry of Alice — which
     * has not said it — says what it does before it does it: another choice made by hand for the label, by which
     * the line that followed Bob's is left without a category.
     */
    private function assertBobWasNotStoppedAndTheEntrySaysWhatItDoes(Testable $page): void
    {
        $this->assertSame(
            [['Restaurants et cafés', 'manual'], ['Restaurants et cafés', 'learned'], 2, 4, null],
            [$this->classified($this->first), $this->classified($this->second), DB::table('transactions')->count(), DB::table('transaction_versions')->count(), DB::table('accounts')->where('id', $this->joint->id)->value('detected_on')],
        );

        $before = $this->committed();
        $page->call('add')->assertHasErrors('entry.category')
            ->assertSee('1 autre(s) opération(s) de même libellé seront classées autrement ou redeviendront non catégorisées. Validez de nouveau pour l’enregistrer.');
        $this->assertSame($before, $this->committed());
        $page->call('add')->assertHasNoErrors()
            ->assertSee('Dépense enregistrée sur « Compte joint », classée en « Alimentation › Courses ». 1 autre(s) opération(s) de même libellé ont été classées autrement ou sont redevenues non catégorisées.');
        $entered = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('amount_cents', -840)->sole();
        $this->assertSame([['Restaurants et cafés', 'manual'], [null, null], ['Courses', 'manual']], [$this->classified($this->first), $this->classified($this->second), $this->classified($entered)]);
    }

    public function test_an_announcement_leaves_nothing_behind_that_another_connection_could_read(): void
    {
        $before = $this->committed();
        $this->assertSame('2 row(s) ', substr($before['transactions'], 0, 9));

        // Said for the two lines of the label, said again for an entry that changes — money received, another label,
        // then the first one again —: each time the entry is recorded, its lines classified, and all of it undone.
        $page = $this->entry()->set('entry.label', self::LABEL)
            ->assertSet('announced', [2, 0, 0])->assertSeeHtml('<strong>2 autre(s) opération(s) de même libellé prendront cette catégorie.</strong>');
        $page->set('entry.type', 'income')->assertSet('announced', [0, 0, 0])
            ->set('entry.type', 'expense')->set('entry.label', 'Krapotin Exemple')->assertSet('announced', [0, 0, 0])
            ->set('entry.label', self::LABEL)->assertSet('announced', [2, 0, 0]);

        // Not a line, not a version, not a category, not the day the account was worked out — nothing, in any table.
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($before, $this->committed());
    }

    public function test_a_member_classifying_a_line_is_not_given_up_for_an_announcement_that_waits_for_that_line(): void
    {
        $page = $this->entry();
        // Bob holds the lines of the label, and goes on only once the announcement waits behind him — then stands
        // still 850 ms more: longer than an announcement waits for anybody.
        $pid = $this->bobClassifies(onceTheLineIsAwaited: true, thenFor: 0.85);

        $thrown = null;
        try {
            $this->assertTrue($this->isHeld('transactions', $this->first->id), 'Bob never held the line.');
            try {
                // The label completes the entry: the announcement asks for the lines of the label, which Bob holds.
                $page->set('entry.label', self::LABEL);
            } catch (Throwable $caught) {
                $thrown = $caught;
            }
        } finally {
            $outcome = $this->outcome($pid);
        }

        // Neither waited for the other for ever, the database gave neither up, and the page of Alice did not fail.
        $this->assertNull($thrown, 'The page of the entry failed: '.($thrown === null ? '' : $thrown::class.': '.$thrown->getMessage()));
        $this->assertSame('done', $outcome);
        $page->assertSet('announced', null)->assertSee(self::SAID_LATER, false)->assertDontSee('Ce qu\'il leur fera s\'affiche ici', false)->assertDontSee('prendront cette catégorie');
        $this->assertBobWasNotStoppedAndTheEntrySaysWhatItDoes($page);
    }

    public function test_a_member_classifying_a_line_waits_for_an_announcement_that_holds_its_lines(): void
    {
        $page = $this->entry();
        // Bob starts once the announcement holds the account, and so the lines of the label, which it held first: he
        // asks for those lines, and waits. Before AD-034 he held his line and waited for the account, the announcement
        // held the account and came to ask for that line: one of the two had to give way.
        $pid = $this->bobClassifies(afterTheAccountIsHeld: true);
        $held = false;
        $this->theFormStandsStillUntilBobWaits($held);

        $thrown = null;
        try {
            try {
                $page->set('entry.label', self::LABEL);
            } catch (Throwable $caught) {
                $thrown = $caught;
            }
        } finally {
            $outcome = $this->outcome($pid);
        }

        // Neither was given up, and the announcement did not give way: it said what the entry did at that moment.
        $this->assertTrue($held, 'The announcement never held the account.');
        $this->assertNull($thrown, 'The page of the entry failed: '.($thrown === null ? '' : $thrown::class.': '.$thrown->getMessage()));
        $this->assertSame('done', $outcome);
        $page->assertSet('announced', [2, 0, 0])->assertSeeHtml('<strong>2 autre(s) opération(s) de même libellé prendront cette catégorie.</strong>')->assertDontSee(self::SAID_LATER, false);
        // Bob classified his line since: what was said is no longer what the entry does, and it says so first.
        $this->assertBobWasNotStoppedAndTheEntrySaysWhatItDoes($page);
    }

    public function test_an_announcement_the_database_gives_up_says_nothing_and_writes_nothing(): void
    {
        $before = $this->committed();
        // The database gives the announcement up once it holds the account, as it does one of two transactions that
        // wait for each other (SQLSTATE 40P01).
        $gaveUp = 0;
        DB::listen(function (QueryExecuted $query) use (&$gaveUp): void {
            if ($gaveUp === 0 && str_starts_with($query->sql, 'update "accounts" set "detected_on"')) {
                $gaveUp++;
                DB::unprepared('do $$ begin raise exception \'deadlock detected\' using errcode = \'40P01\'; end $$');
            }
        });

        $page = $this->entry()->set('entry.label', self::LABEL)
            ->assertSet('announced', null)->assertSee(self::SAID_LATER, false)->assertDontSee('prendront cette catégorie');
        $this->assertSame([1, 0], [$gaveUp, DB::transactionLevel()]);
        $this->assertSame($before, $this->committed());

        // The entry then says what it does before it does it, as for anything the form has not said.
        $page->call('add')->assertHasErrors('entry.category')->assertSee('2 autre(s) opération(s) de même libellé prendront cette catégorie. Validez de nouveau pour l’enregistrer.');
        $this->assertSame($before, $this->committed());
        $page->call('add')->assertHasNoErrors()->assertSee('2 autre(s) opération(s) de même libellé ont pris cette catégorie.');
        $this->assertSame([['Courses', 'learned'], ['Courses', 'learned']], [$this->classified($this->first), $this->classified($this->second)]);
    }

    public function test_a_member_classifying_a_line_is_not_given_up_for_an_entry_that_waits_for_that_line(): void
    {
        $page = $this->entry()->set('entry.label', self::LABEL)->assertSet('announced', [2, 0, 0]);
        // Bob holds the lines of the label, and goes on only once the entry, validated for real, waits behind him —
        // then stands still 850 ms more: longer than the entry waits, as in the trial that showed the defect in UX-02.
        $pid = $this->bobClassifies(onceTheLineIsAwaited: true, thenFor: 0.85);

        $thrown = null;
        try {
            $this->assertTrue($this->isHeld('transactions', $this->first->id), 'Bob never held the line.');
            $started = microtime(true);
            try {
                $page->call('add');
            } catch (Throwable $caught) {
                $thrown = $caught;
            }
            $waited = microtime(true) - $started;
        } finally {
            $outcome = $this->outcome($pid);
        }

        // The entry gave way after a quarter of a second, well before Bob was done: it wrote nothing, says so, and
        // what it had announced is still what the page says.
        $this->assertNull($thrown, 'The page of the entry failed: '.($thrown === null ? '' : $thrown::class.': '.$thrown->getMessage()));
        $this->assertSame('done', $outcome);
        $this->assertGreaterThan(0.25, $waited, 'The entry did not wait for the lines.');
        $this->assertLessThan(0.85, $waited, 'The entry waited until Bob was done.');
        $page->assertHasErrors('entry.category')->assertSee(self::GAVE_WAY)->assertSet('announced', [2, 0, 0]);
        $this->assertBobWasNotStoppedAndTheEntrySaysWhatItDoes($page);
    }

    public function test_a_member_classifying_a_line_waits_for_an_entry_that_holds_its_lines_for_long(): void
    {
        $page = $this->entry()->set('entry.label', self::LABEL)->assertSet('announced', [2, 0, 0]);
        // Bob starts once the entry, validated for real, holds the account, and so the lines of the label: he waits
        // for them. The entry then stands still 850 ms — longer than it would wait itself, and nearly as long as the
        // database lets two writes wait for each other — and goes on.
        $pid = $this->bobClassifies(afterTheAccountIsHeld: true);
        $held = false;
        $this->theFormStandsStillUntilBobWaits($held, thenFor: 0.85);

        $thrown = null;
        try {
            try {
                $page->call('add');
            } catch (Throwable $caught) {
                $thrown = $caught;
            }
        } finally {
            $outcome = $this->outcome($pid);
        }

        // The entry held everything it writes before Bob asked for any of it: it is written as announced, without
        // giving way, and Bob, who waited, is not given up.
        $this->assertTrue($held, 'The entry never held the account.');
        $this->assertNull($thrown, 'The page of the entry failed: '.($thrown === null ? '' : $thrown::class.': '.$thrown->getMessage()));
        $this->assertSame('done', $outcome);
        $page->assertHasNoErrors()
            ->assertSee('Dépense enregistrée sur « Compte joint », classée en « Alimentation › Courses ». 2 autre(s) opération(s) de même libellé ont pris cette catégorie.');
        // Bob classified his line after the entry: two different choices made by hand for one label teach nothing
        // (R-18), and the line that had followed the entry is left without a category.
        $entered = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('amount_cents', -840)->sole();
        $this->assertSame(
            [['Restaurants et cafés', 'manual'], [null, null], ['Courses', 'manual'], 3, null],
            [$this->classified($this->first), $this->classified($this->second), $this->classified($entered), DB::table('transactions')->count(), DB::table('accounts')->where('id', $this->joint->id)->value('detected_on')],
        );
    }

    public function test_an_entry_the_database_gives_up_writes_nothing_and_is_validated_again(): void
    {
        $page = $this->entry()->set('entry.label', self::LABEL)->assertSet('announced', [2, 0, 0]);
        $before = $this->committed();
        // The database gives the entry up once it holds the account (SQLSTATE 40P01).
        $gaveUp = 0;
        DB::listen(function (QueryExecuted $query) use (&$gaveUp): void {
            if ($gaveUp === 0 && str_starts_with($query->sql, 'update "accounts" set "detected_on"')) {
                $gaveUp++;
                DB::unprepared('do $$ begin raise exception \'deadlock detected\' using errcode = \'40P01\'; end $$');
            }
        });

        $page->call('add')->assertHasErrors('entry.category')->assertSee(self::GAVE_WAY)->assertSet('announced', [2, 0, 0]);
        $this->assertSame([1, 0], [$gaveUp, DB::transactionLevel()]);
        $this->assertSame($before, $this->committed());

        // Validated again, it does what it had announced.
        $page->call('add')->assertHasNoErrors()->assertSee('2 autre(s) opération(s) de même libellé ont pris cette catégorie.');
        $this->assertSame([['Courses', 'learned'], ['Courses', 'learned']], [$this->classified($this->first), $this->classified($this->second)]);
    }

    public function test_a_failure_of_the_database_is_never_taken_for_giving_way(): void
    {
        $failing = false;
        // Neither a lock that is held nor two writes waiting for each other: a failure, whatever its message says.
        DB::listen(function (QueryExecuted $query) use (&$failing): void {
            if ($failing && str_starts_with($query->sql, 'update "accounts" set "detected_on"')) {
                DB::unprepared('do $$ begin raise exception \'deadlock detected\' using errcode = \'XX000\'; end $$');
            }
        });
        $page = $this->entry()->set('entry.label', self::LABEL)->assertSet('announced', [2, 0, 0]);
        $before = $this->committed();
        $failing = true;

        // The announcement fails, and so does the entry: the page tells it, instead of saying nothing or asking again.
        foreach (['the announcement' => fn () => $this->entry()->set('entry.label', self::LABEL), 'the entry' => fn () => $page->call('add')] as $what => $write) {
            $thrown = null;
            try {
                $write();
            } catch (Throwable $caught) {
                $thrown = $caught;
            }
            $this->assertStringContainsString('SQLSTATE[XX000]', (string) $thrown?->getMessage(), "A failure of the database during {$what} was taken for giving way.");
            $this->assertSame(0, DB::transactionLevel());
        }
        $this->assertSame($before, $this->committed());
    }

    public function test_a_line_recorded_by_somebody_else_during_the_validation_is_not_changed_unsaid(): void
    {
        config(['database.connections.other' => config('database.connections.'.DB::getDefaultConnection())]);
        $page = $this->entry()->set('entry.label', self::LABEL)->assertSet('announced', [2, 0, 0]);
        $before = $this->committed();
        // Once the entry has looked at the lines of the label, and before its choice is taught, another connection
        // commits a third line of the label on the joint account — a copy of the first one, − 15,00 —, as a member
        // entering one at that very moment would.
        $recorded = 0;
        DB::listen(function (QueryExecuted $query) use (&$recorded): void {
            if ($recorded === 0 && str_starts_with($query->sql, 'update "transactions" set "category_id"')) {
                $recorded++;
                DB::connection('other')->statement(
                    "insert into transactions select (jsonb_populate_record(null::transactions, to_jsonb(t) || jsonb_build_object('id', gen_random_uuid(), 'amount_cents', -1500))).* from transactions t where id = ?",
                    [$this->first->id],
                );
            }
        });

        // The rules would teach three lines, two were looked at: nothing of the entry is written, and it says why.
        $page->call('add')->assertHasErrors('entry.category')
            ->assertSee('Des opérations de même libellé ont changé pendant l’enregistrement : rien n’a été enregistré. Validez de nouveau.');
        DB::disconnect('other');
        $after = $this->committed();
        $this->assertSame(1, $recorded);
        $this->assertSame(Arr::except($before, 'transactions'), Arr::except($after, 'transactions'));
        $lines = fn (): array => DB::table('transactions')->orderBy('amount_cents')->get()->map(fn (object $row) => [(int) $row->amount_cents, ...$this->classified(Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->findOrFail($row->id))])->all();
        $this->assertSame([[-3500, null, null], [-1500, null, null], [-1200, null, null]], $lines());

        // Validated again, the three are looked at: three would take the category, two were announced. Said first, then done.
        $page->call('add')->assertHasErrors('entry.category')->assertSee('3 autre(s) opération(s) de même libellé prendront cette catégorie. Validez de nouveau pour l’enregistrer.');
        $this->assertSame($after, $this->committed());
        $page->call('add')->assertHasNoErrors()->assertSee('3 autre(s) opération(s) de même libellé ont pris cette catégorie.');
        $this->assertSame([[-3500, 'Courses', 'learned'], [-1500, 'Courses', 'learned'], [-1200, 'Courses', 'learned'], [-840, 'Courses', 'manual']], $lines());
    }

    public function test_nobody_classifies_a_line_of_the_label_while_the_entry_is_validated(): void
    {
        config(['database.connections.other' => config('database.connections.'.DB::getDefaultConnection())]);
        $page = $this->entry()->set('entry.label', self::LABEL)->assertSet('announced', [2, 0, 0]);
        // Once the entry has looked at the lines of the label, and before its choice is taught, another connection
        // tries to commit a choice made by hand for the first line — restaurants —, as a member classifying it at
        // that very moment would. The entry holds that line since before its first look (AD-034): the other
        // connection waits, here a fifth of a second, and writes nothing.
        $answered = [];
        DB::listen(function (QueryExecuted $query) use (&$answered): void {
            if ($answered === [] && str_starts_with($query->sql, 'update "transactions" set "category_id"')) {
                try {
                    DB::connection('other')->transaction(function (): void {
                        DB::connection('other')->statement("set local lock_timeout = '200ms'");
                        DB::connection('other')->update("update transactions set category_id = ?, category_source = 'manual' where id = ?", [$this->restaurants->id, $this->first->id]);
                    });
                    $answered[] = 'written';
                } catch (QueryException $busy) {
                    $answered[] = $busy->getCode();
                }
            }
        });

        // No line changed between the two looks of the entry: it does what it announced, and nothing else.
        $page->call('add')->assertHasNoErrors()
            ->assertSee('Dépense enregistrée sur « Compte joint », classée en « Alimentation › Courses ». 2 autre(s) opération(s) de même libellé ont pris cette catégorie.');
        DB::disconnect('other');
        $this->assertSame(['55P03'], $answered);   // lock_not_available
        $lines = fn (): array => DB::table('transactions')->orderBy('amount_cents')->get()->map(fn (object $row) => [(int) $row->amount_cents, ...$this->classified(Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->findOrFail($row->id))])->all();
        $this->assertSame([[-3500, 'Courses', 'learned'], [-1200, 'Courses', 'learned'], [-840, 'Courses', 'manual']], $lines());

        // A member who classified the line before the entry was validated is another matter: what the form said is
        // no longer what the entry does — two choices made by hand that differ teach nothing (R-18) —, and it says so
        // before anything is written.
        $next = $this->entry()->set('entry.label', 'Krapotin Exemple')->assertSet('announced', [0, 0, 0]);
        $other = Transaction::factory()->on($this->joint)->create(['booked_on' => '2026-03-03', 'amount_cents' => -700, 'label' => 'Krapotin Exemple']);
        $before = $this->committed();
        $next->call('add')->assertHasErrors('entry.category')->assertSee('1 autre(s) opération(s) de même libellé prendront cette catégorie. Validez de nouveau pour l’enregistrer.');
        $this->assertSame($before, $this->committed());
        DB::table('transactions')->where('id', $other->id)->update(['category_id' => $this->restaurants->id, 'category_source' => 'manual']);
        $before = $this->committed();
        $next->call('add')->assertHasErrors('entry.category')->assertSee('Aucune autre opération ne changera, contrairement à ce qui était annoncé. Validez de nouveau pour l’enregistrer.');
        $this->assertSame($before, $this->committed());
        $next->call('add')->assertHasNoErrors()->assertSee('Dépense enregistrée sur « Compte joint », classée en « Alimentation › Courses ».')->assertDontSee('autre(s) opération(s)');
        $this->assertSame([-700, 'Restaurants et cafés', 'manual'], [(int) DB::table('transactions')->where('id', $other->id)->value('amount_cents'), ...$this->classified($other)]);
    }

    public function test_only_an_entry_with_a_category_gives_way_and_only_while_it_is_written(): void
    {
        // How long this connection waits for a lock — nothing set: as long as it takes — and each time it is told to
        // wait less, with what it then holds to at the moment the line of the entry is written.
        $waits = fn (): string => DB::selectOne('show lock_timeout')->lock_timeout;
        $told = [];
        $whileWritten = [];
        DB::listen(function (QueryExecuted $query) use (&$told, &$whileWritten, $waits): void {
            if (str_contains($query->sql, 'lock_timeout') && ! str_starts_with($query->sql, 'show')) {
                $told[] = $query->sql;
            }
            if (str_starts_with($query->sql, 'insert into "transactions"')) {
                $whileWritten[] = $waits();
            }
        });
        $this->assertSame('0', $waits());

        // Without a category, an entry changes no other line and holds nothing another member would wait for in the
        // reverse order: it waits as any writing does, and is told nothing.
        $this->entry()->set('entry.category', '')->set('entry.label', 'Krapotin Exemple')->call('add')->assertHasNoErrors();
        $this->assertSame([[], ['0'], '0'], [$told, $whileWritten, $waits()]);

        // With one, the announcement then the entry are each told once to wait a quarter of a second at most, for the
        // time of their own transaction: undone or committed, the connection waits again as long as it takes.
        $page = $this->entry()->set('entry.label', self::LABEL)->assertSet('announced', [2, 0, 0]);
        $this->assertSame([1, ['0', '250ms'], '0'], [count($told), $whileWritten, $waits()]);
        $page->call('add')->assertHasNoErrors();
        $this->assertSame([2, ['0', '250ms', '250ms'], '0', 0], [count($told), $whileWritten, $waits(), DB::transactionLevel()]);
    }
}
