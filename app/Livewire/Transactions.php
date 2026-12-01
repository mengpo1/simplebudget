<?php

namespace App\Livewire;

use App\Enums\TransactionKind;
use App\Enums\TransactionNature;
use App\Finance\Money;
use App\Livewire\Concerns\ParsesAmounts;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\Transfer;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The register: every line of the accounts the signed-in user may see, with quick entry, search,
 * sorting, filters and correction (docs/FINANCE.md R-10 to R-13).
 *
 * Every line and account is found through the visibility filter; what is not visible answers
 * "not found" and matches no filter. A line of a confirmed transfer shows the same thing and
 * accepts the same changes whether its other line is hidden, untracked or unknown.
 */
#[Layout('components.layout')]
#[Title('Transactions')]
class Transactions extends Component
{
    use ParsesAmounts, WithPagination;

    private const PER_PAGE = 50;

    private const FILTERS = ['account', 'from', 'to', 'min', 'max', 'type', 'search', 'sort', 'direction'];

    #[Url(as: 'compte')]
    public string $account = '';

    #[Url(as: 'du')]
    public string $from = '';

    #[Url(as: 'au')]
    public string $to = '';

    #[Url(as: 'min')]
    public string $min = '';

    #[Url(as: 'max')]
    public string $max = '';

    /** '', expense, income, transfer, adjustment or deleted */
    #[Url(as: 'type')]
    public string $type = '';

    #[Url(as: 'q')]
    public string $search = '';

    /** date, amount or label */
    #[Url(as: 'tri')]
    public string $sort = 'date';

    #[Url(as: 'sens')]
    public string $direction = 'desc';

    /** @var array{type: string, on: string, account: string, to: string, amount: string, label: string} */
    public array $entry = ['type' => 'expense', 'on' => '', 'account' => '', 'to' => '', 'amount' => '', 'label' => ''];

    public ?string $editingId = null;

    /** line: an ordinary line; locked: date and label only; fixed: nothing (an adjustment); transfer: both lines of one's own transfer */
    public string $editMode = 'line';

    /** @var array{type: string, on: string, account: string, amount: string, label: string} */
    public array $edit = ['type' => 'expense', 'on' => '', 'account' => '', 'amount' => '', 'label' => ''];

    public ?string $notice = null;

    public function mount(): void
    {
        // Filters come from the address: text that is not valid UTF-8 cannot match anything.
        foreach (self::FILTERS as $filter) {
            if (! mb_check_encoding($this->{$filter}, 'UTF-8')) {
                $this->{$filter} = '';
            }
        }
        $this->entry['on'] = now()->toDateString();
        $this->entry['account'] = $this->account;
    }

    public function updated(string $property): void
    {
        if (in_array($property, self::FILTERS, true)) {
            $this->resetPage();
        }
    }

    public function sortBy(string $column): void
    {
        $this->direction = $this->sort === $column && $this->direction === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(self::FILTERS);
        $this->resetPage();
    }

    /**
     * Quick entry of an expense, an income, or a transfer between two accounts.
     */
    public function add(): void
    {
        $this->begin();
        $this->validate([
            'entry.type' => ['required', 'in:expense,income,transfer'],
            'entry.on' => $this->day(),
            'entry.account' => ['nullable', 'string'],
            'entry.to' => ['nullable', 'string'],
            'entry.amount' => ['required', 'string'],
            'entry.label' => ['required', 'string', 'max:255'],
        ]);
        $amount = $this->unsignedCents('entry.amount', $this->entry['amount'], zeroAllowed: $this->entry['type'] !== 'transfer');
        $account = $this->recordable('entry.account', (string) $this->entry['account']);
        $label = trim($this->entry['label']);

        if ($this->entry['type'] === 'transfer') {
            $to = $this->recordable('entry.to', (string) $this->entry['to']);
            $this->attempt('entry.to', fn () => Transfer::between($account, $to, $amount, CarbonImmutable::parse($this->entry['on']), $label));
            $this->notice = "Virement de « {$account->name} » vers « {$to->name} » enregistré.";
        } else {
            $line = new Transaction([
                'amount_cents' => $this->entry['type'] === 'income' ? $amount : -$amount,
                'booked_on' => $this->entry['on'],
                'label' => $label,
            ]);
            $line->account_id = $account->id;
            $line->save();
            $this->notice = ($this->entry['type'] === 'income' ? 'Revenu enregistré' : 'Dépense enregistrée')." sur « {$account->name} ».";
        }

        // Ready for the next line: same type, date and accounts.
        $this->entry['amount'] = '';
        $this->entry['label'] = '';
    }

    public function startEditing(string $id): void
    {
        $this->begin();
        $line = $this->line($id);
        $transfer = $line->transfer;   // null for anyone but the author of the transfer

        $this->editingId = $line->id;
        $this->editMode = match (true) {
            $transfer !== null && $transfer->isConfirmed() && $transfer->transactions()->count() === 2 => 'transfer',
            $line->kind === TransactionKind::Adjustment => 'fixed',
            in_array($line->nature(), [TransactionNature::InternalTransfer, TransactionNature::FundsIn, TransactionNature::FundsOut], true) => 'locked',
            default => 'line',
        };
        $this->edit = [
            'type' => $line->amount_cents > 0 ? 'income' : 'expense',
            'on' => $line->booked_on->toDateString(),
            'account' => $line->account_id,
            'amount' => $this->plain(abs($line->amount_cents)),
            'label' => $line->label,
        ];
    }

    public function save(): void
    {
        $this->begin();
        $line = $this->line($this->editingId);
        Gate::authorize('update', $line->account);
        $this->validate([
            'edit.on' => $this->day(),
            'edit.account' => ['nullable', 'string'],
            'edit.amount' => ['nullable', 'string'],
            'edit.label' => ['required', 'string', 'max:255'],
        ]);
        $changes = ['booked_on' => $this->edit['on'], 'label' => trim($this->edit['label'])];

        if ($this->editMode === 'transfer') {
            $amount = $this->unsignedCents('edit.amount', (string) $this->edit['amount'], zeroAllowed: false);
            $transfer = $line->transfer;
            abort_if($transfer === null, 404);
            // The date goes to both lines only when it was changed here: otherwise each keeps its own.
            $on = $changes['booked_on'] === $line->booked_on->toDateString() ? null : CarbonImmutable::parse($changes['booked_on']);
            $this->attempt('edit.amount', fn () => $transfer->amend($amount, $on, $changes['label']));
        } elseif (in_array($this->editMode, ['locked', 'fixed'], true)) {
            $this->attempt('edit.label', fn () => $line->update($changes));
        } else {
            $this->validate(['edit.type' => ['required', 'in:expense,income']]);
            $amount = $this->unsignedCents('edit.amount', (string) $this->edit['amount'], zeroAllowed: true);
            $line->fill($changes + ['amount_cents' => $this->edit['type'] === 'income' ? $amount : -$amount]);
            $moving = $this->edit['account'] !== $line->account_id;
            if ($moving) {
                $line->account_id = $this->recordable('edit.account', (string) $this->edit['account'])->id;
            }
            $this->attempt($moving ? 'edit.account' : 'edit.amount', fn () => $line->save());
        }

        $this->reset('editingId', 'edit', 'editMode');
        $this->notice = 'Modification enregistrée.';
    }

    /**
     * Removes a line; it stays in the history and can be restored. For the author of a transfer,
     * both lines go together.
     */
    public function remove(string $id): void
    {
        $this->begin();
        $line = $this->line($id);
        Gate::authorize('update', $line->account);
        $transfer = $line->transfer;

        $this->attempt('register', fn () => $transfer !== null && $transfer->isConfirmed() ? $transfer->remove() : $line->delete());

        $this->reset('editingId', 'edit', 'editMode');
        $this->notice = $transfer !== null && $transfer->isConfirmed()
            ? 'Virement supprimé : ses deux lignes sont dans les opérations supprimées. Restaurer l’une d’elles restaure le virement entier.'
            : 'Opération supprimée. Elle reste dans les opérations supprimées, d’où elle peut être restaurée.';
    }

    /**
     * The author undoes the link of a transfer: both lines stay, as ordinary lines.
     */
    public function dissolve(): void
    {
        $this->begin();
        $transfer = $this->line($this->editingId)->transfer;
        abort_if($transfer === null, 404);
        $this->attempt('register', fn () => $transfer->dissolve());

        $this->reset('editingId', 'edit', 'editMode');
        $this->notice = 'Virement dissocié : ses lignes sont de nouveau des opérations ordinaires.';
    }

    public function restore(string $id): void
    {
        $this->begin();
        abort_unless(Str::isUuid($id), 404);
        $line = Transaction::onlyTrashed()->with('account')->findOrFail($id);
        Gate::authorize('update', $line->account);

        // The transfer removed with this line, for its author only: it comes back whole.
        $transfer = $line->transfer;
        $this->attempt('register', fn () => $transfer !== null ? $transfer->restoreRemoved() : $line->restore());
        $this->notice = $transfer !== null ? 'Virement restauré, avec ses deux lignes.' : 'Opération restaurée.';
    }

    public function render(): View
    {
        $accounts = Account::query()->orderBy('name')->get();
        // Through the visibility filter, like every line: an identifier put there by the browser shows nothing.
        $editing = $this->editingId !== null && Str::isUuid($this->editingId)
            ? Transaction::query()->withNature()->with(['account', 'versions.account'])->find($this->editingId)
            : null;

        $lines = $this->filtered()->paginate(self::PER_PAGE);
        if ($lines->isEmpty() && $lines->currentPage() > 1) {
            // The page asked for no longer exists (its last line was removed, or the address is stale).
            $this->resetPage();
            $lines = $this->filtered()->paginate(self::PER_PAGE);
        }

        return view('livewire.transactions', [
            'lines' => $lines,
            'accounts' => $accounts,
            'inService' => $accounts->reject->isArchived(),
            'editing' => $editing,
        ]);
    }

    /**
     * The lines matching the filters. Every condition bears on lines the reader may see: a filter
     * naming an account, an amount or a text of someone else simply matches nothing.
     *
     * @return Builder<Transaction>
     */
    private function filtered(): Builder
    {
        $query = ($this->type === 'deleted' ? Transaction::onlyTrashed() : Transaction::query())->withNature()->with('account');

        if ($this->account !== '') {
            Str::isUuid($this->account) ? $query->where('transactions.account_id', $this->account) : $query->whereRaw('1 = 0');
        }
        if ($this->isDate($this->from)) {
            $query->where('booked_on', '>=', $this->from);
        }
        if ($this->isDate($this->to)) {
            $query->where('booked_on', '<=', $this->to);
        }
        foreach (['min' => '>=', 'max' => '<='] as $bound => $operator) {
            if (trim($this->{$bound}) !== '') {
                try {
                    $query->whereRaw("abs(amount_cents) {$operator} ?", [abs(Money::parse($this->{$bound}))]);
                } catch (InvalidArgumentException) {
                    $this->addError($bound, 'Montant invalide.');
                }
            }
        }
        match ($this->type) {
            'expense' => $query->ordinary()->where('amount_cents', '<', 0),
            'income' => $query->ordinary()->where('amount_cents', '>', 0),
            'transfer' => $query->inConfirmedTransfer(),
            'adjustment' => $query->where('transactions.kind', TransactionKind::Adjustment),
            default => null,
        };
        if (trim($this->search) !== '') {
            $query->where('label', 'ilike', '%'.addcslashes(trim($this->search), '%_\\').'%');
        }

        $direction = $this->direction === 'asc' ? 'asc' : 'desc';
        match ($this->sort) {
            'amount' => $query->orderBy('amount_cents', $direction),
            'label' => $query->orderBy('label', $direction),
            default => $query->orderBy('booked_on', $direction),
        };

        // Identifiers are random: the creation time breaks ties, so that pages are stable.
        return $query->orderBy('transactions.created_at', $direction)->orderBy('transactions.id');
    }

    /** Clears what the previous action left on screen. */
    private function begin(): void
    {
        $this->resetErrorBag();
        $this->notice = null;
    }

    /** A visible line with what tells its nature, or "not found". */
    private function line(?string $id): Transaction
    {
        $line = is_string($id) && Str::isUuid($id) ? Transaction::query()->withNature()->with('account')->find($id) : null;
        abort_if($line === null, 404);

        return $line;
    }

    /** An account in service on which the current user may record lines, or an error on the field. */
    private function recordable(string $field, string $id): Account
    {
        $account = Str::isUuid($id) ? Account::query()->active()->find($id) : null;
        if ($account === null) {
            throw ValidationException::withMessages([$field => 'Choisissez un compte en service.']);
        }
        Gate::authorize('update', $account);

        return $account;
    }

    /** An amount without sign: the direction comes from the type. Zero is a real bank line, but not a transfer. */
    private function unsignedCents(string $field, string $text, bool $zeroAllowed): int
    {
        $cents = $this->cents($field, $text);
        if ($cents < 0 || ($cents === 0 && ! $zeroAllowed)) {
            throw ValidationException::withMessages([$field => $zeroAllowed
                ? 'Saisissez un montant sans signe : le sens vient du type d’opération.'
                : 'Saisissez un montant positif : le sens vient du type d’opération.']);
        }

        return $cents;
    }

    /**
     * Runs a change the financial rules may refuse, and shows the refusal on the form. The
     * messages of these rules never depend on what the reader cannot see.
     */
    private function attempt(string $field, callable $change): void
    {
        try {
            $change();
        } catch (DomainException $refusal) {
            throw ValidationException::withMessages([$field => $refusal->getMessage()]);
        }
    }

    private function isDate(string $text): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1 && checkdate((int) substr($text, 5, 2), (int) substr($text, 8, 2), (int) substr($text, 0, 4));
    }
}
