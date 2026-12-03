<?php

namespace Tests\Feature\Loans;

use App\Finance\Analysis;
use App\Finance\Flows;
use App\Finance\Period;
use App\Loans\ScheduleImport;
use App\Models\Account;
use App\Models\Loan;
use App\Models\Recurrence;
use App\Models\Transaction;
use App\Recurring\Detector;
use App\Recurring\Overview as Recurring;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A loan changes no total (AD-022, R-20, R-23): the whole instalment stays one expense of the bank
 * side, counted once — in the expenses, and once in the fixed charges when a person follows it as
 * one. Entering a loan, setting payments against its instalments, correcting, recalculating,
 * importing or ending it writes no line and moves no figure of App\Finance; an instalment to come
 * counts nowhere.
 *
 * The register is synthetic: a salary of 2 500,00 at the end of each month, groceries, and the
 * instalment of the loan of LoanCase — 856,07 — taken on the 5th from February to June 2026.
 */
class LoanTotalsTest extends LoanCase
{
    /** @var array<int, Transaction> */
    private array $paid = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([1 => '2026-02-05', 2 => '2026-03-05', 3 => '2026-04-06', 4 => '2026-05-05', 5 => '2026-06-05'] as $number => $on) {
            $this->paid[$number] = $this->line($this->courant, $on, -85607);
        }
        foreach (['2026-01-28', '2026-02-27', '2026-03-27', '2026-04-28', '2026-05-28'] as $on) {
            $this->line($this->courant, $on, 250000, 'VIR SEPA EMPLOYEUR EXEMPLE');
        }
        $this->line($this->courant, '2026-05-09', -6410, 'CARTE EPICERIE EXEMPLE');
        $this->line($this->joint, '2026-05-12', -12000, 'CARTE EPICERIE EXEMPLE');
        // The detection proposes the instalment as a monthly expense; Alice follows it as a fixed charge.
        Detector::refreshVisible();
        Recurrence::query()->where('account_id', $this->courant->id)->sole()->confirm(fixedCharge: true, subscription: false);
    }

    /**
     * Everything App\Finance and the fixed charges tell the current user, for each month of 2026, the
     * year, and today — as one text, so that a single figure that moved would show.
     */
    private function everything(): string
    {
        $year = Period::year(2026);
        $accounts = Account::query()->orderBy('id')->get();

        return json_encode([
            'months' => array_map(fn (int $month) => Analysis::totals(Period::month(2026, $month)), range(1, 12)),
            'year' => Analysis::totals($year),
            'courant' => Analysis::totals($year, [$this->courant]),
            'categories' => Analysis::byCategory($year),
            'monthly' => Analysis::monthly($year->from, $year->to),
            'flows' => Flows::between($year->from, $year->to),
            'cash' => Analysis::liquidity(CarbonImmutable::today()),
            'balances' => $accounts->map(fn (Account $account) => [$account->id, $account->balanceOn()])->all(),
            'recurring' => array_map(fn (array $row) => [$row['recurrence']->id, $row['count'], $row['paid'], $row['monthly'], $row['yearly']], Recurring::of(null, CarbonImmutable::today())),
        ], JSON_THROW_ON_ERROR);
    }

    public function test_nothing_a_loan_does_moves_a_total_or_writes_a_line(): void
    {
        // Before any loan. May: 2 500,00 received; 856,07 + 64,10 + 120,00 spent; one fixed charge of 856,07; 1 643,93 left after it.
        $may = Analysis::totals(Period::month(2026, 5));
        $this->assertSame([250000, -(85607 + 6410 + 12000), -85607, 1, 250000 - 85607], [$may['income'], $may['expense'], $may['fixed_charges'], $may['fixed_count'], $may['left_after_fixed_charges']]);
        $year = Analysis::totals(Period::year(2026));
        // The year so far: five salaries, five instalments and the groceries; five fixed charges.
        $this->assertSame([5 * 250000, -(5 * 85607 + 6410 + 12000), -5 * 85607, 5], [$year['income'], $year['expense'], $year['fixed_charges'], $year['fixed_count']]);
        $before = $this->everything();
        $register = $this->register();
        $lines = DB::table('transactions')->count();

        // The loan is entered, with an insurance and fees; a second one on the joint account.
        $loan = $this->loan(null, ['insurance_cents' => 1250, 'fees_cents' => 15000]);
        $joint = $this->loan($this->joint, ['name' => 'Prêt commun']);
        $this->assertSame($before, $this->everything());

        // Each instalment due is set against the line the bank wrote — a line already counted as a fixed charge.
        foreach ($this->paid as $number => $line) {
            $loan->match($this->instalment($loan, $number), $line);
        }
        // The bank took 856,07 each time for 868,57 expected with the insurance: five payments of 4 280,35 in all are set,
        // each for a part of its instalment — 5 × 868,57 = 4 342,85 expected —, and none counts for the parts of one.
        $this->assertSame([0, 5 * 85607, ['count' => 5, 'paid' => 5 * 85607, 'expected' => 5 * 86857]], [$this->figures($loan)['matched']['count'], $this->figures($loan)['matched']['paid'], $this->figures($loan)['partial']]);
        $this->assertSame($before, $this->everything());
        $may = Analysis::totals(Period::month(2026, 5));
        // Still one fixed charge of 856,07 in May, and the same expenses: the instalment is not counted twice.
        $this->assertSame([-(85607 + 6410 + 12000), -85607, 1, 250000 - 85607], [$may['expense'], $may['fixed_charges'], $may['fixed_count'], $may['left_after_fixed_charges']]);

        // Corrected, recalculated, repaid early on a day to come, replaced by the schedule of a lender, detached, ended, reopened.
        $loan->correct($this->instalment($loan, 5), CarbonImmutable::parse('2026-06-05'), 82806, 2801, 1250, 0);
        $loan->recalculate($this->instalment($loan, 5));
        $loan->repayEarly(CarbonImmutable::parse('2026-09-20'), 100000, 2500);
        $loan->amend($this->terms(['rate_milli_percent' => 4500, 'insurance_cents' => 1500]));
        $read = ScheduleImport::read("Date;Capital;Interets\n05/02/2026;5000,00;41,67\n05/03/2026;5000,00;20,83\n", ['delimiter' => ';', 'encoding' => 'UTF-8', 'has_header' => '1', 'skip_lines' => '0', 'date_format' => 'd/m/Y', 'decimal_separator' => ',', 'thousands_separator' => '', 'date' => 'Date', 'principal' => 'Capital', 'interest' => 'Interets'], $loan);
        $loan->replaceSchedule(array_map(fn (array $row) => ['due_on' => $row['due_on'], 'principal' => $row['principal'], 'interest' => $row['interest'], 'insurance' => $row['insurance'], 'fees' => $row['fees'], 'balance' => $row['balance']], $read['rows']));
        $loan->unmatch($this->instalment($loan, 1));
        $loan->end(CarbonImmutable::today());
        $loan->reopen();
        $joint->recalculate();
        $this->assertSame($before, $this->everything());

        // Not one line was written, changed or removed, and none was made: the register is what it was, to the byte.
        $this->assertSame($register, $this->register());
        $this->assertSame($lines, DB::table('transactions')->count());
        $this->assertSame(2, Loan::query()->count());
    }

    public function test_an_instalment_to_come_counts_nowhere_before_it_is_really_paid(): void
    {
        $loan = $this->loan();
        $lines = DB::table('transactions')->count();
        // Seven instalments are planned from July 2026 to January 2027: no month to come holds any expense.
        $this->assertSame(array_fill(1, 5, 'unmatched') + array_fill(6, 7, 'planned'), $this->states($loan));
        foreach ([7, 8, 12] as $month) {
            $totals = Analysis::totals(Period::month(2026, $month));
            $this->assertSame([0, 0, 0, 0, null], [$totals['income'], $totals['expense'], $totals['fixed_charges'], $totals['fixed_count'], $totals['left_after_fixed_charges']]);
        }
        $cash = Analysis::liquidity(CarbonImmutable::today())['total'];

        // The 10th of July: the sixth instalment is due, and the bank has written nothing yet. It waits; nothing was spent
        // in July, cash did not move, and no line was made for it.
        $this->travelTo('2026-07-10 12:00');
        $this->assertSame('unmatched', $this->states($loan)[6]);
        $july = Analysis::totals(Period::month(2026, 7));
        $this->assertSame([0, 0, 0, null], [$july['expense'], $july['fixed_charges'], $july['fixed_count'], $july['left_after_fixed_charges']]);
        $this->assertSame([$cash, $lines], [Analysis::liquidity(CarbonImmutable::today())['total'], DB::table('transactions')->count()]);

        // Once the bank has taken it, the line counts — as any line does, once — and the instalment is paid by it.
        $taken = $this->line($this->courant, '2026-07-06', -85607);
        $loan->match($this->instalment($loan, 6), $taken);
        $july = Analysis::totals(Period::month(2026, 7));
        $this->assertSame([-85607, -85607, 1, 'paid'], [$july['expense'], $july['fixed_charges'], $july['fixed_count'], $this->states($loan)[6]]);
        $this->assertSame([$cash - 85607, $lines + 1], [Analysis::liquidity(CarbonImmutable::today())['total'], DB::table('transactions')->count()]);
    }

    public function test_what_a_lender_says_is_left_to_repay_moves_no_total_and_writes_no_line(): void
    {
        // The five instalments due are paid by the five lines the bank wrote, to the cent.
        $loan = $this->loan();
        foreach ($this->paid as $number => $line) {
            $loan->match($this->instalment($loan, $number), $line);
        }
        $kept = fn (): array => [$this->figures($loan)['outstanding']['cents'], $this->figures($loan)['outstanding']['origin']];
        // By the payments: 10 000,00 − (814,40 + 817,80 + 821,20 + 824,63 + 828,06) = 10 000,00 − 4 106,09 = 5 893,91.
        $this->assertSame([589391, 'payments'], $kept());
        $before = $this->everything();
        $register = $this->register();
        $lines = DB::table('transactions')->count();
        $cash = Analysis::liquidity(CarbonImmutable::today())['total'];

        // The lender says 6 000,00 were left at the end of the 31st of May: 6 000,00 − 828,06 paid on the 5th of June =
        // 5 171,94 are kept as left to repay — 721,97 less than before —, and not one figure of App\Finance has moved.
        $first = $loan->addObservation(CarbonImmutable::parse('2026-05-31'), 600000);
        $this->assertSame([517194, 'updated'], $kept());
        $this->assertSame($before, $this->everything());
        // Corrected — 5 100,00 at the end of the 10th of June —, then a second one: nothing left at all today.
        $loan->correctObservation($first, CarbonImmutable::parse('2026-06-10'), 510000);
        $this->assertSame([510000, 'observed'], $kept());
        $second = $loan->addObservation(CarbonImmutable::today(), 0);
        $this->assertSame([0, 'observed'], $kept());
        $this->assertSame($before, $this->everything());
        // A debt said to be repaid is no money received: cash is what it was, and so is every balance.
        $this->assertSame($cash, Analysis::liquidity(CarbonImmutable::today())['total']);
        // Removed, one then the other: by the payments again.
        $loan->removeObservation($second);
        $loan->removeObservation($first);
        $this->assertSame([589391, 'payments'], $kept());
        $this->assertSame($before, $this->everything());

        // From the page too: entered, corrected, removed.
        $page = $this->page($this->alice, ['detail' => $loan->id])->set('observation.on', '2026-05-31')->set('observation.principal', '6 000,00')->call('saveObservation', $loan->id)->assertHasNoErrors();
        $entered = DB::table('loan_observations')->sole();
        $this->assertSame([$loan->id, '2026-05-31', 600000], [$entered->loan_id, $entered->observed_on, $entered->principal_cents]);
        $this->assertSame($before, $this->everything());
        $page->call('startObserving', $entered->id)->set('observation.principal', '5 950')->call('saveObservation', $loan->id)->assertHasNoErrors();
        // 5 950,00 − 828,06 = 5 121,94.
        $this->assertSame([512194, 'updated'], $kept());
        $page->call('removeObservation', $entered->id)->assertHasNoErrors();
        $this->assertSame(0, DB::table('loan_observations')->count());

        // Not one total moved, and not one line was written, changed, removed or made: the register is what it was, to the byte.
        $this->assertSame($before, $this->everything());
        $this->assertSame($register, $this->register());
        $this->assertSame($lines, DB::table('transactions')->count());
    }
}
