<?php

namespace App\Finance;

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
 * - ordinary line, including a leg of a transfer that is only suspected: income or expense;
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
 * nowhere.
 */
final class Flows
{
    /**
     * @param  iterable<Account>|null  $accounts  the perimeter; null means every account the current user may see
     * @return array{income: int, expense: int, funds_in: int, funds_out: int, adjustments: int} cents;
     *                                                                                           expense and funds_out are zero or negative, adjustments is a signed net
     */
    public static function between(DateTimeInterface $from, DateTimeInterface $to, ?iterable $accounts = null): array
    {
        // Through the visibility filter: a perimeter is never wider than what the reader may see.
        $perimeter = Account::query()->select('id');
        if ($accounts !== null) {
            $perimeter->whereKey(collect($accounts)->map(fn (Account $account) => $account->id)->all());
        }

        $lines = Transaction::query()
            ->whereIn('account_id', clone $perimeter)
            ->whereBetween('booked_on', [$from->format('Y-m-d'), $to->format('Y-m-d')]);

        $ordinary = (clone $lines)->ordinary();

        $crossingThePerimeter = (clone $lines)
            ->inConfirmedTransfer()
            ->whereNotExists(fn (QueryBuilder $other) => $other
                ->from('transactions as other')
                ->whereColumn('other.transfer_id', 'transactions.transfer_id')
                ->whereColumn('other.id', '!=', 'transactions.id')
                ->whereNull('other.deleted_at')
                ->whereIn('other.account_id', clone $perimeter));

        $sum = fn (Builder $query, string $sign): int => (int) (clone $query)->where('amount_cents', $sign, 0)->sum('amount_cents');

        return [
            'income' => $sum($ordinary, '>'),
            'expense' => $sum($ordinary, '<'),
            'funds_in' => $sum($crossingThePerimeter, '>'),
            'funds_out' => $sum($crossingThePerimeter, '<'),
            'adjustments' => (int) (clone $lines)->where('kind', TransactionKind::Adjustment)->sum('amount_cents'),
        ];
    }
}
