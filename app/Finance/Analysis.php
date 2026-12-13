<?php

namespace App\Finance;

use App\Enums\CategoryKind;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * What the dashboard and the analyses show: totals, indicators, sums by category and by month,
 * comparisons (docs/FINANCE.md R-19 to R-21).
 *
 * Everything is computed from the register, each time, by queries that go through the visibility
 * filter: a perimeter is never wider than what the reader sees, and nothing is stored apart.
 * Only the lines that count are read (Flows::lines()): none dated after today, until its day (AD-022).
 * Amounts are integer cents, signed as in the register: an expense is negative.
 */
final class Analysis
{
    /**
     * The totals and the indicators of a period (R-20). The three indicators — flow balance,
     * available cash (see liquidity()) and what is left after fixed charges — are distinct, never
     * one for another (DF-021).
     *
     * @param  iterable<Account>|null  $accounts  the perimeter; null means every account the current user may see
     * @return array{income: int, expense: int, funds_in: int, funds_out: int, adjustments: int, flow_balance: int, fixed_charges: int, fixed_count: int, left_after_fixed_charges: ?int, exceptional: int, exceptional_count: int, subscriptions: int, subscription_count: int, uncategorised: int}
     */
    public static function totals(Period $period, ?iterable $accounts = null): array
    {
        $flows = Flows::between($period->from, $period->to, $accounts);
        [$countedAs, $bindings] = Transaction::countedAsSql();
        $ordinary = self::ordinary($period->from, $period->to, $accounts);

        // Fixed charges: the expenses a person said to be one, and those of the recurring expenses
        // followed as fixed charges, unless a person said otherwise of a line (R-23). Nothing proposed counts.
        $expenses = (clone $ordinary)->whereRaw($countedAs.' = ?', [...$bindings, CategoryKind::Expense->value]);
        $sum = fn (Builder $lines) => $lines->toBase()->selectRaw('coalesce(sum(transactions.amount_cents), 0) as total, count(*) as lines')->first();
        $fixed = $sum((clone $expenses)->whereRaw(Transaction::fixedSql()));
        $fixedCount = (int) ($fixed->lines ?? 0);
        // Exceptional expenses: said so by a person; counted in the expenses like any other, and shown apart (R-25).
        $exceptional = $sum((clone $expenses)->where('transactions.exceptional', true));
        // What the subscriptions a person follows really took over the period: payments, never an equivalent (R-22).
        $subscriptions = $sum((clone $expenses)->whereRaw(Transaction::heldSql('subscription')));

        return $flows + [
            // Everything that entered the perimeter or left it; adjustments are no flow.
            'flow_balance' => $flows['income'] + $flows['expense'] + $flows['funds_in'] + $flows['funds_out'],
            'fixed_charges' => (int) ($fixed->total ?? 0),
            'fixed_count' => $fixedCount,
            // Without any marked fixed charge the indicator is not known: it is not the income.
            'left_after_fixed_charges' => $fixedCount > 0 ? $flows['income'] + (int) $fixed->total : null,
            'exceptional' => (int) ($exceptional->total ?? 0),
            'exceptional_count' => (int) ($exceptional->lines ?? 0),
            'subscriptions' => (int) ($subscriptions->total ?? 0),
            'subscription_count' => (int) ($subscriptions->lines ?? 0),
            // What is left to categorise, lines of zero included: what the register lists as uncategorised.
            'uncategorised' => Flows::lines($period->from, $period->to, $accounts)->ordinary()->where(fn (Builder $line) => $line
                ->whereNull('transactions.category_id')->orWhereNotIn('transactions.category_id', Category::query()->select('id')))->count(),
        ];
    }

    /**
     * Expenses and income by category, sub-categories under their category, largest first. A line
     * whose category the reader does not see counts as uncategorised (R-17); each kind has one
     * such row at most, with a null category.
     *
     * @param  iterable<Account>|null  $accounts
     * @return array{expense: list<array{category: ?Category, total: int, count: int, subs: list<array{category: ?Category, total: int, count: int}>}>, income: list<array{category: ?Category, total: int, count: int, subs: list<array{category: ?Category, total: int, count: int}>}>}
     */
    public static function byCategory(Period $period, ?iterable $accounts = null): array
    {
        $visible = Category::query()->get()->keyBy('id');
        $rows = self::ordinary($period->from, $period->to, $accounts)->toBase()
            ->selectRaw('transactions.category_id as category_id, (transactions.amount_cents < 0) as negative, sum(transactions.amount_cents) as total, count(*) as lines')
            ->groupByRaw('transactions.category_id, (transactions.amount_cents < 0)')->get();

        $tree = [CategoryKind::Expense->value => [], CategoryKind::Income->value => []];
        foreach ($rows as $row) {
            $category = $row->category_id === null ? null : $visible->get($row->category_id);
            $kind = $category?->kind->value ?? ($row->negative ? CategoryKind::Expense->value : CategoryKind::Income->value);
            $top = $category === null || $category->parent_id === null ? $category : ($visible->get($category->parent_id) ?? $category);
            $sub = $category !== null && $top !== null && $top->id !== $category->id ? $category : null;

            $topKey = $top->id ?? '';
            $subKey = $sub->id ?? '';
            $tree[$kind][$topKey] ??= ['category' => $top, 'total' => 0, 'count' => 0, 'subs' => []];
            $tree[$kind][$topKey]['total'] += (int) $row->total;
            $tree[$kind][$topKey]['count'] += (int) $row->lines;
            // Under a category, the lines that have no sub-category make one row, with a null category.
            $tree[$kind][$topKey]['subs'][$subKey] ??= ['category' => $sub, 'total' => 0, 'count' => 0];
            $tree[$kind][$topKey]['subs'][$subKey]['total'] += (int) $row->total;
            $tree[$kind][$topKey]['subs'][$subKey]['count'] += (int) $row->lines;
        }

        // Largest first: the most negative for expenses, the most positive for income.
        foreach ($tree as $kind => $rowsOfKind) {
            // Equal amounts are told apart by name, so that the order never depends on the database.
            $order = fn (array $a, array $b) => ($kind === CategoryKind::Expense->value ? $a['total'] <=> $b['total'] : $b['total'] <=> $a['total'])
                ?: self::byName($a, $b);
            $rowsOfKind = array_map(function (array $row) use ($order) {
                usort($row['subs'], $order);

                return $row;
            }, array_values($rowsOfKind));
            usort($rowsOfKind, $order);
            $tree[$kind] = $rowsOfKind;
        }

        return $tree;
    }

    /**
     * Income and expenses month by month, for every month the two days span.
     *
     * @param  iterable<Account>|null  $accounts
     * @return array<string, array{income: int, expense: int}> by month, as "YYYY-MM"
     */
    public static function monthly(CarbonImmutable $from, CarbonImmutable $to, ?iterable $accounts = null): array
    {
        [$countedAs, $bindings] = Transaction::countedAsSql();
        $rows = self::ordinary($from, $to, $accounts)->toBase()
            ->selectRaw("to_char(transactions.booked_on, 'YYYY-MM') as month, ".$countedAs.' as counted, sum(transactions.amount_cents) as total', $bindings)
            ->groupByRaw('1, 2')->get();

        $months = [];
        for ($month = $from->startOfMonth(); $month->lessThanOrEqualTo($to); $month = $month->addMonthNoOverflow()) {
            $months[$month->format('Y-m')] = [CategoryKind::Income->value => 0, CategoryKind::Expense->value => 0];
        }
        foreach ($rows as $row) {
            $months[$row->month][$row->counted] = (int) $row->total;
        }

        return $months;
    }

    /**
     * Income and expenses of each month the two days span, each month with why its amounts are only
     * known in part (R-21): it is not over, or it starts before the first data of an account of the
     * perimeter. A month still to come, or ended before any account of the perimeter has data, has no
     * amounts at all: it is never shown as nothing received or spent (R-21, R-28). Expenses as amounts
     * spent: positive, refunds deducted.
     *
     * @param  iterable<Account>|null  $accounts
     * @param  list<array{0: string, 1: ?string}>|null  $dataStarts  what dataStarts() gives for these accounts, when already read
     * @return list<array{period: Period, income: ?int, expense: ?int, partial: ?string}>
     */
    public static function months(CarbonImmutable $from, CarbonImmutable $to, ?iterable $accounts, CarbonImmutable $today, ?array $dataStarts = null): array
    {
        $starts = array_column($dataStarts ?? self::dataStarts($accounts), 1);
        $knownFrom = $starts === [] || in_array(null, $starts, true) ? null : max($starts);
        $known = array_filter($starts);
        $knownSince = $known === [] ? null : min($known);
        $months = [];
        foreach (self::monthly($from, $to, $accounts) as $month => $sums) {
            $period = Period::month((int) substr($month, 0, 4), (int) substr($month, 5, 2));
            $missing = match (true) {
                $period->from->greaterThan($today) => 'à venir',
                $knownSince === null || $period->to->toDateString() < $knownSince => 'aucune donnée',
                default => null,
            };
            $partial = match (true) {
                $missing !== null => $missing,
                $period->isUnfinished($today) => 'mois non terminé',
                $knownFrom === null || $period->from->toDateString() < $knownFrom => 'données incomplètes',
                default => null,
            };
            $months[] = ['period' => $period, 'income' => $missing === null ? $sums['income'] : null, 'expense' => $missing === null ? -$sums['expense'] : null, 'partial' => $partial];
        }

        return $months;
    }

    /**
     * Available cash at the end of a day: the balances of the accounts of the perimeter that their
     * owner counts as available (R-20). A balance that is not known is not counted as zero: it is
     * reported, and the total is then partial. Like any balance, it holds no line dated after today.
     *
     * @param  iterable<Account>|null  $accounts
     * @param  array<string, ?int>  $known  balances on that day already read, by account id (a UUID)
     * @return array{total: int, accounts: list<array{account: Account, balance: ?int}>, unknown: int}
     */
    public static function liquidity(CarbonImmutable $day, ?iterable $accounts = null, array $known = []): array
    {
        $balances = Account::query()->whereIn('accounts.id', Flows::perimeter($accounts))->where('available', true)->orderBy('name')->get()
            ->map(fn (Account $account) => ['account' => $account, 'balance' => array_key_exists($account->id, $known) ? $known[$account->id] : $account->balanceOn($day)])->values()->all();

        return [
            'total' => array_sum(array_map(fn (array $entry) => $entry['balance'] ?? 0, $balances)),
            'accounts' => $balances,
            'unknown' => count(array_filter($balances, fn (array $entry) => $entry['balance'] === null)),
        ];
    }

    /**
     * Why the figures of a period may be incomplete (R-21): it is not over, or it starts before
     * the first data of an account — its opening balance or its oldest line. Having no data is
     * not having no expense.
     *
     * @param  iterable<Account>|null  $accounts
     * @param  list<array{0: string, 1: ?string}>|null  $dataStarts  what dataStarts() gives for these accounts, when already read
     * @return list<string> one sentence per reason; none when the period is complete
     */
    public static function gaps(Period $period, ?iterable $accounts, CarbonImmutable $today, ?array $dataStarts = null): array
    {
        $gaps = [];
        if ($period->isUnfinished($today)) {
            $gaps[] = 'La période n’est pas terminée : elle va jusqu’au '.$period->to->format('d/m/Y').'.';
        }
        [$late, $empty] = [[], []];
        foreach ($dataStarts ?? self::dataStarts($accounts) as [$name, $day]) {
            if ($day === null) {
                $empty[] = $name;
            } elseif ($period->from->toDateString() < $day) {
                $late[$day][] = $name;
            }
        }
        // Accounts that start on the same day are named together.
        $named = fn (array $names): string => collect($names)->map(fn (string $name) => "« {$name} »")->join(', ', ' et ');
        ksort($late);
        foreach ($late as $day => $names) {
            $gaps[] = 'Les données de '.$named($names).' commencent le '.CarbonImmutable::parse($day)->format('d/m/Y').' : la période commence avant.';
        }
        if ($empty !== []) {
            $gaps[] = $named($empty).(count($empty) > 1 ? ' n’ont' : ' n’a').' encore aucune donnée.';
        }

        return $gaps;
    }

    /**
     * The day the data of each account of the perimeter start on: its opening balance or its oldest
     * line, whichever comes first; none for an account that has neither (R-21). A line dated after
     * today is no data yet (AD-022): an account that only has such lines has none.
     *
     * @param  iterable<Account>|null  $accounts
     * @return list<array{0: string, 1: ?string}> name of the account and day as YYYY-MM-DD, in the order of the names
     */
    public static function dataStarts(?iterable $accounts): array
    {
        $perimeter = Account::query()->whereIn('accounts.id', Flows::perimeter($accounts))->orderBy('name')->get();
        $oldest = Transaction::query()->effective()->whereIn('account_id', $perimeter->modelKeys())->toBase()
            ->groupBy('account_id')->selectRaw('account_id, min(booked_on) as oldest')->pluck('oldest', 'account_id');

        return $perimeter->map(function (Account $account) use ($oldest) {
            $days = array_filter([$account->opening_balance_on?->toDateString(), isset($oldest[$account->id]) ? substr((string) $oldest[$account->id], 0, 10) : null]);

            return [$account->name, $days === [] ? null : min($days)];
        })->values()->all();
    }

    /**
     * Two periods side by side, category by category: the rows of byCategory() for each, matched.
     *
     * @param  list<array{category: ?Category, total: int, count: int, subs: list<array{category: ?Category, total: int, count: int}>}>  $first
     * @param  list<array{category: ?Category, total: int, count: int, subs: list<array{category: ?Category, total: int, count: int}>}>  $second
     * @return list<array{category: ?Category, first: int, second: int, subs: list<array{category: ?Category, first: int, second: int}>}>
     */
    public static function sideBySide(array $first, array $second): array
    {
        $rows = [];
        foreach (['first' => $first, 'second' => $second] as $side => $period) {
            foreach ($period as $row) {
                $key = $row['category']->id ?? '';
                $rows[$key] ??= ['category' => $row['category'], 'first' => 0, 'second' => 0, 'subs' => []];
                $rows[$key][$side] = $row['total'];
                foreach ($row['subs'] as $sub) {
                    $subKey = $sub['category']->id ?? '';
                    $rows[$key]['subs'][$subKey] ??= ['category' => $sub['category'], 'first' => 0, 'second' => 0];
                    $rows[$key]['subs'][$subKey][$side] = $sub['total'];
                }
            }
        }
        // By the larger of the two amounts, whatever its sign: what weighs most comes first.
        $weight = fn (array $row): int => max(abs($row['first']), abs($row['second']));
        $order = fn (array $a, array $b) => $weight($b) <=> $weight($a) ?: self::byName($a, $b);
        $rows = array_map(function (array $row) use ($order) {
            $row['subs'] = array_values($row['subs']);
            usort($row['subs'], $order);

            return $row;
        }, array_values($rows));
        usort($rows, $order);

        return $rows;
    }

    /**
     * Rows of sideBySide() ordered by their gap (R-21), read as amounts received ($sign 1) or spent
     * ($sign -1): the largest rise first, the largest fall last. A gap too large to be computed exactly
     * is a rise beyond every other one, or a fall beyond every other one; equal gaps by name.
     * Sub-categories in the same order within their category.
     *
     * @param  list<array{category: ?Category, first: int, second: int, subs: list<array{category: ?Category, first: int, second: int}>}>  $rows
     * @return list<array{category: ?Category, first: int, second: int, subs: list<array{category: ?Category, first: int, second: int}>}>
     */
    public static function byGap(array $rows, int $sign): array
    {
        // The gap of amounts spent is the opposite of that of the signed amounts: worked out the other way round, never negated.
        $key = function (array $row) use ($sign): array {
            $gap = $sign > 0 ? self::gap($row['first'], $row['second']) : self::gap($row['second'], $row['first']);

            return $gap === null ? [$sign * ($row['second'] <=> $row['first']), 0] : [0, $gap];
        };
        $order = fn (array $a, array $b): int => $key($b) <=> $key($a) ?: self::byName($a, $b);
        $rows = array_map(function (array $row) use ($order) {
            usort($row['subs'], $order);

            return $row;
        }, $rows);
        usort($rows, $order);

        return $rows;
    }

    /**
     * The second amount minus the first, in cents (R-21). Not given when it leaves the range of
     * integers, where PHP would make it an inexact float: no figure is better than a wrong one.
     */
    public static function gap(int $first, int $second): ?int
    {
        // The difference leaves the integers exactly when one of these bounds is passed (PHP would make it a float).
        if (($first < 0 && $second > PHP_INT_MAX + $first) || ($first > 0 && $second < PHP_INT_MIN + $first)) {
            return null;
        }

        return $second - $first;
    }

    /**
     * The change from one amount to another, in tenths of a percent of the absolute value of the
     * first, rounded half away from zero. Not computed when the first is zero: no percentage is
     * made up (R-21).
     */
    public static function variation(int $first, int $second): ?int
    {
        $gap = self::gap($first, $second);
        if ($gap === null || $gap === PHP_INT_MIN || $first === PHP_INT_MIN) {
            return null;
        }
        $tenths = self::share(abs($gap), abs($first));

        return $tenths === null ? null : ($second < $first ? -$tenths : $tenths);
    }

    /**
     * What a part is of a whole, in tenths of a percent, rounded half up — in whole numbers only.
     * Not computed without a positive whole, for a negative part, nor for amounts so large that
     * the exact computation would leave the range of integers: no figure is better than a wrong one.
     */
    public static function share(int $part, int $whole): ?int
    {
        if ($whole <= 0 || $part < 0 || $part > intdiv(PHP_INT_MAX - $whole, 2000)) {
            return null;
        }

        // Half up: the quotient, plus one when the remainder is at least half the whole — the same as
        // (2000 × part + whole) ÷ (2 × whole), without doubling a whole that may exceed half the integers.
        [$quotient, $remainder] = [intdiv($part * 1000, $whole), $part * 1000 % $whole];

        return $remainder >= $whole - $remainder ? $quotient + 1 : $quotient;
    }

    /**
     * The length of a bar for an amount, in thousandths of the longest: a drawing, never a figure.
     * What is not above zero draws nothing; amounts too large for the exact share are scaled down first.
     */
    public static function length(int $amount, int $longest): int
    {
        if ($amount <= 0 || $longest <= 0) {
            return 0;
        }

        return min(1000, self::share($amount, $longest) ?? intdiv($amount, max(1, intdiv($longest, 1000))));
    }

    /**
     * "+12,3 %", "-4,0 %", or a dash when there is no percentage.
     */
    public static function percent(?int $tenths): string
    {
        if ($tenths === null) {
            return '—';
        }

        return ($tenths > 0 ? '+' : ($tenths < 0 ? '-' : '')).intdiv(abs($tenths), 10).','.(abs($tenths) % 10)."\u{00A0}%";
    }

    /**
     * Alphabetical order of two rows by the name of their category, whatever the case and the accents.
     *
     * @param  array{category: ?Category}  $a
     * @param  array{category: ?Category}  $b
     */
    private static function byName(array $a, array $b): int
    {
        return strcmp(Str::lower(Str::ascii($a['category']->name ?? '')), Str::lower(Str::ascii($b['category']->name ?? '')));
    }

    /**
     * The ordinary lines of a perimeter over a period that count somewhere: not those of zero.
     *
     * @param  iterable<Account>|null  $accounts
     * @return Builder<Transaction>
     */
    private static function ordinary(CarbonImmutable $from, CarbonImmutable $to, ?iterable $accounts): Builder
    {
        return Flows::lines($from, $to, $accounts)->ordinary()->where('transactions.amount_cents', '!=', 0);
    }
}
