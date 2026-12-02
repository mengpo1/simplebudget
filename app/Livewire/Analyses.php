<?php

namespace App\Livewire;

use App\Finance\Analysis;
use App\Finance\Money;
use App\Finance\Period;
use App\Livewire\Concerns\ChoosesAccounts;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Going further than the dashboard: a month or a year beside another one — the one before, the
 * same month a year earlier, or any other —, category by category, and income and expenses month
 * by month (docs/FINANCE.md R-19 to R-21). Every figure leads to its lines in the register.
 *
 * Nothing is computed here: App\Finance\Analysis reads the register through the visibility filter.
 */
#[Layout('components.layout')]
#[Title('Analyses')]
class Analyses extends Component
{
    use ChoosesAccounts;

    /** month or year */
    #[Url(as: 'par')]
    public string $unit = 'month';

    /** The period studied, as YYYY-MM or YYYY; '' is the one in progress. */
    #[Url(as: 'periode')]
    public string $studied = '';

    /** What it is compared with: '' the period before, 'year-before' the same one a year earlier, or YYYY-MM or YYYY. */
    #[Url(as: 'reference')]
    public string $reference = '';

    /** '1' to compare what is over of a period in progress with the same days of the other one: "à date égale" (R-21) */
    #[Url(as: 'date-egale')]
    public string $equal = '';

    public function mount(): void
    {
        $this->dropInvalidText('unit', 'studied', 'reference', 'equal', 'accounts');
    }

    public function updatedUnit(): void
    {
        // A month is not compared with a year.
        $this->reset('studied', 'reference');
    }

    public function render(): View
    {
        $today = CarbonImmutable::today();
        $visible = Account::query()->orderBy('name')->get();
        $accounts = $this->perimeter($visible);
        $byYear = $this->unit === 'year';

        $second = $this->periodOf($this->studied, $byYear) ?? ($byYear ? Period::year($today->year) : Period::month($today->year, $today->month));
        $first = ($this->reference === 'year-before' ? $second->yearBefore() : $this->periodOf($this->reference, $byYear)) ?? $second->before();
        // At equal dates: the days of the period in progress that are over, beside the same days of the other
        // one. Whole periods otherwise — and always once the period studied is finished (R-21).
        [$studiedWhole, $inProgress, $atEqualDates] = [$second, $second->isUnfinished($today), null];
        if ($this->equal === '1' && $inProgress && ($elapsed = $second->elapsed($today)) !== null) {
            [$atEqualDates, $second, $first] = [['whole' => $first, 'shorter' => $first->days() < $elapsed->days()], $elapsed, $first->alike($elapsed)];
        }
        [$totalsFirst, $totalsSecond] = [Analysis::totals($first, $accounts), Analysis::totals($second, $accounts)];
        [$categoriesFirst, $categoriesSecond] = [Analysis::byCategory($first, $accounts), Analysis::byCategory($second, $accounts)];
        $filters = fn (Period $period): array => array_filter(['compte' => $accounts === null ? null : implode(',', $accounts->modelKeys()), 'du' => $period->from->toDateString(), 'au' => $period->to->toDateString()]);

        // Twelve months to see where the period stands: those of the year, or those that end with the month.
        [$from, $to] = $byYear ? [$studiedWhole->from, $studiedWhole->to] : [$studiedWhole->from->subMonthsNoOverflow(11), $studiedWhole->to];
        // A month is known only in part while it lasts, and before the data of an account of the perimeter start (R-21).
        $starts = array_column(Analysis::dataStarts($accounts), 1);
        $knownFrom = $starts === [] || in_array(null, $starts, true) ? null : max($starts);
        $months = [];
        foreach (Analysis::monthly($from, $to, $accounts) as $month => $sums) {
            $period = Period::month((int) substr($month, 0, 4), (int) substr($month, 5, 2));
            $partial = match (true) {
                $period->isUnfinished($today) => 'mois non terminé',
                $knownFrom === null || $period->from->toDateString() < $knownFrom => 'données incomplètes',
                default => null,
            };
            $months[] = ['period' => $period, 'income' => $sums['income'], 'expense' => -$sums['expense'], 'partial' => $partial, 'filters' => $filters($period)];
        }

        return view('livewire.analyses', [
            'visible' => $visible,
            'chosen' => $accounts,
            'choices' => $this->choices($byYear, $today, [$first, $studiedWhole]),
            'first' => $first,
            'second' => $second,
            'inProgress' => $inProgress,
            'atEqualDates' => $atEqualDates,
            'gapsFirst' => Analysis::gaps($first, $accounts, $today),
            'gapsSecond' => Analysis::gaps($second, $accounts, $today),
            'filtersFirst' => $filters($first),
            'filtersSecond' => $filters($second),
            // Expenses and funds going out are shown as amounts spent: positive, refunds deducted.
            // Each row: its name, the amount of each period, and the filter of the register that lists its lines, if one does.
            'totals' => [
                ['Revenus encaissés', $totalsFirst['income'], $totalsSecond['income'], ['type' => 'income']],
                ['Dépenses effectuées', -$totalsFirst['expense'], -$totalsSecond['expense'], ['type' => 'expense']],
                // All the expenses are real ones: the exceptional ones are only shown apart (R-25).
                ['dont dépenses ordinaires', $totalsFirst['exceptional'] - $totalsFirst['expense'], $totalsSecond['exceptional'] - $totalsSecond['expense'], null],
                ['dont dépenses exceptionnelles', -$totalsFirst['exceptional'], -$totalsSecond['exceptional'], ['exceptionnelle' => '1']],
                ['Entrées de fonds', $totalsFirst['funds_in'], $totalsSecond['funds_in'], ['type' => 'funds_in']],
                ['Sorties de fonds', -$totalsFirst['funds_out'], -$totalsSecond['funds_out'], ['type' => 'funds_out']],
                ['Ajustements', $totalsFirst['adjustments'], $totalsSecond['adjustments'], ['type' => 'adjustment']],
                ['Solde des flux', $totalsFirst['flow_balance'], $totalsSecond['flow_balance'], null],
            ],
            'expenses' => $this->shown(Analysis::sideBySide($categoriesFirst['expense'], $categoriesSecond['expense']), -1),
            'income' => $this->shown(Analysis::sideBySide($categoriesFirst['income'], $categoriesSecond['income']), 1),
            'split' => array_map(fn (array $row) => [
                'name' => $row['category']->name ?? 'Non catégorisé',
                'amount' => -$row['total'],
                'href' => route('transactions', $filters($second) + ['type' => 'expense', 'categorie' => $row['category']->id ?? 'none']),
            ], $categoriesSecond['expense']),
            'months' => $months,
            'columns' => fn (string $what, string $type): array => array_map(fn (array $month) => [
                'label' => $month['period']->from->locale('fr')->translatedFormat('M'),
                'year' => $month['period']->from->format('Y'),
                'amount' => $month[$what],
                'soft' => $month['partial'] !== null,
                'href' => route('transactions', $month['filters'] + ['type' => $type]),
                'title' => Str::ucfirst($month['period']->label()).' : '.Money::format($month[$what]).($month['partial'] === null ? '' : " ({$month['partial']})"),
            ], $months),
        ]);
    }

    /**
     * A month typed as YYYY-MM, or a year as YYYY; nothing for anything else.
     */
    private function periodOf(string $text, bool $byYear): ?Period
    {
        if (preg_match($byYear ? '/^(\d{4})$/' : '/^(\d{4})-(\d{2})$/', $text, $parts) !== 1) {
            return null;
        }
        [$year, $month] = [(int) $parts[1], (int) ($parts[2] ?? 1)];

        return match (true) {
            $year < 1900 || $year > 2199 || $month < 1 || $month > 12 => null,
            $byYear => Period::year($year),
            default => Period::month($year, $month),
        };
    }

    /**
     * The months, or the years, to choose from: from the oldest line the reader sees to today —
     * and the periods shown, should they lie outside —, most recent first.
     *
     * @param  list<Period>  $shown
     * @return array<string, string> YYYY-MM or YYYY => its name
     */
    private function choices(bool $byYear, CarbonImmutable $today, array $shown): array
    {
        $oldest = Transaction::query()->min('booked_on');
        $starts = [$today, ...array_map(fn (Period $period) => $period->from, $shown), ...($oldest === null ? [] : [CarbonImmutable::parse($oldest)])];
        $ends = [$today, ...array_map(fn (Period $period) => $period->to, $shown)];
        $choices = [];
        for ($month = max($ends)->startOfMonth(); $month->greaterThanOrEqualTo(min($starts)->startOfMonth()); $month = $month->subMonthNoOverflow()) {
            $byYear
                ? $choices[$month->format('Y')] = $month->format('Y')
                : $choices[$month->format('Y-m')] = Str::ucfirst($month->locale('fr')->translatedFormat('F Y'));
        }

        return $choices;
    }

    /**
     * Rows of two periods side by side, as the page shows them: named, with the sign of an amount
     * spent or received, and sub-categories only where there is something to tell apart.
     *
     * @param  list<array{category: ?Category, first: int, second: int, subs: list<array{category: ?Category, first: int, second: int}>}>  $rows
     * @return list<array{name: string, id: string, first: int, second: int, subs: list<array{name: string, id: ?string, first: int, second: int}>}>
     */
    private function shown(array $rows, int $sign): array
    {
        return array_map(fn (array $row) => [
            'name' => $row['category']->name ?? 'Non catégorisé',
            'id' => $row['category']->id ?? 'none',
            'first' => $sign * $row['first'],
            'second' => $sign * $row['second'],
            // Lines put on the category itself make a row of their own beside its sub-categories.
            'subs' => collect($row['subs'])->contains(fn (array $sub) => $sub['category'] !== null)
                ? array_map(fn (array $sub) => ['name' => $sub['category']->name ?? 'Sans sous-catégorie', 'id' => $sub['category']?->id, 'first' => $sign * $sub['first'], 'second' => $sign * $sub['second']], $row['subs'])
                : [],
        ], $rows);
    }
}
