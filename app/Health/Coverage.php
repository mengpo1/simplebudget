<?php

namespace App\Health;

use App\Enums\CategoryKind;
use App\Enums\HealthPayer;
use App\Finance\Flows;
use App\Finance\Period;
use App\Models\Account;
use App\Models\Category;
use App\Models\HealthFollowup;
use App\Models\Reimbursement;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What health really cost (REQ-19, AD-022): for each medical expense, what was paid, what was
 * refunded, and what is left to pay — for the person who reads, from what that person sees.
 *
 * Nothing is stored and nothing is written here. Each figure is read from the register and from
 * the relations between its lines (Reimbursement), by queries that go through the visibility
 * filter: a refund set against an expense by someone else, from an account the reader does not
 * see, is in no amount, no count, no state and no proposal given to that reader. The bank side is
 * unchanged: an expense counts in the month it was paid, a refund in the month it was received
 * (App\Finance\Flows, R-19); only this follow-up brings them together, on the day of the expense.
 *
 * A medical expense is care that may be paid back: the premium paid to a mutual insurer is a
 * health expense of the bank side, and no part of this follow-up. A refund that counts here is
 * classified as a health expense too: what counts as a refund is never income (INV-14).
 *
 * Only what happened counts (AD-022): a line dated after today is neither a medical expense nor a
 * refund received before its day. Amounts are integer cents, here positive: paid, refunded, left.
 */
final class Coverage
{
    /** The entry of the initial nomenclature (App\Categories\Nomenclature) whose categories are health expenses. */
    private const FAMILY = 'health';

    /** Its sub-category that is no care: the premium of a complementary insurance. */
    public const PREMIUMS = 'health.insurance';

    /** How many days before a refund an expense may have been paid for the two to be proposed together. */
    private const DAYS = 180;

    /**
     * The categories of health expenses the reader sees: the category of the nomenclature, whatever
     * it is called since, and its sub-categories. A refund received is classified in one of them.
     *
     * @return Builder<Category>
     */
    public static function family(): Builder
    {
        $family = Category::query()->whereNull('categories.parent_id')->where('categories.code', self::FAMILY)->select('categories.id');

        return Category::query()->where('categories.kind', CategoryKind::Expense)
            ->where(fn (Builder $category) => $category->whereIn('categories.id', $family)->orWhereIn('categories.parent_id', (clone $family)));
    }

    /**
     * Among them, the categories of care: all but the premiums of a mutual insurance, which pay for
     * a cover and are paid back by nobody.
     *
     * @return Builder<Category>
     */
    public static function care(): Builder
    {
        return self::family()->where(fn (Builder $category) => $category->whereNull('categories.code')->orWhere('categories.code', '!=', self::PREMIUMS));
    }

    /**
     * The medical expenses among lines the reader sees: ordinary lines that count (dated today or
     * before), of money going out, in a category of care — hence expenses for that reader (R-19).
     *
     * @param  Builder<Transaction>|null  $lines  lines read through the visibility filter; every line that counts when null
     * @return Builder<Transaction>
     */
    public static function medical(?Builder $lines = null): Builder
    {
        return ($lines ?? Transaction::query()->effective())
            ->ordinary()
            ->where('transactions.amount_cents', '<', 0)
            ->whereIn('transactions.category_id', self::care()->select('categories.id'));
    }

    /**
     * What was refunded of each of these expenses, as the reader sees it: the relations that hold,
     * between two lines the reader sees, whose refund counts (counting()). The relations are read
     * through the visibility filter, whatever lines the caller asks about.
     *
     * @param  Builder<Transaction>  $expenses
     * @return Collection<array-key, int> cents, by identifier of expense; no entry for an expense nothing is set against
     */
    public static function refunded(Builder $expenses): Collection
    {
        return Reimbursement::query()->active()
            ->whereIn('reimbursements.expense_id', (clone $expenses)->select('transactions.id'))
            ->whereIn('reimbursements.refund_id', self::counting()->select('transactions.id'))
            ->toBase()->groupBy('reimbursements.expense_id')
            ->selectRaw('reimbursements.expense_id as expense_id, sum(reimbursements.amount_cents) as cents')
            ->pluck('cents', 'expense_id')->map(fn (mixed $cents): int => (int) $cents);
    }

    /**
     * How many relations of each of these expenses hold while their refund counts nowhere — removed,
     * dated after today, taken into a confirmed transfer, no longer a sum received or classified out of
     * health (counting()) —: those the detail of the expense says « non compté ». Read through the
     * visibility filter, like refunded(): a relation the reader does not see is not counted. No amount
     * is read, and nothing that is computed changes.
     *
     * @param  Builder<Transaction>  $expenses
     * @return Collection<array-key, int> relations, by identifier of expense; no entry for an expense that has none
     */
    public static function uncounted(Builder $expenses): Collection
    {
        return Reimbursement::query()->active()
            ->whereIn('reimbursements.expense_id', (clone $expenses)->select('transactions.id'))
            ->whereNotIn('reimbursements.refund_id', self::counting()->select('transactions.id'))
            ->toBase()->groupBy('reimbursements.expense_id')
            ->selectRaw('reimbursements.expense_id as expense_id, count(*) as relations')
            ->pluck('relations', 'expense_id')->map(fn (mixed $relations): int => (int) $relations);
    }

    /**
     * The medical expenses paid over a period on a perimeter of accounts, most recent first, and
     * their totals. The period bears on the day of the expense: its refunds count whenever they
     * were received.
     *
     * Each row: line, paid, refunded, remaining (never below zero), excess (what the refunds the
     * reader sees exceed the expense by: to be checked), expected (what a person said to expect,
     * or null), closed, state — none, partial, full or closed —, and uncounted: the relations that
     * hold while their refund counts nowhere (uncounted()), to be undone or checked.
     * Totals, kept apart: paid; refunded; remaining; excess; expected — of the expenses whose
     * follow-up is not over, never more than what is left of each —; closed_count and
     * closed_remaining, the expenses whose follow-up is over and what they finally cost.
     *
     * @param  iterable<Account>|null  $accounts  the perimeter; null means every account the current user may see
     * @return array{rows: list<array{line: Transaction, paid: int, refunded: int, remaining: int, excess: int, expected: ?int, closed: bool, state: string, uncounted: int}>, totals: array{paid: int, refunded: int, remaining: int, excess: int, expected: int, closed_count: int, closed_remaining: int}}
     */
    public static function of(Period $period, ?iterable $accounts = null): array
    {
        $rows = self::rows(self::medical(Flows::lines($period->from, $period->to, $accounts)));
        $closed = array_values(array_filter($rows, fn (array $row) => $row['closed']));
        $sum = fn (array $of, string $what): int => (int) array_sum(array_column($of, $what));

        return ['rows' => $rows, 'totals' => [
            'paid' => $sum($rows, 'paid'),
            'refunded' => $sum($rows, 'refunded'),
            'remaining' => $sum($rows, 'remaining'),
            'excess' => $sum($rows, 'excess'),
            // A note typed in by a person, never a claim: not counted beyond what is left, nor once the follow-up is over.
            'expected' => (int) array_sum(array_map(fn (array $row) => $row['closed'] ? 0 : min($row['expected'] ?? 0, $row['remaining']), $rows)),
            'closed_count' => count($closed),
            'closed_remaining' => $sum($closed, 'remaining'),
        ]];
    }

    /**
     * The refunds received that wait on a perimeter of accounts, most recent first (see waiting()),
     * and those from which a relation that counts nowhere still takes its part, until it is undone:
     * its expense was removed or is no longer a medical expense, or the refund itself is no longer
     * classified as health.
     *
     * Each row: line, available, classified (health, other, or none: what the refund is classified
     * as today — set against an expense, it takes the category of that expense), payer (said by a
     * person, or null), guess (from the label), pending (whether it waits to be set against an
     * expense), stale (the relations to undo, each with what is lost: its expense or its refund),
     * and what is proposed for it — worked out here each time, never stored, never applied by
     * itself. Among the medical expenses of the perimeter that the accounts allow, whose follow-up
     * is not over, with something left, paid on the day of the refund or within the 180 days before,
     * and not already set against this refund: the only one of which exactly the available amount is
     * left; failing that the only one there is; otherwise none, and "candidates" says how many a
     * person has to choose from.
     *
     * @param  iterable<Account>|null  $accounts
     * @return list<array{line: Transaction, available: int, classified: string, payer: ?HealthPayer, guess: HealthPayer, pending: bool, stale: list<array{relation: Reimbursement, lost: string}>, proposal: ?array{line: Transaction, remaining: int, amount: int, exact: bool}, candidates: int}>
     */
    public static function refunds(?iterable $accounts = null): array
    {
        $perimeter = Flows::perimeter($accounts);
        $stale = Reimbursement::query()->active()
            ->where(fn (Builder $relation) => $relation
                ->whereNotIn('reimbursements.expense_id', self::medical()->select('transactions.id'))
                ->orWhereNotIn('reimbursements.refund_id', self::counting()->select('transactions.id')))
            ->with(['expense', 'author'])->orderBy('reimbursements.created_at')->orderBy('reimbursements.id')->get();
        // Of these, the relations whose expense still is a medical one: it is their refund that no longer counts.
        $stillMedical = self::medical()->whereKey($stale->pluck('expense_id')->unique()->values()->all())->pluck('transactions.id')->flip();
        $stale = $stale->groupBy('refund_id');

        $lines = self::received(withAvailable: true)
            ->whereIn('transactions.account_id', $perimeter)
            ->where(fn (Builder $line) => self::waiting($line)->orWhereIn('transactions.id', $stale->keys()->all()))
            ->with(['account', 'category'])
            ->orderByDesc('transactions.booked_on')->orderByDesc('transactions.amount_cents')->orderByDesc('transactions.created_at')->orderBy('transactions.id')
            ->get();
        $payers = HealthFollowup::query()->whereKey($lines->modelKeys())->whereNotNull('payer')->get()->keyBy('transaction_id');
        $health = self::family()->pluck('categories.id')->flip();

        // The expenses a waiting refund may be proposed for, read once for all of them.
        $waiting = self::waiting(self::received())->whereKey($lines->modelKeys())->pluck('transactions.id')->flip();
        $candidates = [];
        $linked = collect();
        if ($waiting->isNotEmpty()) {
            $days = $lines->filter(fn (Transaction $line) => $waiting->has($line->id))->map(fn (Transaction $line) => $line->booked_on->toDateString());
            $candidates = array_filter(
                self::rows(self::medical()->whereIn('transactions.account_id', $perimeter)
                    ->whereBetween('transactions.booked_on', [CarbonImmutable::parse($days->min())->subDays(self::DAYS)->toDateString(), $days->max()])),
                fn (array $row) => ! $row['closed'] && $row['remaining'] > 0,
            );
            $linked = Reimbursement::query()->active()->whereIn('reimbursements.refund_id', $waiting->keys()->all())->toBase()
                ->get(['expense_id', 'refund_id'])->mapWithKeys(fn (object $pair) => [$pair->refund_id.'|'.$pair->expense_id => true]);
        }

        // The day of each candidate, read once: every refund that waits is compared with every candidate, and reading
        // the day of a line makes a date each time.
        $paidOn = array_map(fn (array $row): string => $row['line']->booked_on->toDateString(), $candidates);

        return $lines->map(function (Transaction $line) use ($stale, $stillMedical, $payers, $health, $waiting, $candidates, $paidOn, $linked) {
            $available = self::available($line);
            $pending = $waiting->has($line->id);
            $received = $line->booked_on;
            [$earliest, $day] = [$received->subDays(self::DAYS)->toDateString(), $received->toDateString()];
            $compatible = $pending ? array_values(array_filter($candidates, fn (array $row, int $at) => $paidOn[$at] <= $day && $paidOn[$at] >= $earliest
                && Reimbursement::allowedBetween($row['line']->account, $line->account)
                && ! $linked->has($line->id.'|'.$row['line']->id), ARRAY_FILTER_USE_BOTH)) : [];
            $exact = array_values(array_filter($compatible, fn (array $row) => $row['remaining'] === $available));
            $proposed = match (true) {
                count($exact) === 1 => $exact[0],
                count($compatible) === 1 => $compatible[0],
                default => null,
            };

            return [
                'line' => $line,
                'available' => $available,
                'classified' => self::classified($line, $health),
                'payer' => $payers->get($line->id)?->payer,
                'guess' => HealthPayer::guess($line->label_key),
                'pending' => $pending,
                'stale' => array_values(array_map(fn (Reimbursement $relation) => [
                    'relation' => $relation, 'lost' => $stillMedical->has($relation->expense_id) ? 'refund' : 'expense',
                ], $stale->has($line->id) ? $stale->get($line->id)->all() : [])),
                'proposal' => $proposed === null ? null : [
                    'line' => $proposed['line'], 'remaining' => $proposed['remaining'],
                    'amount' => min($available, $proposed['remaining']), 'exact' => $proposed['remaining'] === $available,
                ],
                'candidates' => count($compatible),
            ];
        })->values()->all();
    }

    /**
     * What may be set against one expense, for the person who reads its row: the refunds already set
     * against it — whose amount is then corrected — and those that wait on the perimeter, on accounts
     * the rule allows. For each: line, classified (as in refunds()), already (what is set between the
     * two today) and most (the highest amount the pair may take: what is left of the refund and of
     * the expense, as the reader sees it).
     *
     * @param  array{line: Transaction, paid: int, refunded: int}  $row  a row of of()
     * @param  iterable<Account>|null  $accounts
     * @return list<array{line: Transaction, classified: string, already: int, most: int}>
     */
    public static function attachable(array $row, ?iterable $accounts = null): array
    {
        $expense = $row['line'];
        $set = Reimbursement::query()->active()->where('reimbursements.expense_id', $expense->id)->pluck('amount_cents', 'refund_id');
        $health = self::family()->pluck('categories.id')->flip();

        return self::received(withAvailable: true)
            ->where(fn (Builder $line) => $line
                ->whereIn('transactions.id', $set->keys()->all())
                ->orWhere(fn (Builder $waiting) => self::waiting($waiting)->whereIn('transactions.account_id', Flows::perimeter($accounts))))
            ->with(['account', 'category'])
            ->orderByDesc('transactions.booked_on')->orderByDesc('transactions.amount_cents')->orderByDesc('transactions.created_at')->orderBy('transactions.id')
            ->get()
            ->filter(fn (Transaction $line) => Reimbursement::allowedBetween($expense->account, $line->account))
            ->map(function (Transaction $line) use ($row, $set, $health) {
                $already = (int) $set->get($line->id, 0);
                $classified = self::classified($line, $health);
                // What is set between the two is in "refunded" only while the refund is classified as health.
                $left = $row['paid'] - $row['refunded'] + ($classified === 'health' ? $already : 0);

                return ['line' => $line, 'classified' => $classified, 'already' => $already, 'most' => max(0, min(self::available($line) + $already, $left))];
            })
            ->filter(fn (array $choice) => $choice['most'] > 0)->values()->all();
    }

    /**
     * Every refund ever set against an expense, as the reader sees them, oldest first — those that
     * hold and those that were undone: the history, with its authors.
     *
     * @return list<array{relation: Reimbursement, counts: bool, payer: ?HealthPayer}> counts: whether it lowers what is left to pay today
     */
    public static function relations(Transaction $expense): array
    {
        $relations = Reimbursement::query()->where('reimbursements.expense_id', $expense->id)->with(['refund.account', 'author', 'undoer'])
            ->orderBy('reimbursements.created_at')->orderByRaw('reimbursements.undone_at is null')->orderBy('reimbursements.undone_at')->orderBy('reimbursements.id')->get();
        $refunds = $relations->pluck('refund_id')->unique()->values()->all();
        $counting = self::counting()->whereKey($refunds)->pluck('transactions.id')->flip();
        $payers = HealthFollowup::query()->whereKey($refunds)->get()->keyBy('transaction_id');

        return $relations->map(fn (Reimbursement $relation) => [
            'relation' => $relation,
            'counts' => $relation->undone_at === null && $counting->has($relation->refund_id),
            'payer' => $payers->get($relation->refund_id)?->payer,
        ])->all();
    }

    /**
     * @param  Builder<Transaction>  $expenses
     * @return list<array{line: Transaction, paid: int, refunded: int, remaining: int, excess: int, expected: ?int, closed: bool, state: string, uncounted: int}>
     */
    private static function rows(Builder $expenses): array
    {
        $refunded = self::refunded($expenses);
        $uncounted = self::uncounted($expenses);
        $followups = HealthFollowup::query()->whereIn('health_followups.transaction_id', (clone $expenses)->select('transactions.id'))->get()->keyBy('transaction_id');

        return (clone $expenses)->with(['account', 'category.parent'])
            ->orderByDesc('transactions.booked_on')->orderBy('transactions.amount_cents')->orderByDesc('transactions.created_at')->orderBy('transactions.id')
            ->get()
            ->map(function (Transaction $line) use ($refunded, $uncounted, $followups) {
                $paid = -$line->amount_cents;
                $back = $refunded->get($line->id, 0);
                $followup = $followups->get($line->id);
                $closed = $followup !== null && $followup->isClosed();

                return [
                    'line' => $line,
                    'paid' => $paid,
                    'refunded' => $back,
                    'remaining' => max(0, $paid - $back),
                    'excess' => max(0, $back - $paid),
                    'expected' => $followup?->expected_cents,
                    'closed' => $closed,
                    'state' => match (true) {
                        $closed => 'closed',
                        $back === 0 => 'none',
                        $back < $paid => 'partial',
                        default => 'full',
                    },
                    'uncounted' => $uncounted->get($line->id, 0),
                ];
            })->values()->all();
    }

    /**
     * The sums received: ordinary lines of a positive amount, dated today or before, still there.
     *
     * @param  bool  $withAvailable  adds to each line what is already set against expenses (see available())
     * @return Builder<Transaction>
     */
    private static function received(bool $withAvailable = false): Builder
    {
        $lines = Transaction::query()->effective()->ordinary()->where('transactions.amount_cents', '>', 0);

        return $withAvailable ? $lines->select('transactions.*')->selectRaw(Reimbursement::consumedSql().' as consumed_cents') : $lines;
    }

    /**
     * The refunds that count: sums received that are classified as a health expense — like the
     * expense on its side —, so that what lowers the cost of health is never income as well (INV-14).
     * Removed, dated after today, taken into a confirmed transfer or classified elsewhere by a
     * person, a refund refunds nothing; back, it does again.
     *
     * @return Builder<Transaction>
     */
    private static function counting(): Builder
    {
        return self::received()->whereIn('transactions.category_id', self::family()->select('categories.id'));
    }

    /**
     * Narrows sums received to those that wait to be set against an expense, with something still
     * available: classified as health — by a person, or by what that person taught (R-18) —; or
     * given a payer by a person; or classified by nobody yet while their label names the health
     * insurance or a mutual insurer (HealthPayer). The last ones are only shown: nothing says they
     * are refunds until a person sets them against an expense (R-18, R-19).
     *
     * @param  Builder<Transaction>  $lines
     * @return Builder<Transaction>
     */
    private static function waiting(Builder $lines): Builder
    {
        return $lines->where(fn (Builder $line) => $line
            ->whereRaw('transactions.amount_cents > '.Reimbursement::consumedSql())
            ->where(fn (Builder $said) => $said
                ->whereIn('transactions.category_id', self::family()->select('categories.id'))
                ->orWhereIn('transactions.id', HealthFollowup::query()->whereNotNull('health_followups.payer')->select('health_followups.transaction_id'))
                ->orWhere(fn (Builder $named) => $named
                    // What the reader sees as uncategorised, as in the register (R-17).
                    ->where(fn (Builder $none) => $none->whereNull('transactions.category_id')->orWhereNotIn('transactions.category_id', Category::query()->select('categories.id')))
                    ->where(function (Builder $label) {
                        // Whole words of the label key, as HealthPayer::guess() reads them.
                        foreach (HealthPayer::words() as $word) {
                            $label->orWhereRaw("(' ' || transactions.label_key || ' ') like ?", ['% '.$word.' %']);
                        }
                    }))));
    }

    /**
     * What a sum received is classified as, for the reader: a health expense, something else, or nothing.
     *
     * @param  Collection<array-key, mixed>  $health  the identifiers of the categories of family(), as keys
     * @return 'health'|'other'|'none'
     */
    private static function classified(Transaction $refund, Collection $health): string
    {
        return match (true) {
            $health->has($refund->category_id ?? '') => 'health',
            $refund->category === null => 'none',
            default => 'other',
        };
    }

    /**
     * What is left of a refund read with received(withAvailable: true): its amount less everything
     * set against expenses (Reimbursement::consumed()).
     */
    private static function available(Transaction $refund): int
    {
        return $refund->amount_cents - (int) $refund->getAttribute('consumed_cents');
    }
}
