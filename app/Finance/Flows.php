<?php

namespace App\Finance;

use App\Models\Transaction;
use DateTimeInterface;

/**
 * Income and expense actually recorded over a period, for everything the current user may see.
 * Each account is counted once (a joint account is one account), and the legs of a confirmed
 * internal transfer are left out, so moving money between own accounts changes neither total.
 */
final class Flows
{
    /**
     * @return array{income: int, expense: int} cents; expense is zero or negative
     */
    public static function between(DateTimeInterface $from, DateTimeInterface $to): array
    {
        $counted = Transaction::query()
            ->countedInFlows()
            ->whereBetween('booked_on', [$from->format('Y-m-d'), $to->format('Y-m-d')]);

        return [
            'income' => (int) (clone $counted)->where('amount_cents', '>', 0)->sum('amount_cents'),
            'expense' => (int) (clone $counted)->where('amount_cents', '<', 0)->sum('amount_cents'),
        ];
    }
}
