<?php

namespace App\Loans;

use App\Models\Account;
use App\Models\Loan;
use App\Models\LoanInstalment;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a loan tells (REQ-20, AD-022): where each instalment stands, what was really paid, what
 * part of it repaid the principal and what it cost, and what is left to repay.
 *
 * Nothing is stored and nothing is written here: every state and every figure is read, each time,
 * from the schedule and from the lines of the register set against its instalments, through the
 * visibility filter. Nothing here enters a total of App\Finance: an instalment is no transaction.
 *
 * Each figure says where it comes from. **Confirmed**: what was paid is the sum of the bank lines set
 * against instalments; the parts of an instalment — principal, interest, insurance, fees — are
 * confirmed only when its payment covers what was expected of it (paid, or paid with a gap), and
 * are as sure as the schedule they are read in (worked out here: an estimate; given by the lender;
 * corrected by hand). An instalment **paid in part** confirms none of its parts and repays no
 * principal: what was paid for it is told apart, with what was expected. **Deemed paid before the
 * follow-up**: instalments due before the day the loan is followed from, always estimates.
 * **Planned**: the whole schedule, as sure as each of its instalments is.
 *
 * Amounts are integer cents.
 */
final class Overview
{
    /** A line is proposed for an instalment when it is dated from this many days before it is due… */
    public const PROPOSED_BEFORE = 7;

    /** …to this many days after. */
    public const PROPOSED_AFTER = 10;

    /** The lines offered to choose from are dated this many days either side of the due date at most. */
    public const OFFERED_AROUND = 15;

    /**
     * The schedule of a loan as its reader sees it, and its figures.
     *
     * Each row: instalment; before (what is left to repay before it); total (its four parts); state;
     * line (the payment set against it, when it counts); paid and gap (what that line paid, and the
     * difference with the total: both null without a payment that counts); dormant (a line is set
     * against it but pays nothing for now: removed, moved to another account, or no longer a
     * payment — the link is kept, and holds again once the line is back); proposal (see below).
     *
     * States, never stored: `paid` (the payment equals the total), `partial` (it is smaller), `over`
     * (it is larger), `planned` (no payment, due on a day to come), `deemed` (no payment, due today
     * or before, and before the day the loan is followed from) and `unmatched` (no payment, due
     * today or before). An instalment to come is never paid, nor deemed paid, without a real payment.
     *
     * With $proposals, an instalment that is due, without any line set against it, is given the one
     * line that may pay it (Loan::payable()), pays no instalment yet, is dated from 7 days before to
     * 10 days after the due date and is of exactly its total — when there is exactly one such line.
     * Otherwise nothing is proposed. A proposal is never applied by itself.
     *
     * @return array{rows: list<array{instalment: LoanInstalment, before: int, total: int, state: string, line: ?Transaction, paid: ?int, gap: ?int, dormant: bool, proposal: ?Transaction}>, figures: array<string, mixed>}
     */
    public static function of(Loan $loan, CarbonImmutable $today, bool $proposals = false): array
    {
        $instalments = $loan->schedule()->get();
        $linked = $instalments->pluck('transaction_id')->filter()->values()->all();
        // Among the lines set against instalments, those that pay: the others are dormant links.
        $payments = $linked === [] ? new Collection : $loan->payable()->whereKey($linked)->get()->keyBy('id');
        [$now, $followedFrom] = [$today->toDateString(), $loan->followed_from?->toDateString()];

        $rows = [];
        $before = $loan->principal_cents;
        foreach ($instalments as $instalment) {
            $line = $instalment->transaction_id === null ? null : $payments->get($instalment->transaction_id);
            $total = $instalment->total();
            $paid = $line === null ? null : -$line->amount_cents;
            $due = $instalment->due_on->toDateString();
            $rows[] = [
                'instalment' => $instalment,
                'before' => $before,
                'total' => $total,
                'state' => match (true) {
                    $paid !== null && $paid === $total => 'paid',
                    $paid !== null && $paid < $total => 'partial',
                    $paid !== null => 'over',
                    // To come: never deemed paid, whatever the day the loan is followed from (AD-022).
                    $due > $now => 'planned',
                    $followedFrom !== null && $due < $followedFrom => 'deemed',
                    default => 'unmatched',
                },
                'line' => $line,
                'paid' => $paid,
                'gap' => $paid === null ? null : $paid - $total,
                'dormant' => $instalment->transaction_id !== null && $line === null,
                'proposal' => null,
            ];
            $before = $instalment->balance_after_cents;
        }
        if ($proposals) {
            $proposed = self::propose($loan, $rows);
            $rows = array_map(fn (array $row, int $at): array => [...$row, 'proposal' => $proposed[$at] ?? null], $rows, array_keys($rows));
        }

        return ['rows' => $rows, 'figures' => self::figures($loan, $rows, $now)];
    }

    /**
     * The lines a person may choose from to pay an instalment: those that may pay one of this loan,
     * pay none yet, and are dated 15 days either side of its due date at most; nearest day first.
     *
     * @return Collection<int, Transaction>
     */
    public static function choices(Loan $loan, LoanInstalment $instalment): Collection
    {
        $due = $instalment->due_on;

        return self::free($loan)
            ->whereBetween('transactions.booked_on', [$due->subDays(self::OFFERED_AROUND)->toDateString(), $due->addDays(self::OFFERED_AROUND)->toDateString()])
            ->orderByRaw('abs(transactions.booked_on - ?::date)', [$due->toDateString()])
            ->orderBy('transactions.booked_on')->orderBy('transactions.amount_cents')->orderBy('transactions.created_at')->orderBy('transactions.id')
            ->get();
    }

    /**
     * What is left to repay, confirmed, of the loans that are not over, on a perimeter of accounts:
     * what the home page sums up. A loan a person said is over is no longer a debt.
     *
     * With what that figure rests on, so that the page can say it: how many instalments are paid, by
     * where their split comes from (worked out here, it is an estimate), and the principal deemed
     * repaid before the follow-up — always an estimate.
     *
     * @param  iterable<Account>|null  $accounts  those of these accounts the current user sees; null for all of them
     * @return array{cents: int, count: int, paid: array{computed: int, imported: int, manual: int}, deemed: int}
     */
    public static function outstanding(?iterable $accounts, CarbonImmutable $today): array
    {
        $loans = Loan::query()->whereNull('loans.ended_on')
            ->when($accounts !== null, fn (Builder $query) => $query->whereIn('loans.account_id', collect($accounts)->map(fn (Account $account) => $account->id)->all()))
            ->get();
        $figures = $loans->map(fn (Loan $loan) => self::of($loan, $today)['figures']);

        return [
            'cents' => (int) $figures->sum('outstanding'),
            'count' => $loans->count(),
            'paid' => [
                'computed' => (int) $figures->sum('confirmed.sources.computed'),
                'imported' => (int) $figures->sum('confirmed.sources.imported'),
                'manual' => (int) $figures->sum('confirmed.sources.manual'),
            ],
            'deemed' => (int) $figures->sum('deemed.principal'),
        ];
    }

    /**
     * @param  list<array{instalment: LoanInstalment, before: int, total: int, state: string, line: ?Transaction, paid: ?int, gap: ?int, dormant: bool, proposal: ?Transaction}>  $rows
     * @return array<string, mixed>
     */
    private static function figures(Loan $loan, array $rows, string $today): array
    {
        $parts = function (array $rows): array {
            $sum = fn (string $part): int => array_sum(array_map(fn (array $row): int => $row['instalment']->{$part}, $rows));
            [$interest, $insurance, $fees] = [$sum('interest_cents'), $sum('insurance_cents'), $sum('fees_cents')];

            return ['count' => count($rows), 'principal' => $sum('principal_cents'), 'interest' => $interest, 'insurance' => $insurance, 'fees' => $fees, 'cost' => $interest + $insurance + $fees];
        };
        // Where the figures of instalments come from, counted: worked out here, they are estimates.
        $sources = fn (array $rows): array => array_replace(['computed' => 0, 'imported' => 0, 'manual' => 0], array_count_values(array_map(fn (array $row): string => $row['instalment']->source, $rows)));
        $in = fn (string ...$states): array => array_values(array_filter($rows, fn (array $row) => in_array($row['state'], $states, true)));
        // Paid: the payment covers what was expected. Paid in part, an instalment confirms none of its parts —
        // a payment of one cent repays no principal.
        [$paid, $short] = [$in('paid', 'over'), $in('partial')];
        [$confirmed, $deemed] = [$parts($paid), $parts($in('deemed'))];
        $due = array_values(array_filter($rows, fn (array $row) => $row['instalment']->due_on->toDateString() <= $today));
        $next = collect($rows)->first(fn (array $row) => $row['state'] === 'planned');
        $planned = $parts($rows);
        $last = $rows === [] ? null : $rows[count($rows) - 1]['instalment'];

        return [
            // Really paid: every bank line set against an instalment, those of instalments paid in part included.
            // The split: the schedule, for the instalments paid, whose origin is counted with it.
            'confirmed' => $confirmed + [
                'paid' => (int) array_sum(array_column([...$paid, ...$short], 'paid')),
                'gap' => (int) array_sum(array_column($paid, 'gap')),
                'sources' => $sources($paid),
            ],
            // Paid in part: what was paid is counted above; it is told apart here with what was expected.
            'partial' => ['count' => count($short), 'paid' => (int) array_sum(array_column($short, 'paid')), 'expected' => (int) array_sum(array_column($short, 'total'))],
            'deemed' => $deemed,
            // The whole schedule, and the arrangement fees paid once, which are no part of it: what the loan is planned to cost.
            'planned' => $planned + ['total' => $planned['principal'] + $planned['cost'], 'cost_with_fees' => $planned['cost'] + $loan->fees_cents, 'sources' => $sources($rows)],
            // Confirmed: what was borrowed less the principal of the instalments paid or deemed paid.
            'outstanding' => max(0, $loan->principal_cents - $confirmed['principal'] - $deemed['principal']),
            // By the schedule alone: what is left after the last instalment due today or before.
            'theoretical' => $due === [] ? $loan->principal_cents : $due[count($due) - 1]['instalment']->balance_after_cents,
            'overdue' => count(array_filter($rows, fn (array $row) => $row['state'] === 'unmatched')),
            'next' => $next === null ? null : ['on' => $next['instalment']->due_on, 'total' => $next['total']],
            // Whether the schedule repays what was borrowed, no more and no less.
            'settles' => $last !== null && $last->balance_after_cents === 0 && $planned['principal'] === $loan->principal_cents,
        ];
    }

    /**
     * The line proposed for each instalment that is due and waits, when exactly one fits (see of()).
     *
     * @param  list<array{instalment: LoanInstalment, before: int, total: int, state: string, line: ?Transaction, paid: ?int, gap: ?int, dormant: bool, proposal: ?Transaction}>  $rows
     * @return array<int, Transaction> by rank of the row
     */
    private static function propose(Loan $loan, array $rows): array
    {
        $waiting = array_filter($rows, fn (array $row) => $row['state'] === 'unmatched' && ! $row['dormant'] && $row['total'] > 0);
        if ($waiting === []) {
            return [];
        }
        $dues = array_map(fn (array $row) => $row['instalment']->due_on, $waiting);
        // One query for all of them: only lines of exactly one of their totals can be proposed.
        $lines = self::free($loan)
            ->whereIn('transactions.amount_cents', array_values(array_unique(array_map(fn (array $row): int => -$row['total'], $waiting))))
            ->whereBetween('transactions.booked_on', [min($dues)->subDays(self::PROPOSED_BEFORE)->toDateString(), max($dues)->addDays(self::PROPOSED_AFTER)->toDateString()])
            ->get();
        $proposed = [];
        foreach ($waiting as $at => $row) {
            [$from, $to] = [$row['instalment']->due_on->subDays(self::PROPOSED_BEFORE)->toDateString(), $row['instalment']->due_on->addDays(self::PROPOSED_AFTER)->toDateString()];
            $exact = $lines->filter(fn (Transaction $line) => $line->amount_cents === -$row['total'] && $line->booked_on->toDateString() >= $from && $line->booked_on->toDateString() <= $to);
            if ($exact->count() === 1) {
                $proposed[$at] = $exact->sole();
            }
        }

        return $proposed;
    }

    /**
     * The lines that may pay an instalment of this loan and pay none yet. Whoever sees the account
     * of the loan sees every instalment one of its lines could pay (Loan::match()): read through
     * the visibility filter, the list of lines already taken is whole.
     *
     * @return Builder<Transaction>
     */
    private static function free(Loan $loan): Builder
    {
        return $loan->payable()->whereNotIn('transactions.id', LoanInstalment::query()->whereNotNull('loan_instalments.transaction_id')->select('loan_instalments.transaction_id'));
    }
}
