<?php

namespace App\Wealth;

use App\Loans\Overview;
use App\Models\Account;
use App\Models\Asset;
use App\Models\Loan;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * The wealth of a perimeter at the end of a day (REQ-21, AD-024, INV-13): what is owned — the gross
 * wealth —, what is owed, and the difference — the net wealth, which may be negative.
 *
 * A state on a day, never a flow, and never stored: it is worked out again at each reading from the
 * register (the balance of each account), from the valuations a person entered for the assets that
 * are no bank account (App\Models\Asset) and from the loans (App\Loans\Overview). Nothing is
 * written here, and nothing here enters a total of App\Finance.
 *
 * Each thing is counted once. A bank account, current or savings, is in the wealth by its balance
 * and by nothing else; when that balance is negative it is an overdraft, counted on the side of the
 * debts and not taken off what is owned. A loan is in the wealth by what is left to repay of it —
 * the value kept, with where it comes from — and by nothing else: the instalment paid already left
 * the balance of its account.
 *
 * What is not known is never counted for zero (INV-16): a balance that is not known on the day, an
 * asset without any valuation of that day or before, a loan whose figures do not hold together are
 * listed as missing, each in the class it is recorded in, and the wealth is said incomplete — its
 * sums are then those of what is known. How much is known of each sum is told apart (known()):
 * nothing is part of it; all of it is known; a part of it is, and the sum is said incomplete;
 * nothing of it is, and it has no figure at all — never 0,00. The net wealth has no figure either
 * when nothing is known of what is owned, or of what is owed.
 *
 * Three perimeters, all read through the visibility filter (INV-18): `accessible`, what the reader
 * sees — what is private to them and what is common to their household —; `private`, their private
 * accounts, their private assets and the loans of those accounts; `common`, the joint accounts of
 * their household, its common assets and the loans of those accounts. The common perimeter is the
 * same for every member. Nothing of what is private to somebody else is ever read. A person
 * without household has one perimeter: what is private to them.
 *
 * Amounts are integer cents.
 *
 * @phpstan-import-type Reading from Overview as LoanReading
 *
 * @phpstan-type Reading array{scope: string, today: CarbonImmutable, accounts: Collection<int, Account>, movements: array<string, list<array{string, int}>>, assets: Collection<int, Asset>, loans: list<LoanReading>}
 * @phpstan-type Item array{kind: string, id: string, name: string, cents: int, origin: string, on: ?CarbonImmutable, estimated: bool, unpaid: int}
 * @phpstan-type Gap array{kind: string, id: string, name: string, class: string, reason: string}
 * @phpstan-type Classes array<string, array{cents: int, items: list<Item>}>
 * @phpstan-type State array{day: CarbonImmutable, gross: int, debts: int, net: int, assets: Classes, liabilities: Classes, missing: list<Gap>, complete: bool, elements: array<string, string>}
 * @phpstan-type Change array{first: ?int, second: ?int, change: ?int}
 */
final class NetWorth
{
    /** The perimeters a member of a household chooses from; the first is the one shown unless asked otherwise. */
    public const SCOPES = ['accessible' => 'Accessible', 'private' => 'Privé', 'common' => 'Commun'];

    /** What is owned, class by class: the bank accounts by their type, the other assets by theirs. */
    public const ASSETS = [
        'checking' => 'Comptes courants',
        'savings' => 'Épargne',
        'investment' => 'Placements financiers',
        'life_insurance' => 'Assurance-vie',
        'securities' => 'Portefeuilles de titres',
        'real_estate' => 'Immobilier',
        'other' => 'Autres actifs',
    ];

    /** What is owed, class by class. */
    public const DEBTS = ['overdraft' => 'Découverts', 'loan' => 'Crédits'];

    /** The classes of what is owned that are bank balances. */
    public const BANK = ['checking', 'savings'];

    /**
     * The sums a state is read by, in the order they are compared: the side each is on — what is
     * owned, what is owed, or the difference — and the classes it adds up, all of them when none is named.
     */
    public const SUMS = [
        'bank' => ['assets', self::BANK],
        'other' => ['assets', ['investment', 'life_insurance', 'securities', 'real_estate', 'other']],
        'gross' => ['assets', null],
        'overdraft' => ['liabilities', ['overdraft']],
        'loan' => ['liabilities', ['loan']],
        'debts' => ['liabilities', null],
        'net' => ['net', null],
    ];

    /** How much is known of a sum (known()): nothing is part of it. */
    public const NONE = 'none';

    /** Everything that is part of the sum is known: the sum is exact. */
    public const WHOLE = 'whole';

    /** A part of it is known: the sum is the one of what is known alone, and is said incomplete. */
    public const PARTIAL = 'partial';

    /** Nothing of what is part of it is known: no figure, never zero. */
    public const UNKNOWN = 'unknown';

    /** Nothing is recorded as owed, while a balance that is not known may be an overdraft: no debt is known, and none is said to be zero. */
    public const OPEN = 'open';

    /** How many months before the one of the day studied the monthly history goes back. */
    public const MONTHS = 12;

    /**
     * The perimeters the current user chooses from: the three of them within a household, what is
     * private to them alone without one.
     *
     * @return array<string, string>
     */
    public static function scopes(): array
    {
        $user = Auth::user();

        return $user instanceof User && $user->household_id !== null ? self::SCOPES : ['private' => self::SCOPES['private']];
    }

    /**
     * Everything the wealth of a perimeter is worked out from, read once through the visibility
     * filter: its accounts, archived ones included, with what moved on each of them day by day — one
     * grouped reading of the register for all of them —, its assets with their valuations, and its
     * loans, each read once as of today (Overview::read()). The wealth of any day, today at the
     * latest, is then worked out without reading anything again (on(), history()).
     *
     * A perimeter that is not one the current user chooses from reads as the first that is.
     *
     * @return Reading
     */
    public static function read(string $scope, CarbonImmutable $today): array
    {
        $scopes = self::scopes();
        $scope = array_key_exists($scope, $scopes) ? $scope : (string) array_key_first($scopes);

        $accounts = Account::query()
            ->when($scope === 'private', fn (Builder $query) => $query->whereNull('accounts.household_id'))
            ->when($scope === 'common', fn (Builder $query) => $query->whereNotNull('accounts.household_id'))
            ->orderBy('accounts.name')->orderBy('accounts.id')->get();
        $assets = Asset::query()->with('valuations')
            ->when($scope === 'private', fn (Builder $query) => $query->whereNotNull('assets.user_id'))
            ->when($scope === 'common', fn (Builder $query) => $query->whereNotNull('assets.household_id'))
            ->orderBy('assets.name')->orderBy('assets.id')->get();

        // What moved on each account, day by day, summed up as it goes: only days after the opening balance count
        // in a balance, as in Account::balanceOn(). Removed lines and lines dated after today are left out.
        $opened = [];
        foreach ($accounts as $account) {
            if ($account->opening_balance_cents !== null && $account->opening_balance_on !== null) {
                $opened[$account->id] = $account->opening_balance_on->toDateString();
            }
        }
        /** @var array<string, list<array{string, int}>> $movements */
        $movements = array_fill_keys(array_keys($opened), []);
        if ($opened !== []) {
            $days = Transaction::query()->effective()->whereIn('transactions.account_id', array_keys($opened))->toBase()
                ->selectRaw('transactions.account_id as account_id, transactions.booked_on as day, sum(transactions.amount_cents) as total')
                ->groupBy('transactions.account_id', 'transactions.booked_on')
                ->orderBy('transactions.booked_on')
                ->get();
            foreach ($days as $row) {
                [$id, $day] = [(string) $row->account_id, (string) $row->day];
                if ($day > $opened[$id]) {
                    $before = $movements[$id] === [] ? 0 : $movements[$id][count($movements[$id]) - 1][1];
                    $movements[$id][] = [$day, $before + (int) $row->total];
                }
            }
        }

        $loans = [];
        if ($accounts->isNotEmpty()) {
            foreach (Loan::query()->whereIn('loans.account_id', $accounts->modelKeys())->orderBy('loans.name')->orderBy('loans.id')->get() as $loan) {
                $loans[] = Overview::read($loan, $today);
            }
        }

        return ['scope' => $scope, 'today' => $today->startOfDay(), 'accounts' => $accounts, 'movements' => $movements, 'assets' => $assets, 'loans' => $loans];
    }

    /**
     * The balance of an account of the reading at the end of a day, as YYYY-MM-DD: its opening
     * balance and what moved since — the same answer as Account::balanceOn(), without reading
     * anything. Null when it is not known: no opening balance, or a day before it.
     *
     * @param  Reading  $read
     */
    public static function balance(array $read, Account $account, string $day): ?int
    {
        $openedOn = $account->opening_balance_on?->toDateString();
        if ($account->opening_balance_cents === null || $openedOn === null || $day < $openedOn) {
            return null;
        }
        $moved = 0;
        foreach ($read['movements'][$account->id] ?? [] as [$on, $sum]) {
            if ($on > $day) {
                break;
            }
            $moved = $sum;
        }

        return $account->opening_balance_cents + $moved;
    }

    /**
     * The wealth of the perimeter at the end of a day — today at the latest: a later day reads as today.
     *
     * - Each account, archived or not: its balance of that day. Zero or more, it is owned, in the
     *   class of its type. Less than zero, it is an overdraft: owed, for its amount, and nothing is
     *   taken off what is owned. Not known, it is missing — recorded in the class of its type, on the
     *   side of what is owned, though it may be an overdraft (known()).
     * - Each asset that is part of the wealth on that day (followed, not archived yet): its last
     *   valuation of that day or before — never a later one —, with the day of that valuation.
     *   Without any, it is missing. On a day outside, it is neither counted nor missing.
     * - Each loan of an account of the perimeter that is a debt on that day (taken, not said to be
     *   over): the value kept as left to repay (Overview::outstandingOn()), with where it comes
     *   from. Incoherent, it is missing.
     *
     * `gross`: the sum of what is owned and known. `debts`: the sum of what is owed and known.
     * `net`: gross less debts. `complete`: nothing is missing; otherwise the three sums are those of
     * what is known alone, and `missing` names each thing that is not, with the class it is recorded
     * in and the reason. `elements`: everything that is part of the perimeter on that day, known or
     * not, by "kind:identifier".
     *
     * @param  Reading  $read
     * @return State
     */
    public static function on(array $read, CarbonImmutable $day): array
    {
        $day = $day->greaterThan($read['today']) ? $read['today'] : $day->startOfDay();
        $on = $day->toDateString();
        $assets = array_map(fn (): array => ['cents' => 0, 'items' => []], self::ASSETS);
        $liabilities = array_map(fn (): array => ['cents' => 0, 'items' => []], self::DEBTS);
        [$missing, $elements] = [[], []];

        foreach ($read['accounts'] as $account) {
            $elements["account:{$account->id}"] = $account->name;
            $balance = self::balance($read, $account, $on);
            if ($balance === null) {
                $missing[] = ['kind' => 'account', 'id' => $account->id, 'name' => $account->name, 'class' => $account->type->value, 'reason' => $account->opening_balance_on === null
                    ? 'aucun solde initial n’est renseigné : son solde n’est pas connu'
                    : 'son solde n’est pas connu avant son solde initial du '.$account->opening_balance_on->format('d/m/Y')];

                continue;
            }
            $item = ['kind' => 'account', 'id' => $account->id, 'name' => $account->name, 'cents' => abs($balance), 'origin' => 'balance', 'on' => null, 'estimated' => false, 'unpaid' => 0];
            if ($balance < 0) {
                $liabilities = self::count($liabilities, 'overdraft', $item);
            } else {
                $assets = self::count($assets, $account->type->value, $item);
            }
        }

        foreach ($read['assets'] as $asset) {
            if (! $asset->isHeldOn($on)) {
                continue;
            }
            $elements["asset:{$asset->id}"] = $asset->name;
            $valuation = $asset->valuationOn($on);
            if ($valuation === null) {
                $missing[] = ['kind' => 'asset', 'id' => $asset->id, 'name' => $asset->name, 'class' => $asset->type->value, 'reason' => 'aucune valorisation au '.$day->format('d/m/Y').' ni avant : sa valeur n’est pas connue'];

                continue;
            }
            $assets = self::count($assets, $asset->type->value, [
                'kind' => 'asset', 'id' => $asset->id, 'name' => $asset->name, 'cents' => $valuation->value_cents, 'origin' => 'valuation', 'on' => $valuation->valued_on, 'estimated' => false, 'unpaid' => 0,
            ]);
        }

        foreach ($read['loans'] as $loan) {
            $kept = Overview::outstandingOn($loan, $day);
            if (in_array($kept['origin'], ['none', 'ended'], true)) {
                continue;
            }
            [$id, $name] = [$loan['loan']->id, $loan['loan']->name];
            $elements["loan:{$id}"] = $name;
            if ($kept['cents'] === null) {
                $missing[] = ['kind' => 'loan', 'id' => $id, 'name' => $name, 'class' => 'loan', 'reason' => 'son capital restant dû est incohérent : plus de capital remboursé que le montant dont le calcul part'];

                continue;
            }
            $liabilities = self::count($liabilities, 'loan', [
                'kind' => 'loan', 'id' => $id, 'name' => $name, 'cents' => $kept['cents'], 'origin' => $kept['origin'], 'on' => $kept['observed_on'], 'estimated' => $kept['estimated'], 'unpaid' => $kept['missing'],
            ]);
        }

        [$gross, $debts] = [array_sum(array_column($assets, 'cents')), array_sum(array_column($liabilities, 'cents'))];

        return [
            'day' => $day, 'gross' => $gross, 'debts' => $debts, 'net' => $gross - $debts,
            'assets' => $assets, 'liabilities' => $liabilities,
            'missing' => $missing, 'complete' => $missing === [], 'elements' => $elements,
        ];
    }

    /**
     * How much is known of one sum of a state — a class, several, a whole side (`assets`,
     * `liabilities`: every class of it when none is named) or the difference (`net`) — so that
     * nothing is ever shown as a figure that is not one (INV-16):
     *
     * - NONE: nothing is part of it on that day — it is zero, or absent;
     * - WHOLE: all of it is known — the sum is exact;
     * - PARTIAL: a part of it is known — the sum is the one of what is known, said incomplete;
     * - UNKNOWN: nothing of what is part of it is known — no figure, never 0,00;
     * - OPEN: nothing is recorded as owed, while the balance of an account is not known.
     *
     * An account whose balance is not known is recorded with what is owned, in the class of its
     * type; it may be an overdraft all the same. What is owed is therefore never said whole, nor
     * said to be nothing, while such a balance is missing: its sum is PARTIAL, or OPEN.
     *
     * The net wealth cannot be worked out when nothing is known of what is owned, or of what is
     * owed: it is then UNKNOWN, whatever is known of the other side.
     *
     * @param  State  $state
     * @param  list<string>|null  $classes
     */
    public static function known(array $state, string $side, ?array $classes = null): string
    {
        if ($side === 'net') {
            return match (true) {
                $state['elements'] === [] => self::NONE,
                in_array(self::UNKNOWN, [self::known($state, 'assets'), self::known($state, 'liabilities')], true) => self::UNKNOWN,
                $state['missing'] !== [] => self::PARTIAL,
                default => self::WHOLE,
            };
        }
        $of = $side === 'liabilities' ? $state['liabilities'] : $state['assets'];
        $classes ??= array_keys($of);
        [$known, $unknown, $hidden] = [0, 0, 0];
        foreach ($classes as $class) {
            $known += count($of[$class]['items']);
        }
        foreach ($state['missing'] as $gap) {
            $unknown += in_array($gap['class'], $classes, true) ? 1 : 0;
            // A balance that is not known may be an overdraft.
            $hidden += $gap['kind'] === 'account' && $side === 'liabilities' && in_array('overdraft', $classes, true) ? 1 : 0;
        }

        return match (true) {
            $known === 0 && $unknown === 0 => $hidden > 0 ? self::OPEN : self::NONE,
            $known === 0 => self::UNKNOWN,
            $unknown + $hidden > 0 => self::PARTIAL,
            default => self::WHOLE,
        };
    }

    /**
     * One sum of a state, as known() reads it: the sum of what is known of it. Whether it is a
     * figure to show is for known() to say.
     *
     * @param  State  $state
     * @param  list<string>|null  $classes
     */
    public static function sum(array $state, string $side, ?array $classes = null): int
    {
        if ($side === 'net') {
            return $state['net'];
        }
        $of = $side === 'liabilities' ? $state['liabilities'] : $state['assets'];
        $cents = 0;
        foreach ($classes ?? array_keys($of) as $class) {
            $cents += $of[$class]['cents'];
        }

        return $cents;
    }

    /**
     * One of the sums a state is read by (SUMS) when it is a figure to give; null when nothing is
     * followed on its day, when nothing of the sum is known, or when no debt is known while a
     * balance is missing.
     *
     * @param  State  $state
     */
    public static function figure(array $state, string $what): ?int
    {
        [$side, $classes] = self::SUMS[$what];

        return $state['elements'] === [] || in_array(self::known($state, $side, $classes), [self::UNKNOWN, self::OPEN], true)
            ? null
            : self::sum($state, $side, $classes);
    }

    /**
     * What changed between the wealth of two days of one perimeter, the earlier first: the bank
     * balances that are owned (`bank`: current accounts and savings), the values of the other assets
     * (`other`), what is owned in all (`gross`), the overdrafts (`overdraft`), what is left to repay
     * of the loans (`loan`), what is owed in all (`debts`) and the net wealth (`net`) — each on the
     * first day, on the second, and the difference. The change of the net wealth is the change of
     * the bank balances plus the change of the other values less the change of the debts.
     *
     * What is not known is never zero (INV-16): a sum nothing is known of on one of the two days —
     * or a day on which nothing is followed — has no figure (figure()), and no difference is then
     * worked out for it. A sum known in part keeps what is known of it.
     *
     * A change of value is a change of state between two days: neither income, nor an amount put
     * aside, nor what an asset brought in. The two days are not directly comparable — and the
     * reasons are given — when one of them is incomplete, or when what the perimeter is made of
     * changed in between: an asset followed or archived, a loan taken or over.
     *
     * @param  State  $first
     * @param  State  $second
     * @return array{first: State, second: State, rows: array<string, Change>, comparable: bool, reasons: list<string>}
     */
    public static function evolution(array $first, array $second): array
    {
        $rows = [];
        foreach (array_keys(self::SUMS) as $what) {
            [$before, $after] = [self::figure($first, $what), self::figure($second, $what)];
            $rows[$what] = ['first' => $before, 'second' => $after, 'change' => $before === null || $after === null ? null : $after - $before];
        }

        $reasons = [];
        foreach ([$first, $second] as $state) {
            if (! $state['complete']) {
                $reasons[] = 'le patrimoine au '.$state['day']->format('d/m/Y').(self::blank($state)
                    ? ' est inconnu : aucun des '.count($state['elements']).' élément(s) n’a de valeur connue'
                    : ' est incomplet : '.count($state['missing']).' élément(s) manquant(s)');
            }
        }
        [$arrived, $gone] = [array_diff_key($second['elements'], $first['elements']), array_diff_key($first['elements'], $second['elements'])];
        if ($arrived !== []) {
            $reasons[] = 'présent(s) au '.$second['day']->format('d/m/Y').' et pas au '.$first['day']->format('d/m/Y').' : '.implode(', ', $arrived);
        }
        if ($gone !== []) {
            $reasons[] = 'présent(s) au '.$first['day']->format('d/m/Y').' et plus au '.$second['day']->format('d/m/Y').' : '.implode(', ', $gone);
        }

        return ['first' => $first, 'second' => $second, 'rows' => $rows, 'comparable' => $reasons === [], 'reasons' => $reasons];
    }

    /**
     * The wealth of the perimeter over time, each point a state of its own (on()), which says when
     * it is incomplete: at the end of each of the twelve months before the month of the day studied,
     * then on that day (`months`); and at the end of each year from the first one something owned is
     * known for — an opening balance, a valuation — to the year before that of the day studied, then
     * on that day (`years`). Nothing is read from the database.
     *
     * @param  Reading  $read
     * @return array{months: list<State>, years: list<State>}
     */
    public static function history(array $read, CarbonImmutable $day): array
    {
        $day = $day->greaterThan($read['today']) ? $read['today'] : $day->startOfDay();

        $months = [];
        foreach (self::monthEnds($day) as $end) {
            $months[] = self::on($read, $end);
        }

        $known = [];
        foreach ($read['accounts'] as $account) {
            if ($account->opening_balance_cents !== null && $account->opening_balance_on !== null) {
                $known[] = $account->opening_balance_on->year;
            }
        }
        foreach ($read['assets'] as $asset) {
            $first = $asset->valuations->first();
            if ($first !== null) {
                $known[] = $first->valued_on->year;
            }
        }
        $years = [];
        for ($year = $known === [] ? $day->year : min($known); $year < $day->year; $year++) {
            $years[] = self::on($read, CarbonImmutable::create($year, 12, 31)->startOfDay());
        }
        $years[] = self::on($read, $day);

        return ['months' => $months, 'years' => $years];
    }

    /**
     * The last day of each of the twelve months before the month of a day, oldest first, then that day.
     *
     * @return list<CarbonImmutable>
     */
    public static function monthEnds(CarbonImmutable $day): array
    {
        $first = $day->startOfMonth()->startOfDay();
        $ends = [];
        for ($back = self::MONTHS; $back >= 1; $back--) {
            $ends[] = $first->subMonthsNoOverflow($back)->endOfMonth()->startOfDay();
        }
        $ends[] = $day->startOfDay();

        return $ends;
    }

    /**
     * Whether a state has no sum to give: nothing is followed on its day, or nothing of what is
     * followed has a known value.
     *
     * @param  State  $state
     */
    private static function blank(array $state): bool
    {
        return count($state['missing']) === count($state['elements']);
    }

    /**
     * @param  Classes  $classes
     * @param  Item  $item
     * @return Classes
     */
    private static function count(array $classes, string $class, array $item): array
    {
        $classes[$class]['items'][] = $item;
        $classes[$class]['cents'] += $item['cents'];

        return $classes;
    }
}
