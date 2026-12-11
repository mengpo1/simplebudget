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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * UX-02 (C06; docs/FINANCE.md R-18): the entry form says what a category chosen in it would do to the other
 * lines of the label by recording the entry and undoing it (Transactions::followers()). While it does, it holds
 * what an entry holds: the account, then the lines of the label. A member who classifies one of those lines by
 * hand at that very moment holds the line, then the account: each would wait for the other, and the database
 * would give one of them up — the announcement, or what the member was doing for real. An announcement is never
 * worth that: it waits for nobody for long, gives up, says nothing, and the entry says it when it is validated.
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
    private const LABEL = 'Zorglub Exemple';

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

    /**
     * Every table of the database but the list of its migrations, as another connection reads it: how many rows
     * it holds, and a digest of all of them. Only what was committed is seen from there.
     *
     * @return array<string, string>
     */
    private function committed(): array
    {
        DB::reconnect();
        $stored = [];
        foreach (DB::select("select tablename from pg_tables where schemaname = current_schema() and tablename <> 'migrations' order by tablename") as $table) {
            $stored[$table->tablename] = DB::selectOne('select count(*) || \' row(s) \' || coalesce(md5(string_agg(t::text, \'|\' order by t::text)), \'\') as digest from "'.$table->tablename.'" t')->digest;
        }

        return $stored;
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
     * (Transaction::categorise()): the line, then the account, then the other lines of the label.
     *
     * @param  bool  $afterTheAccountIsHeld  Bob starts once another connection holds the account — the announcement —, and so comes to wait for it first
     * @param  bool  $onceTheLineIsAwaited  Bob holds the line, then stands still until another connection waits for a lock — the announcement, behind that line —, which so waits first
     * @return int the process started
     */
    private function bobClassifies(bool $afterTheAccountIsHeld = false, bool $onceTheLineIsAwaited = false): int
    {
        DB::disconnect();   // a connection must not be shared across a fork
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'Could not start a process.');
        if ($pid === 0) {
            $signal = SIGKILL;
            try {
                Auth::setUser(User::query()->findOrFail($this->bob->id));
                if ($afterTheAccountIsHeld && ! $this->isHeld('accounts', $this->joint->id)) {
                    throw new RuntimeException('The announcement never held the account. '.$this->others());
                }
                $held = false;
                DB::listen(function (QueryExecuted $query) use (&$held, $onceTheLineIsAwaited): void {
                    if ($onceTheLineIsAwaited && ! $held && str_starts_with($query->sql, 'update "transactions"')) {
                        $held = true;
                        if (! $this->anotherWaits()) {
                            throw new RuntimeException('The announcement never waited for the line. '.$this->others());
                        }
                    }
                });
                Transaction::query()->findOrFail($this->first->id)->categorise(Category::query()->findOrFail($this->restaurants->id));
                $signal = SIGUSR1;
            } catch (Throwable $stopped) {
                $signal = $this->tells($stopped);
            } finally {
                // Leaves at once, without running the end of the test in the child.
                posix_kill(posix_getpid(), $signal);
            }
        }
        DB::reconnect();

        return $pid;
    }

    /** The file in which a second process says what stopped it: outcome() reads it into the message of a failure. */
    private function reason(int $pid): string
    {
        return sys_get_temp_dir().'/simplebudget-concurrent-'.$pid.'.txt';
    }

    /**
     * In the second process: writes down what stopped it, and answers the signal it ends with — the
     * database giving it up (SIGUSR2), or anything else (SIGKILL).
     */
    private function tells(Throwable $stopped): int
    {
        file_put_contents($this->reason(posix_getpid()), $stopped::class.': '.$stopped->getMessage());

        return $stopped instanceof \PDOException ? SIGUSR2 : SIGKILL;
    }

    /** What the other connections to this database are doing, for a process that waited in vain. */
    private function others(): string
    {
        DB::statement('select pg_stat_clear_snapshot()');
        $seen = DB::select('select pid, state, wait_event_type, wait_event, round(extract(epoch from clock_timestamp() - state_change)::numeric, 1) as seconds, left(query, 90) as query from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid()');

        return 'Other connections: '.($seen === [] ? 'none' : implode(' | ', array_map(
            fn (object $one) => "{$one->pid} {$one->state} ".($one->wait_event_type ?? '-').'/'.($one->wait_event ?? '-')." for {$one->seconds} s [{$one->query}]", $seen,
        ))).'.';
    }

    /** Whether another connection holds this row, asked for up to ten seconds. */
    private function isHeld(string $table, string $id): bool
    {
        $until = microtime(true) + 10;
        do {
            try {
                DB::select("select id from {$table} where id = ? for update nowait", [$id]);
            } catch (QueryException $busy) {
                if ($busy->getCode() === '55P03') {   // lock_not_available
                    return true;
                }
                throw $busy;
            }
            usleep(20000);
        } while (microtime(true) < $until);

        return false;
    }

    /** Whether another connection to this database is waiting for a lock, asked for up to ten seconds. */
    private function anotherWaits(): bool
    {
        $until = microtime(true) + 10;
        do {
            // Inside a transaction PostgreSQL shows the connections as they were at the first look: a process that
            // reached the database after it — the other one, on a busy machine — would never be seen waiting.
            DB::statement('select pg_stat_clear_snapshot()');
            $waiting = DB::selectOne("select count(*) as n from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid() and wait_event_type = 'Lock'")->n;
            if ($waiting > 0) {
                return true;
            }
            usleep(20000);
        } while (microtime(true) < $until);

        return false;
    }

    /**
     * How the second process ended: "done", "given up" by the database, or "failed" — and then how it
     * left (signal or exit code) and what it said had stopped it, so that a failure names its cause.
     */
    private function outcome(int $pid): string
    {
        pcntl_waitpid($pid, $status);
        $why = '';
        if (is_file($this->reason($pid))) {
            $why = ' — '.file_get_contents($this->reason($pid));
            unlink($this->reason($pid));
        }
        $left = pcntl_wifsignaled($status) ? 'signal '.pcntl_wtermsig($status) : 'exit code '.pcntl_wexitstatus($status);

        return match (pcntl_wtermsig($status)) {
            SIGUSR1 => 'done',
            SIGUSR2 => 'given up'.$why,
            default => "failed ({$left})".$why,
        };
    }

    /**
     * What Bob did is whole, and nothing of the announcement is there: his line under « Restaurants et cafés » by
     * hand, the other line of the label following it (R-18), and no third line. Then the entry of Alice — which
     * announced nothing — says what it does before it does it: another choice made by hand for the label, by
     * which the line that followed Bob's is left without a category.
     */
    private function assertBobWasNotStoppedAndTheEntrySaysWhatItDoes(Testable $page): void
    {
        $this->assertSame(
            [['Restaurants et cafés', 'manual'], ['Restaurants et cafés', 'learned'], 2, 4, null],
            [$this->classified($this->first), $this->classified($this->second), DB::table('transactions')->count(), DB::table('transaction_versions')->count(), DB::table('accounts')->where('id', $this->joint->id)->value('detected_on')],
        );
        $page->assertSet('announced', null)->assertSee('Ce qu\'il leur fera s\'affiche ici', false)->assertDontSee('prendront cette catégorie');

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
        // Bob holds the line, and goes on to the account only once the announcement waits behind him.
        $pid = $this->bobClassifies(onceTheLineIsAwaited: true);

        $thrown = null;
        try {
            $this->assertTrue($this->isHeld('transactions', $this->first->id), 'Bob never held the line.');
            try {
                // The label completes the entry: the announcement holds the account, then asks for the line.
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
        $this->assertBobWasNotStoppedAndTheEntrySaysWhatItDoes($page);
    }

    public function test_a_member_classifying_a_line_is_not_given_up_for_an_announcement_that_holds_the_account(): void
    {
        $page = $this->entry();
        // Bob starts once the announcement holds the account: he holds the line, then waits for the account.
        $pid = $this->bobClassifies(afterTheAccountIsHeld: true);
        // The announcement holds the account, then stands still until Bob waits behind it; then it asks for the line.
        $held = false;
        DB::listen(function (QueryExecuted $query) use (&$held): void {
            if (! $held && str_starts_with($query->sql, 'update "accounts" set "detected_on"')) {
                $held = true;
                if (! $this->anotherWaits()) {
                    throw new RuntimeException('Bob never waited for the account. '.$this->others());
                }
            }
        });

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

        // Bob waited first: the one the database would give up, were they to wait for each other. He is not.
        $this->assertTrue($held, 'The announcement never held the account.');
        $this->assertNull($thrown, 'The page of the entry failed: '.($thrown === null ? '' : $thrown::class.': '.$thrown->getMessage()));
        $this->assertSame('done', $outcome);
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
            ->assertSet('announced', null)->assertSee('Ce qu\'il leur fera s\'affiche ici', false)->assertDontSee('prendront cette catégorie');
        $this->assertSame([1, 0], [$gaveUp, DB::transactionLevel()]);
        $this->assertSame($before, $this->committed());

        // The entry then says what it does before it does it, as for anything the form has not said.
        $page->call('add')->assertHasErrors('entry.category')->assertSee('2 autre(s) opération(s) de même libellé prendront cette catégorie. Validez de nouveau pour l’enregistrer.');
        $this->assertSame($before, $this->committed());
        $page->call('add')->assertHasNoErrors()->assertSee('2 autre(s) opération(s) de même libellé ont pris cette catégorie.');
        $this->assertSame([['Courses', 'learned'], ['Courses', 'learned']], [$this->classified($this->first), $this->classified($this->second)]);
    }
}
