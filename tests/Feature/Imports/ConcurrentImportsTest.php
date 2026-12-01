<?php

namespace Tests\Feature\Imports;

use App\Imports\CsvProfile;
use App\Models\Account;
use App\Models\Import;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two confirmations at the same moment, in two real processes and two database connections:
 * the lock taken on the account makes them follow each other, and the second one is compared
 * with what the first wrote. Data is committed for both processes to see it, hence no testing
 * trait here: the test empties what it wrote, on the dedicated test database.
 */
class ConcurrentImportsTest extends TestCase
{
    /** What these tests write, emptied before and after each of them (the journal of administration is not touched). */
    private const TABLES = ['import_rows', 'imports', 'transaction_versions', 'transactions', 'transfers', 'accounts'];

    private const CSV = "Date;Libellé;Montant\r\n02/02/2026;PRLV LOYER FEVRIER;-700,00\r\n05/02/2026;CB CAFE DE LA GARE;-1,20\r\n05/02/2026;CB CAFE DE LA GARE;-1,20\r\n06/02/2026;VIR SALAIRE EXEMPLE SA;2 500,00\r\n";

    private User $alice;

    private Account $courant;

    protected function setUp(): void
    {
        parent::setUp();
        // Without it these tests fail: a test that did not run is never shown as passed.
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'These tests need the pcntl and posix extensions to run two processes.');

        $this->artisan('migrate')->assertSuccessful();   // brings the test database up to date; destroys nothing
        $this->clean();

        $this->alice = User::factory()->create(['username' => 'concurrent-alice']);
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(0, '2026-01-01')->create();
        $this->actingAs($this->alice);
    }

    protected function tearDown(): void
    {
        $this->clean();

        parent::tearDown();
    }

    private function clean(): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->delete();
        }
        // The private categories this person received when she was created, sub-categories first.
        $categories = DB::table('categories')->whereIn('user_id', DB::table('users')->where('username', 'concurrent-alice')->select('id'));
        (clone $categories)->whereNotNull('parent_id')->delete();
        $categories->delete();
        DB::table('users')->where('username', 'concurrent-alice')->delete();
    }

    private function draft(): Import
    {
        $import = Import::start($this->courant, 'releve.csv', self::CSV);
        $import->read(new CsvProfile(
            delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ',
            dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant',
        ));

        return $import;
    }

    /**
     * Runs each attempt in its own process, all released at the same moment.
     *
     * @param  list<callable(): void>  $attempts
     * @return list<string> "done" or "refused" for each attempt, in order
     */
    private function together(array $attempts): array
    {
        $start = microtime(true) + 0.5;   // every child waits for the same instant
        DB::disconnect();                 // a connection must not be shared across a fork

        $children = [];
        foreach ($attempts as $index => $attempt) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid, 'Could not start a process.');
            if ($pid === 0) {
                $code = 2;
                try {
                    Auth::setUser(User::query()->findOrFail($this->alice->id));
                    time_sleep_until($start);
                    $attempt();
                    $code = 0;
                } catch (DomainException) {
                    $code = 1;
                } finally {
                    // Leaves at once, without running the end of the test in the child.
                    posix_kill(posix_getpid(), $code === 0 ? SIGUSR1 : ($code === 1 ? SIGUSR2 : SIGKILL));
                }
            }
            $children[$index] = $pid;
        }

        $results = [];
        foreach ($children as $index => $pid) {
            pcntl_waitpid($pid, $status);
            $results[$index] = match (pcntl_wtermsig($status)) {
                SIGUSR1 => 'done',
                SIGUSR2 => 'refused',
                default => 'failed',
            };
        }
        DB::reconnect();

        return $results;
    }

    public function test_two_previews_of_one_statement_confirmed_together_write_it_once(): void
    {
        $first = $this->draft();
        $second = $this->draft();
        $this->assertSame(0, DB::table('transactions')->count());

        $results = $this->together([fn () => $first->confirm(), fn () => $second->confirm()]);

        // One wrote the four lines; the other found its preview outdated and wrote nothing.
        sort($results);
        $this->assertSame(['done', 'refused'], $results);
        $this->assertSame(4, DB::table('transactions')->count());
        $this->assertSame([-70000, -120, -120, 250000], DB::table('transactions')->orderBy('amount_cents')->pluck('amount_cents')->all());
        $this->assertSame(['confirmed', 'draft'], DB::table('imports')->orderBy('status')->pluck('status')->all());
        // The one that was refused now says "already there", and confirming it creates nothing.
        $left = Import::query()->where('status', 'draft')->firstOrFail();
        $this->assertSame(['probable' => 4], $left->rows()->get()->countBy(fn ($row) => $row->classification->value)->all());
        $left->confirm();
        $this->assertSame(4, DB::table('transactions')->count());
    }

    public function test_one_draft_confirmed_twice_together_is_written_once(): void
    {
        $draft = $this->draft();

        $results = $this->together([fn () => $draft->confirm(), fn () => Import::query()->findOrFail($draft->id)->confirm(), fn () => Import::query()->findOrFail($draft->id)->confirm()]);

        sort($results);
        $this->assertSame(['done', 'refused', 'refused'], $results);
        $this->assertSame(4, DB::table('transactions')->count());
        $this->assertSame(4, DB::table('transaction_versions')->count());
        $this->assertSame(4, DB::table('import_rows')->where('outcome', 'created')->distinct()->count('transaction_id'));
    }

    public function test_a_confirmation_and_a_cancellation_together_leave_a_coherent_register(): void
    {
        $confirmed = $this->draft();
        $confirmed->confirm();
        $draft = $this->draft();   // previewed after: four probable matches

        $results = $this->together([fn () => $confirmed->cancel(), fn () => $draft->confirm()]);

        $live = DB::table('transactions')->whereNull('deleted_at')->count();
        // Either order is right, and nothing in between: cancel first, then the draft is outdated and refused
        // (no line left); or the draft matched the four lines first, and the cancellation keeps them all.
        $this->assertContains([$results, $live], [[['done', 'refused'], 0], [['done', 'done'], 4]]);
        $this->assertSame(4, DB::table('transactions')->count(), 'Never a fifth line.');
    }
}
