<?php

namespace Tests\Feature\Loans;

use App\Livewire\Loans;
use App\Loans\Overview;
use App\Models\Account;
use App\Models\Household;
use App\Models\Loan;
use App\Models\LoanInstalment;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * What the tests of the loans share (REQ-20, AD-022): a synthetic household read on Monday 15 June
 * 2026 — Alice and Bob, two private accounts for Alice, one for Bob and a joint account —, Carol
 * of another household, and an administrator who belongs to none.
 *
 * The loan most tests follow is made up: 10 000,00 borrowed on 5 January 2026 at 5 % a year, repaid
 * in 12 monthly instalments from 5 February 2026. Its schedule (SCHEDULE) was worked out apart from
 * the code under test, with exact fractions: an instalment of 856,07 by the annuity formula, the
 * interest of each month rounded to the cent, half up, and a last instalment of 856,12 that repays
 * the 852,57 left. On the day of the tests five instalments are due, the sixth comes on 5 July.
 */
abstract class LoanCase extends TestCase
{
    use RefreshDatabase;

    /** Each instalment of the loan followed: principal, interest, and what is left to repay after it. */
    protected const SCHEDULE = [
        1 => [81440, 4167, 918560], 2 => [81780, 3827, 836780], 3 => [82120, 3487, 754660], 4 => [82463, 3144, 672197],
        5 => [82806, 2801, 589391], 6 => [83151, 2456, 506240], 7 => [83498, 2109, 422742], 8 => [83846, 1761, 338896],
        9 => [84195, 1412, 254701], 10 => [84546, 1061, 170155], 11 => [84898, 709, 85257], 12 => [85257, 355, 0],
    ];

    protected const DUE = [
        1 => '2026-02-05', 2 => '2026-03-05', 3 => '2026-04-05', 4 => '2026-05-05', 5 => '2026-06-05', 6 => '2026-07-05',
        7 => '2026-08-05', 8 => '2026-09-05', 9 => '2026-10-05', 10 => '2026-11-05', 11 => '2026-12-05', 12 => '2027-01-05',
    ];

    /** What the bank writes when it takes an instalment: a made-up label. */
    protected const DEBIT = 'PRLV SEPA CREDIT EXEMPLE ECHEANCE';

    protected Household $household;

    protected User $alice;

    protected User $bob;

    protected User $carol;

    protected User $admin;

    protected Account $courant;

    protected Account $second;

    protected Account $joint;

    protected Account $bobCourant;

    protected Account $carolCourant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00'));
        // A component under test checks texts in order as a page fetched over HTTP does: escaped like the views.
        Testable::macro('assertSeeInOrder', fn (array $texts, bool $escape = true) => $this->assertSeeHtmlInOrder($escape ? array_map(e(...), $texts) : $texts));

        $this->household = Household::factory()->create();
        $this->alice = User::factory()->inHousehold($this->household)->create(['name' => 'Alice Martin']);
        $this->bob = User::factory()->inHousehold($this->household)->create(['name' => 'Bob Martin']);
        $this->carol = User::factory()->inHousehold(Household::factory()->create())->create(['name' => 'Carol Durand']);
        $this->admin = User::factory()->admin()->create(['name' => 'Dana Admin']);
        $this->courant = Account::factory()->ownedBy($this->alice)->opening(500000, '2025-12-31')->create(['name' => 'Courant Alice']);
        $this->second = Account::factory()->ownedBy($this->alice)->opening(0, '2025-12-31')->create(['name' => 'Second compte Alice']);
        $this->joint = Account::factory()->ownedBy($this->alice)->joint()->opening(300000, '2025-12-31')->create(['name' => 'Compte commun']);
        $this->bobCourant = Account::factory()->ownedBy($this->bob)->opening(0, '2025-12-31')->create(['name' => 'Courant Bob']);
        $this->carolCourant = Account::factory()->ownedBy($this->carol)->opening(0, '2025-12-31')->create(['name' => 'Courant Carol']);
        $this->actingAs($this->alice);
    }

    /**
     * The terms of the loan followed, with what a test changes of them.
     *
     * @param  array<string, mixed>  $changes
     * @return array{name: string, lender: ?string, principal_cents: int, started_on: string, rate_milli_percent: int, instalments: int, frequency: string, payment_cents: ?int, insurance_cents: int, fees_cents: int, first_due_on: string, followed_from: ?string}
     */
    protected function terms(array $changes = []): array
    {
        return $changes + [
            'name' => 'Prêt auto', 'lender' => 'Banque Exemple', 'principal_cents' => 1000000, 'started_on' => '2026-01-05', 'rate_milli_percent' => 5000,
            'instalments' => 12, 'frequency' => 'monthly', 'payment_cents' => null, 'insurance_cents' => 0, 'fees_cents' => 0,
            'first_due_on' => '2026-02-05', 'followed_from' => null,
        ];
    }

    /**
     * The loan followed, entered by the current user on one of their accounts.
     *
     * @param  array<string, mixed>  $changes
     */
    protected function loan(?Account $account = null, array $changes = []): Loan
    {
        return Loan::open($account ?? $this->courant, $this->terms($changes));
    }

    /** A line written by the current user. */
    protected function line(Account $account, string $on, int $cents, string $label = self::DEBIT): Transaction
    {
        return Transaction::factory()->on($account)->create(['booked_on' => $on, 'amount_cents' => $cents, 'label' => $label]);
    }

    /** An instalment by its number, whoever may see it. */
    protected function instalment(Loan $loan, int $number): LoanInstalment
    {
        return LoanInstalment::withoutGlobalScope(VisibleToCurrentUser::class)->where('loan_id', $loan->id)->where('number', $number)->sole();
    }

    /**
     * The schedule as the database holds it: for each number, its day, its four parts, what is left
     * after it and where it comes from.
     *
     * @return array<int, array{string, int, int, int, int, int, string}>
     */
    protected function schedule(Loan $loan): array
    {
        return LoanInstalment::withoutGlobalScope(VisibleToCurrentUser::class)->where('loan_id', $loan->id)->orderBy('number')->get()
            ->mapWithKeys(fn (LoanInstalment $row) => [$row->number => [
                $row->due_on->toDateString(), $row->principal_cents, $row->interest_cents, $row->insurance_cents, $row->fees_cents, $row->balance_after_cents, $row->source,
            ]])->all();
    }

    /**
     * The schedule worked out apart for the loan followed, in the same form.
     *
     * @param  list<int>|null  $numbers  those instalments only
     * @return array<int, array{string, int, int, int, int, int, string}>
     */
    protected function reference(?array $numbers = null, int $insurance = 0): array
    {
        $rows = [];
        foreach ($numbers ?? array_keys(self::SCHEDULE) as $number) {
            [$principal, $interest, $left] = self::SCHEDULE[$number];
            $rows[$number] = [self::DUE[$number], $principal, $interest, $insurance, 0, $left, 'computed'];
        }

        return $rows;
    }

    /**
     * Where each instalment stands for the current user, by number.
     *
     * @return array<int, string>
     */
    protected function states(Loan $loan): array
    {
        return collect(Overview::of($loan, CarbonImmutable::today())['rows'])->mapWithKeys(fn (array $row) => [$row['instalment']->number => $row['state']])->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function figures(Loan $loan): array
    {
        return Overview::of($loan, CarbonImmutable::today())['figures'];
    }

    /**
     * What is left to repay of a loan at the end of a day, for the current user: the loan is read
     * once, as of today, then the answer worked out for that day — the four named values, the one
     * kept, where it comes from and what is to be known of it. The day observed is given as a text.
     *
     * @return array{cents: ?int, origin: string, observed_on: ?string, estimated: bool, missing: int, incoherent: bool, base: ?int, repaid: ?int, theoretical: ?int, payments: ?int, observed: ?int, updated: ?int}
     */
    protected function outstanding(Loan $loan, string $on): array
    {
        $value = Overview::outstandingOn(Overview::read($loan, CarbonImmutable::today()), CarbonImmutable::parse($on));

        return array_replace($value, ['observed_on' => $value['observed_on']?->toDateString()]);
    }

    /**
     * What the history of a loan says, in order, with who decided.
     *
     * @return list<string>
     */
    protected function history(Loan $loan): array
    {
        return array_map(fn (array $entry) => $entry['action'].' — '.$entry['name'], $loan->refresh()->history);
    }

    /**
     * The register as the database holds it, lines and versions: to see that nothing of a loan ever
     * writes, changes or removes a line.
     */
    protected function register(): string
    {
        return DB::table('transactions')->orderBy('id')->get()->toJson().DB::table('transaction_versions')->orderBy('id')->get()->toJson();
    }

    /** The refusal of what the rules do not allow; the test fails if it is accepted. */
    protected function refusal(callable $write): string
    {
        try {
            $write();
        } catch (DomainException $refusal) {
            return $refusal->getMessage();
        }
        $this->fail('What the rules of the loans refuse was accepted.');
    }

    /** An amount as the pages print it: "1 234,56 €". */
    protected function euros(string $amount): string
    {
        return str_replace(' ', "\u{202F}", $amount)."\u{00A0}€";
    }

    /**
     * @param  array<string, string>  $query
     */
    protected function page(User $user, array $query = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Loans::class);
    }
}
