<?php

namespace Tests\Feature\Categories;

use App\Categories\Categorizer;
use App\Imports\CsvProfile;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Import;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use App\Recurring\Detector;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\RunsAnotherProcess;
use Tests\TestCase;
use Throwable;

/**
 * UX-03 (docs/DECISIONS.md AD-034; docs/FINANCE.md R-18): whoever chooses a category holds everything the choice
 * may write before writing any of it, in one order for everybody — the lines by identifier, then their accounts
 * by identifier (Categorizer::hold()). Two members who classify lines of one label at the same moment, selections
 * that overlap, the rules applied again to everything, an import: each waits for the other, and none is given up
 * by the database for having taken the same rows the other way round.
 *
 * Each test makes the two processes meet at the worst moment: the second one writes its first line, then stands
 * still until the first one waits for a lock. Before AD-034 the choice went on to the account, which the first
 * one held while waiting for that line: the database gave one of them up after a second.
 *
 * Synthetic, read on 15 June 2026: two members of a household, two joint accounts whose recurring expenses were
 * worked out, and lines of two labels that nobody classified.
 *
 * Everything is committed for real — two processes and two database connections must see it —, hence no
 * testing trait: the dedicated test database is emptied before and after each test.
 */
class ConcurrentCategorisationTest extends TestCase
{
    use RunsAnotherProcess;

    private User $alice;

    private User $bob;

    private Account $joint;

    private Account $savings;

    /** @var array<string, Transaction> */
    private array $lines = [];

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
        $this->savings = Account::factory()->ownedBy($this->bob)->joint()->opening(0, '2026-01-01')->create(['name' => 'Épargne commune']);
        Auth::setUser($this->alice);
        foreach ([
            'zorglub 1' => [$this->joint, '2026-03-01', -3500, 'Zorglub Exemple'],
            'krapotin 1' => [$this->joint, '2026-03-02', -2000, 'Krapotin Exemple'],
            'zorglub 2' => [$this->joint, '2026-03-03', -1200, 'Zorglub Exemple'],
            'krapotin 2' => [$this->joint, '2026-03-04', -2100, 'Krapotin Exemple'],
            'zorglub 3' => [$this->joint, '2026-03-05', -800, 'Zorglub Exemple'],
            'zorglub elsewhere' => [$this->savings, '2026-03-06', -500, 'Zorglub Exemple'],
        ] as $name => [$account, $on, $cents, $label]) {
            $this->lines[$name] = Transaction::factory()->on($account)->create(['booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
        }
        $this->groceries = Category::query()->where('code', 'food.groceries')->sole();
        $this->restaurants = Category::query()->where('code', 'food.restaurants')->sole();
        // The state accounts rest in once their pages were read: their recurring expenses are worked out.
        Detector::refresh($this->joint);
        Detector::refresh($this->savings);
        Auth::forgetUser();
        $this->assertSame(2, DB::table('accounts')->whereNotNull('detected_on')->count());
        $this->assertSame(array_fill_keys(array_keys($this->lines), [null, null]), $this->classified());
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

    /** A line as its member reads it now. */
    private function line(string $name): Transaction
    {
        return Transaction::query()->findOrFail($this->lines[$name]->id);
    }

    /**
     * Starts a second process in which Bob does this, standing still once he wrote his first line until another
     * connection waits for a lock — the worst moment for the two to meet —, then for that long again.
     */
    private function bob(callable $work, float $thenFor = 0.0): int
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
     * What Alice does meanwhile, once Bob holds his line: how it ended for her, how it ended for Bob, and how
     * long she took.
     *
     * @return array{?Throwable, string, float}
     */
    private function meanwhile(int $pid, string $held, callable $work): array
    {
        $thrown = null;
        $started = microtime(true);
        try {
            $this->assertTrue($this->isHeld('transactions', $this->lines[$held]->id), 'Bob never held his line.');
            Auth::setUser(User::query()->findOrFail($this->alice->id));
            try {
                $work();
            } catch (Throwable $caught) {
                $thrown = $caught;
            }
        } finally {
            $outcome = $this->outcome($pid);
        }

        return [$thrown, $outcome, microtime(true) - $started];
    }

    private function assertNeitherWasGivenUp(?Throwable $thrown, string $outcome): void
    {
        $this->assertNull($thrown, 'What Alice did failed: '.($thrown === null ? '' : $thrown::class.': '.$thrown->getMessage()));
        $this->assertSame('done', $outcome);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_two_members_classifying_two_lines_of_one_label_at_once_are_both_done(): void
    {
        $pid = $this->bob(fn () => $this->line('zorglub 2')->categorise(Category::query()->findOrFail($this->groceries->id)));
        [$thrown, $outcome] = $this->meanwhile($pid, 'zorglub 2', fn () => $this->line('zorglub 1')->categorise(Category::query()->findOrFail($this->restaurants->id)));

        $this->assertNeitherWasGivenUp($thrown, $outcome);
        // Bob's choice first, which the other lines of the label followed; then Alice's: two different choices
        // made by hand for one label teach nothing, and the lines that had learnt the first one lose it (R-18).
        $this->assertSame([
            'zorglub 1' => ['Restaurants et cafés', 'manual'], 'krapotin 1' => [null, null], 'zorglub 2' => ['Courses', 'manual'],
            'krapotin 2' => [null, null], 'zorglub 3' => [null, null], 'zorglub elsewhere' => [null, null],
        ], $this->classified());
        // One version per line at its creation; Bob wrote the four lines of the label, Alice hers and the two that followed Bob.
        $this->assertSame(6 + 4 + 3, DB::table('transaction_versions')->count());
        $this->assertSame(0, DB::table('accounts')->whereNotNull('detected_on')->count());
    }

    public function test_two_selections_that_overlap_the_other_way_round_are_both_done(): void
    {
        $pid = $this->bob(fn () => Transaction::choose([$this->line('krapotin 2'), $this->line('zorglub 2')], Category::query()->findOrFail($this->restaurants->id)));
        [$thrown, $outcome] = $this->meanwhile($pid, 'krapotin 2', fn () => Transaction::choose([$this->line('zorglub 1'), $this->line('krapotin 1')], Category::query()->findOrFail($this->groceries->id)));

        $this->assertNeitherWasGivenUp($thrown, $outcome);
        $this->assertSame([
            'zorglub 1' => ['Courses', 'manual'], 'krapotin 1' => ['Courses', 'manual'], 'zorglub 2' => ['Restaurants et cafés', 'manual'],
            'krapotin 2' => ['Restaurants et cafés', 'manual'], 'zorglub 3' => [null, null], 'zorglub elsewhere' => [null, null],
        ], $this->classified());
    }

    public function test_a_member_who_holds_the_lines_for_long_makes_the_other_wait_and_neither_is_given_up(): void
    {
        // 850 ms: the delay with which, before AD-034, the database gave up the member who was classifying.
        $pid = $this->bob(fn () => $this->line('zorglub 2')->categorise(Category::query()->findOrFail($this->groceries->id)), thenFor: 0.85);
        [$thrown, $outcome, $seconds] = $this->meanwhile($pid, 'zorglub 2', fn () => $this->line('zorglub 1')->categorise(Category::query()->findOrFail($this->restaurants->id)));

        $this->assertNeitherWasGivenUp($thrown, $outcome);
        $this->assertGreaterThan(0.8, $seconds, 'Alice did not wait for Bob.');
        $this->assertSame([['Restaurants et cafés', 'manual'], ['Courses', 'manual'], [null, null]], array_values(array_intersect_key($this->classified(), array_flip(['zorglub 1', 'zorglub 2', 'zorglub 3']))));
    }

    public function test_the_rules_applied_again_to_everything_while_a_member_classifies_a_line_are_both_done(): void
    {
        // Choices the rules have not been applied to yet, so that applying them again writes lines of both labels.
        DB::table('transactions')->whereIn('id', [$this->lines['zorglub 1']->id, $this->lines['krapotin 1']->id])->update(['category_id' => $this->groceries->id, 'category_source' => 'manual']);

        $pid = $this->bob(fn () => $this->line('krapotin 2')->categorise(Category::query()->findOrFail($this->restaurants->id)));
        [$thrown, $outcome] = $this->meanwhile($pid, 'krapotin 2', fn () => Categorizer::recompute());

        $this->assertNeitherWasGivenUp($thrown, $outcome);
        $this->assertSame([
            'zorglub 1' => ['Courses', 'manual'], 'krapotin 1' => ['Courses', 'manual'], 'zorglub 2' => ['Courses', 'learned'],
            'krapotin 2' => ['Restaurants et cafés', 'manual'], 'zorglub 3' => ['Courses', 'learned'], 'zorglub elsewhere' => ['Courses', 'learned'],
        ], $this->classified());
    }

    /** A statement of the joint account that Alice read and is about to confirm: a line of the label, and another. */
    private function statement(): Import
    {
        $import = Import::start(Account::query()->findOrFail($this->joint->id), 'releve.csv', "Date;Libellé;Montant\r\n02/04/2026;Zorglub Exemple;-9,90\r\n03/04/2026;Autre Exemple;-1,00\r\n");
        $import->read(new CsvProfile(
            delimiter: ';', encoding: 'UTF-8', hasHeader: true, skipLines: 0, dateFormat: 'd/m/Y', decimalSeparator: ',', thousandsSeparator: ' ',
            dateColumn: 'Date', labelColumns: ['Libellé'], amountColumn: 'Montant',
        ));

        return $import;
    }

    /** Whoever came second saw what the first had committed: the imported line of the label has the category chosen by hand. */
    private function assertTheImportedLineFollowedTheChoice(): void
    {
        $imported = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('amount_cents', -990)->sole();
        $this->assertSame([$this->groceries->id, 'learned'], [$imported->category_id, $imported->category_source->value]);
        $this->assertSame([['Courses', 'learned'], ['Courses', 'manual'], ['Courses', 'learned']], array_values(array_intersect_key($this->classified(), array_flip(['zorglub 1', 'zorglub 2', 'zorglub 3']))));
        $this->assertSame(8, DB::table('transactions')->count());
    }

    public function test_an_import_confirmed_while_a_member_classifies_a_line_of_its_label_waits_for_the_choice(): void
    {
        // Bob holds the lines of the label and their accounts: the import, which takes the account first, waits for him.
        $pid = $this->bob(fn () => $this->line('zorglub 2')->categorise(Category::query()->findOrFail($this->groceries->id)));
        [$thrown, $outcome] = $this->meanwhile($pid, 'zorglub 2', fn () => $this->statement()->confirm());

        $this->assertNeitherWasGivenUp($thrown, $outcome);
        $this->assertTheImportedLineFollowedTheChoice();
    }

    public function test_a_member_classifying_a_line_while_an_import_of_its_label_is_confirmed_waits_for_the_import(): void
    {
        // Bob starts once the import holds the account: he holds the lines of the label, then waits for the account.
        $pid = $this->elsewhere(function (): void {
            Auth::setUser(User::query()->findOrFail($this->bob->id));
            if (! $this->isHeld('accounts', $this->joint->id)) {
                throw new RuntimeException('The import never held the account. '.$this->others());
            }
            $this->line('zorglub 2')->categorise(Category::query()->findOrFail($this->groceries->id));
        });
        $thrown = null;
        try {
            Auth::setUser(User::query()->findOrFail($this->alice->id));
            $import = $this->statement();
            try {
                DB::transaction(function () use ($import): void {
                    DB::table('accounts')->where('id', $this->joint->id)->lockForUpdate()->value('id');
                    $this->assertTrue($this->anotherWaits(), 'Bob never waited for the import.');
                    $import->confirm();
                });
            } catch (Throwable $caught) {
                $thrown = $caught;
            }
        } finally {
            $outcome = $this->outcome($pid);
        }

        $this->assertNeitherWasGivenUp($thrown, $outcome);
        $this->assertTheImportedLineFollowedTheChoice();
    }

    public function test_a_choice_that_fails_midway_leaves_nothing_behind(): void
    {
        $before = $this->committed();
        Auth::setUser(User::query()->findOrFail($this->alice->id));
        $written = 0;
        DB::listen(function (QueryExecuted $query) use (&$written): void {
            // The line chosen is written, the versions too, and the first lines that follow: then the database fails.
            if (str_starts_with($query->sql, 'insert into "transaction_versions"') && ++$written === 2) {
                throw new RuntimeException('The database failed midway.');
            }
        });

        try {
            Transaction::choose([$this->line('zorglub 1'), $this->line('krapotin 1')], Category::query()->findOrFail($this->groceries->id));
            $this->fail('The choice went through.');
        } catch (RuntimeException $failed) {
            $this->assertSame('The database failed midway.', $failed->getMessage());
        }

        $this->assertSame(2, $written);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($before, $this->committed());
    }

    public function test_the_rules_applied_again_to_everything_that_fail_midway_leave_nothing_behind(): void
    {
        // Choices the rules have not been applied to yet, so that applying them again writes lines of both accounts.
        DB::table('transactions')->whereIn('id', [$this->lines['zorglub 1']->id, $this->lines['krapotin 1']->id])->update(['category_id' => $this->groceries->id, 'category_source' => 'manual']);
        $before = $this->committed();
        Auth::setUser(User::query()->findOrFail($this->alice->id));
        $written = 0;
        DB::listen(function (QueryExecuted $query) use (&$written): void {
            // The lines of one account are written, with their versions: at those of the other, the database fails.
            if (str_starts_with($query->sql, 'insert into "transaction_versions"') && ++$written === 2) {
                throw new RuntimeException('The database failed midway.');
            }
        });

        try {
            Categorizer::recompute();
            $this->fail('The rules were applied.');
        } catch (RuntimeException $failed) {
            $this->assertSame('The database failed midway.', $failed->getMessage());
        }

        $this->assertSame(2, $written);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($before, $this->committed());
    }
}
