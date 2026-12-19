<?php

namespace App\Livewire;

use App\Enums\HealthPayer;
use App\Finance\Money;
use App\Finance\Period;
use App\Health\Coverage;
use App\Livewire\Concerns\ChoosesAccounts;
use App\Livewire\Concerns\ParsesAmounts;
use App\Models\Account;
use App\Models\HealthFollowup;
use App\Models\Reimbursement;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Health and refunds (REQ-19, AD-022): the medical expenses of a period, what was refunded of each
 * and what is left to pay; the refunds received that wait to be set against an expense, with what
 * is proposed for each; and what a person says of a follow-up — who paid, what is still expected,
 * whether it is over.
 *
 * Nothing is computed here (App\Health\Coverage), and nothing here writes a line of the register:
 * a refund set against an expense is a relation between two lines that are already there. Every
 * line and relation is found through the visibility filter — what is not visible answers "not
 * found" —, and the rules (Reimbursement, HealthFollowup) refuse the rest in words that never
 * depend on what the reader cannot see.
 */
#[Layout('components.layout')]
#[Title('Santé et remboursements')]
class Health extends Component
{
    use ChoosesAccounts, ParsesAmounts {
        ChoosesAccounts::toggleAccount as private tickAccount;
    }

    public const PERIODS = [
        'this-year' => 'Année en cours',
        'last-year' => 'Année précédente',
        'this-month' => 'Mois en cours',
        'last-month' => 'Mois précédent',
        'custom' => 'Période personnalisée',
    ];

    /** The period the expenses were paid in. */
    #[Url(as: 'periode')]
    public string $period = 'this-year';

    #[Url(as: 'du')]
    public string $from = '';

    #[Url(as: 'au')]
    public string $to = '';

    /** The expense whose refunds are shown, completed and corrected. */
    #[Url(as: 'detail')]
    public string $openId = '';

    /** @var array<string, mixed> for the expense that is open: the refund chosen, the amount to set against it, and what is still expected — as the browser sends them */
    public array $form = ['refund' => '', 'amount' => '', 'expected' => ''];

    /** Rows shown before « Afficher les autres » (DESIGN.md §10.7): the others are one click away, and in every figure. */
    public const FIRST_EXPENSES = 10;

    public const FIRST_REFUNDS = 5;

    /** Whether every expense of the period is listed, and every refund that waits. */
    public bool $allExpenses = false;

    public bool $allRefunds = false;

    public ?string $notice = null;

    /** Where the notice leads, and what its link says: the expense just set against, or the refund just undone (REC-005). Written here only. */
    #[Locked]
    public ?string $noticeHref = null;

    #[Locked]
    public ?string $noticeMore = null;

    public function mount(): void
    {
        $this->dropInvalidText('period', 'from', 'to', 'accounts', 'openId');
    }

    /**
     * A browser sends texts for these properties. An update that would leave one of them without a
     * value is no request of this page: it is answered "not found", rather than leaving the page
     * with a property it can no longer read.
     */
    public function updating(string $property, mixed $value): void
    {
        abort_if($value === null && $property !== 'notice', 404);
    }

    /** Another period lists its first expenses again; a notice that led to an expense of the period before leads nowhere now. */
    public function updatedPeriod(): void
    {
        $this->allExpenses = false;
        $this->noticeHref = $this->noticeMore = null;
    }

    /** Other days, or other accounts: the expense the notice led to may no longer be listed (REC-005, counter-check). */
    public function updatedFrom(): void
    {
        $this->updatedPeriod();
    }

    public function updatedTo(): void
    {
        $this->updatedPeriod();
    }

    public function updatedAccounts(): void
    {
        $this->noticeHref = $this->noticeMore = null;
    }

    public function toggleAccount(string $id): void
    {
        $this->tickAccount($id);
        $this->updatedAccounts();
    }

    /**
     * Opens the detail of an expense, or closes it. An identifier that names no expense of the page opens nothing.
     */
    public function open(string $id): void
    {
        $this->begin();
        $this->openId = $id === $this->openId || ! Str::isUuid($id) ? '' : $id;
        $this->reset('form');
    }

    /**
     * Once a refund is chosen for the open expense, the amount is filled in with the most the two
     * may take: the smaller of what is left of the refund and of the expense.
     */
    public function updatedForm(mixed $value, ?string $key = null): void
    {
        if ($key !== 'refund') {
            return;
        }
        $chosen = collect($this->page()['choices'])->first(fn (array $choice) => $choice['line']->id === $value);
        $this->form['amount'] = $chosen === null ? '' : $this->plain($chosen['most']);
    }

    /**
     * A person sets a refund received against a medical expense, for an amount — or corrects the
     * amount already set between the two. No line is made, and none changes its amount or its day;
     * what the two are classified as becomes that person's choice, and the notice says what followed.
     */
    public function attach(string $expenseId, string $refundId, string $amount): void
    {
        $this->begin();
        [$expense, $refund] = [$this->line($expenseId), $this->line($refundId)];
        $cents = $this->cents('health', $amount);
        // Who paid: what a person already said of this line stays; otherwise what its label seems
        // to name is kept with it, and corrected in one choice.
        $said = HealthFollowup::query()->find($refund->id);
        $payer = $said !== null && $said->payer !== null ? null : HealthPayer::guess($refund->label_key);

        $followed = null;
        $this->attempt(function () use ($expense, $refund, $cents, $payer, &$followed) {
            $followed = Reimbursement::attach($expense, $refund, $cents, $payer)->followed;
        });
        $this->reset('form');
        // The expense is opened, its refunds and their « Dissocier » in sight; one link away when its day is not of
        // the period shown — the link shows that day, the expense open (REC-005).
        $this->openId = $expense->id;
        $period = $this->chosenPeriod(CarbonImmutable::today());
        $day = $expense->booked_on->toDateString();
        $this->noticeHref = ($period !== null && $period->from->toDateString() <= $day && $day <= $period->to->toDateString()
            ? '' : route('health', ['periode' => 'custom', 'du' => $day, 'au' => $day, 'detail' => $expense->id])).'#detail';
        $this->noticeMore = 'Voir la dépense, et dissocier si besoin';
        // A category chosen by hand teaches the other lines of the same label (R-18): said, with how many followed.
        $this->notice = Money::format($cents)." de « {$refund->label} » associés à « {$expense->label} ». ".($followed === null
            ? 'Aucune opération n’est créée ni modifiée : chacune garde son montant et sa date.'
            : 'Aucune opération n’est créée, et chacune garde son montant et sa date. Cette association vaut choix de catégorie fait à la main, gardé dans l’historique des opérations concernées.'
                .($followed > 0 ? " {$followed} autre(s) opération(s) de même libellé ont suivi : une somme reçue ainsi classée en Santé compte comme un remboursement de son mois, non comme un revenu." : ''));
    }

    /**
     * The same, from the form of the expense that is open.
     */
    public function attachChosen(): void
    {
        [$refund, $amount] = [Arr::get($this->form, 'refund'), Arr::get($this->form, 'amount')];
        if (! is_string($refund) || $refund === '') {
            $this->begin();
            throw ValidationException::withMessages(['health' => 'Choisissez le remboursement à associer.']);
        }
        $this->attach($this->openId, $refund, is_string($amount) ? $amount : '');
    }

    /**
     * A person undoes a refund set against an expense: the relation stays in the history, marked.
     */
    public function undo(string $id): void
    {
        $this->begin();
        $relation = Str::isUuid($id) ? Reimbursement::query()->find($id) : null;
        abort_if($relation === null, 404);
        $this->attempt(fn () => $relation->undo());
        // Not an undoing of everything: the category the association chose stays, said with where to change it (REC-005).
        $refund = $relation->refund;
        $category = $refund?->category?->path();
        $this->notice = 'Remboursement dissocié : '.Money::format($relation->amount_cents).' redeviennent à associer. Ce n’est pas une annulation : '
            .'les deux opérations gardent leur montant, leur date et leur catégorie'.($category === null ? '' : " (le remboursement reste classé en « {$category} »)").'.';
        if ($refund !== null && ! $refund->trashed()) {
            $this->noticeHref = route('transactions', ['compte' => $refund->account_id, 'libelle' => $refund->label_key, 'du' => $refund->booked_on->toDateString(), 'au' => $refund->booked_on->toDateString()]);
            $this->noticeMore = 'Changer sa catégorie dans les opérations';
        }
    }

    /**
     * Who paid a sum received, as a person says it; '' takes back what was said.
     */
    public function setPayer(string $id, string $payer): void
    {
        $this->begin();
        $line = $this->line($id);
        $chosen = HealthPayer::tryFrom($payer);
        abort_if($payer !== '' && $chosen === null, 404);
        $this->attempt(fn () => HealthFollowup::paidBy($line, $chosen));
        $this->notice = $chosen === null ? 'Organisme retiré.' : "Organisme enregistré : {$chosen->label()}.";
    }

    /**
     * What a person still expects back for an expense — typed in, or nothing: a note, never a line.
     */
    public function expect(string $id): void
    {
        $this->begin();
        $line = $this->line($id);
        $typed = Arr::get($this->form, 'expected');
        $typed = is_string($typed) ? trim($typed) : '';
        $cents = $typed === '' ? null : $this->cents('health', $typed);
        $this->attempt(fn () => HealthFollowup::expect($line, $cents));
        $this->form['expected'] = '';
        $this->notice = $cents === null
            ? 'Plus aucun remboursement attendu n’est noté pour cette dépense.'
            : 'Remboursement attendu noté : '.Money::format($cents).'. Ce n’est ni une recette, ni une certitude.';
    }

    public function close(string $id): void
    {
        $this->begin();
        $line = $this->line($id);
        $this->attempt(fn () => HealthFollowup::close($line));
        $this->notice = 'Suivi terminé : plus rien n’est attendu pour cette dépense. Il se rouvre à tout moment.';
    }

    public function reopen(string $id): void
    {
        $this->begin();
        $line = $this->line($id);
        $this->attempt(fn () => HealthFollowup::reopen($line));
        $this->notice = 'Suivi rouvert.';
    }

    public function render(): View
    {
        return view('livewire.health', $this->page());
    }

    /**
     * What the page shows: read each time, for the reader, the period and the accounts chosen.
     *
     * @return array<string, mixed>
     */
    private function page(): array
    {
        $visible = Account::query()->orderBy('name')->get();
        $accounts = $this->perimeter($visible);
        $period = $this->chosenPeriod(CarbonImmutable::today());
        if ($period === null) {
            return ['visible' => $visible, 'chosen' => $accounts, 'span' => null, 'choices' => []];
        }
        $coverage = Coverage::of($period, $accounts);
        // The expense that is open, when it is one of the page: an identifier put there by the browser shows nothing.
        $open = collect($coverage['rows'])->first(fn (array $row) => $row['line']->id === $this->openId);

        return [
            'visible' => $visible,
            'chosen' => $accounts,
            // Not named "period": that is the choice made in the list, a public property the view receives too.
            'span' => $period,
            'rows' => $coverage['rows'],
            'totals' => $coverage['totals'],
            'refunds' => Coverage::refunds($accounts),
            'open' => $open,
            'relations' => $open === null ? [] : Coverage::relations($open['line']),
            'choices' => $open === null ? [] : Coverage::attachable($open, $accounts),
            'payers' => HealthPayer::cases(),
        ];
    }

    /**
     * The period asked for; none while two days of a custom period are missing or make no period.
     */
    private function chosenPeriod(CarbonImmutable $today): ?Period
    {
        if ($this->period !== 'custom') {
            return Period::named($this->period, $today) ?? Period::named('this-year', $today);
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

    /** Clears what the previous action left on screen. */
    private function begin(): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        $this->noticeHref = $this->noticeMore = null;
    }

    /** A line the current user sees, or "not found": the rules then say what it may be used for. */
    private function line(string $id): Transaction
    {
        $line = Str::isUuid($id) ? Transaction::query()->find($id) : null;
        abort_if($line === null, 404);

        return $line;
    }

    /**
     * Runs what the rules may refuse, and shows the refusal on the page. Their messages never
     * depend on what the reader cannot see.
     */
    private function attempt(callable $change): void
    {
        try {
            $change();
        } catch (DomainException $refusal) {
            throw ValidationException::withMessages(['health' => $refusal->getMessage()]);
        }
    }
}
