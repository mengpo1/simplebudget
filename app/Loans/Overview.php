<?php

namespace App\Loans;

use App\Models\Account;
use App\Models\Loan;
use App\Models\LoanInstalment;
use App\Models\LoanObservation;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a loan tells (REQ-20, AD-022, AD-024): where each instalment stands, what was really paid,
 * what part of it repaid the principal and what it cost, and what is left to repay.
 *
 * Nothing is stored and nothing is written here: every state and every figure is read, each time,
 * from the schedule, from the lines of the register set against its instalments and from what was
 * observed of the loan, through the visibility filter. Nothing here enters a total of App\Finance:
 * an instalment is no transaction, and neither is an observation.
 *
 * Each figure says where it comes from, and none is called sure when part of it is an estimate.
 * **Really paid**: the sum of the bank lines set against instalments. **Matched**: the parts of an
 * instalment — principal, interest, insurance, fees — count as paid only when its payment covers
 * what was expected of it (paid, or paid with a gap), and are as sure as the schedule they are read
 * in (worked out here: an estimate; given by the lender; corrected by hand). An instalment **paid
 * in part** counts for none of its parts and repays no principal: what was paid for it is told
 * apart, with what was expected. **Deemed paid before the follow-up**: instalments due before the
 * day the loan is followed from, always estimates. **Planned**: the whole schedule, as sure as each
 * of its instalments is. **Left to repay**: four values, each always named, and the one that is
 * kept with where it comes from (outstandingOn()).
 *
 * Amounts are integer cents.
 *
 * @phpstan-type Row array{instalment: LoanInstalment, due: string, before: int, total: int, state: string, line: ?Transaction, paid: ?int, paid_on: ?string, gap: ?int, dormant: bool, proposal: ?Transaction}
 * @phpstan-type Reading array{loan: Loan, rows: list<Row>, observations: Collection<int, LoanObservation>}
 * @phpstan-type Outstanding array{cents: ?int, origin: string, observed_on: ?CarbonImmutable, estimated: bool, missing: int, incoherent: bool, base: ?int, repaid: ?int, theoretical: ?int, payments: ?int, observed: ?int, updated: ?int}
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
     * The schedule of a loan as its reader sees it, what was observed of it, and its figures.
     *
     * Each row: instalment; due (the day it is due); before (what is left to repay before it); total
     * (its four parts); state; line (the payment set against it, when it counts); paid, paid_on and
     * gap (what that line paid, the day the bank dated it, and the difference with the total: all
     * null without a payment that counts); dormant (a line is set against it but pays nothing for
     * now: removed, moved to another account, or no longer a payment — the link is kept, and holds
     * again once the line is back); proposal (see below).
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
     * @return array{rows: list<Row>, observations: Collection<int, LoanObservation>, figures: array<string, mixed>}
     */
    public static function of(Loan $loan, CarbonImmutable $today, bool $proposals = false): array
    {
        $read = self::read($loan, $today);
        if ($proposals) {
            $proposed = self::propose($loan, $read['rows']);
            $read['rows'] = array_map(fn (array $row, int $at): array => [...$row, 'proposal' => $proposed[$at] ?? null], $read['rows'], array_keys($read['rows']));
        }

        return ['rows' => $read['rows'], 'observations' => $read['observations'], 'figures' => self::figures($read, $today)];
    }

    /**
     * Everything the figures of a loan are worked out from, read once through the visibility
     * filter: its schedule and the payments set against it, row by row (see of()), and what was
     * observed of it, oldest first. What is left to repay on any day is then worked out from this
     * reading, without reading anything again (outstandingOn()).
     *
     * @return Reading
     */
    public static function read(Loan $loan, CarbonImmutable $today): array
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
                'due' => $due,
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
                'paid_on' => $line?->booked_on->toDateString(),
                'gap' => $paid === null ? null : $paid - $total,
                'dormant' => $instalment->transaction_id !== null && $line === null,
                'proposal' => null,
            ];
            $before = $instalment->balance_after_cents;
        }

        return ['loan' => $loan, 'rows' => $rows, 'observations' => $loan->observations()->get()];
    }

    /**
     * What is left to repay of a loan at the end of a day (AD-024, B): four values, each always
     * named, and the one that is kept — the one the home page and the net worth use. Nothing is
     * read from the database here: one reading (read()) answers for as many days as are asked.
     *
     * - `theoretical`: by the schedule alone — what is left after the last instalment due that day
     *   or before, whether it was paid or not.
     * - `payments`: by the payments — what was borrowed, less the principal of the instalments paid
     *   (their payment covers what was expected: `paid`, `over`) whose payment the bank dated that
     *   day or before, less the principal of the instalments deemed paid before the follow-up that
     *   were due that day or before.
     * - `observed`: the last observation of that day or before, made on `observed_on` — what a
     *   person read in a document of the lender.
     * - `updated`: that observation, less the principal of the instalments paid whose payment the
     *   bank dated strictly after the day observed, and that day or before. The day the bank dated
     *   the payment counts, never the day the instalment was due. A payment of the day observed or
     *   before is in the amount observed already, and an instalment deemed paid is no payment:
     *   neither is ever taken off an observation.
     *
     * The value kept (`cents`), and where it comes from (`origin`): with an observation of that day
     * or before, the value updated from it — `observed` while no payment was taken off it, `updated`
     * once one was; without any, the value by the payments (`payments`). Before the day the loan was
     * taken there is no loan and no debt (`none`: 0, and no other value); from the day a person
     * said it was over nothing is left, and it is said (`ended`: 0, beside what the schedule, the
     * payments and the observations still say).
     *
     * What is to be known of the value kept comes with it. `base` and `repaid`: what it starts from
     * — the amount observed, or what was borrowed — and the principal taken off it. `estimated`: an
     * instalment taken off has a split worked out here, or is deemed paid. `missing`: how many
     * instalments due within the days the value was worked out over — after the day observed, or
     * since the beginning, until that day — have no payment that counts: not matched, paid in part,
     * a link that sleeps and, after an observation, deemed paid; what is left is then perhaps
     * overstated. `incoherent`: more principal was repaid than what the value starts from; it is
     * then not known — `cents` is null, never zero —, and whoever sums it treats it as a figure
     * that is missing.
     *
     * States are those of the reading: an instalment that was to come on the day it was made is
     * never paid nor deemed paid, whatever the day asked for.
     *
     * @param  Reading  $read
     * @return Outstanding
     */
    public static function outstandingOn(array $read, CarbonImmutable $day): array
    {
        [$loan, $rows, $on] = [$read['loan'], $read['rows'], $day->toDateString()];
        if ($on < $loan->started_on->toDateString()) {
            return [
                'cents' => 0, 'origin' => 'none', 'observed_on' => null, 'estimated' => false, 'missing' => 0, 'incoherent' => false, 'base' => null, 'repaid' => null,
                'theoretical' => null, 'payments' => null, 'observed' => null, 'updated' => null,
            ];
        }

        $theoretical = $loan->principal_cents;
        foreach ($rows as $row) {
            if ($row['due'] <= $on) {
                $theoretical = $row['instalment']->balance_after_cents;
            }
        }
        $observation = $read['observations']->last(fn (LoanObservation $observation) => $observation->observed_on->toDateString() <= $on);
        $byPayments = self::left($rows, $loan->principal_cents, null, $on);
        $fromObservation = $observation === null ? null : self::left($rows, $observation->principal_cents, $observation->observed_on->toDateString(), $on);
        $named = [
            'theoretical' => $theoretical,
            'payments' => $byPayments['cents'],
            'observed' => $observation?->principal_cents,
            'updated' => $fromObservation === null ? null : $fromObservation['cents'],
        ];
        if ($loan->ended_on !== null && $on >= $loan->ended_on->toDateString()) {
            return ['cents' => 0, 'origin' => 'ended', 'observed_on' => $observation?->observed_on, 'estimated' => false, 'missing' => 0, 'incoherent' => false, 'base' => null, 'repaid' => null] + $named;
        }
        $kept = $fromObservation ?? $byPayments;

        return [
            'cents' => $kept['cents'],
            'origin' => match (true) {
                $fromObservation === null => 'payments',
                $fromObservation['count'] > 0 => 'updated',
                default => 'observed',
            },
            'observed_on' => $observation?->observed_on,
            'estimated' => $kept['estimated'],
            'missing' => $kept['missing'],
            'incoherent' => $kept['incoherent'],
            'base' => $kept['base'],
            'repaid' => $kept['repaid'],
        ] + $named;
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
     * What is left to repay today of the loans of a perimeter of accounts that are a debt today —
     * taken, and not said to be over —: the sum of the values kept (outstandingOn()), which the home
     * page sums up.
     *
     * With what that sum is made of, so that the page can say it: how many loans, how many values of
     * each origin, how many values rest on estimates, how many on payments that are missing, and how
     * many loans are incoherent. An incoherent loan has no value: it is out of the sum, which is then
     * incomplete — never counted for zero in silence —, and out of each of these counts but the last.
     *
     * @param  iterable<Account>|null  $accounts  those of these accounts the current user sees; null for all of them
     * @return array{cents: int, count: int, origins: array{observed: int, updated: int, payments: int}, estimated: int, incomplete: int, incoherent: int}
     */
    public static function outstanding(?iterable $accounts, CarbonImmutable $today): array
    {
        $now = $today->toDateString();
        // A loan not yet taken, or said to be over, is no debt today and is not read at all; outstandingOn() says the same of it.
        $loans = Loan::query()
            ->when($accounts !== null, fn (Builder $query) => $query->whereIn('loans.account_id', collect($accounts)->map(fn (Account $account) => $account->id)->all()))
            ->where('loans.started_on', '<=', $now)
            ->where(fn (Builder $query) => $query->whereNull('loans.ended_on')->orWhere('loans.ended_on', '>', $now))
            ->get();
        $debts = [];
        foreach ($loans as $loan) {
            $value = self::outstandingOn(self::read($loan, $today), $today);
            if (! in_array($value['origin'], ['none', 'ended'], true)) {
                $debts[] = $value;
            }
        }
        $known = array_filter($debts, fn (array $value) => ! $value['incoherent']);
        // Where the values in the sum come from: a loan without a value kept has no origin to count.
        $origins = array_count_values(array_column($known, 'origin'));

        return [
            'cents' => array_sum(array_map(fn (array $value): int => (int) $value['cents'], $known)),
            'count' => count($debts),
            'origins' => ['observed' => $origins['observed'] ?? 0, 'updated' => $origins['updated'] ?? 0, 'payments' => $origins['payments'] ?? 0],
            'estimated' => count(array_filter($known, fn (array $value) => $value['estimated'])),
            'incomplete' => count(array_filter($known, fn (array $value) => $value['missing'] > 0)),
            'incoherent' => count($debts) - count($known),
        ];
    }

    /**
     * What is left of an amount once the principal of the instalments paid over a span of days is
     * taken off it, and what is to be known of the result (see outstandingOn()). The span: after
     * the day of an observation — then payments only are taken off, by the day the bank dated them
     * —, or since the beginning when $after is null — then the instalments deemed paid are taken
     * off too, by the day they were due —, until $on.
     *
     * @param  list<Row>  $rows
     * @return array{cents: ?int, base: int, repaid: int, count: int, estimated: bool, missing: int, incoherent: bool}
     */
    private static function left(array $rows, int $base, ?string $after, string $on): array
    {
        [$repaid, $count, $estimated, $missing] = [0, 0, false, 0];
        foreach ($rows as $row) {
            $instalment = $row['instalment'];
            $dueWithin = ($after === null || $row['due'] > $after) && $row['due'] <= $on;
            if ($row['paid_on'] !== null && in_array($row['state'], ['paid', 'over'], true)) {
                if (($after === null || $row['paid_on'] > $after) && $row['paid_on'] <= $on) {
                    $repaid += $instalment->principal_cents;
                    $count++;
                    $estimated = $estimated || $instalment->source === 'computed';
                }
            } elseif ($row['state'] === 'deemed' && $after === null) {
                if ($dueWithin) {
                    $repaid += $instalment->principal_cents;
                    $estimated = true;
                }
            } elseif ($dueWithin && in_array($row['state'], ['unmatched', 'partial', 'deemed'], true)) {
                $missing++;
            }
        }
        $left = $base - $repaid;

        return ['cents' => $left < 0 ? null : $left, 'base' => $base, 'repaid' => $repaid, 'count' => $count, 'estimated' => $estimated, 'missing' => $missing, 'incoherent' => $left < 0];
    }

    /**
     * @param  Reading  $read
     * @return array<string, mixed>
     */
    private static function figures(array $read, CarbonImmutable $today): array
    {
        [$loan, $rows] = [$read['loan'], $read['rows']];
        $parts = function (array $rows): array {
            $sum = fn (string $part): int => array_sum(array_map(fn (array $row): int => $row['instalment']->{$part}, $rows));
            [$interest, $insurance, $fees] = [$sum('interest_cents'), $sum('insurance_cents'), $sum('fees_cents')];

            return ['count' => count($rows), 'principal' => $sum('principal_cents'), 'interest' => $interest, 'insurance' => $insurance, 'fees' => $fees, 'cost' => $interest + $insurance + $fees];
        };
        // Where the figures of instalments come from, counted: worked out here, they are estimates.
        $sources = fn (array $rows): array => array_replace(['computed' => 0, 'imported' => 0, 'manual' => 0], array_count_values(array_map(fn (array $row): string => $row['instalment']->source, $rows)));
        $in = fn (string ...$states): array => array_values(array_filter($rows, fn (array $row) => in_array($row['state'], $states, true)));
        // Paid: the payment covers what was expected. Paid in part, an instalment counts for none of its parts —
        // a payment of one cent repays no principal.
        [$paid, $short] = [$in('paid', 'over'), $in('partial')];
        $next = collect($rows)->first(fn (array $row) => $row['state'] === 'planned');
        $planned = $parts($rows);
        $last = $rows === [] ? null : $rows[count($rows) - 1]['instalment'];

        return [
            // Really paid: every bank line set against an instalment, those of instalments paid in part included.
            // The split: the schedule, for the instalments paid, whose origin is counted with it — an estimate where it was worked out here.
            'matched' => $parts($paid) + [
                'paid' => (int) array_sum(array_column([...$paid, ...$short], 'paid')),
                'gap' => (int) array_sum(array_column($paid, 'gap')),
                'sources' => $sources($paid),
            ],
            // Paid in part: what was paid is counted above; it is told apart here with what was expected.
            'partial' => ['count' => count($short), 'paid' => (int) array_sum(array_column($short, 'paid')), 'expected' => (int) array_sum(array_column($short, 'total'))],
            'deemed' => $parts($in('deemed')),
            // The whole schedule, and the arrangement fees paid once, which are no part of it: what the loan is planned to cost.
            'planned' => $planned + ['total' => $planned['principal'] + $planned['cost'], 'cost_with_fees' => $planned['cost'] + $loan->fees_cents, 'sources' => $sources($rows)],
            // What is left to repay today: the value kept, where it comes from, and the other values, each with its name.
            'outstanding' => self::outstandingOn($read, $today),
            'overdue' => count(array_filter($rows, fn (array $row) => $row['state'] === 'unmatched')),
            'next' => $next === null ? null : ['on' => $next['instalment']->due_on, 'total' => $next['total']],
            // Whether the schedule repays what was borrowed, no more and no less.
            'settles' => $last !== null && $last->balance_after_cents === 0 && $planned['principal'] === $loan->principal_cents,
        ];
    }

    /**
     * The line proposed for each instalment that is due and waits, when exactly one fits (see of()).
     *
     * @param  list<Row>  $rows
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
