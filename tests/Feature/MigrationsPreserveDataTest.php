<?php

namespace Tests\Feature;

use App\Categories\Nomenclature;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Households\Transition;
use App\Loans\Overview;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Loan;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * AD-014: from LOT-03 on, an installation is updated by `php artisan migrate` and keeps its data.
 * The database is built as LOT-02 left it, filled with synthetic data, then migrated: every row
 * that existed is still there, unchanged, and the application still computes on it.
 *
 * No testing trait here: the test drives the schema itself, on the dedicated test database that
 * Tests\TestCase has checked.
 */
class MigrationsPreserveDataTest extends TestCase
{
    /** The migrations of the installation merged at the end of LOT-02 (commit 887bcb0). */
    private const LOT_02 = [
        '0001_01_01_000000_create_users_table.php',
        '0001_01_01_000001_create_cache_table.php',
        '0001_01_01_000002_create_jobs_table.php',
        '2026_11_30_000000_create_finance_tables.php',
        '2026_11_30_000001_create_admin_actions_table.php',
    ];

    /** What LOT-03 and LOT-04 added: the installation merged at the end of LOT-04 (commit e1e1ea5). */
    private const LOT_03_AND_04 = [
        '2026_12_01_000000_create_import_tables.php',
        '2026_12_02_000000_create_category_tables.php',
    ];

    /** What LOT-05 and LOT-06 added: the installation merged at the end of LOT-06, before the repair of LOT-07. */
    private const LOT_05_AND_06 = [
        '2026_12_03_000000_create_recurrence_tables.php',
        '2026_12_04_000000_create_health_tables.php',
        '2026_12_05_000000_create_loan_tables.php',
    ];

    private const TABLES = ['households', 'users', 'accounts', 'transfers', 'transactions', 'transaction_versions', 'admin_actions', 'sessions'];

    protected function tearDown(): void
    {
        // Nothing of this installation is left behind: the following test classes start again from
        // an empty database, rebuilt by their own trait or by their own call to the migrations.
        $this->artisan('db:wipe');
        RefreshDatabaseState::$migrated = false;

        parent::tearDown();
    }

    public function test_an_installation_of_lot_02_keeps_its_data_through_the_later_migrations(): void
    {
        $this->artisan('db:wipe')->assertSuccessful();
        foreach (self::LOT_02 as $file) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$file}"])->assertSuccessful();
        }
        $this->assertFalse(Schema::hasTable('imports'), 'The starting point is LOT-02, without the tables of LOT-03.');
        $this->assertFalse(Schema::hasColumn('transfers', 'removed_at'));

        $this->fillAsLot02();
        $before = $this->snapshot();
        $this->assertSame([1, 3, 4, 2, 7, 8, 1, 1], array_map(count(...), array_values($before)));

        $this->artisan('migrate')->assertSuccessful();

        $this->assertTrue(Schema::hasTable('imports'));
        $after = $this->snapshot();
        // The only difference allowed: a new column, empty on every row that existed.
        foreach ($after['transfers'] as &$transfer) {
            $this->assertNull($transfer['removed_at']);
            unset($transfer['removed_at']);
        }
        // LOT-04 and LOT-05 add columns as well. A line that existed has the key of the label it was
        // created with, no category, nothing said of it as a fixed charge, and is no exceptional expense;
        // its versions likewise; an account counts as available cash unless it is a savings account,
        // and its recurring expenses are still to be worked out.
        $keys = ['COURSES BIO', 'SALAIRE', 'EPARGNE', 'EPARGNE', 'AJUSTEMENT SOLDE CONSTATE EUR', 'SAISIE PAR ERREUR', 'BOULANGERIE'];
        foreach ($after['transactions'] as $n => &$line) {
            $this->assertSame([$keys[$n], null, null, null, false], [$line['label_key'], $line['category_id'], $line['category_source'], $line['fixed_charge'], $line['exceptional']]);
            unset($line['label_key'], $line['category_id'], $line['category_source'], $line['fixed_charge'], $line['exceptional']);
        }
        foreach ($after['transaction_versions'] as &$version) {
            $this->assertSame([null, null, null, false], [$version['category_id'], $version['category_source'], $version['fixed_charge'], $version['exceptional']]);
            unset($version['category_id'], $version['category_source'], $version['fixed_charge'], $version['exceptional']);
        }
        foreach ($after['accounts'] as &$account) {
            $this->assertSame([$account['type'] !== 'savings', null], [$account['available'], $account['detected_on']]);
            unset($account['available'], $account['detected_on']);
        }
        $this->assertSame([0, 0], [DB::table('recurrences')->count(), DB::table('alerts')->count()]);
        // LOT-06 adds the two tables of the health follow-up and changes nothing that existed: no refund is set
        // against an expense, and nothing is said of any line, that a person did not set or say.
        $this->assertSame([0, 0], [DB::table('reimbursements')->count(), DB::table('health_followups')->count()]);
        // It adds the two tables of the loans as well, empty: no loan, no instalment and no payment of one that a person did not enter.
        $this->assertSame([0, 0], [DB::table('loans')->count(), DB::table('loan_instalments')->count()]);
        // LOT-07 adds the table of what lenders said was left to repay, empty: nothing was observed that a person did not enter.
        $this->assertSame([true, 0], [Schema::hasTable('loan_observations'), DB::table('loan_observations')->count()]);
        // It adds the two tables of the assets valued by hand as well, empty: nothing is owned beside the accounts, and
        // nothing is valued, that a person did not enter — and no wealth is stored anywhere.
        $this->assertSame([true, true, 0, 0], [Schema::hasTable('assets'), Schema::hasTable('asset_valuations'), DB::table('assets')->count(), DB::table('asset_valuations')->count()]);
        // And the four tables of the split of the common expenses, empty: no key, no share and no split of a line that a
        // member did not decide — the household that existed has no key, its common expenses are unsplit, and no part is stored.
        $split = ['split_keys', 'split_key_shares', 'transaction_splits', 'transaction_split_shares'];
        $this->assertSame([true, true, true, true, 0, 0, 0, 0], [...array_map(Schema::hasTable(...), $split), ...array_map(fn (string $table) => DB::table($table)->count(), $split)]);
        // And one column to the households, empty: the one that existed is not said to have been left by its last member.
        foreach ($after['households'] as &$household) {
            $this->assertNull($household['vacated_by']);
            unset($household['vacated_by']);
        }
        // The closing of LOT-08 adds one column to the users, empty: no access of an account that existed was revoked.
        foreach ($after['users'] as &$user) {
            $this->assertNull($user['auth_generation']);
            unset($user['auth_generation']);
        }
        unset($line, $version, $account, $household, $user);
        $this->assertSame($before, $after);

        // The household that existed received the initial categories, common to its members: sub-categories
        // under categories of the same kind, each with its code, none archived. A person without household
        // received them in private; the members of a household received nothing of their own.
        $this->assertSame([1], DB::table('categories')->whereNotNull('household_id')->distinct()->pluck('household_id')->all());
        $this->assertSame(count(Nomenclature::entries()), DB::table('categories')->whereNotNull('code')->whereNull('archived_at')->whereNull('user_id')->count());
        $this->assertSame([3], DB::table('categories')->whereNotNull('user_id')->distinct()->pluck('user_id')->all());
        $this->assertSame(count(Nomenclature::entries()), DB::table('categories')->whereNotNull('code')->whereNull('archived_at')->where('user_id', 3)->whereNull('household_id')->count());
        $this->assertSame(0, DB::table('categories as child')->join('categories as parent', 'parent.id', '=', 'child.parent_id')
            ->where(fn ($wrong) => $wrong->whereColumn('parent.kind', '!=', 'child.kind')->orWhereNotNull('parent.parent_id'))->count());
        // What the new columns hold is constrained too: a kind and a source that exist, one owner, a category with its source.
        $category = ['id' => '55555555-5555-4555-8555-555555555555', 'name' => 'Essai', 'created_at' => now(), 'updated_at' => now()];
        $this->assertSame('23514', $this->sqlState(fn () => DB::table('categories')->insert(['kind' => 'other', 'household_id' => 1] + $category)), 'A kind that does not exist.');
        $this->assertSame('23514', $this->sqlState(fn () => DB::table('categories')->insert(['kind' => 'expense'] + $category)), 'A category of nobody.');
        $this->assertSame('23514', $this->sqlState(fn () => DB::table('categories')->insert(['kind' => 'expense', 'household_id' => 1, 'user_id' => 1] + $category)), 'A category both common and private.');
        DB::table('categories')->insert(['kind' => 'expense', 'user_id' => 1] + $category);
        $first = DB::table('transactions')->where('id', sprintf('00000000-0000-4000-8000-%012d', 1));
        $this->assertSame('23514', $this->sqlState(fn () => (clone $first)->update(['category_id' => $category['id']])), 'A category without its source.');
        $this->assertSame('23514', $this->sqlState(fn () => (clone $first)->update(['category_id' => $category['id'], 'category_source' => 'guess'])), 'A source that does not exist.');
        $this->assertSame('23503', $this->sqlState(fn () => (clone $first)->update(['category_id' => '66666666-6666-4666-8666-666666666666', 'category_source' => 'manual'])), 'A category that does not exist.');
        (clone $first)->update(['category_id' => $category['id'], 'category_source' => 'manual']);
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('categories')->where('id', $category['id'])->delete()), 'A category that a line carries is not erased.');
        (clone $first)->update(['category_id' => null, 'category_source' => null]);
        DB::table('categories')->where('id', $category['id'])->delete();

        // What the new tables hold is constrained: a status that exists, a transaction that exists.
        $import = ['id' => '99999999-9999-4999-8999-999999999999', 'account_id' => '11111111-1111-4111-8111-111111111111', 'user_id' => 1,
            'filename' => 'releve.csv', 'format' => 'csv', 'source_hash' => str_repeat('0', 64), 'created_at' => now(), 'updated_at' => now()];
        $this->assertSame('23514', $this->sqlState(fn () => DB::table('imports')->insert(['status' => 'unknown'] + $import)));
        DB::table('imports')->insert(['status' => 'draft'] + $import);
        $row = ['import_id' => $import['id'], 'position' => 1, 'raw' => '{}'];
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('import_rows')->insert(['transaction_id' => '88888888-8888-4888-8888-888888888888'] + $row)));
        DB::table('import_rows')->insert(['transaction_id' => sprintf('00000000-0000-4000-8000-%012d', 1)] + $row);
        // A statement has one line per position, an import belongs to an account that exists, and a user
        // has one profile per name.
        $this->assertSame('23505', $this->sqlState(fn () => DB::table('import_rows')->insert($row)), 'Two lines at the same position of one import.');
        DB::table('import_rows')->insert(['position' => 2] + $row);
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('imports')->insert(
            ['id' => '77777777-7777-4777-8777-777777777777', 'account_id' => '66666666-6666-4666-8666-666666666666', 'status' => 'draft'] + $import,
        )), 'An import for an account that does not exist.');
        $profile = ['user_id' => 1, 'name' => 'Ma banque', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()];
        DB::table('import_profiles')->insert($profile);
        $this->assertSame('23505', $this->sqlState(fn () => DB::table('import_profiles')->insert($profile)), 'Two profiles of one user under the same name.');
        DB::table('import_profiles')->insert(['user_id' => 2] + $profile);   // another user may use the same name
        $this->assertSame(2, DB::table('import_profiles')->count());
        DB::table('import_profiles')->delete();

        DB::table('imports')->where('id', $import['id'])->delete();   // its lines go with it
        $this->assertSame(0, DB::table('import_rows')->count());

        // What the health tables hold is constrained too. A refund set against an expense: two different lines that
        // exist, a positive amount, nobody named for undoing a relation that holds, and one relation that holds per
        // pair of lines. Since LOT-07 a relation may be undone by nobody: a change of household unties what nobody
        // reaches any more (AD-024).
        // Two lines written for this check, without history, on the archived account: nothing else names them.
        [$paid, $back] = [sprintf('00000000-0000-4000-8000-%012d', 8), sprintf('00000000-0000-4000-8000-%012d', 9)];
        foreach ([[$paid, -2500], [$back, 2500]] as [$id, $cents]) {
            DB::table('transactions')->insert(['id' => $id, 'account_id' => '44444444-4444-4444-8444-444444444444', 'amount_cents' => $cents, 'booked_on' => '2026-03-01', 'label' => 'Essai', 'created_at' => now(), 'updated_at' => now()]);
        }
        $relation = ['expense_id' => $paid, 'refund_id' => $back, 'amount_cents' => 1000, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()];
        $earlier = ['id' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc'] + $relation;
        $later = ['id' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd'] + $relation;
        $this->assertSame('23514', $this->sqlState(fn () => DB::table('reimbursements')->insert(['amount_cents' => 0] + $earlier)), 'A refund of nothing.');
        $this->assertSame('23514', $this->sqlState(fn () => DB::table('reimbursements')->insert(['refund_id' => $paid] + $earlier)), 'A line set against itself.');
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('reimbursements')->insert(['refund_id' => '88888888-8888-4888-8888-888888888888'] + $earlier)), 'A refund that does not exist.');
        $this->assertSame('23514', $this->sqlState(fn () => DB::table('reimbursements')->insert(['undone_by' => 2] + $earlier)), 'Undone by a person while it holds.');
        $this->assertNull($this->sqlState(fn () => DB::table('reimbursements')->insert(['id' => 'abababab-abab-4bab-8bab-abababababab', 'undone_at' => now()] + $relation)), 'Undone by nobody: by a change of household.');
        DB::table('reimbursements')->insert($earlier);
        $this->assertSame('23505', $this->sqlState(fn () => DB::table('reimbursements')->insert($later)), 'Two relations that hold between the same two lines.');
        DB::table('reimbursements')->where('id', $earlier['id'])->update(['undone_at' => now(), 'undone_by' => 2]);
        DB::table('reimbursements')->insert($later);   // once the first is undone, the pair may be set again: the history keeps both
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('transactions')->where('id', $paid)->delete()), 'An expense that a relation names is not erased.');
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('transactions')->where('id', $back)->delete()), 'Nor is a refund.');
        DB::table('reimbursements')->delete();
        // What is said of a line: once per line, a payer that exists, nothing owed, and an author for a follow-up that is over.
        $said = ['transaction_id' => $back, 'updated_by' => 1, 'created_at' => now(), 'updated_at' => now()];
        $this->assertSame('23514', $this->sqlState(fn () => DB::table('health_followups')->insert(['payer' => 'employer'] + $said)), 'A payer that does not exist.');
        $this->assertSame('23514', $this->sqlState(fn () => DB::table('health_followups')->insert(['expected_cents' => -1] + $said)), 'A negative amount expected.');
        $this->assertSame('23514', $this->sqlState(fn () => DB::table('health_followups')->insert(['closed_at' => now()] + $said)), 'A follow-up ended by nobody.');
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('health_followups')->insert(['transaction_id' => '88888888-8888-4888-8888-888888888888'] + $said)), 'A follow-up of no line.');
        DB::table('health_followups')->insert(['payer' => 'mutual', 'expected_cents' => 0] + $said);
        $this->assertSame('23505', $this->sqlState(fn () => DB::table('health_followups')->insert($said)), 'Two follow-ups of one line.');
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('transactions')->where('id', $back)->delete()), 'A line something is said of is not erased.');
        DB::table('health_followups')->delete();
        DB::table('transactions')->whereIn('id', [$paid, $back])->delete();

        // What the loan tables hold is constrained as well. A loan: an account that exists, something borrowed, a rate, a
        // number of instalments and a frequency that are those of a loan, an instalment that pays, no negative insurance or fees.
        $loan = ['id' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', 'account_id' => '11111111-1111-4111-8111-111111111111', 'name' => 'Prêt synthétique',
            'principal_cents' => 1000000, 'started_on' => '2026-01-05', 'rate_milli_percent' => 5000, 'instalments' => 12, 'frequency' => 'monthly',
            'payment_cents' => 85607, 'payment_given' => false, 'insurance_cents' => 0, 'fees_cents' => 0, 'first_due_on' => '2026-02-05', 'history' => '[]',
            'created_at' => now(), 'updated_at' => now()];
        $wrongLoans = [['principal_cents' => 0], ['principal_cents' => 10000000000001], ['rate_milli_percent' => -1], ['rate_milli_percent' => 100001], ['instalments' => 0],
            ['instalments' => 601], ['frequency' => 'weekly'], ['payment_cents' => 0], ['insurance_cents' => -1], ['fees_cents' => -1]];
        foreach ($wrongLoans as $wrong) {
            $this->assertSame('23514', $this->sqlState(fn () => DB::table('loans')->insert($wrong + $loan)), 'A loan out of bounds: '.json_encode($wrong));
        }
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('loans')->insert(['account_id' => '66666666-6666-4666-8666-666666666666'] + $loan)), 'A loan on an account that does not exist.');
        DB::table('loans')->insert($loan);
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('accounts')->where('id', $loan['account_id'])->delete()), 'An account that carries a loan is not erased.');
        // An instalment: of a loan that exists, a rank from 1 held once in its loan, no negative part, a known origin; and
        // its payment — a line that exists, paying one instalment — has its author and its moment, or there is none.
        $instalment = ['id' => 'ffffffff-ffff-4fff-8fff-ffffffffffff', 'loan_id' => $loan['id'], 'number' => 1, 'due_on' => '2026-02-05', 'principal_cents' => 81440,
            'interest_cents' => 4167, 'insurance_cents' => 0, 'fees_cents' => 0, 'balance_after_cents' => 918560, 'source' => 'computed', 'created_at' => now(), 'updated_at' => now()];
        $payment = ['transaction_id' => sprintf('00000000-0000-4000-8000-%012d', 1), 'matched_by' => 1, 'matched_at' => now()];
        $wrongInstalments = [['number' => 0], ['principal_cents' => -1], ['interest_cents' => -1], ['insurance_cents' => -1], ['fees_cents' => -1], ['balance_after_cents' => -1],
            ['source' => 'guessed'], ['transaction_id' => $payment['transaction_id']], ['matched_by' => 1], ['matched_at' => now()]];
        foreach ($wrongInstalments as $wrong) {
            $this->assertSame('23514', $this->sqlState(fn () => DB::table('loan_instalments')->insert($wrong + $instalment)), 'An instalment out of bounds: '.json_encode(array_keys($wrong)));
        }
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('loan_instalments')->insert(['loan_id' => '88888888-8888-4888-8888-888888888888'] + $instalment)), 'An instalment of no loan.');
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('loan_instalments')->insert(['transaction_id' => '88888888-8888-4888-8888-888888888888'] + $payment + $instalment)), 'A payment that does not exist.');
        DB::table('loan_instalments')->insert($payment + $instalment);
        $next = ['id' => '12121212-1212-4212-8212-121212121212', 'number' => 2, 'due_on' => '2031-03-05'] + $instalment;
        $this->assertSame('23505', $this->sqlState(fn () => DB::table('loan_instalments')->insert(['number' => 1] + $next)), 'Two instalments of the same rank in one loan.');
        $this->assertSame('23505', $this->sqlState(fn () => DB::table('loan_instalments')->insert($payment + $next)), 'One line paying two instalments.');
        DB::table('loan_instalments')->insert($next);   // due on a day to come: an instalment is no line of the register
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('transactions')->where('id', $payment['transaction_id'])->delete()), 'A line that pays an instalment is not erased.');
        // What a lender said was left to repay: of a loan that exists, entered by a person who exists, no negative amount
        // and none beyond what a loan may be, one for a day of its loan. Zero is an amount: the loan is repaid.
        $observation = ['id' => '13131313-1313-4313-8313-131313131313', 'loan_id' => $loan['id'], 'observed_on' => '2026-03-31', 'principal_cents' => 760000, 'created_by' => 1,
            'created_at' => now(), 'updated_at' => now()];
        foreach ([['principal_cents' => -1], ['principal_cents' => 10000000000001]] as $wrong) {
            $this->assertSame('23514', $this->sqlState(fn () => DB::table('loan_observations')->insert($wrong + $observation)), 'An observation out of bounds: '.json_encode($wrong));
        }
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('loan_observations')->insert(['loan_id' => '88888888-8888-4888-8888-888888888888'] + $observation)), 'An observation of no loan.');
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('loan_observations')->insert(['created_by' => 999999] + $observation)), 'An observation entered by nobody who exists.');
        foreach (['loan_id', 'observed_on', 'principal_cents', 'created_by'] as $required) {
            $this->assertSame('23502', $this->sqlState(fn () => DB::table('loan_observations')->insert([$required => null] + $observation)), "An observation without its {$required}.");
        }
        DB::table('loan_observations')->insert($observation);
        $this->assertSame('23505', $this->sqlState(fn () => DB::table('loan_observations')->insert(['id' => '14141414-1414-4414-8414-141414141414', 'principal_cents' => 1] + $observation)), 'Two observations of one loan for the same day.');
        DB::table('loan_observations')->insert(['id' => '14141414-1414-4414-8414-141414141414', 'observed_on' => '2026-04-30', 'principal_cents' => 0] + $observation);
        DB::table('loan_observations')->insert(['id' => '15151515-1515-4515-8515-151515151515', 'observed_on' => '2026-05-31', 'principal_cents' => 10000000000000] + $observation);
        // An observation is no line of the register: three are held, and the lines are the seven that were.
        $this->assertSame([3, 7], [DB::table('loan_observations')->count(), DB::table('transactions')->count()]);
        DB::table('loans')->where('id', $loan['id'])->delete();   // its instalments and its observations go with it, and the line they named stays
        $this->assertSame([0, 7], [DB::table('loan_instalments')->count(), DB::table('transactions')->count()]);
        $this->assertSame(0, DB::table('loan_observations')->count());

        // What the tables of the assets hold is constrained as well. An asset: private to a person or common to a household —
        // one of the two, never both and never neither —, of a nature that exists, never archived from a day before it is
        // followed, with its owner and the person who entered it both existing.
        $asset = ['id' => '16161616-1616-4616-8616-161616161616', 'user_id' => 1, 'household_id' => null, 'name' => 'Actif synthétique', 'type' => 'securities',
            'followed_from' => '2026-01-01', 'ended_on' => null, 'history' => '[]', 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()];
        $wrongAssets = [['user_id' => null], ['household_id' => 1], ['type' => 'bank_account'], ['ended_on' => '2025-12-31']];
        foreach ($wrongAssets as $wrong) {
            $this->assertSame('23514', $this->sqlState(fn () => DB::table('assets')->insert($wrong + $asset)), 'An asset out of bounds: '.json_encode($wrong));
        }
        foreach ([['user_id' => 999999], ['user_id' => null, 'household_id' => 999999], ['created_by' => 999999]] as $wrong) {
            $this->assertSame('23503', $this->sqlState(fn () => DB::table('assets')->insert($wrong + $asset)), 'An asset of nobody who exists: '.json_encode($wrong));
        }
        foreach (['name', 'type', 'followed_from', 'history', 'created_by'] as $required) {
            $this->assertSame('23502', $this->sqlState(fn () => DB::table('assets')->insert([$required => null] + $asset)), "An asset without its {$required}.");
        }
        DB::table('assets')->insert($asset);
        // Common to the household, and archived from the very day it is followed from: both are allowed.
        $common = ['id' => '17171717-1717-4717-8717-171717171717', 'user_id' => null, 'household_id' => 1, 'type' => 'real_estate', 'ended_on' => '2026-01-01'] + $asset;
        DB::table('assets')->insert($common);
        // A person who holds an asset, or entered one, is not erased with it: nothing else names this one.
        DB::table('users')->insert(['id' => 4, 'name' => 'Dana Exemple', 'username' => 'dana', 'password' => 'not-a-real-hash', 'is_admin' => false, 'created_at' => now(), 'updated_at' => now()]);
        $held = ['id' => '22222222-1616-4616-8616-161616161616', 'user_id' => 4] + $asset;
        DB::table('assets')->insert($held);
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('users')->where('id', 4)->delete()), 'A person who holds an asset is not erased.');
        DB::table('assets')->where('id', $held['id'])->update(['user_id' => 1, 'created_by' => 4]);
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('users')->where('id', 4)->delete()), 'Nor is a person who entered one.');
        DB::table('assets')->where('id', $held['id'])->delete();
        $this->assertNull($this->sqlState(fn () => DB::table('users')->where('id', 4)->delete()));
        // A valuation: of an asset that exists, entered by a person who exists, no negative value and none beyond what an
        // asset may be worth, one for a day of its asset. Zero is a value: worth nothing, which is not "unknown".
        $valuation = ['id' => '18181818-1818-4818-8818-181818181818', 'asset_id' => $asset['id'], 'valued_on' => '2026-03-31', 'value_cents' => 1234500, 'created_by' => 1,
            'created_at' => now(), 'updated_at' => now()];
        foreach ([['value_cents' => -1], ['value_cents' => 10000000000001]] as $wrong) {
            $this->assertSame('23514', $this->sqlState(fn () => DB::table('asset_valuations')->insert($wrong + $valuation)), 'A valuation out of bounds: '.json_encode($wrong));
        }
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('asset_valuations')->insert(['asset_id' => '88888888-8888-4888-8888-888888888888'] + $valuation)), 'A valuation of no asset.');
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('asset_valuations')->insert(['created_by' => 999999] + $valuation)), 'A valuation entered by nobody who exists.');
        foreach (['asset_id', 'valued_on', 'value_cents', 'created_by'] as $required) {
            $this->assertSame('23502', $this->sqlState(fn () => DB::table('asset_valuations')->insert([$required => null] + $valuation)), "A valuation without its {$required}.");
        }
        DB::table('asset_valuations')->insert($valuation);
        $this->assertSame('23505', $this->sqlState(fn () => DB::table('asset_valuations')->insert(['id' => '19191919-1919-4919-8919-191919191919', 'value_cents' => 1] + $valuation)), 'Two valuations of one asset for the same day.');
        DB::table('asset_valuations')->insert(['id' => '19191919-1919-4919-8919-191919191919', 'valued_on' => '2026-04-30', 'value_cents' => 0] + $valuation);
        DB::table('asset_valuations')->insert(['id' => '20202020-2020-4020-8020-202020202020', 'valued_on' => '2026-05-31', 'value_cents' => 10000000000000] + $valuation);
        DB::table('asset_valuations')->insert(['id' => '21212121-2121-4121-8121-212121212121', 'asset_id' => $common['id']] + $valuation);   // the same day, for another asset
        // A valuation is no line of the register: four are held, and the lines are the seven that were.
        $this->assertSame([4, 7, 8], [DB::table('asset_valuations')->count(), DB::table('transactions')->count(), DB::table('transaction_versions')->count()]);
        DB::table('assets')->whereIn('id', [$asset['id'], $common['id']])->delete();   // their valuations go with them, and nothing else
        $this->assertSame([0, 0, 7], [DB::table('assets')->count(), DB::table('asset_valuations')->count(), DB::table('transactions')->count()]);

        // What the tables of the split of the common expenses hold is constrained as well. A key: of a household that
        // exists, of a reason that exists, defined by a person who exists — or, when it closes a key, by nobody —, and
        // replaced by a person only once it is replaced; one entry stands for a household and a day.
        $key = ['id' => '23232323-2323-4323-8323-232323232323', 'household_id' => 1, 'starts_on' => '2026-02-01', 'reason' => 'defined', 'created_by' => 1,
            'replaced_at' => null, 'replaced_by' => null, 'created_at' => '2026-12-09 10:00:00'];
        foreach ([['reason' => 'automatic'], ['created_by' => null], ['reason' => 'member_left'], ['reason' => 'member_joined'], ['replaced_by' => 2]] as $wrong) {
            $this->assertSame('23514', $this->sqlState(fn () => DB::table('split_keys')->insert($wrong + $key)), 'A key out of bounds: '.json_encode($wrong));
        }
        foreach ([['household_id' => 999999], ['created_by' => 999999], ['replaced_at' => '2026-12-09 11:00:00', 'replaced_by' => 999999]] as $wrong) {
            $this->assertSame('23503', $this->sqlState(fn () => DB::table('split_keys')->insert($wrong + $key)), 'A key of nobody who exists: '.json_encode($wrong));
        }
        foreach (['household_id', 'starts_on', 'reason', 'created_at'] as $required) {
            $this->assertSame('23502', $this->sqlState(fn () => DB::table('split_keys')->insert([$required => null] + $key)), "A key without its {$required}.");
        }
        DB::table('split_keys')->insert($key);
        $this->assertSame('23505', $this->sqlState(fn () => DB::table('split_keys')->insert(['id' => '24242424-2424-4424-8424-242424242424', 'created_by' => 2] + $key)), 'Two keys stand for one day.');
        // Replaced, it makes way for another one — or for the entry that closes it, written by nobody; another day is another entry.
        DB::table('split_keys')->where('id', $key['id'])->update(['replaced_at' => '2026-12-09 11:00:00', 'replaced_by' => 2]);
        $closing = ['id' => '24242424-2424-4424-8424-242424242424', 'reason' => 'member_left', 'created_by' => null] + $key;
        DB::table('split_keys')->insert($closing);
        DB::table('split_keys')->insert(['id' => '25252525-2525-4525-8525-252525252525', 'starts_on' => '2026-03-01'] + $key);
        // A share: of a key and of a person who exist, from nothing to a whole, one for a person in a key.
        $share = ['split_key_id' => $key['id'], 'user_id' => 1, 'share' => 6000];
        foreach ([-1, 10001] as $wrong) {
            $this->assertSame('23514', $this->sqlState(fn () => DB::table('split_key_shares')->insert(['share' => $wrong] + $share)), "A share of {$wrong}.");
        }
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('split_key_shares')->insert(['split_key_id' => '88888888-8888-4888-8888-888888888888'] + $share)), 'A share of no key.');
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('split_key_shares')->insert(['user_id' => 999999] + $share)), 'A share of nobody who exists.');
        $this->assertSame('23502', $this->sqlState(fn () => DB::table('split_key_shares')->insert(['share' => null] + $share)), 'A share that says nothing.');
        DB::table('split_key_shares')->insert([$share, ['user_id' => 2, 'share' => 4000] + $share, ['split_key_id' => '25252525-2525-4525-8525-252525252525', 'share' => 10000] + $share]);
        DB::table('split_key_shares')->insert(['split_key_id' => '25252525-2525-4525-8525-252525252525', 'user_id' => 2, 'share' => 0]);   // a member may have nothing
        $this->assertSame('23505', $this->sqlState(fn () => DB::table('split_key_shares')->insert(['share' => 1] + $share)), 'Two shares of one person in one key.');
        // A person a key names, or who defined or replaced one, is not erased; nor is a household that has keys.
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('users')->where('id', 2)->delete()), 'A person a key names is not erased.');
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('households')->where('id', 1)->delete()), 'A household that has keys is not erased.');

        // The split a person gave one line: of a line and by a person who exist, taken back by a person at a moment —
        // both or neither —, one standing for a line.
        $joint = '00000000-0000-4000-8000-000000000007';
        $given = ['id' => '26262626-2626-4626-8626-262626262626', 'transaction_id' => $joint, 'created_by' => 2, 'removed_at' => null, 'removed_by' => null, 'created_at' => '2026-12-09 10:00:00'];
        foreach ([['removed_at' => '2026-12-09 11:00:00'], ['removed_by' => 1]] as $wrong) {
            $this->assertSame('23514', $this->sqlState(fn () => DB::table('transaction_splits')->insert($wrong + $given)), 'A split taken back by halves: '.json_encode($wrong));
        }
        foreach ([['transaction_id' => '88888888-8888-4888-8888-888888888888'], ['created_by' => 999999], ['removed_at' => '2026-12-09 11:00:00', 'removed_by' => 999999]] as $wrong) {
            $this->assertSame('23503', $this->sqlState(fn () => DB::table('transaction_splits')->insert($wrong + $given)), 'A split of nothing that exists: '.json_encode($wrong));
        }
        foreach (['transaction_id', 'created_by', 'created_at'] as $required) {
            $this->assertSame('23502', $this->sqlState(fn () => DB::table('transaction_splits')->insert([$required => null] + $given)), "A split without its {$required}.");
        }
        DB::table('transaction_splits')->insert($given);
        $this->assertSame('23505', $this->sqlState(fn () => DB::table('transaction_splits')->insert(['id' => '27272727-2727-4727-8727-272727272727'] + $given)), 'Two splits stand for one line.');
        DB::table('transaction_splits')->where('id', $given['id'])->update(['removed_at' => '2026-12-09 11:00:00', 'removed_by' => 1]);
        DB::table('transaction_splits')->insert(['id' => '27272727-2727-4727-8727-272727272727'] + $given);   // the one taken back is history; another stands
        $part = ['transaction_split_id' => $given['id'], 'user_id' => 1, 'share' => 10000];
        foreach ([-1, 10001] as $wrong) {
            $this->assertSame('23514', $this->sqlState(fn () => DB::table('transaction_split_shares')->insert(['share' => $wrong] + $part)), "A share of {$wrong} in the split of a line.");
        }
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('transaction_split_shares')->insert(['transaction_split_id' => '88888888-8888-4888-8888-888888888888'] + $part)), 'A share of no split.');
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('transaction_split_shares')->insert(['user_id' => 999999] + $part)), 'A share of nobody who exists, in the split of a line.');
        DB::table('transaction_split_shares')->insert([$part, ['user_id' => 2, 'share' => 0] + $part]);
        $this->assertSame('23505', $this->sqlState(fn () => DB::table('transaction_split_shares')->insert(['share' => 1] + $part)), 'Two shares of one person in one split.');
        // A line that has a split is not erased; and a split is no line of the register: the lines are the seven that were.
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('transactions')->where('id', $joint)->delete()), 'A line that was given a split is not erased.');
        $this->assertSame([3, 4, 2, 2, 7, 8], array_map(fn (string $table) => DB::table($table)->count(), [...$split, 'transactions', 'transaction_versions']));
        // The shares go with their key or their split, and nothing else does.
        DB::table('transaction_splits')->delete();
        DB::table('split_keys')->delete();
        $this->assertSame([0, 0, 0, 0, 7, 3, 1], array_map(fn (string $table) => DB::table($table)->count(), [...$split, 'transactions', 'users', 'households']));

        // The household remembers the last person to have left it: a person who exists, and who is not erased while it
        // does — nothing else names this one —; or nobody.
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('households')->where('id', 1)->update(['vacated_by' => 999999])), 'A household left last by nobody who exists.');
        DB::table('users')->insert(['id' => 4, 'name' => 'Dana Exemple', 'username' => 'dana', 'password' => 'not-a-real-hash', 'is_admin' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('households')->where('id', 1)->update(['vacated_by' => 4]);
        $this->assertSame('23503', $this->sqlState(fn () => DB::table('users')->where('id', 4)->delete()), 'The last person to have left a household is not erased.');
        DB::table('households')->where('id', 1)->update(['vacated_by' => null]);
        $this->assertNull($this->sqlState(fn () => DB::table('users')->where('id', 4)->delete()));
        $this->assertSame([3, 1, null], [DB::table('users')->count(), DB::table('households')->count(), DB::table('households')->value('vacated_by')]);

        // The journal of administration actions is still protected by its trigger.
        try {
            DB::table('admin_actions')->delete();
            $this->fail('The journal accepted a deletion.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('admin_actions')->count());
        }

        // And the application computes on the migrated data what LOT-02 computed.
        $this->actingAs(User::query()->findOrFail(1));
        $courant = Account::query()->findOrFail('11111111-1111-4111-8111-111111111111');
        // 1 000,00 at the end of 2026-01-01, then - 45,90 + 2 500,00 - 300,00 (transfer) + 12,34 (adjustment);
        // the removed line of - 80,00 does not count.
        $this->assertSame(100000 - 4590 + 250000 - 30000 + 1234, $courant->balanceOn(CarbonImmutable::parse('2026-12-31')));
        $this->assertSame(30000 + 5000, Account::query()->findOrFail('22222222-2222-4222-8222-222222222222')->balanceOn(CarbonImmutable::parse('2026-12-31')));
        $this->assertSame(1, Transfer::query()->whereNotNull('confirmed_at')->count());
        $this->assertSame(1, Transaction::onlyTrashed()->count());
    }

    public function test_an_installation_of_lot_04_keeps_the_fixed_charges_marked_by_hand(): void
    {
        $this->artisan('db:wipe')->assertSuccessful();
        foreach (self::LOT_02 as $file) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$file}"])->assertSuccessful();
        }
        $this->fillAsLot02();
        foreach (self::LOT_03_AND_04 as $file) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$file}"])->assertSuccessful();
        }
        $this->assertFalse(Schema::hasTable('recurrences'), 'The starting point is LOT-04, without the tables of LOT-05.');

        // As LOT-04 stored them: every line is a fixed charge or is not. Two were marked by hand — a purchase, and
        // a line removed since —, and the versions of the purchase tell when: not at first, then yes.
        $id = fn (int $n): string => sprintf('00000000-0000-4000-8000-%012d', $n);
        $marks = fn (string $table, string $key): array => DB::table($table)->orderBy($key)->orderBy('id')->get()->map(fn (object $row) => $row->fixed_charge)->all();
        $this->assertSame(array_fill(0, 7, false), $marks('transactions', 'id'));
        DB::table('transactions')->whereIn('id', [$id(1), $id(6)])->update(['fixed_charge' => true]);
        DB::table('transaction_versions')->insert([
            'transaction_id' => $id(1), 'user_id' => 1, 'action' => 'updated', 'account_id' => '11111111-1111-4111-8111-111111111111',
            'amount_cents' => -4590, 'booked_on' => '2026-02-03', 'label' => 'Courses « Bio » 100 %', 'fixed_charge' => true, 'created_at' => '2026-12-01 10:00:00',
        ]);
        $versions = DB::table('transaction_versions')->count();

        $this->artisan('migrate')->assertSuccessful();

        // A mark made by hand is kept; what was never marked is now "nothing said", free to follow a recurring expense.
        $this->assertSame([true, null, null, null, null, true, null], $marks('transactions', 'id'));
        $this->assertSame([null, true], DB::table('transaction_versions')->where('transaction_id', $id(1))->orderBy('id')->pluck('fixed_charge')->all());
        $this->assertSame([$versions, 1], [DB::table('transaction_versions')->count(), DB::table('transaction_versions')->where('fixed_charge', true)->count()]);
        $this->assertSame([0, 0], [DB::table('transactions')->where('exceptional', true)->count(), DB::table('transaction_versions')->where('exceptional', true)->count()]);
        // The application still counts the marked purchase as a fixed charge of its month, and only it: 45,90.
        $this->actingAs(User::query()->findOrFail(1));
        $february = Analysis::totals(Period::month(2026, 2));
        $this->assertSame([-4590, 1], [$february['fixed_charges'], $february['fixed_count']]);

        // First undo the later isolated category choice migration; this installation has no such choices yet.
        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        $this->assertTrue(Schema::hasColumn('users', 'auth_generation'));

        // The generation of the accesses of an account came last at the closing of LOT-08: it is undone next. Its column
        // goes, and nothing else moves — the users are there, each with everything else it had.
        $users = fn (): array => DB::table('users')->orderBy('id')->get()->map(fn (object $row) => array_diff_key((array) $row, ['auth_generation' => true]))->all();
        $people = $users();
        $this->assertSame([true, 3], [Schema::hasColumn('users', 'auth_generation'), count($people)]);
        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        $this->assertSame([false, true], [Schema::hasColumn('users', 'auth_generation'), Schema::hasColumn('households', 'vacated_by')]);
        $this->assertSame($people, $users());
        $this->assertSame([true, null, null, null, null, true, null], $marks('transactions', 'id'));

        // What a household remembers of its last member to have left came before it (LOT-07): it is undone next. Its
        // column goes, and nothing else moves — the household is there, with its name and its members.
        $split = ['split_keys', 'split_key_shares', 'transaction_splits', 'transaction_split_shares'];
        $households = fn (): array => DB::table('households')->orderBy('id')->get(['id', 'name', 'created_at', 'updated_at'])->map(fn (object $row) => (array) $row)->all();
        $kept = $households();
        $this->assertSame([true, 1], [Schema::hasColumn('households', 'vacated_by'), count($kept)]);
        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        $this->assertSame([false, true, true, true, true], [Schema::hasColumn('households', 'vacated_by'), ...array_map(Schema::hasTable(...), $split)]);
        $this->assertSame([$kept, [1, 1, null]], [$households(), DB::table('users')->orderBy('id')->pluck('household_id')->all()]);
        $this->assertSame([true, null, null, null, null, true, null], $marks('transactions', 'id'));

        // The split of the common expenses came before it: it is undone next. Its four tables go, and nothing else moves.
        $this->assertSame([true, true, true, true], array_map(Schema::hasTable(...), $split));
        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        $this->assertSame([false, false, false, false, true, true], [...array_map(Schema::hasTable(...), $split), Schema::hasTable('assets'), Schema::hasTable('asset_valuations')]);
        $this->assertSame([true, null, null, null, null, true, null], $marks('transactions', 'id'));

        // The assets valued by hand came before it: they are undone next. Their two tables go, and nothing else moves.
        $this->assertSame([true, true], [Schema::hasTable('assets'), Schema::hasTable('asset_valuations')]);
        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        $this->assertSame([false, false, true, true, true], [Schema::hasTable('assets'), Schema::hasTable('asset_valuations'), Schema::hasTable('loan_observations'), Schema::hasTable('loans'), Schema::hasTable('loan_instalments')]);
        $this->assertSame([true, null, null, null, null, true, null], $marks('transactions', 'id'));

        // The observations of what is left to repay of the loans came before them: they are undone next. Their table
        // goes, and nothing else moves.
        $this->assertTrue(Schema::hasTable('loan_observations'));
        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        $this->assertSame([false, true, true, true, true], [Schema::hasTable('loan_observations'), Schema::hasTable('loans'), Schema::hasTable('loan_instalments'), Schema::hasTable('reimbursements'), Schema::hasTable('health_followups')]);
        $this->assertSame([true, null, null, null, null, true, null], $marks('transactions', 'id'));

        // The repair of LOT-07 came before them, and added no table: undoing it changes nothing — what it settled stays settled.
        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        $this->assertSame([true, true, true, true], [Schema::hasTable('loans'), Schema::hasTable('loan_instalments'), Schema::hasTable('reimbursements'), Schema::hasTable('health_followups')]);
        $this->assertSame([true, null, null, null, null, true, null], $marks('transactions', 'id'));

        // The loans of LOT-06 came before it: they are undone next. Their two tables go, and nothing else moves.
        $this->assertSame([true, true], [Schema::hasTable('loans'), Schema::hasTable('loan_instalments')]);
        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        $this->assertSame([false, false, true, true], [Schema::hasTable('loans'), Schema::hasTable('loan_instalments'), Schema::hasTable('reimbursements'), Schema::hasTable('health_followups')]);
        $this->assertSame([true, null, null, null, null, true, null], $marks('transactions', 'id'));

        // The update of LOT-06 is undone first: its two tables go, and nothing else moves.
        $this->assertSame([true, true], [Schema::hasTable('reimbursements'), Schema::hasTable('health_followups')]);
        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        $this->assertSame([false, false, true], [Schema::hasTable('reimbursements'), Schema::hasTable('health_followups'), Schema::hasTable('recurrences')]);
        $this->assertSame([true, null, null, null, null, true, null], $marks('transactions', 'id'));

        // Undone, the update gives LOT-04 its marks back: yes or no, as they were.
        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('recurrences'));
        $this->assertSame([true, false, false, false, false, true, false], $marks('transactions', 'id'));
        $this->assertSame([false, true], DB::table('transaction_versions')->where('transaction_id', $id(1))->orderBy('id')->pluck('fixed_charge')->all());
    }

    public function test_an_installation_of_lot_06_has_its_earlier_changes_of_household_settled(): void
    {
        $this->artisan('db:wipe')->assertSuccessful();
        foreach ([...self::LOT_02, ...self::LOT_03_AND_04, ...self::LOT_05_AND_06] as $file) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$file}"])->assertSuccessful();
        }
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));

        // A synthetic household of two, another household, and a person who belongs to none and has nothing — and a
        // household that has no member any more, as LOT-06 could leave one: nothing says who left it last.
        $martin = Household::factory()->create(['name' => 'Foyer Martin']);
        $durand = Household::factory()->create(['name' => 'Foyer Durand']);
        $empty = Household::factory()->create(['name' => 'Foyer sans membre']);
        $alice = User::factory()->inHousehold($martin)->create(['username' => 'alice']);
        $bob = User::factory()->inHousehold($martin)->create(['username' => 'bob']);
        $erin = User::factory()->create(['username' => 'erin']);
        $joint = Account::factory()->ownedBy($alice)->joint()->opening(100000, '2025-12-31')->create(['name' => 'Compte commun']);
        $own = Account::factory()->ownedBy($bob)->opening(0, '2025-12-31')->create(['name' => 'Courant Bob']);
        $category = fn (Household $household, string $code): string => DB::table('categories')->where('household_id', $household->id)->where('code', $code)->sole()->id;
        // A loan as LOT-06 stored it, on the joint account: 10 000,00 at 5 % over 12 months from the 5th of February,
        // its schedule worked out, no payment set against it.
        $this->actingAs($alice);
        $loan = Loan::open($joint, ['name' => 'Prêt synthétique', 'lender' => 'Banque Exemple', 'principal_cents' => 1000000, 'started_on' => '2026-01-05', 'rate_milli_percent' => 5000,
            'instalments' => 12, 'frequency' => 'monthly', 'payment_cents' => null, 'insurance_cents' => 0, 'fees_cents' => 0, 'first_due_on' => '2026-02-05', 'followed_from' => null]);
        $line = function (User $author, Account $account, string $on, int $cents, string $label, ?string $categoryId = null): Transaction {
            $this->actingAs($author);
            $line = Transaction::factory()->on($account)->create(['booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
            if ($categoryId !== null) {
                $line->categorise(Category::query()->findOrFail($categoryId));
            }

            return $line;
        };

        // While Bob was a member: a certain transfer and a supposed one between the joint account and his own, a
        // refund received on his account set against an expense of the joint account, a purchase of his classified
        // by hand, and three alerts on his account about the categories of the household.
        $out = $line($bob, $joint, '2026-03-01', -50000, 'VIR VERS BOB');
        $in = $line($bob, $own, '2026-03-01', 50000, 'VIR DU COMMUN');
        $certain = Transfer::link($out, $in, confirmed: true);
        $supposedOut = $line($bob, $joint, '2026-03-04', -1200, 'VIR EPARGNE BOB');
        $supposedIn = $line($bob, $own, '2026-03-04', 1200, 'VIR RECU EPARGNE');
        $supposed = Transfer::link($supposedOut, $supposedIn, confirmed: false);
        $clinic = $line($alice, $joint, '2026-03-10', -10000, 'CARTE CLINIQUE DES LILAS', $category($martin, 'health.care'));
        $refund = $line($bob, $own, '2026-03-25', 7000, 'VIR CPAM PARIS');
        $relation = Reimbursement::attach($clinic, $refund, 7000);
        $purchase = $line($bob, $own, '2026-04-02', -4200, 'CARTE ZORGLUB', $category($martin, 'leisure.outings'));
        $alert = fn (int $n, string $categoryId, string $month, string $state): array => [
            'id' => sprintf('aaaaaaaa-aaaa-4aaa-8aaa-%012d', $n), 'account_id' => $own->id, 'type' => 'category_increase',
            'fingerprint' => "category:{$own->id}:{$categoryId}:{$month}", 'category_id' => $categoryId, 'occurred_on' => $month.'-28', 'amount_cents' => -50000,
            'details' => '{}', 'state' => $state, 'decided_by' => $state === 'open' ? null : $bob->id, 'decided_at' => $state === 'open' ? null : '2026-06-01 10:00:00',
            'created_at' => '2026-06-01 09:00:00', 'updated_at' => '2026-06-01 10:00:00',
        ];
        DB::table('alerts')->insert([
            $alert(1, $category($martin, 'food'), '2026-05', 'handled'),
            $alert(2, $category($martin, 'transport'), '2026-04', 'rejected'),
        ]);

        // Then, as LOT-06 did it: his household changed, and nothing else. Since then an alert was raised again on
        // his account, about the same month, under the category of the household he joined.
        DB::table('users')->where('id', $bob->id)->update(['household_id' => $durand->id]);
        DB::table('alerts')->insert($alert(3, $category($durand, 'food'), '2026-05', 'open'));
        $this->actingAs($bob->refresh());
        $this->assertSame([2, 1, null], [Transfer::query()->count(), Transaction::query()->where('transfer_id', $certain->id)->count(), Transaction::query()->findOrFail($purchase->id)->category]);
        $this->assertSame(7000, Reimbursement::consumed($refund->id));
        $this->assertSame(0, Reimbursement::query()->count());

        $rows = fn (string $table, ?callable $only = null): array => DB::table($table)->when($only !== null, $only)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all();
        $ofTheHousehold = fn (): array => [
            array_map(fn (array $row) => array_diff_key($row, ['transfer_id' => true]), $rows('transactions', fn ($lines) => $lines->where('account_id', $joint->id))),
            $rows('transaction_versions', fn ($versions) => $versions->where('account_id', $joint->id)),
            $rows('accounts', fn ($accounts) => $accounts->where('id', $joint->id)),
            $rows('categories', fn ($categories) => $categories->whereNotNull('household_id')),
            $rows('categories', fn ($categories) => $categories->where('user_id', $erin->id)),
            // The users, but for the generation of their accesses, which the closing of LOT-08 adds (below).
            array_map(fn (array $row) => array_diff_key($row, ['auth_generation' => true]), $rows('users')), $rows('admin_actions'),
        ];
        $before = $ofTheHousehold();
        $loans = [$rows('loans'), $rows('loan_instalments')];
        $this->assertSame([1, 12, false], [count($loans[0]), count($loans[1]), Schema::hasTable('loan_observations')]);
        $counts = fn (): array => array_map(fn (string $table) => DB::table($table)->count(), ['transactions', 'transaction_versions', 'reimbursements', 'alerts', 'categories']);
        $counted = $counts();
        $households = $rows('households');
        $this->assertSame([3, false], [count($households), Schema::hasColumn('households', 'vacated_by')]);
        $this->travel(5)->minutes();

        $this->artisan('migrate')->assertSuccessful();

        // The households are what they were, and the update marks none of them: neither the one a member left for
        // another, nor the one that has no member — nobody is made up as the last to have left it, and it stays open.
        $this->assertSame($households, array_map(fn (array $row) => array_diff_key($row, ['vacated_by' => true]), $rows('households')));
        $this->assertSame([null, null, null], array_column($rows('households'), 'vacated_by'));
        $this->assertSame(0, DB::table('users')->where('household_id', $empty->id)->count());

        // The certain transfer is two: the line of the joint account keeps the record, now Alice's, who holds that
        // account; the line of Bob has a record of its own, certain like the first. The supposed one is gone.
        $record = fn (string $lineId): array => array_values((array) DB::table('transfers')->join('transactions', 'transactions.transfer_id', '=', 'transfers.id')
            ->where('transactions.id', $lineId)->first(['transfers.id', 'transfers.created_by', 'transfers.confirmed_at']));
        $this->assertSame([$certain->id, $alice->id, '2026-06-15 12:00:00'], $record($out->id));
        $this->assertSame([$bob->id, '2026-06-15 12:00:00'], array_slice($record($in->id), 1));
        $this->assertNotSame($certain->id, $record($in->id)[0]);
        $this->assertSame([2, 0], [DB::table('transfers')->count(), DB::table('transfers')->where('id', $supposed->id)->count()]);
        $this->assertSame([null, null], DB::table('transactions')->whereIn('id', [$supposedOut->id, $supposedIn->id])->pluck('transfer_id')->all());
        // The refund is free again: the relation is kept, undone by nobody on the day of the update.
        $this->assertSame(
            [$relation->id, '2026-06-15 12:05:00', null],
            array_values((array) DB::table('reimbursements')->sole(['id', 'undone_at', 'undone_by'])),
        );
        // His purchase names the same entry in the household he is in, chosen by hand as it was; and so do his alerts —
        // but for the one whose place was taken since, which keeps what told it apart.
        $this->assertSame([$category($durand, 'leisure.outings'), 'manual'], array_values((array) DB::table('transactions')->where('id', $purchase->id)->first(['category_id', 'category_source'])));
        $this->assertSame([
            [$category($durand, 'food'), "category:{$own->id}:".$category($martin, 'food').':2026-05', 'handled'],
            [$category($durand, 'transport'), "category:{$own->id}:".$category($durand, 'transport').':2026-04', 'rejected'],
            [$category($durand, 'food'), "category:{$own->id}:".$category($durand, 'food').':2026-05', 'open'],
        ], DB::table('alerts')->orderBy('id')->get()->map(fn (object $row) => [$row->category_id, $row->fingerprint, $row->state])->all());
        // No line, no version, no relation and no alert was made or removed, and no category: every one has its equivalent.
        $this->assertSame($counted, $counts());
        // Nothing of the household, of the journal, nor of the person who had nothing to settle was written.
        $this->assertSame($before, $ofTheHousehold());
        // The users have one column more, empty: the update revoked the accesses of none of them.
        $this->assertSame([null, null, null], array_column($rows('users'), 'auth_generation'));

        // The loan and its schedule are what they were, to the byte, and nothing was observed for it: what is left to
        // repay is still read by the payments — none is set, so the 10 000,00 borrowed, five instalments due waiting —
        // beside what the schedule leaves after the fifth: 5 893,91.
        $this->assertSame([$loans, 0], [[$rows('loans'), $rows('loan_instalments')], DB::table('loan_observations')->count()]);
        // And nothing is owned beside the accounts that a person did not enter: the tables of the assets are there, empty.
        $this->assertSame([0, 0], [DB::table('assets')->count(), DB::table('asset_valuations')->count()]);
        // Nor is anything split that a member did not decide: no key was made up for the households whose members changed.
        $this->assertSame([0, 0, 0, 0], array_map(fn (string $table) => DB::table($table)->count(), ['split_keys', 'split_key_shares', 'transaction_splits', 'transaction_split_shares']));
        $this->actingAs($alice);
        $left = Overview::outstandingOn(Overview::read(Loan::query()->findOrFail($loan->id), CarbonImmutable::today()), CarbonImmutable::today());
        $this->assertSame([1000000, 'payments', null, null, 589391, 5], [$left['cents'], $left['origin'], $left['observed'], $left['observed_on'], $left['theoretical'], $left['missing']]);

        // What Bob could not reach is his again, or no longer his at all.
        $this->actingAs($bob->refresh());
        $this->assertSame([1, 0, 'Sorties et culture'], [Transfer::query()->count(), Reimbursement::consumed($refund->id), Transaction::query()->findOrFail($purchase->id)->category?->name]);
        Transfer::query()->sole()->dissolve();
        $this->assertNull(DB::table('transactions')->where('id', $in->id)->value('transfer_id'));

        // The rule is told by the state it finds: applied again to everybody, it writes nothing.
        $everything = fn (): array => array_map(fn (string $table) => $rows($table), ['transfers', 'transactions', 'transaction_versions', 'reimbursements', 'alerts', 'categories', 'accounts', 'users']);
        $settled = $everything();
        $this->travel(5)->minutes();
        User::query()->orderBy('id')->get()->each(fn (User $user) => Transition::settle($user));
        $this->assertSame($settled, $everything());
    }

    /**
     * The closing of LOT-08 adds the generation of the accesses to the users. The installation is the one of the
     * commit before it, with users as the application writes them — a token of "Rester connecté", a second factor,
     * a disabled account, open sessions.
     */
    public function test_the_users_of_an_installation_keep_everything_when_the_generation_of_their_accesses_is_added(): void
    {
        $this->artisan('db:wipe')->assertSuccessful();
        $this->artisan('migrate')->assertSuccessful();
        // Undo the subsequent isolated category choice migration as well as the generation of accesses.
        $this->artisan('migrate:rollback', ['--step' => 2])->assertSuccessful();
        $this->assertFalse(Schema::hasColumn('users', 'auth_generation'), 'The starting point is the installation before the generation of accesses.');

        $at = '2026-12-03 09:00:00';
        $user = fn (int $id, string $username, array $own): array => $own + [
            'id' => $id, 'name' => ucfirst($username).' Exemple', 'username' => $username, 'password' => "not-a-real-hash-{$id}",
            'household_id' => null, 'is_admin' => false, 'password_change_required' => false, 'disabled_at' => null, 'remember_token' => null,
            'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null,
            'created_at' => $at, 'updated_at' => $at,
        ];
        DB::table('households')->insert(['id' => 1, 'name' => 'Foyer synthétique', 'created_at' => $at, 'updated_at' => $at]);
        DB::table('users')->insert([
            $user(1, 'alice', ['household_id' => 1, 'is_admin' => true, 'remember_token' => '1796288400.abc']),
            $user(2, 'bob', ['household_id' => 1, 'two_factor_secret' => 'synthetic-sealed-secret', 'two_factor_recovery_codes' => 'synthetic-sealed-codes', 'two_factor_confirmed_at' => '2026-12-02 08:00:00']),
            $user(3, 'carol', ['disabled_at' => '2026-12-02 18:30:00', 'password_change_required' => true, 'remember_token' => 'synthetic-token-without-date', 'updated_at' => '2026-12-02 18:30:00']),
        ]);
        $session = fn (string $id, ?int $userId): array => ['id' => $id, 'user_id' => $userId, 'ip_address' => '127.0.0.1', 'user_agent' => 'test', 'payload' => 'e30=', 'last_activity' => 1796288400];
        DB::table('sessions')->insert([$session('session-of-alice', 1), $session('session-of-bob', 2), $session('second-session-of-bob', 2), $session('session-of-nobody', null)]);

        $rows = fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all();
        $before = ['users' => $rows('users'), 'sessions' => $rows('sessions'), 'households' => $rows('households')];
        $this->assertSame([3, 4, 1], array_map(count(...), array_values($before)));

        $this->artisan('migrate')->assertSuccessful();

        // The only difference: the new column, empty on each of the three users. Not a row is rewritten.
        $withoutGeneration = fn (array $users): array => array_map(fn (array $row) => array_diff_key($row, ['auth_generation' => true]), $users);
        $this->assertSame([null, null, null], array_column($rows('users'), 'auth_generation'));
        $this->assertSame($before, ['users' => $withoutGeneration($rows('users')), 'sessions' => $rows('sessions'), 'households' => $rows('households')]);

        // And the application acts on these rows: the accesses of Bob are revoked — a generation for him, his two
        // sessions closed —, and nothing of anybody else moves.
        User::query()->findOrFail(2)->revokeAccess();
        $after = $rows('users');
        $this->assertSame([null, 40, null], array_map(fn (array $row) => $row['auth_generation'] === null ? null : strlen($row['auth_generation']), $after));
        $this->assertSame($before['users'], $withoutGeneration($after));
        $this->assertSame(['session-of-alice', 'session-of-nobody'], array_column($rows('sessions'), 'id'));

        // Undo both later migrations: the column goes and nothing else moves.
        $this->artisan('migrate:rollback', ['--step' => 2])->assertSuccessful();
        $this->assertFalse(Schema::hasColumn('users', 'auth_generation'));
        $this->assertSame($before['users'], $rows('users'));
    }

    public function test_isolated_category_choices_preserve_existing_rows_and_refuse_a_lossy_rollback(): void
    {
        $this->artisan('db:wipe')->assertSuccessful();
        foreach (self::LOT_02 as $file) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$file}"])->assertSuccessful();
        }
        $this->fillAsLot02();
        $this->artisan('migrate')->assertSuccessful();
        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();

        $category = DB::table('categories')->where('household_id', 1)->where('code', 'food.groceries')->value('id');
        $this->assertNotNull($category);
        $id = '00000000-0000-4000-8000-000000000001';
        $line = DB::table('transactions')->where('id', $id);
        $history = DB::table('transaction_versions')->where('transaction_id', $id);
        $manual = ['category_id' => $category, 'category_source' => 'manual'];
        $this->assertSame(1, (clone $line)->update($manual));
        $this->assertSame(1, (clone $history)->update($manual));
        $before = $this->snapshot();
        $this->assertSame('23514', $this->sqlState(fn () => (clone $line)->update(['category_source' => 'manual_isolated'])));

        $this->artisan('migrate')->assertSuccessful();
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(1, (clone $line)->update(['category_source' => 'manual_isolated']));
        $migration = require database_path('migrations/2026_12_27_000000_allow_isolated_category_choices.php');
        $refusesRollback = function () use ($migration): void {
            $refusal = null;
            try {
                $migration->down();
            } catch (\RuntimeException $error) {
                $refusal = $error;
            }
            $this->assertInstanceOf(\RuntimeException::class, $refusal);
            $this->assertSame('Restore a backup before rolling back isolated category choices.', $refusal->getMessage());
        };
        $isolated = $this->snapshot();
        $refusesRollback();
        $this->assertSame($isolated, $this->snapshot());

        // Even when only a historical version carries an isolated choice, rollback would lose information.
        (clone $line)->update($manual);
        $this->assertSame(1, (clone $history)->update(['category_source' => 'manual_isolated']));
        $isolated = $this->snapshot();
        $refusesRollback();
        $this->assertSame($isolated, $this->snapshot());
        $this->assertSame(1, (clone $line)->update(['category_source' => 'manual_isolated']));

        // With the original data alone, the migration can be reversed without changing a row.
        (clone $line)->update($manual);
        (clone $history)->update($manual);
        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('23514', $this->sqlState(fn () => (clone $line)->update(['category_source' => 'manual_isolated'])));
    }

    private function sqlState(callable $query): ?string
    {
        try {
            $query();
        } catch (QueryException $refusal) {
            return (string) $refusal->getCode();
        }

        return null;
    }

    /**
     * Synthetic rows written the way LOT-02 stored them, without any model of the current code.
     */
    private function fillAsLot02(): void
    {
        $at = '2026-11-30 10:00:00';
        $stamps = ['created_at' => $at, 'updated_at' => $at];
        [$courant, $livret, $joint, $ancien] = [
            '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222',
            '33333333-3333-4333-8333-333333333333', '44444444-4444-4444-8444-444444444444',
        ];
        [$confirmed, $supposed] = ['aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'];

        DB::table('households')->insert(['id' => 1, 'name' => 'Foyer synthétique'] + $stamps);
        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Alice Exemple', 'username' => 'alice', 'password' => 'not-a-real-hash', 'household_id' => 1, 'is_admin' => true] + $stamps,
            ['id' => 2, 'name' => 'Bob Exemple', 'username' => 'bob', 'password' => 'not-a-real-hash', 'household_id' => 1, 'is_admin' => false] + $stamps,
            ['id' => 3, 'name' => 'Carol Exemple', 'username' => 'carol', 'password' => 'not-a-real-hash', 'household_id' => null, 'is_admin' => false] + $stamps,
        ]);
        $account = fn (string $id, string $name, string $type, ?int $household, ?int $opening, ?string $archivedAt) => [
            'id' => $id, 'owner_id' => 1, 'household_id' => $household, 'name' => $name, 'type' => $type,
            'opening_balance_cents' => $opening, 'opening_balance_on' => $opening === null ? null : '2026-01-01', 'archived_at' => $archivedAt,
        ] + $stamps;
        DB::table('accounts')->insert([
            $account($courant, 'Courant', 'checking', null, 100000, null),
            $account($livret, 'Livret', 'savings', null, 5000, null),
            $account($joint, 'Compte joint', 'checking', 1, null, null),
            $account($ancien, 'Ancien compte', 'checking', null, 0, $at),
        ]);
        DB::table('transfers')->insert([
            ['id' => $confirmed, 'created_by' => 1, 'confirmed_at' => $at] + $stamps,
            ['id' => $supposed, 'created_by' => 1, 'confirmed_at' => null] + $stamps,
        ]);
        $line = fn (int $n, string $accountId, int $cents, string $on, string $label, ?string $transfer = null, string $kind = 'ordinary', ?string $deletedAt = null) => [
            'id' => sprintf('00000000-0000-4000-8000-%012d', $n), 'account_id' => $accountId, 'transfer_id' => $transfer, 'kind' => $kind,
            'amount_cents' => $cents, 'booked_on' => $on, 'label' => $label, 'deleted_at' => $deletedAt,
        ] + $stamps;
        DB::table('transactions')->insert([
            $line(1, $courant, -4590, '2026-02-03', 'Courses « Bio » 100 %'),
            $line(2, $courant, 250000, '2026-02-04', 'Salaire'),
            $line(3, $courant, -30000, '2026-02-05', 'Épargne', $confirmed),
            $line(4, $livret, 30000, '2026-02-05', 'Épargne', $confirmed),
            $line(5, $courant, 1234, '2026-02-10', 'Ajustement : solde constaté 3 166,44 €', null, 'adjustment'),
            $line(6, $courant, -8000, '2026-02-11', 'Saisie par erreur', null, 'ordinary', $at),
            $line(7, $joint, -1500, '2026-02-12', 'Boulangerie', $supposed),
        ]);
        foreach (DB::table('transactions')->orderBy('id')->get() as $n => $stored) {
            DB::table('transaction_versions')->insert([
                'transaction_id' => $stored->id, 'user_id' => 1, 'action' => 'created', 'account_id' => $stored->account_id,
                'amount_cents' => $stored->amount_cents, 'booked_on' => $stored->booked_on, 'label' => $stored->label, 'created_at' => $at,
            ]);
        }
        DB::table('transaction_versions')->insert([
            'transaction_id' => sprintf('00000000-0000-4000-8000-%012d', 6), 'user_id' => 1, 'action' => 'deleted', 'account_id' => $courant,
            'amount_cents' => -8000, 'booked_on' => '2026-02-11', 'label' => 'Saisie par erreur', 'created_at' => $at,
        ]);
        DB::table('admin_actions')->insert(['actor_id' => 1, 'subject_id' => 2, 'action' => 'password_reset', 'details' => null, 'created_at' => $at]);
        // A session open during the update: technical tables are part of the installation too.
        DB::table('sessions')->insert(['id' => 'synthetic-session', 'user_id' => 1, 'ip_address' => '127.0.0.1', 'user_agent' => 'test', 'payload' => 'e30=', 'last_activity' => 1796000000]);
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        $tables = [];
        foreach (self::TABLES as $table) {
            $tables[$table] = DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all();
        }

        return $tables;
    }
}
