<?php

namespace App\Livewire;

use App\Enums\AlertState;
use App\Enums\RecurrenceState;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Finance\RegisterFilter;
use App\Health\Coverage;
use App\Households\Sharing;
use App\Livewire\Concerns\ChoosesAccounts;
use App\Loans\Overview as LoanOverview;
use App\Models\Account;
use App\Models\Alert;
use App\Models\Import;
use App\Models\Recurrence;
use App\Models\Transfer;
use App\Recurring\Detector;
use App\Recurring\Overview;
use App\Wealth\NetWorth;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The synthesis of the home page: what was received and spent over a period, on the accounts
 * chosen among those the reader sees, and three indicators that are never one for another —
 * flow balance, available cash, what is left after fixed charges (docs/FINANCE.md R-19 to R-21, DF-021).
 * Then what waits for a decision, twelve months of expenses beside the twelve before, the categories,
 * the accounts and what is followed (docs/DESIGN.md §3).
 *
 * Nothing is computed here: App\Finance\Analysis reads the register through the visibility filter,
 * and each counter of « À traiter » is read the way the page it leads to reads its list.
 */
class Dashboard extends Component
{
    use ChoosesAccounts;

    public const PERIODS = [
        'this-month' => 'Mois en cours',
        'last-month' => 'Mois précédent',
        'this-year' => 'Année en cours',
        'last-year' => 'Année précédente',
        'custom' => 'Période personnalisée',
    ];

    /** The years a period may cover; the chart reads the twelve months before it a year earlier, back to 1898. */
    private const FIRST_YEAR = 1900;

    private const LAST_YEAR = 2199;

    /** One of PERIODS, or a month as YYYY-MM: where the arrows lead. */
    #[Url(as: 'periode')]
    public string $period = 'this-month';

    #[Url(as: 'du')]
    public string $from = '';

    #[Url(as: 'au')]
    public string $to = '';

    public function mount(): void
    {
        $this->dropInvalidText('period', 'from', 'to', 'accounts');
        // The register may have changed since recurring expenses and alerts were last worked out (R-27).
        Detector::refreshVisible();
    }

    public function render(): View
    {
        $today = CarbonImmutable::today();
        $visible = Account::query()->orderBy('name')->get();
        // An archived account keeps its place in every total, but leaves the lists of the home page:
        // it is counted while no account is ticked, and cannot be ticked here.
        $listed = $visible->reject->isArchived()->values();
        $accounts = $this->perimeter($listed);
        $period = $this->chosenPeriod($today);
        // The balances of today of the accounts listed, whatever the period: read once.
        $balances = [];
        foreach ($listed as $account) {
            $balances[$account->id] = $account->balanceOn($today);
        }
        if ($visible->isEmpty() || $period === null) {
            return view('livewire.dashboard', ['visible' => $visible, 'listed' => $listed, 'chosen' => $accounts, 'span' => null, 'months' => $this->monthChoice($period), 'balances' => $balances]);
        }

        $expenses = Analysis::byCategory($period, $accounts)['expense'];
        // Available cash is a state, not a flow: at the end of the period, or today while it lasts.
        $cashOn = $period->to->greaterThan($today) ? $today : $period->to;

        $totals = Analysis::totals($period, $accounts);
        // Read once, used by every reading below that needs them — never kept beyond this page.
        $starts = Analysis::dataStarts($accounts);
        $todo = $this->todo();
        $filters = array_filter(['compte' => $accounts === null ? null : implode(',', $accounts->modelKeys()), 'du' => $period->from->toDateString(), 'au' => $period->to->toDateString()]);

        return view('livewire.dashboard', [
            'visible' => $visible,
            'listed' => $listed,
            'chosen' => $accounts,
            // Not named "period": that is the choice made in the list, a public property the view receives too.
            'span' => $period,
            'months' => $this->monthChoice($period),
            'gaps' => Analysis::gaps($period, $accounts, $today, $starts),
            'totals' => $totals,
            'compared' => $this->compared($period, $accounts, $today, $totals, $starts),
            // The balances of today, already read for the list of the accounts, when cash is read today.
            'cash' => Analysis::liquidity($cashOn, $accounts, $cashOn->equalTo($today) ? $balances : []),
            'balances' => $balances,
            'cashOn' => $cashOn,
            'expenses' => $expenses,
            // What is followed or waits, on the same accounts (R-22, R-26).
            // With no account ticked, the count of « À traiter ».
            'pending' => $accounts === null ? $todo['recurrences'][1] : Recurrence::query()->where('state', RecurrenceState::Proposed)->whereIn('account_id', $accounts->modelKeys())->count(),
            'subscriptionsMonthly' => (int) collect(Overview::of($accounts, $today, subscriptionsOnly: true))->sum('monthly'),
            // What the medical expenses of the period cost once the refunds the reader sees are deducted (App\Health\Coverage).
            'healthRemaining' => Coverage::of($period, $accounts)['totals']['remaining'],
            // What is left to repay today of the loans of the same accounts: the values kept, with where they come from — a state, like cash (App\Loans\Overview).
            'loans' => LoanOverview::outstanding($accounts, $today),
            // The net wealth today of everything the reader sees, whatever the period and the accounts ticked: a state (App\Wealth\NetWorth).
            'wealth' => NetWorth::on(NetWorth::read('accessible', $today), $today),
            // For a member of a household: their part of its common expenses over the period, and what is not split —
            // whatever the accounts ticked. None for a person without household (App\Households\Sharing).
            'household' => Sharing::shares($period),
            // The register, on the same accounts and days: the lines behind a figure.
            'filters' => $filters,
            'todo' => $todo,
            'chart' => $this->chart($period, $accounts, $today, $starts),
        ]);
    }

    /**
     * The month shown, the one before and the one after — the arrows of the page —, when the period is a calendar
     * month; never beyond the month in progress, where no line counts yet (R-28).
     *
     * @return array{previous: string, next: ?string}|null as YYYY-MM
     */
    private function monthChoice(?Period $period): ?array
    {
        if ($period === null || ! $period->isMonth()) {
            return null;
        }
        $next = $period->from->addMonthNoOverflow();

        $previous = $period->from->subMonthNoOverflow();

        return [
            'previous' => $previous->year < self::FIRST_YEAR ? null : $previous->format('Y-m'),
            'next' => $next->greaterThan(CarbonImmutable::today()) ? null : $next->format('Y-m'),
        ];
    }

    /**
     * Income and expenses of a calendar month that is over, beside the month before and the same month a year
     * earlier: what the analyses compare (R-21), each reference with its own incompleteness. Nothing while the
     * month lasts, nor for another kind of period: the analyses compare those.
     *
     * @param  iterable<Account>|null  $accounts
     * @param  array{income: int, expense: int}  $totals
     * @param  list<array{0: string, 1: ?string}>  $starts  Analysis::dataStarts() of these accounts
     * @return list<array{period: Period, income: int, expense: int, incomeGap: ?int, expenseGap: ?int, incomeChange: ?int, expenseChange: ?int, incomplete: bool}>
     */
    private function compared(Period $period, ?iterable $accounts, CarbonImmutable $today, array $totals, array $starts): array
    {
        if (! $period->isMonth() || $period->isUnfinished($today)) {
            return [];
        }

        return array_map(function (Period $reference) use ($accounts, $today, $totals, $starts) {
            $sums = Analysis::totals($reference, $accounts);

            return [
                'period' => $reference,
                'income' => $sums['income'],
                // Amounts spent, as everywhere in the syntheses: positive, refunds deducted.
                'expense' => -$sums['expense'],
                // As in the analyses: the period studied minus the reference, then the variation from the reference.
                'incomeGap' => Analysis::gap($sums['income'], $totals['income']),
                'expenseGap' => Analysis::gap(-$sums['expense'], -$totals['expense']),
                'incomeChange' => Analysis::variation($sums['income'], $totals['income']),
                'expenseChange' => Analysis::variation(-$sums['expense'], -$totals['expense']),
                'incomplete' => Analysis::gaps($reference, $accounts, $today, $starts) !== [],
            ];
        }, [$period->before(), $period->yearBefore()]);
    }

    /**
     * What waits for a decision, each count read like the list of the page it leads to — that page opened without
     * any choice: every account the reader sees, whatever the accounts ticked here. No rule of its own.
     *
     * @return array<string, array{0: string, 1: int, 2: string}> name, count, address — by the route they lead to
     */
    private function todo(): array
    {
        return [
            // What the register lists as uncategorised: the figure of the menu and of the tab (UX-02, UX-03).
            'uncategorised' => ['Opérations à catégoriser', (new RegisterFilter(category: 'none'))->query()->reorder()->count(), route('uncategorised')],
            'alerts' => ['Alertes ouvertes', Alert::query()->standing()->where('state', AlertState::Open)->count(), route('alerts')],
            // The suspected transfers that still have a line the reader sees: those the page of the transfers asks about.
            'transfers' => ['Virements supposés', Transfer::query()->whereNull('removed_at')->whereNull('confirmed_at')->whereHas('transactions')->count(), route('transfers')],
            'imports' => ['Imports à terminer', Import::query()->withoutFile()->where('status', 'draft')->where('created_at', '>=', Import::draftsKeptSince())->count(), route('imports')],
            // The proposals the page of the recurring expenses lists to confirm (Overview::of() reads every recurrence the reader sees).
            'recurrences' => ['Dépenses récurrentes proposées', Recurrence::query()->where('state', RecurrenceState::Proposed)->count(), route('recurrences')],
            'health' => ['Remboursements de santé à rattacher', count(Coverage::refunds()), route('health')],
        ];
    }

    /**
     * Twelve months of expenses that end with the month of the last day of the period, beside the same twelve months
     * a year earlier (DESIGN.md §3). A month that is not over, or begins before the data of an account, is partial;
     * one that ends before any data is known has no amount at all — having no data is not having no expense (R-21).
     *
     * @param  iterable<Account>|null  $accounts
     * @param  list<array{0: string, 1: ?string}>  $starts  Analysis::dataStarts() of these accounts
     * @return array{studied: array{0: Period, 1: Period}, earlier: array{0: Period, 1: Period}, months: list<array{period: Period, expense: ?int, partial: ?string, earlier: array{period: Period, expense: ?int, partial: ?string}}>}
     */
    private function chart(Period $period, ?iterable $accounts, CarbonImmutable $today, array $starts): array
    {
        $to = $period->to->startOfMonth();
        $from = $to->subMonthsNoOverflow(11);
        $known = array_filter(array_column($starts, 1));
        $knownSince = $known === [] ? null : min($known);
        // A month still to come, or ended before any account has data, has no amount: it is never
        // shown as nothing spent (R-21, R-28).
        $missing = fn (Period $month): ?string => match (true) {
            $month->from->greaterThan($today) => 'à venir',
            $knownSince === null || $month->to->toDateString() < $knownSince => 'aucune donnée',
            default => null,
        };
        $read = fn (array $month): array => [
            'period' => $month['period'],
            'expense' => $missing($month['period']) === null ? $month['expense'] : null,
            'partial' => $missing($month['period']) ?? $month['partial'],
        ];
        $studied = array_map($read, Analysis::months($from, $to->endOfMonth(), $accounts, $today, $starts));
        $earlier = array_map($read, Analysis::months($from->subYearNoOverflow(), $to->subYearNoOverflow()->endOfMonth(), $accounts, $today, $starts));

        return [
            'studied' => [$studied[0]['period'], $studied[11]['period']],
            'earlier' => [$earlier[0]['period'], $earlier[11]['period']],
            'months' => array_map(fn (array $month, array $before) => $month + ['earlier' => $before], $studied, $earlier),
        ];
    }

    /**
     * The period asked for; none while two days of a custom period are missing or make no period.
     */
    private function chosenPeriod(CarbonImmutable $today): ?Period
    {
        if (preg_match('/^(\d{4})-(\d{2})\z/', $this->period, $parts) === 1 && (int) $parts[1] >= self::FIRST_YEAR && (int) $parts[1] <= self::LAST_YEAR && (int) $parts[2] >= 1 && (int) $parts[2] <= 12) {
            return Period::month((int) $parts[1], (int) $parts[2]);
        }
        if ($this->period !== 'custom') {
            return Period::named($this->period, $today) ?? Period::named('this-month', $today);
        }
        try {
            $period = Period::between($this->from, $this->to);
            if ($period->from->year < self::FIRST_YEAR || $period->to->year > self::LAST_YEAR) {
                throw new InvalidArgumentException('Choisissez une période comprise entre '.self::FIRST_YEAR.' et '.self::LAST_YEAR.'.');
            }

            return $period;
        } catch (InvalidArgumentException $refusal) {
            if ($this->from !== '' && $this->to !== '') {
                $this->addError('period', $refusal->getMessage());
            }

            return null;
        }
    }
}
