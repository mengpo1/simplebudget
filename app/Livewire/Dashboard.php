<?php

namespace App\Livewire;

use App\Enums\AlertState;
use App\Enums\RecurrenceState;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Health\Coverage;
use App\Households\Sharing;
use App\Livewire\Concerns\ChoosesAccounts;
use App\Loans\Overview as LoanOverview;
use App\Models\Account;
use App\Models\Alert;
use App\Models\Recurrence;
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
 *
 * Nothing is computed here: App\Finance\Analysis reads the register through the visibility filter.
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
        if ($visible->isEmpty() || $period === null) {
            return view('livewire.dashboard', ['visible' => $visible, 'listed' => $listed, 'chosen' => $accounts, 'span' => null]);
        }

        $expenses = Analysis::byCategory($period, $accounts)['expense'];
        // Available cash is a state, not a flow: at the end of the period, or today while it lasts.
        $cashOn = $period->to->greaterThan($today) ? $today : $period->to;

        return view('livewire.dashboard', [
            'visible' => $visible,
            'listed' => $listed,
            'chosen' => $accounts,
            // Not named "period": that is the choice made in the list, a public property the view receives too.
            'span' => $period,
            'gaps' => Analysis::gaps($period, $accounts, $today),
            'totals' => Analysis::totals($period, $accounts),
            'cash' => Analysis::liquidity($cashOn, $accounts),
            'cashOn' => $cashOn,
            'expenses' => $expenses,
            // What is followed or waits, on the same accounts (R-22, R-26).
            'pending' => Recurrence::query()->where('state', RecurrenceState::Proposed)->when($accounts !== null, fn ($query) => $query->whereIn('account_id', $accounts->modelKeys()))->count(),
            'alerts' => Alert::query()->standing()->where('state', AlertState::Open)->when($accounts !== null, fn ($query) => $query->whereIn('account_id', $accounts->modelKeys()))->count(),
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
            'filters' => array_filter(['compte' => $accounts === null ? null : implode(',', $accounts->modelKeys()), 'du' => $period->from->toDateString(), 'au' => $period->to->toDateString()]),
        ]);
    }

    /**
     * The period asked for; none while two days of a custom period are missing or make no period.
     */
    private function chosenPeriod(CarbonImmutable $today): ?Period
    {
        if ($this->period !== 'custom') {
            return Period::named($this->period, $today) ?? Period::named('this-month', $today);
        }
        try {
            return Period::between($this->from, $this->to);
        } catch (InvalidArgumentException $refusal) {
            if ($this->from !== '' && $this->to !== '') {
                $this->addError('period', $refusal->getMessage());
            }

            return null;
        }
    }
}
