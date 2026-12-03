<?php

namespace App\Wealth;

use App\Enums\AccountType;
use App\Enums\TransactionKind;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use Carbon\CarbonImmutable;

/**
 * What the savings accounts of a perimeter tell (REQ-21, AD-024): the balance of each at the end of
 * a day, their sum, those balances month after month, and what moved on them over a year.
 *
 * A savings account is a bank account of the register, and nothing else: nothing is entered here,
 * and nothing here changes how a line counts. Money moved to a savings account by a transfer stays
 * a transfer (AD-008) — neither an expense nor income — and no total of App\Finance reads this.
 *
 * Over a span of days, what moved on a savings account is told in four parts, each a signed sum of
 * its lines of those days — removed lines and lines dated after today left out:
 * **interest really received**, the ordinary lines classified in the category of the initial
 * nomenclature « Intérêts et dividendes » as the reader sees it; **adjustments**, the lines written
 * to match an observed balance; **deposits**, every other line that brings money in, transfers
 * received included; **withdrawals**, every other line that takes money out. The four add up to
 * the change of the balance over the span, whenever both balances are known: nothing is counted
 * twice, and nothing is left out. No rate, and nothing an account "brought in" beyond these lines,
 * is ever worked out.
 *
 * Amounts are integer cents.
 *
 * @phpstan-import-type Reading from NetWorth
 *
 * @phpstan-type Moved array{deposits: int, withdrawals: int, interest: int, adjustments: int, change: ?int}
 * @phpstan-type Year array{from: CarbonImmutable, to: CarbonImmutable, rows: list<array{account: Account, moved: Moved}>, total: Moved}
 */
final class Savings
{
    /** The entry of the initial nomenclature (App\Categories\Nomenclature) whose lines are interest received. */
    public const INTEREST = 'assets.interest';

    private const NOTHING = ['deposits' => 0, 'withdrawals' => 0, 'interest' => 0, 'adjustments' => 0];

    /**
     * The savings accounts of a reading (NetWorth::read()) at the end of a day, today at the latest.
     *
     * `accounts`: each with its balance of that day, null when it is not known — never zero.
     * `total` and `unknown`: the sum of the balances that are known, and how many are not. `months`:
     * the same two figures at the end of each of the twelve months before, then on that day.
     * `years`: what moved from 1 January of the year of that day to that day, then over the whole
     * year before — for each account and in all; `change` is the balance at the end less the balance
     * on the eve of the first day, null when either is not known.
     *
     * Two grouped readings of the register, through the visibility filter, whatever the number of accounts.
     *
     * @param  Reading  $read
     * @return array{accounts: list<array{account: Account, balance: ?int}>, total: int, unknown: int, months: list<array{day: CarbonImmutable, total: int, unknown: int}>, years: list<Year>}
     */
    public static function of(array $read, CarbonImmutable $day): array
    {
        $day = $day->greaterThan($read['today']) ? $read['today'] : $day->startOfDay();
        $accounts = $read['accounts']->filter(fn (Account $account) => $account->type === AccountType::Savings)->values();

        $months = [];
        foreach (NetWorth::monthEnds($day) as $end) {
            [$total, $unknown] = [0, 0];
            foreach ($accounts as $account) {
                $balance = NetWorth::balance($read, $account, $end->toDateString());
                $total += $balance ?? 0;
                $unknown += $balance === null ? 1 : 0;
            }
            $months[] = ['day' => $end, 'total' => $total, 'unknown' => $unknown];
        }
        $now = $months[count($months) - 1];

        $spans = [
            ['from' => CarbonImmutable::create($day->year, 1, 1)->startOfDay(), 'to' => $day],
            ['from' => CarbonImmutable::create($day->year - 1, 1, 1)->startOfDay(), 'to' => CarbonImmutable::create($day->year - 1, 12, 31)->startOfDay()],
        ];
        $moved = $accounts->isEmpty() ? [] : self::moved($accounts->modelKeys(), $spans[1]['from'], $day);

        $years = [];
        foreach ($spans as $span) {
            [$rows, $changes] = [[], []];
            $sum = self::NOTHING;
            foreach ($accounts as $account) {
                $parts = $moved[$account->id][$span['from']->year] ?? self::NOTHING;
                [$before, $after] = [NetWorth::balance($read, $account, $span['from']->subDay()->toDateString()), NetWorth::balance($read, $account, $span['to']->toDateString())];
                $changes[] = $before === null || $after === null ? null : $after - $before;
                $rows[] = ['account' => $account, 'moved' => $parts + ['change' => $changes[count($changes) - 1]]];
                foreach ($parts as $part => $cents) {
                    $sum[$part] += $cents;
                }
            }
            // The change of the whole is known when the change of each account is.
            $years[] = ['from' => $span['from'], 'to' => $span['to'], 'rows' => $rows, 'total' => $sum + ['change' => in_array(null, $changes, true) ? null : (int) array_sum($changes)]];
        }

        $balances = [];
        foreach ($accounts as $account) {
            $balances[] = ['account' => $account, 'balance' => NetWorth::balance($read, $account, $day->toDateString())];
        }

        return [
            'accounts' => $balances,
            'total' => $now['total'],
            'unknown' => $now['unknown'],
            'months' => $months,
            'years' => $years,
        ];
    }

    /**
     * What moved on accounts between two days, by account and by calendar year, in four signed parts
     * (see the class). Interest is read apart — the ordinary lines of the category the reader sees —
     * and taken off the money that came in or went out, of which it is a part.
     *
     * @param  list<string>  $accountIds
     * @return array<string, array<int, array{deposits: int, withdrawals: int, interest: int, adjustments: int}>>
     */
    private static function moved(array $accountIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $lines = fn () => Transaction::query()->effective()
            ->whereIn('transactions.account_id', $accountIds)
            ->whereBetween('transactions.booked_on', [$from->toDateString(), $to->toDateString()]);
        $byYear = 'transactions.account_id as account_id, cast(extract(year from transactions.booked_on) as integer) as year';

        $moved = [];
        $all = $lines()->toBase()
            ->selectRaw($byYear.', '
                .'sum(case when transactions.kind = ? then transactions.amount_cents else 0 end) as adjustments, '
                .'sum(case when transactions.kind <> ? and transactions.amount_cents > 0 then transactions.amount_cents else 0 end) as money_in, '
                .'sum(case when transactions.kind <> ? and transactions.amount_cents < 0 then transactions.amount_cents else 0 end) as money_out', array_fill(0, 3, TransactionKind::Adjustment->value))
            ->groupByRaw('1, 2')
            ->get();
        foreach ($all as $row) {
            $moved[(string) $row->account_id][(int) $row->year] = ['deposits' => (int) $row->money_in, 'withdrawals' => (int) $row->money_out, 'interest' => 0, 'adjustments' => (int) $row->adjustments];
        }

        $interest = $lines()->ordinary()
            ->whereIn('transactions.category_id', Category::query()->where('categories.code', self::INTEREST)->select('categories.id'))
            ->toBase()
            ->selectRaw($byYear.', '
                .'sum(case when transactions.amount_cents > 0 then transactions.amount_cents else 0 end) as money_in, '
                .'sum(case when transactions.amount_cents < 0 then transactions.amount_cents else 0 end) as money_out')
            ->groupByRaw('1, 2')
            ->get();
        foreach ($interest as $row) {
            $parts = $moved[(string) $row->account_id][(int) $row->year] ?? self::NOTHING;
            $moved[(string) $row->account_id][(int) $row->year] = [
                'deposits' => $parts['deposits'] - (int) $row->money_in,
                'withdrawals' => $parts['withdrawals'] - (int) $row->money_out,
                'interest' => (int) $row->money_in + (int) $row->money_out,
                'adjustments' => $parts['adjustments'],
            ];
        }

        return $moved;
    }
}
