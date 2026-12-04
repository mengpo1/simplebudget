<?php

namespace Tests\Feature\Households;

use App\Households\Transition;
use App\Models\Account;
use App\Models\AdminAction;
use App\Models\Category;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use App\Recurring\Detector;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * AD-024 (A1, A4): a member writes on their private account at the very moment an administrator
 * changes their household — a line corrected, which holds the line before its account; or lines
 * written or removed together, as an import does, which holds the account before its lines. The
 * change must not fail on it — a failure that depends on private data would be a sign to the
 * administrator: it holds the account shared, then the lines, and writes on the account last, so
 * one waits for the other and neither for ever; and should the database give the change up all
 * the same, it is made again, whole.
 *
 * Synthetic, read on 15 June 2026: one member, alone in a household, with one private account whose
 * recurring expenses were worked out, and one line of − 35,00 classified by hand in a common
 * category of the household.
 *
 * Everything is committed for real — two processes and two database connections must see it, and a
 * change made again is one that was committed —, hence no testing trait. The journal of
 * administration then holds lines that nothing can remove: the dedicated test database is emptied
 * before and after each test, and built again by whoever needs it next.
 */
class ConcurrentPrivateLineTest extends TestCase
{
    private Household $household;

    private User $member;

    private Account $private;

    private Transaction $line;

    /** The common category of the household the line is classified in. */
    private string $common;

    protected function setUp(): void
    {
        parent::setUp();
        // Without it these tests fail: a test that did not run is never shown as passed.
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'These tests need the pcntl and posix extensions to run two processes.');

        $this->artisan('db:wipe')->assertSuccessful();
        $this->artisan('migrate')->assertSuccessful();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));

        $this->household = Household::factory()->create(['name' => 'Foyer concurrent']);
        $this->member = User::factory()->inHousehold($this->household)->create(['username' => 'concurrent-member']);
        $this->private = Account::factory()->ownedBy($this->member)->opening(0, '2026-01-01')->create(['name' => 'Courant concurrent']);
        Auth::setUser($this->member);
        $this->line = Transaction::factory()->on($this->private)->create(['booked_on' => '2026-03-01', 'amount_cents' => -3500, 'label' => 'CARTE ZORGLUB']);
        $category = Category::query()->where('code', 'food.groceries')->sole();
        $this->line->categorise($category);
        $this->common = $category->id;
        // The state an account rests in once its pages were read: its recurring expenses are worked out.
        Detector::refresh($this->private);
        Auth::forgetUser();
        $this->assertSame(
            [$this->household->id, '2026-06-15', $this->common, 'manual'],
            [$category->household_id, DB::table('accounts')->where('id', $this->private->id)->value('detected_on'), ...$this->classified()],
        );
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
     * The category of the line and where it came from, as the database holds them.
     *
     * @return array{?string, ?string}
     */
    private function classified(): array
    {
        return array_values((array) DB::table('transactions')->where('id', $this->line->id)->first(['category_id', 'category_source']));
    }

    /** The category of the member alone that stands for an entry of the initial nomenclature, once they belong to no household. */
    private function own(string $code): ?string
    {
        return DB::table('categories')->where('user_id', $this->member->id)->where('code', $code)->value('id');
    }

    /**
     * The journal of administration, as the database holds it.
     *
     * @return list<array{string, string, ?string}> person concerned, action, details
     */
    private function journal(): array
    {
        return DB::table('admin_actions')->join('users', 'users.id', '=', 'admin_actions.subject_id')->orderBy('admin_actions.id')
            ->get(['users.username', 'admin_actions.action', 'admin_actions.details'])
            ->map(fn (object $row) => [$row->username, $row->action, $row->details])->all();
    }

    /**
     * Starts a second process in which the member corrects the amount of their line. Once the line
     * is held, the correction stands still until another connection waits for a lock — the change
     * of household, behind that line —, then goes on to its account and ends.
     *
     * @return int the process started
     */
    private function memberCorrects(int $cents): int
    {
        DB::disconnect();   // a connection must not be shared across a fork
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'Could not start a process.');
        if ($pid === 0) {
            $signal = SIGKILL;
            try {
                Auth::setUser(User::query()->findOrFail($this->member->id));
                // Heard after the guards of the model, which hold the line (Transaction::booted()).
                Transaction::updating(function (): void {
                    if (! $this->anotherWaits()) {
                        throw new RuntimeException('The change of household never waited for the line. '.$this->others());
                    }
                });
                Transaction::query()->findOrFail($this->line->id)->update(['amount_cents' => $cents]);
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

    /**
     * Starts a second process that holds the account, then asks for its line: the order in which
     * an import is written or cancelled (Import::confirm(), Import::cancel()) — the account, then
     * lines that are there. Once the account is held, it stands still until another connection waits
     * for a lock — the change of household —, then asks for the line and ends. Nothing is written.
     *
     * @return int the process started
     */
    private function memberHoldsTheAccountThenTheLine(): int
    {
        DB::disconnect();   // a connection must not be shared across a fork
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'Could not start a process.');
        if ($pid === 0) {
            $signal = SIGKILL;
            try {
                DB::beginTransaction();
                DB::table('accounts')->where('id', $this->private->id)->lockForUpdate()->value('id');
                if (! $this->anotherWaits()) {
                    throw new RuntimeException('The change of household never waited. '.$this->others());
                }
                DB::table('transactions')->where('id', $this->line->id)->lockForUpdate()->value('id');
                DB::commit();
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
     * database giving it up (SIGUSR2), or anything else (SIGKILL), as before the reason was kept.
     */
    private function tells(Throwable $stopped): int
    {
        file_put_contents($this->reason(posix_getpid()), $stopped::class.': '.$stopped->getMessage());

        return $stopped instanceof QueryException ? SIGUSR2 : SIGKILL;
    }

    /** What the other connections to this database are doing, for a second process that waited in vain. */
    private function others(): string
    {
        DB::statement('select pg_stat_clear_snapshot()');
        $seen = DB::select('select pid, state, wait_event_type, wait_event, round(extract(epoch from clock_timestamp() - state_change)::numeric, 1) as seconds, left(query, 90) as query from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid()');

        return 'Other connections: '.($seen === [] ? 'none' : implode(' | ', array_map(
            fn (object $one) => "{$one->pid} {$one->state} ".($one->wait_event_type ?? '-').'/'.($one->wait_event ?? '-')." for {$one->seconds} s [{$one->query}]", $seen,
        ))).'.';
    }

    /** Whether another connection holds the line — or the account, when told so —, asked for up to ten seconds. */
    private function isHeld(bool $account = false): bool
    {
        $until = microtime(true) + 10;
        do {
            try {
                DB::select('select id from '.($account ? 'accounts' : 'transactions').' where id = ? for update nowait', [$account ? $this->private->id : $this->line->id]);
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

    /** Makes the database say what it says when it gives up one of two transactions that wait for each other (SQLSTATE 40P01). */
    private function giveUp(): void
    {
        DB::unprepared('do $$ begin raise exception \'deadlock detected\' using errcode = \'40P01\'; end $$');
    }

    public function test_a_member_corrects_a_private_line_while_their_household_changes(): void
    {
        // The member holds their line, and goes on to its account only once the change of household waits behind them.
        $pid = $this->memberCorrects(-3600);

        $thrown = null;
        try {
            $this->assertTrue($this->isHeld(), 'The member never held the line.');
            // In a transaction of its own: there, a change the database gives up is not made again — and here it
            // must not be given up at all.
            DB::beginTransaction();
            try {
                Transition::move(User::query()->findOrFail($this->member->id), null);
                DB::commit();
            } catch (Throwable $caught) {
                DB::rollBack();
                $thrown = $caught;
            }
        } finally {
            $outcome = $this->outcome($pid);
        }

        // Both went through: neither waited for the other for ever, and the database gave neither up.
        $this->assertNull($thrown, 'The change of household failed: '.$thrown?->getMessage());
        $this->assertSame('done', $outcome);

        // The correction of the member is there — 36,00, in their name —, and the line and each of its versions name
        // the member's own copy of the same entry, chosen by hand as it was.
        $own = $this->own('food.groceries');
        $this->assertNotNull($own);
        $this->assertSame([-3600, $own, 'manual'], [DB::table('transactions')->where('id', $this->line->id)->value('amount_cents'), ...$this->classified()]);
        $this->assertSame(
            [['created', -3500, null, $this->member->id], ['updated', -3500, $own, $this->member->id], ['updated', -3600, $own, $this->member->id]],
            DB::table('transaction_versions')->where('transaction_id', $this->line->id)->orderBy('id')->get()
                ->map(fn (object $version) => [$version->action, $version->amount_cents, $version->category_id, $version->user_id])->all(),
        );
        // The member belongs to no household, which remembers who left it last; the journal says it once; and the
        // recurring expenses of the account are to be worked out again.
        $this->assertSame(
            [null, $this->member->id, null],
            [DB::table('users')->where('id', $this->member->id)->value('household_id'), DB::table('households')->where('id', $this->household->id)->value('vacated_by'), DB::table('accounts')->where('id', $this->private->id)->value('detected_on')],
        );
        $this->assertSame([['concurrent-member', 'household_changed', '« Foyer concurrent » → aucun foyer']], $this->journal());
    }

    public function test_an_account_held_before_its_lines_as_an_import_holds_it_does_not_stop_the_change_either(): void
    {
        // The other order in which a register is written: the account first, then lines that are there. The change of
        // household waits for the account before it holds any line, so neither waits for the other for ever.
        $pid = $this->memberHoldsTheAccountThenTheLine();

        $thrown = null;
        try {
            $this->assertTrue($this->isHeld(account: true), 'The member never held the account.');
            // In a transaction of its own, where a change the database gives up is not made again: it must not be given up.
            DB::beginTransaction();
            try {
                Transition::move(User::query()->findOrFail($this->member->id), null);
                DB::commit();
            } catch (Throwable $caught) {
                DB::rollBack();
                $thrown = $caught;
            }
        } finally {
            $outcome = $this->outcome($pid);
        }

        $this->assertNull($thrown, 'The change of household failed: '.$thrown?->getMessage());
        $this->assertSame('done', $outcome);
        // The change is whole: the member is out, the household remembers them, the line names their own copy of the
        // entry — its amount untouched —, the account is to be worked out again, and the journal says it once.
        $own = $this->own('food.groceries');
        $this->assertNotNull($own);
        $this->assertSame(
            [null, $this->member->id, null, -3500, $own, 'manual'],
            [DB::table('users')->where('id', $this->member->id)->value('household_id'), DB::table('households')->where('id', $this->household->id)->value('vacated_by'),
                DB::table('accounts')->where('id', $this->private->id)->value('detected_on'), DB::table('transactions')->where('id', $this->line->id)->value('amount_cents'), ...$this->classified()],
        );
        $this->assertSame([['concurrent-member', 'household_changed', '« Foyer concurrent » → aucun foyer']], $this->journal());
    }

    public function test_a_change_of_household_the_database_gives_up_is_made_again_whole(): void
    {
        // Given up twice: at the first pass in the middle of what it settles, once the lines are held — where a line
        // being corrected would stop it —, at the second at its last write, the journal. The third goes through.
        $gaveUp = [];
        DB::listen(function (QueryExecuted $query) use (&$gaveUp): void {
            if ($gaveUp === [] && str_starts_with($query->sql, 'select "id" from "transactions"') && str_ends_with($query->sql, 'for update')) {
                $gaveUp[] = 'settling';
                $this->giveUp();
            }
        });
        AdminAction::creating(function () use (&$gaveUp): void {
            if ($gaveUp === ['settling']) {
                $gaveUp[] = 'journal';
                $this->giveUp();
            }
        });

        Transition::move(User::query()->findOrFail($this->member->id), null);

        $this->assertSame(['settling', 'journal'], $gaveUp);
        // Exactly what one change writes, once: the household left and remembered, the initial nomenclature for the
        // member alone — 16 categories and 44 sub-categories —, the line carried over, and one line in the journal
        // that names the household left: nothing of the passes given up outlived them.
        $own = $this->own('food.groceries');
        $this->assertNotNull($own);
        $this->assertSame(
            [null, $this->member->id, 60, $own, 'manual'],
            [DB::table('users')->where('id', $this->member->id)->value('household_id'), DB::table('households')->where('id', $this->household->id)->value('vacated_by'),
                DB::table('categories')->where('user_id', $this->member->id)->count(), ...$this->classified()],
        );
        $this->assertSame([['concurrent-member', 'household_changed', '« Foyer concurrent » → aucun foyer']], $this->journal());
        $this->assertSame([-3500, 2], [DB::table('transactions')->where('id', $this->line->id)->value('amount_cents'), DB::table('transaction_versions')->count()]);
    }

    public function test_a_change_of_household_given_up_every_time_fails_and_writes_nothing(): void
    {
        $passes = 0;
        AdminAction::creating(function () use (&$passes): void {
            $passes++;
            $this->giveUp();
        });
        $stored = fn (): array => array_map(
            fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all(),
            ['users', 'households', 'accounts', 'categories', 'transactions', 'transaction_versions', 'admin_actions'],
        );
        $before = $stored();

        $thrown = null;
        try {
            Transition::move(User::query()->findOrFail($this->member->id), null);
        } catch (QueryException $given) {
            $thrown = $given;
        }

        // Three passes, no more; then the failure is told, and nothing of any pass is kept.
        $this->assertSame(['40P01', 3], [$thrown?->getCode(), $passes]);
        $this->assertSame($before, $stored());
    }
}
