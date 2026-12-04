<?php

namespace Tests\Feature\Households;

use App\Households\Transition;
use App\Models\Account;
use App\Models\Household;
use App\Models\User;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * AD-024 (A2): a handover of a joint account to a person and a change of the household of that
 * person, at the same moment, in two real processes and two database connections. Both take the
 * row of the person first: whichever comes second waits for the first to end, then reads again who
 * holds what and who belongs where — so that a joint account is never held outside its household.
 *
 * What each does once it comes after the other is told by the other tests of this folder; here,
 * only that it does wait. Both attempts are given up at the end: nothing is left in the journal of
 * administration, which nothing can empty. Data is committed for both processes to see it, hence
 * no testing trait: the test removes what it wrote, on the dedicated test database.
 */
class ConcurrentHouseholdChangeTest extends TestCase
{
    private const HOUSEHOLD = 'Foyer concurrent';

    private const PEOPLE = ['concurrent-holder', 'concurrent-member'];

    private User $holder;

    private User $member;

    private Account $joint;

    protected function setUp(): void
    {
        parent::setUp();
        // Without it these tests fail: a test that did not run is never shown as passed.
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'These tests need the pcntl and posix extensions to run two processes.');

        $this->artisan('migrate')->assertSuccessful();   // brings the test database up to date; destroys nothing
        $this->clean();

        $household = Household::factory()->create(['name' => self::HOUSEHOLD]);
        $this->holder = User::factory()->inHousehold($household)->create(['username' => self::PEOPLE[0]]);
        $this->member = User::factory()->inHousehold($household)->create(['username' => self::PEOPLE[1]]);
        $this->joint = Account::factory()->ownedBy($this->holder)->joint()->opening(0, '2026-01-01')->create();
    }

    protected function tearDown(): void
    {
        $this->clean();

        parent::tearDown();
    }

    private function clean(): void
    {
        $people = DB::table('users')->whereIn('username', self::PEOPLE)->select('id');
        $households = DB::table('households')->where('name', self::HOUSEHOLD)->select('id');
        DB::table('accounts')->whereIn('owner_id', $people)->delete();
        // The categories the household received when it was created, sub-categories first.
        $categories = DB::table('categories')->where(fn ($owned) => $owned->whereIn('household_id', $households)->orWhereIn('user_id', $people));
        (clone $categories)->whereNotNull('parent_id')->delete();
        $categories->delete();
        DB::table('users')->whereIn('username', self::PEOPLE)->delete();
        DB::table('households')->where('name', self::HOUSEHOLD)->delete();
    }

    /**
     * Starts a second process that waits until this one holds the row of the member, then makes
     * its attempt, and gives it up whatever it gave.
     *
     * @return int the process started
     */
    private function behind(callable $attempt): int
    {
        DB::disconnect();   // a connection must not be shared across a fork
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'Could not start a process.');
        if ($pid === 0) {
            $signal = SIGKILL;
            try {
                $until = microtime(true) + 10;
                while (! $this->memberIsHeld()) {
                    if (microtime(true) > $until) {
                        throw new RuntimeException('The first process never held the row.');
                    }
                    usleep(20000);
                }
                DB::beginTransaction();
                try {
                    $attempt();
                    $signal = SIGUSR1;
                } catch (DomainException) {
                    $signal = SIGUSR2;
                }
                DB::rollBack();
            } finally {
                // Leaves at once, without running the end of the test in the child.
                posix_kill(posix_getpid(), $signal);
            }
        }
        DB::reconnect();

        return $pid;
    }

    private function memberIsHeld(): bool
    {
        try {
            DB::select('select id from users where id = ? for no key update nowait', [$this->member->id]);
        } catch (QueryException $busy) {
            if ($busy->getCode() === '55P03') {   // lock_not_available
                return true;
            }
            throw $busy;
        }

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
     * What the second process did once the first one gave up: "done", "refused", or "failed".
     */
    private function outcome(int $pid): string
    {
        pcntl_waitpid($pid, $status);

        return match (pcntl_wtermsig($status)) {
            SIGUSR1 => 'done',
            SIGUSR2 => 'refused',
            default => 'failed',
        };
    }

    private function assertNothingWasWritten(): void
    {
        // Read in the database: the models of this process may still tell what it gave up.
        $household = DB::table('households')->where('name', self::HOUSEHOLD)->sole()->id;
        $this->assertSame(
            [$this->holder->id, $household, $household],
            [DB::table('accounts')->where('id', $this->joint->id)->value('owner_id'), DB::table('users')->where('id', $this->holder->id)->value('household_id'), DB::table('users')->where('id', $this->member->id)->value('household_id')],
        );
        $this->assertSame(0, DB::table('admin_actions')->whereIn('subject_id', [$this->holder->id, $this->member->id])->count());
    }

    public function test_a_change_of_household_waits_for_a_handover_to_that_person(): void
    {
        $member = $this->member->id;
        $pid = $this->behind(fn () => Transition::move(User::query()->findOrFail($member), null));

        DB::beginTransaction();
        Auth::setUser($this->holder);
        $this->joint->handOverTo($member);

        // The handover is not ended: the change of household of who receives stands still behind it.
        $this->assertTrue($this->anotherWaits(), 'The change of household did not wait for the handover.');
        $this->assertSame(0, pcntl_waitpid($pid, $status, WNOHANG));
        DB::rollBack();

        // Given up, it left the member without any joint account: the change of household then went through.
        $this->assertSame('done', $this->outcome($pid));
        $this->assertNothingWasWritten();
    }

    public function test_a_handover_waits_for_the_change_of_household_of_who_receives(): void
    {
        $holder = $this->holder->id;
        $member = $this->member->id;
        $joint = $this->joint->id;
        $pid = $this->behind(function () use ($holder, $member, $joint) {
            Auth::setUser(User::query()->findOrFail($holder));
            Account::query()->findOrFail($joint)->handOverTo($member);
        });

        DB::beginTransaction();
        Transition::move($this->member, null);

        $this->assertTrue($this->anotherWaits(), 'The handover did not wait for the change of household.');
        $this->assertSame(0, pcntl_waitpid($pid, $status, WNOHANG));
        DB::rollBack();

        // Given up, it left the member in the household: the handover then went through.
        $this->assertSame('done', $this->outcome($pid));
        $this->assertNothingWasWritten();
    }
}
