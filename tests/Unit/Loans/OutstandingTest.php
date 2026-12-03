<?php

namespace Tests\Unit\Loans;

use App\Loans\Overview;
use App\Models\Loan;
use App\Models\LoanInstalment;
use App\Models\LoanObservation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\TestCase;

/**
 * What is left to repay of a loan on a day, worked out from one reading (AD-024, B): the four named
 * values, the one that is kept, where it comes from and what is to be known of it.
 *
 * No application runs here and no database is reachable: the reading is built by hand, so that a
 * value which needed to read anything again could not be worked out at all.
 *
 * The loan is made up so that every amount is plain arithmetic: 1 200,00 borrowed on 10 January
 * 2026 without interest, repaid by six instalments of 200,00 due on the 10th of each month from
 * February to July; after each, 1 000,00 · 800,00 · 600,00 · 400,00 · 200,00 · nothing is left. It
 * is read on 20 June 2026: five instalments are due, the sixth is to come.
 */
class OutstandingTest extends TestCase
{
    /**
     * Where each instalment stands in the reading most tests use: the day it is due, its state, the
     * day the bank dated its payment, and where its figures come from.
     *
     * The first is paid on its day; the second is paid two days late, a little too much; the third
     * is paid in part; the fourth is paid three days early; the fifth has no payment; the sixth is
     * to come. None of those paid has a split worked out here.
     */
    private const ROWS = [
        ['2026-02-10', 'paid', '2026-02-10', 'imported'],
        ['2026-03-10', 'over', '2026-03-12', 'manual'],
        ['2026-04-10', 'partial', '2026-04-10', 'computed'],
        ['2026-05-10', 'paid', '2026-05-07', 'imported'],
        ['2026-06-10', 'unmatched', null, 'computed'],
        ['2026-07-10', 'planned', null, 'computed'],
    ];

    /**
     * A reading as App\Loans\Overview::read() gives it, built by hand.
     *
     * @param  list<array{string, string, ?string, string}>  $instalments  each: due, state, day paid, source
     * @param  list<array{string, int}>  $observations  each: day, amount — oldest first
     * @return array{loan: Loan, rows: list<array{instalment: LoanInstalment, due: string, before: int, total: int, state: string, line: null, paid: ?int, paid_on: ?string, gap: ?int, dormant: bool, proposal: null}>, observations: Collection<int, LoanObservation>}
     */
    private function reading(array $instalments = self::ROWS, array $observations = [], ?string $endedOn = null): array
    {
        $rows = [];
        $before = 120000;
        foreach ($instalments as [$due, $state, $paidOn, $source]) {
            $paid = match ($state) {
                'paid' => 20000,
                'over' => 20500,
                'partial' => 5000,
                default => null,
            };
            $rows[] = [
                'instalment' => (new LoanInstalment)->setRawAttributes(['principal_cents' => 20000, 'balance_after_cents' => $before - 20000, 'source' => $source]),
                'due' => $due, 'before' => $before, 'total' => 20000, 'state' => $state, 'line' => null,
                'paid' => $paid, 'paid_on' => $paidOn, 'gap' => $paid === null ? null : $paid - 20000, 'dormant' => false, 'proposal' => null,
            ];
            $before -= 20000;
        }

        return [
            'loan' => (new Loan)->setRawAttributes(['principal_cents' => 120000, 'started_on' => '2026-01-10', 'ended_on' => $endedOn]),
            'rows' => $rows,
            'observations' => new Collection(array_map(fn (array $observed) => (new LoanObservation)->setRawAttributes(['observed_on' => $observed[0], 'principal_cents' => $observed[1]]), $observations)),
        ];
    }

    /**
     * The value kept on a day, in short: its amount, where it comes from, the day observed, whether
     * it is an estimate, and how many instalments due have no payment that counts.
     *
     * @param  array<string, mixed>  $read
     * @return array{?int, string, ?string, bool, int}
     */
    private function kept(array $read, string $on): array
    {
        $value = Overview::outstandingOn($read, CarbonImmutable::parse($on));

        return [$value['cents'], $value['origin'], $value['observed_on']?->toDateString(), $value['estimated'], $value['missing']];
    }

    public function test_the_schedule_and_the_payments_each_give_their_value_day_by_day(): void
    {
        $read = $this->reading();
        // day => [by the schedule alone, by the payments, instalments due without a payment that counts]
        $expected = [
            '2026-01-10' => [120000, 120000, 0],
            '2026-02-09' => [120000, 120000, 0],
            '2026-02-10' => [100000, 100000, 0],
            // The second is due, and the bank dates its payment two days later: it repays nothing before, and is no hole.
            '2026-03-10' => [80000, 100000, 0],
            '2026-03-11' => [80000, 100000, 0],
            '2026-03-12' => [80000, 80000, 0],
            // The third is paid in part: it repays nothing, and it is a hole.
            '2026-04-10' => [60000, 80000, 1],
            // The fourth is paid three days before it is due: it repays its principal from the day of the bank.
            '2026-05-06' => [60000, 80000, 1],
            '2026-05-07' => [60000, 60000, 1],
            '2026-05-10' => [40000, 60000, 1],
            // The fifth has no payment: a second hole.
            '2026-06-09' => [40000, 60000, 1],
            '2026-06-10' => [20000, 60000, 2],
            '2026-06-20' => [20000, 60000, 2],
            // A day to come: the schedule goes on, no payment is known, and the instalment to come is no hole.
            '2026-07-10' => [0, 60000, 2],
            '2030-01-01' => [0, 60000, 2],
        ];
        foreach ($expected as $day => [$theoretical, $payments, $missing]) {
            $value = Overview::outstandingOn($read, CarbonImmutable::parse($day));
            $this->assertSame([$theoretical, $payments, $payments, 'payments', $missing], [$value['theoretical'], $value['payments'], $value['cents'], $value['origin'], $value['missing']], "On {$day}.");
            // No instalment taken off has a split worked out here: nothing is an estimate, whatever is missing.
            $this->assertSame([false, false, null, null, null], [$value['estimated'], $value['incoherent'], $value['observed'], $value['updated'], $value['observed_on']], "On {$day}.");
        }
        // The whole answer, in the order its readers rely on: what it starts from and what was taken off come with it.
        $this->assertSame([
            'cents' => 60000, 'origin' => 'payments', 'observed_on' => null, 'estimated' => false, 'missing' => 2, 'incoherent' => false, 'base' => 120000, 'repaid' => 60000,
            'theoretical' => 20000, 'payments' => 60000, 'observed' => null, 'updated' => null,
        ], Overview::outstandingOn($read, CarbonImmutable::parse('2026-06-20')));
        // Asked twice, or after other days: the same answer — the reading is not changed by being read.
        $this->assertSame(Overview::outstandingOn($read, CarbonImmutable::parse('2026-03-11')), Overview::outstandingOn($read, CarbonImmutable::parse('2026-03-11')));
        $this->assertSame([60000, 'payments', null, false, 2], $this->kept($read, '2026-06-20'));
    }

    public function test_a_split_worked_out_here_makes_an_estimate_from_the_day_it_is_taken_off(): void
    {
        // The fifth instalment is paid a day late, and its split was worked out here.
        $rows = self::ROWS;
        $rows[4] = ['2026-06-10', 'paid', '2026-06-11', 'computed'];
        $read = $this->reading($rows);
        // Until its payment is dated, nothing taken off is an estimate — and the instalment, paid later, is no hole.
        $this->assertSame([60000, 'payments', null, false, 1], $this->kept($read, '2026-06-10'));
        // From that day: 1 200,00 − 4 × 200,00 = 400,00, an estimate.
        $this->assertSame([40000, 'payments', null, true, 1], $this->kept($read, '2026-06-11'));
        // The instalment paid in part has a split worked out here too: it is taken off nowhere, and makes no estimate.
        $this->assertSame([80000, 'payments', null, false, 1], $this->kept($this->reading(), '2026-05-06'));
    }

    public function test_an_observation_is_updated_by_the_payments_dated_after_it_only(): void
    {
        // The lender says 700,00 were left at the end of the 30th of April.
        $read = $this->reading(observations: [['2026-04-30', 70000]]);
        // Before that day nothing was observed: by the payments.
        $this->assertSame([80000, 'payments', null, false, 1], $this->kept($read, '2026-04-29'));
        // From it: what was observed, as it is. The instalment paid in part was due before: it is in that amount, and is no hole.
        $this->assertSame([70000, 'observed', '2026-04-30', false, 0], $this->kept($read, '2026-04-30'));
        $this->assertSame([70000, 'observed', '2026-04-30', false, 0], $this->kept($read, '2026-05-06'));
        // The payment of the 7th of May is dated after it: 700,00 − 200,00 = 500,00. Read in the schedule of the lender: no estimate.
        $this->assertSame([
            'cents' => 50000, 'origin' => 'updated', 'observed_on' => '2026-04-30', 'estimated' => false, 'missing' => 0, 'incoherent' => false, 'base' => 70000, 'repaid' => 20000,
            'theoretical' => 60000, 'payments' => 60000, 'observed' => 70000, 'updated' => 50000,
        ], array_replace($value = Overview::outstandingOn($read, CarbonImmutable::parse('2026-05-07')), ['observed_on' => $value['observed_on']?->toDateString()]));
        // The fifth instalment, due after the day observed, has no payment: the debt is perhaps overstated.
        $this->assertSame([50000, 'updated', '2026-04-30', false, 1], $this->kept($read, '2026-06-10'));

        // Observed on the 8th of May — 450,00 —, a day after the fourth instalment was paid and two days before it was
        // due: its payment is in the amount observed. It is never taken off, and it is no hole when its day comes.
        $early = $this->reading(observations: [['2026-05-08', 45000]]);
        $this->assertSame([45000, 'observed', '2026-05-08', false, 0], $this->kept($early, '2026-05-10'));
        $this->assertSame([45000, 'observed', '2026-05-08', false, 1], $this->kept($early, '2026-06-20'));

        // Observed on the very day a payment is dated — 810,00 at the end of the 12th of March: nothing is taken off for
        // that payment. The instalment paid in part is due after: a hole; the payment of the 7th of May is taken off.
        $sameDay = $this->reading(observations: [['2026-03-12', 81000]]);
        $this->assertSame([81000, 'observed', '2026-03-12', false, 0], $this->kept($sameDay, '2026-03-12'));
        $this->assertSame([81000, 'observed', '2026-03-12', false, 1], $this->kept($sameDay, '2026-05-06'));
        $this->assertSame([61000, 'updated', '2026-03-12', false, 1], $this->kept($sameDay, '2026-05-07'));
        // Observed the day before instead — 1 010,00 at the end of the 11th: the payment of the 12th is taken off.
        $dayBefore = $this->reading(observations: [['2026-03-11', 101000]]);
        $this->assertSame([101000, 'observed', '2026-03-11', false, 0], $this->kept($dayBefore, '2026-03-11'));
        $this->assertSame([81000, 'updated', '2026-03-11', false, 0], $this->kept($dayBefore, '2026-03-12'));

        // Several observations: each holds from its day until the next.
        $both = $this->reading(observations: [['2026-04-30', 70000], ['2026-05-08', 45000]]);
        $this->assertSame([80000, 'payments', null, false, 1], $this->kept($both, '2026-04-29'));
        $this->assertSame([50000, 'updated', '2026-04-30', false, 0], $this->kept($both, '2026-05-07'));
        $this->assertSame([45000, 'observed', '2026-05-08', false, 0], $this->kept($both, '2026-05-08'));
        $this->assertSame([45000, 'observed', '2026-05-08', false, 1], $this->kept($both, '2026-06-20'));
        // By the payments, the value is what it is without any of them.
        $this->assertSame([60000, 60000], [Overview::outstandingOn($both, CarbonImmutable::parse('2026-06-20'))['payments'], Overview::outstandingOn($this->reading(), CarbonImmutable::parse('2026-06-20'))['payments']]);
    }

    public function test_instalments_deemed_paid_count_by_the_payments_and_never_from_an_observation(): void
    {
        // The loan is followed from the 1st of April: its first two instalments are deemed paid.
        $rows = self::ROWS;
        [$rows[0], $rows[1]] = [['2026-02-10', 'deemed', null, 'computed'], ['2026-03-10', 'deemed', null, 'imported']];
        // By the payments, each counts from the day it was due — always an estimate, wherever its figures come from.
        $read = $this->reading($rows);
        $this->assertSame([120000, 'payments', null, false, 0], $this->kept($read, '2026-02-09'));
        $this->assertSame([100000, 'payments', null, true, 0], $this->kept($read, '2026-02-10'));
        $this->assertSame([80000, 'payments', null, true, 0], $this->kept($read, '2026-03-10'));
        $this->assertSame([60000, 'payments', null, true, 2], $this->kept($read, '2026-06-20'));

        // 1 100,00 observed at the end of the 20th of February. The instalment of the 10th of March is deemed paid: it is
        // no payment, is never taken off what was observed, and is a hole in what followed. No estimate enters.
        $observed = $this->reading($rows, [['2026-02-20', 110000]]);
        $this->assertSame([110000, 'observed', '2026-02-20', false, 0], $this->kept($observed, '2026-03-09'));
        $this->assertSame([110000, 'observed', '2026-02-20', false, 1], $this->kept($observed, '2026-03-10'));
        // The payment of the 7th of May is taken off: 1 100,00 − 200,00 = 900,00; the instalment paid in part is a second hole.
        $this->assertSame([90000, 'updated', '2026-02-20', false, 2], $this->kept($observed, '2026-05-07'));
        $this->assertSame([90000, 'updated', '2026-02-20', false, 3], $this->kept($observed, '2026-06-20'));
        // Beside it, the value by the payments keeps the instalments deemed paid: 1 200,00 − 3 × 200,00.
        $value = Overview::outstandingOn($observed, CarbonImmutable::parse('2026-06-20'));
        $this->assertSame([60000, 110000, 20000], [$value['payments'], $value['base'], $value['repaid']]);
    }

    public function test_more_repaid_than_what_the_value_starts_from_gives_no_value(): void
    {
        // 100,00 observed at the end of the 30th of April, and 200,00 repaid on the 7th of May.
        $read = $this->reading(observations: [['2026-04-30', 10000]]);
        $this->assertSame([10000, 'observed', '2026-04-30', false, 0], $this->kept($read, '2026-05-06'));
        $value = Overview::outstandingOn($read, CarbonImmutable::parse('2026-05-07'));
        // Not zero: no value. Its terms are given, and the value by the payments keeps its amount.
        $this->assertSame([
            'cents' => null, 'origin' => 'updated', 'observed_on' => '2026-04-30', 'estimated' => false, 'missing' => 0, 'incoherent' => true, 'base' => 10000, 'repaid' => 20000,
            'theoretical' => 60000, 'payments' => 60000, 'observed' => 10000, 'updated' => null,
        ], array_replace($value, ['observed_on' => $value['observed_on']?->toDateString()]));

        // Exactly what was left is repaid: nothing is left, and that is a value — zero, known.
        $exact = $this->reading(observations: [['2026-04-30', 20000]]);
        $this->assertSame([0, 'updated', '2026-04-30', false, 0], $this->kept($exact, '2026-05-07'));
        $this->assertFalse(Overview::outstandingOn($exact, CarbonImmutable::parse('2026-05-07'))['incoherent']);

        // By the payments too: seven instalments of 200,00 paid for 1 200,00 borrowed.
        $paid = fn (string $day): array => [$day, 'paid', $day, 'imported'];
        $seven = $this->reading([$paid('2026-02-10'), $paid('2026-03-10'), $paid('2026-04-10'), $paid('2026-05-10'), $paid('2026-06-10'), $paid('2026-06-11'), $paid('2026-06-12')]);
        $this->assertSame([0, 'payments', null, false, 0], $this->kept($seven, '2026-06-11'));
        $over = Overview::outstandingOn($seven, CarbonImmutable::parse('2026-06-12'));
        $this->assertSame([null, null, true, 120000, 140000, 'payments'], [$over['cents'], $over['payments'], $over['incoherent'], $over['base'], $over['repaid'], $over['origin']]);
    }

    public function test_before_the_loan_and_once_it_is_over_nothing_is_owed(): void
    {
        $nothing = [
            'cents' => 0, 'origin' => 'none', 'observed_on' => null, 'estimated' => false, 'missing' => 0, 'incoherent' => false, 'base' => null, 'repaid' => null,
            'theoretical' => null, 'payments' => null, 'observed' => null, 'updated' => null,
        ];
        // Before the day the loan was taken: no loan, no debt, and no other value — whatever was observed later.
        $read = $this->reading(observations: [['2026-04-30', 70000]]);
        $this->assertSame($nothing, Overview::outstandingOn($read, CarbonImmutable::parse('2026-01-09')));
        $this->assertSame($nothing, Overview::outstandingOn($read, CarbonImmutable::parse('2020-06-20')));
        $this->assertSame([120000, 'payments', null, false, 0], $this->kept($read, '2026-01-10'));

        // Said to be over on the 20th of May: the day before it is a debt like any other; from that day nothing is
        // left, whatever the schedule, the payments and the observations still say — each under its name.
        $ended = $this->reading(observations: [['2026-04-30', 70000]], endedOn: '2026-05-20');
        $this->assertSame([50000, 'updated', '2026-04-30', false, 0], $this->kept($ended, '2026-05-19'));
        foreach (['2026-05-20', '2026-06-20', '2027-01-01'] as $day) {
            $value = Overview::outstandingOn($ended, CarbonImmutable::parse($day));
            $this->assertSame([0, 'ended', false, 0, false, null, null], [$value['cents'], $value['origin'], $value['estimated'], $value['missing'], $value['incoherent'], $value['base'], $value['repaid']], "On {$day}.");
            $this->assertSame([60000, 70000, 50000, '2026-04-30'], [$value['payments'], $value['observed'], $value['updated'], $value['observed_on']?->toDateString()], "On {$day}.");
        }
        $this->assertSame([40000, 20000, 0], [
            Overview::outstandingOn($ended, CarbonImmutable::parse('2026-05-20'))['theoretical'], Overview::outstandingOn($ended, CarbonImmutable::parse('2026-06-20'))['theoretical'], Overview::outstandingOn($ended, CarbonImmutable::parse('2027-01-01'))['theoretical'],
        ]);
        // Figures that would not hold together are not a matter any more once the loan is over: nothing is left.
        $wrong = $this->reading(observations: [['2026-04-30', 10000]], endedOn: '2026-05-20');
        $this->assertSame([0, 'ended', '2026-04-30', false, 0], $this->kept($wrong, '2026-05-20'));
        $this->assertNull(Overview::outstandingOn($wrong, CarbonImmutable::parse('2026-05-19'))['cents']);
    }
}
