<?php

namespace Tests\Feature\Exports;

use App\Enums\AssetType;
use App\Exports\Snapshot;
use App\Models\Account;
use App\Models\Asset;
use App\Models\Loan;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * An export reads the database once, as it stood when the reading began, and writes nothing
 * (App\Exports\Snapshot): a file never mixes two states of the register, and no defect of an export
 * could change a line.
 *
 * Asked of the database itself, outside the transaction the other tests run in — where an export
 * cannot choose how it reads, so that the tests of the files never see this. Hence no testing
 * trait: the one test that needs data commits it for one made-up person, and removes it, on the
 * dedicated test database.
 */
class SnapshotTest extends TestCase
{
    private const PERSON = 'export-snapshot-reader';

    private const READS_ONCE = 'set transaction isolation level repeatable read, read only';

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate')->assertSuccessful();   // brings the test database up to date; destroys nothing
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();

        parent::tearDown();
    }

    /**
     * Removes all that the made-up person holds, whatever a test left of it.
     */
    private function clean(): void
    {
        $people = DB::table('users')->where('username', self::PERSON)->select('id');
        $accounts = DB::table('accounts')->whereIn('owner_id', $people)->select('id');
        $lines = DB::table('transactions')->whereIn('account_id', $accounts)->select('id');
        $loans = DB::table('loans')->whereIn('account_id', $accounts)->select('id');
        $assets = DB::table('assets')->whereIn('user_id', $people)->select('id');

        DB::table('loan_observations')->whereIn('loan_id', $loans)->delete();
        DB::table('loan_instalments')->whereIn('loan_id', $loans)->delete();
        DB::table('loans')->whereIn('account_id', $accounts)->delete();
        DB::table('asset_valuations')->whereIn('asset_id', $assets)->delete();
        DB::table('assets')->whereIn('user_id', $people)->delete();
        DB::table('alerts')->whereIn('account_id', $accounts)->delete();
        DB::table('recurrences')->whereIn('account_id', $accounts)->delete();
        DB::table('transaction_versions')->whereIn('transaction_id', $lines)->delete();
        DB::table('transactions')->whereIn('account_id', $accounts)->delete();
        DB::table('transfers')->whereIn('created_by', $people)->delete();
        DB::table('accounts')->whereIn('owner_id', $people)->delete();
        // The categories the person received when they were created, sub-categories first.
        DB::table('categories')->whereIn('user_id', $people)->whereNotNull('parent_id')->delete();
        DB::table('categories')->whereIn('user_id', $people)->delete();
        DB::table('users')->where('username', self::PERSON)->delete();
    }

    public function test_an_export_reads_one_state_of_the_database_and_cannot_write(): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $settings = fn (): array => [
            DB::selectOne('show transaction_isolation')->transaction_isolation,
            DB::selectOne('show transaction_read_only')->transaction_read_only,
        ];
        $outside = $settings();
        $inside = null;

        Snapshot::read(function () use (&$inside, $settings) {
            $inside = $settings();
        });

        $this->assertSame(['read committed', 'off'], $outside);
        $this->assertSame(['repeatable read', 'on'], $inside);
        // The choice ends with the reading: what comes next reads and writes as usual.
        $this->assertSame(['read committed', 'off'], $settings());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_the_database_itself_refuses_a_write_during_an_export(): void
    {
        try {
            Snapshot::read(fn () => DB::statement('create table export_snapshot_probe (id integer)'));
            $this->fail('A write was accepted during an export.');
        } catch (QueryException $refusal) {
            // 25006: read_only_sql_transaction.
            $this->assertSame('25006', $refusal->getCode());
        }

        $this->assertSame(0, DB::transactionLevel());
        $this->assertNull(DB::selectOne("select to_regclass('export_snapshot_probe') as found")->found);
    }

    /**
     * Inside a transaction that is already open, the reading is part of it and reads as it does:
     * PostgreSQL only lets a transaction choose before its first query.
     */
    public function test_inside_another_transaction_an_export_reads_as_that_transaction_does(): void
    {
        $inside = null;

        DB::transaction(function () use (&$inside) {
            DB::selectOne('select 1 as one');
            Snapshot::read(function () use (&$inside) {
                $inside = [DB::selectOne('show transaction_isolation')->transaction_isolation, DB::selectOne('show transaction_read_only')->transaction_read_only];
            });
        });

        $this->assertSame(['read committed', 'off'], $inside);
    }

    /**
     * The three files, asked as a browser asks them, of data that is really in the database: each
     * is written whole inside such a reading — so nothing on the way to a file writes anything, and
     * every query of an export reads the same state.
     */
    public function test_each_file_is_written_whole_inside_one_reading_that_cannot_write(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));
        $reader = User::factory()->create(['name' => 'Lecteur Instantané', 'username' => self::PERSON]);
        $this->actingAs($reader);
        $checking = Account::factory()->ownedBy($reader)->create(['name' => 'Compte instantané']);
        $savings = Account::factory()->ownedBy($reader)->create(['name' => 'Livret instantané']);
        $line = Transaction::factory()->on($checking)->create(['booked_on' => '2026-03-02', 'amount_cents' => -4242, 'label' => 'Ligne instantanée']);
        $line->update(['label' => 'Ligne instantanée corrigée']);
        Transfer::between($checking, $savings, 30000, CarbonImmutable::parse('2026-04-01'), 'Vers le livret instantané');
        $loan = Loan::open($checking, [
            'name' => 'Prêt instantané', 'lender' => null, 'principal_cents' => 1000000, 'started_on' => '2026-01-05', 'rate_milli_percent' => 5000,
            'instalments' => 12, 'frequency' => 'monthly', 'payment_cents' => null, 'insurance_cents' => 0, 'fees_cents' => 0, 'first_due_on' => '2026-02-05', 'followed_from' => null,
        ]);
        $loan->addObservation(CarbonImmutable::parse('2026-05-31'), 589391);
        Asset::open('Bien instantané', AssetType::Other, CarbonImmutable::parse('2026-01-01'), false)->addValuation(CarbonImmutable::parse('2026-02-01'), 123400);
        $this->assertSame(0, DB::transactionLevel());

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $asked = [
            [route('exports.transactions'), ['format' => 'csv'], ['Ligne instantanée corrigée', 'Ligne instantanée', '-42,42', 'Vers le livret instantané']],
            [route('exports.transactions'), ['format' => 'json'], ['Ligne instantanée corrigée', '"amount_cents":-4242', '"nature":"internal_transfer"']],
            [route('exports.transactions'), ['format' => 'json', 'ids' => $line->id], ['"filters":{"selection":true,"count":1,']],
            [route('exports.data'), [], ['Compte instantané', 'Ligne instantanée corrigée', 'Prêt instantané', '"principal_cents":589391', 'Bien instantané', '"value_cents":123400']],
        ];

        foreach ($asked as [$address, $form, $said]) {
            $answer = $this->post($address, $form)->assertOk();
            $queries = [];
            $file = $answer->streamedContent();

            foreach ($said as $text) {
                $this->assertStringContainsString($text, $file);
            }
            // The reading is chosen first, once, and everything else is read after it: nothing but reads.
            $this->assertSame(self::READS_ONCE, $queries[0]);
            $this->assertSame(1, count(array_keys($queries, self::READS_ONCE, true)));
            $this->assertGreaterThan(2, count($queries));
            foreach (array_slice($queries, 1) as $sql) {
                $this->assertMatchesRegularExpression('/^select /i', $sql);
            }
            $this->assertSame(0, DB::transactionLevel());
        }
    }
}
