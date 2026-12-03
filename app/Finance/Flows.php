<?php

namespace App\Finance;

use App\Enums\CategoryKind;
use App\Enums\TransactionKind;
use App\Models\Account;
use App\Models\Transaction;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * What entered and left a perimeter — a set of accounts — over a period (docs/FINANCE.md R-06, R-07, R-10, R-12).
 *
 * Each line of the perimeter falls into exactly one case:
 * - ordinary line, including a leg of a transfer that is only suspected: income or expense — by
 *   the kind of its category when the reader sees one, by its sign otherwise, so that a refund
 *   lowers expenses instead of passing for income (R-19);
 * - leg of a confirmed transfer whose other leg is in the perimeter too: internal, counted nowhere,
 *   so moving money inside the perimeter changes no total;
 * - leg of a confirmed transfer whose other leg is elsewhere (outside the perimeter, in an account
 *   that is not tracked, or not known yet): funds entering or leaving the perimeter. This is not
 *   ordinary income or expense, and it is reported apart;
 * - adjustment recorded to match an observed bank balance: reported apart too.
 *
 * The same transfer is therefore internal for one reader and a movement of funds for another. The
 * answer only depends on the lines of the perimeter: it is the same whether the other leg is
 * hidden from the reader or does not exist, so it reveals nothing about it. Removed lines count
 * nowhere. Neither does a line dated after today, until its day (AD-022): the other line of its
 * transfer, once effective, counts as it would with any other line beside it — internal while the
 * perimeter holds both accounts, funds entering or leaving it otherwise.
 */
final class Flows
{
    /**
     * @param  iterable<Account>|null  $accounts  the perimeter; null means every account the current user may see
     * @return array{income: int, expense: int, funds_in: int, funds_out: int, adjustments: int} cents, signed: expenses and funds going out are negative, a refund is a positive part of expenses
     */
    public static function between(DateTimeInterface $from, DateTimeInterface $to, ?iterable $accounts = null): array
    {
        $lines = self::lines($from, $to, $accounts);
        $ordinary = (clone $lines)->ordinary();
        [$countedAs, $bindings] = Transaction::countedAsSql();
        $crossingThePerimeter = self::crossing(clone $lines, $accounts);

        // An ordinary line counts by the kind of its category when its reader sees one, by its sign otherwise (R-19).
        $counted = fn (CategoryKind $kind): int => (int) (clone $ordinary)->whereRaw($countedAs.' = ?', [...$bindings, $kind->value])->sum('amount_cents');
        $sum = fn (Builder $query, string $sign): int => (int) (clone $query)->where('amount_cents', $sign, 0)->sum('amount_cents');

        return [
            'income' => $counted(CategoryKind::Income),
            'expense' => $counted(CategoryKind::Expense),
            'funds_in' => $sum($crossingThePerimeter, '>'),
            'funds_out' => $sum($crossingThePerimeter, '<'),
            'adjustments' => (int) (clone $lines)->where('kind', TransactionKind::Adjustment)->sum('amount_cents'),
        ];
    }

    /**
     * Narrows lines to those of a confirmed transfer whose other line is not in the perimeter: the
     * funds entering it (positive) or leaving it (negative). The register lists them with the same rule.
     * The other line is looked for whatever its day: one dated after today is in the perimeter
     * already, so the line that came first stays internal instead of passing for funds going out.
     *
     * @param  Builder<Transaction>  $lines
     * @param  iterable<Account>|null  $accounts
     * @return Builder<Transaction>
     */
    public static function crossing(Builder $lines, ?iterable $accounts): Builder
    {
        $perimeter = self::perimeter($accounts);

        return $lines->inConfirmedTransfer()->whereNotExists(fn (QueryBuilder $other) => $other
            ->from('transactions as other')
            ->whereColumn('other.transfer_id', 'transactions.transfer_id')
            ->whereColumn('other.id', '!=', 'transactions.id')
            ->whereNull('other.deleted_at')
            ->whereIn('other.account_id', $perimeter));
    }

    /**
     * The lines of a perimeter that count over a period: removed ones and those dated after today
     * left out (AD-022), through the visibility filter — a perimeter is never wider than what the
     * reader may see. Every flow and every analysis starts from here.
     *
     * @param  iterable<Account>|null  $accounts
     * @return Builder<Transaction>
     */
    public static function lines(DateTimeInterface $from, DateTimeInterface $to, ?iterable $accounts = null): Builder
    {
        return Transaction::query()
            ->effective()
            ->whereIn('transactions.account_id', self::perimeter($accounts))
            ->whereBetween('transactions.booked_on', [$from->format('Y-m-d'), $to->format('Y-m-d')]);
    }

    /**
     * @param  iterable<Account>|null  $accounts  null means every account the current user may see
     * @return Builder<Account> the identifiers of the accounts of the perimeter the reader sees
     */
    public static function perimeter(?iterable $accounts): Builder
    {
        $perimeter = Account::query()->select('accounts.id');
        if ($accounts !== null) {
            $perimeter->whereKey(collect($accounts)->map(fn (Account $account) => $account->id)->all());
        }

        return $perimeter;
    }
}
