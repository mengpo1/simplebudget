<?php

namespace App\Livewire;

use App\Categories\Categorizer;
use App\Enums\CategoryKind;
use App\Enums\TransactionKind;
use App\Enums\TransactionNature;
use App\Finance\Flows;
use App\Finance\Money;
use App\Households\Sharing;
use App\Households\Split;
use App\Livewire\Concerns\EntersShares;
use App\Livewire\Concerns\ParsesAmounts;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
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
 * sorting, filters and correction (docs/FINANCE.md R-10 to R-13), and the category of each line,
 * chosen line by line or for several lines at once (R-17, R-18).
 *
 * Every line and account is found through the visibility filter; what is not visible answers
 * "not found" and matches no filter. A line of a confirmed transfer shows the same thing and
 * accepts the same changes whether its other line is hidden, untracked or unknown.
 *
 * A line dated after today is listed like any other, and says that it does not count yet (AD-022).
 * The filters that list what makes a figure leave it out until its day; one filter lists these lines.
 *
 * An expense of a joint account of the household of the reader shows how it is split between its
 * members, or that it is not, and takes a split of its own (App\Households\Sharing, AD-024). Nothing
 * of it is shown on any other line — never on a line of a private account.
 */
#[Layout('components.layout')]
#[Title('Transactions')]
class Transactions extends Component
{
    use EntersShares, ParsesAmounts, WithPagination;

    private const PER_PAGE = 50;

    private const FILTERS = ['account', 'from', 'to', 'min', 'max', 'type', 'category', 'fixed', 'exceptional', 'future', 'sharing', 'label', 'search', 'sort', 'direction'];

    /** The types that list what a total is made of: lines that count, hence none dated after today. */
    private const COUNTED_TYPES = ['expense', 'income', 'funds_in', 'funds_out', 'adjustment'];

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

    /** '', expense, income, transfer, funds_in, funds_out, adjustment or deleted */
    #[Url(as: 'type')]
    public string $type = '';

    /** '', none (uncategorised), or the identifier of a category (with its sub-categories) or of a sub-category */
    #[Url(as: 'categorie')]
    public string $category = '';

    /** '1' for the lines marked as fixed charges only */
    #[Url(as: 'fixe')]
    public string $fixed = '';

    /** '1' for the lines said to be exceptional expenses only */
    #[Url(as: 'exceptionnelle')]
    public string $exceptional = '';

    /** '1' for the lines dated after today only: kept, shown, and counted nowhere until their day (AD-022) */
    #[Url(as: 'futur')]
    public string $future = '';

    /** '', none for the common expenses that are not split, or corrected for those a person split by hand (AD-024) */
    #[Url(as: 'repartition')]
    public string $sharing = '';

    /** The lines of one label key: the payments of a recurring expense, as its page links to them */
    #[Url(as: 'libelle')]
    public string $label = '';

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

    /** The line whose category is being chosen, one at a time. */
    public ?string $categorisingId = null;

    /** The common expense whose split is being given by hand. */
    public ?string $splittingId = null;

    /** @var array<string, mixed> the percentage of each member of the household ("m" and their identifier), as the browser sends them */
    public array $shares = [];

    /** @var array<int|string, mixed> the lines ticked for an action on several lines: identifiers, as the browser sends them — only those that are identifiers of lines the reader sees are used */
    public array $selected = [];

    /** '' gives the choice back to the rules */
    public string $bulkCategory = '';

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
        // The account filter may name several accounts (the perimeter of a synthesis): quick entry starts on one only.
        $this->entry['account'] = Str::isUuid($this->account) ? $this->account : '';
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
        ], ['entry.on.before_or_equal' => Transaction::NOT_AFTER_TODAY]);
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
            // A line dated after today keeps its day while the rest of it is corrected; a day that changes is today or before (AD-022).
            'edit.on' => $this->day(upToToday: Arr::get($this->edit, 'on') !== $line->booked_on->toDateString()),
            'edit.account' => ['nullable', 'string'],
            'edit.amount' => ['nullable', 'string'],
            'edit.label' => ['required', 'string', 'max:255'],
        ], ['edit.on.before_or_equal' => Transaction::NOT_AFTER_TODAY]);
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

    /**
     * A person chooses the category of a line, or gives the choice back to the rules ('').
     */
    public function categorise(string $id, string $categoryId): void
    {
        $this->begin();
        $line = $this->line($id);
        Gate::authorize('update', $line->account);
        $category = $this->chosen($categoryId);
        $followed = 0;
        $this->attempt('register', function () use ($line, $category, &$followed) {
            $followed = $line->categorise($category);
        });

        $this->categorisingId = null;
        $this->notice = ($category === null ? 'Catégorie rendue aux règles automatiques.' : "Opération classée en « {$category->path()} ».")
            .($followed > 0 ? " {$followed} autre(s) opération(s) de même libellé ont suivi." : '');
    }

    /**
     * The same choice for every ticked line that may take it; the others are counted and left alone.
     */
    public function categoriseSelected(): void
    {
        $this->begin();
        $category = $this->chosen($this->bulkCategory);
        [$taking, $left] = $this->ticked()->partition(fn (Transaction $line) => $line->mayTake($category));
        if ($taking->isEmpty()) {
            throw ValidationException::withMessages(['register' => 'Cochez au moins une opération qui peut prendre cette catégorie.']);
        }
        $followed = Transaction::choose($taking, $category);

        $this->selected = [];
        $this->notice = $taking->count().' opération(s) '.($category === null ? 'rendue(s) aux règles automatiques' : "classée(s) en « {$category->path()} »").'.'
            .($followed > 0 ? " {$followed} autre(s) de même libellé ont suivi." : '')
            .($left->isNotEmpty() ? ' '.$left->count().' laissée(s) : cette catégorie n’y est pas utilisable.' : '');
    }

    /**
     * Marks a line as a fixed charge, or not: by hand, line by line (R-20). Only what counts as an expense.
     */
    public function markFixed(string $id, bool $fixed): void
    {
        $this->begin();
        $this->setFixed(new Collection([$this->line($id)]), $fixed);
    }

    public function markSelectedFixed(bool $fixed): void
    {
        $this->begin();
        $this->setFixed($this->ticked(), $fixed);
        $this->selected = [];
    }

    public function markExceptional(string $id, bool $exceptional): void
    {
        $this->begin();
        $this->setExceptional(new Collection([$this->line($id)]), $exceptional);
    }

    public function markSelectedExceptional(bool $exceptional): void
    {
        $this->begin();
        $this->setExceptional($this->ticked(), $exceptional);
        $this->selected = [];
    }

    /** Ticks every line of the page shown, or none if they all are. */
    public function tickPage(): void
    {
        $ids = $this->filtered()->paginate(self::PER_PAGE)->pluck('id')->all();
        $this->selected = array_diff($ids, array_filter($this->selected, fn (mixed $id) => is_string($id))) === [] ? [] : $ids;
    }

    /**
     * Applies the rules again to every line the reader sees that nobody categorised by hand.
     */
    public function recategorise(): void
    {
        $this->begin();
        $changed = Categorizer::recompute();
        $this->notice = $changed === 0 ? 'Aucune opération à classer automatiquement.' : "{$changed} opération(s) classée(s) ou reclassée(s) automatiquement.";
    }

    /**
     * Opens the form that gives a common expense a split of its own. It starts from the split the
     * line has — by hand, or by the key of its day — when that one lists the members of the moment,
     * from equal shares otherwise: a proposal, written nowhere until the person says so.
     */
    public function startSplitting(string $id): void
    {
        $this->begin();
        $line = $this->splittable($id);
        $split = Sharing::splits(Sharing::eligible()->whereKey($line->id))[$line->id] ?? null;
        $key = $split === null || $split['key'] === null || $split['key']->isClosing() ? null : $split['key']->byMember();

        $this->splittingId = $line->id;
        $this->shares = $this->typedShares(Sharing::memberIds(), $split === null || $split['correction'] === null ? $key : $split['correction']->byMember());
    }

    /**
     * A person gives a common expense its own split, in place of the key of its day. Nothing of the
     * line changes: no amount, no version, no balance.
     */
    public function saveSplit(): void
    {
        $this->begin();
        $line = $this->splittable($this->splittingId);
        $shares = $this->readShares('split', $this->shares, Sharing::memberIds());
        $this->attempt('split', fn () => TransactionSplit::correct($line, $shares));

        $this->reset('splittingId', 'shares');
        $this->notice = 'Répartition corrigée pour cette opération : '
            .Sharing::members()->map(fn (User $member) => $member->name.' '.Split::percent($shares[$member->id] ?? 0))->implode(', ')
            .'. L’opération n’est pas modifiée et aucun solde ne change : une répartition n’est ni un virement ni une dette.';
    }

    /**
     * A person takes back the split a common expense had by hand: it follows the key of its day again.
     */
    public function revertSplit(string $id): void
    {
        $this->begin();
        $line = $this->splittable($id);
        $this->attempt('register', fn () => TransactionSplit::revert($line));

        $this->reset('splittingId', 'shares');
        $this->notice = 'L’opération suit de nouveau la clé de sa date — ou reste non répartie si aucune clé ne couvre cette date. La répartition corrigée reste dans son historique.';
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
            ? Transaction::query()->withNature()->with(['account', 'versions.account', 'versions.category.parent'])->find($this->editingId)
            : null;

        $lines = $this->filtered()->paginate(self::PER_PAGE);
        if ($lines->isEmpty() && $lines->currentPage() > 1) {
            // The page asked for no longer exists (its last line was removed, or the address is stale).
            $this->resetPage();
            $lines = $this->filtered()->paginate(self::PER_PAGE);
        }

        $categories = Category::query()->with('parent')->get()->sortBy(fn (Category $category) => mb_strtolower($category->path()))->values();

        // How the common expenses of the page are split, for a member of a household: nothing for anybody else, nor on any other line.
        $members = Sharing::members();
        $splits = $members->isEmpty() ? [] : Sharing::splits(Sharing::eligible()->whereKey($lines->pluck('id')->all()));
        $splitting = $members->isNotEmpty() && $this->splittingId !== null && Str::isUuid($this->splittingId) ? Sharing::eligible()->with('account')->find($this->splittingId) : null;
        // Who has a part on this page: the members, and those of the keys of the time who left since.
        $named = Sharing::memberIds();
        foreach ($splits as $split) {
            $named = [...$named, ...array_keys($split['parts'] ?? [])];
        }

        return view('livewire.transactions', [
            'lines' => $lines,
            'members' => $members,
            'splits' => $splits,
            'people' => $members->isEmpty() ? [] : User::query()->whereKey(array_values(array_unique($named)))->pluck('name', 'id')->all(),
            'splitting' => $splitting,
            'splitHistory' => $splitting === null ? [] : TransactionSplit::query()->with(['shares.member', 'author', 'remover'])->where('transaction_id', $splitting->id)->orderBy('created_at')->orderBy('id')->get()->all(),
            'sharesTotal' => $splitting === null ? null : $this->typedTotal($this->shares, Sharing::memberIds()),
            'accounts' => $accounts,
            'inService' => $accounts->reject->isArchived(),
            'editing' => $editing,
            'categories' => $categories,
            // What a line may take: on a joint account, the common categories only (R-17).
            'choices' => $categories->reject->isArchived()->groupBy(fn (Category $category) => $category->kind->value),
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
        $query = ($this->type === 'deleted' ? Transaction::onlyTrashed() : Transaction::query())->withNature()->with(['account', 'category.parent']);

        $perimeter = null;
        if ($this->account !== '') {
            // One account, or several separated by commas (the perimeter of a synthesis).
            $ids = explode(',', $this->account);
            collect($ids)->every(fn (string $id) => Str::isUuid($id)) ? $query->whereIn('transactions.account_id', $ids) : $query->whereRaw('1 = 0');
            $perimeter = Account::query()->whereKey(array_filter($ids, Str::isUuid(...)))->get();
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
        if ($this->category === 'none') {
            // What the reader sees as uncategorised among the lines that may have a category.
            $query->ordinary()->where(fn (Builder $line) => $line
                ->whereNull('transactions.category_id')->orWhereNotIn('transactions.category_id', Category::query()->select('id')));
        } elseif ($this->category !== '') {
            // Like the totals: the line of a confirmed transfer has no category that counts (R-17).
            Str::isUuid($this->category)
                ? $query->ordinary()->whereIn('transactions.category_id', Category::query()->where(fn (Builder $set) => $set->whereKey($this->category)->orWhere('parent_id', $this->category))->select('id'))
                : $query->whereRaw('1 = 0');
        }
        if ($this->fixed === '1') {
            // What the indicator counts: a mark only holds while its line is an expense (R-20).
            $query->whereRaw(Transaction::fixedSql())->countedAs(CategoryKind::Expense);
        }
        if ($this->exceptional === '1') {
            $query->where('transactions.exceptional', true)->countedAs(CategoryKind::Expense);
        }
        if ($this->future === '1') {
            $query->futureDated();
        }
        // Among the lines that are split at all — the expenses that count on the joint accounts of the household of
        // the reader: those that no key covers, or those a person split by hand (AD-024). Anything else lists nothing.
        match ($this->sharing) {
            '' => null,
            'none' => Sharing::unassigned($query),
            'corrected' => Sharing::corrected($query),
            default => $query->whereRaw('1 = 0'),
        };
        // A filter that lists what a figure is made of lists lines that count: none dated after today,
        // so that every figure leads to exactly its lines (AD-022). Asked with the filter above, nothing matches.
        if (in_array($this->type, self::COUNTED_TYPES, true) || $this->category !== '' || $this->fixed === '1' || $this->exceptional === '1') {
            $query->effective();
        }
        if ($this->label !== '') {
            $query->where('transactions.label_key', $this->label);
        }
        match ($this->type) {
            'expense' => $query->countedAs(CategoryKind::Expense),
            'income' => $query->countedAs(CategoryKind::Income),
            'transfer' => $query->inConfirmedTransfer(),
            // Funds entering or leaving the accounts of the filter — all the reader sees when it names none (R-10).
            'funds_in' => Flows::crossing($query, $perimeter)->where('transactions.amount_cents', '>', 0),
            'funds_out' => Flows::crossing($query, $perimeter)->where('transactions.amount_cents', '<', 0),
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

    /**
     * A line that is split — an expense that counts, on a joint account of the household of the
     * current user — which that user may change, or "not found": the same answer for a line that is
     * unknown, out of reach, private, or no expense.
     */
    private function splittable(?string $id): Transaction
    {
        $line = is_string($id) && Str::isUuid($id) ? Sharing::eligible()->with('account')->find($id) : null;
        abort_if($line === null, 404);
        Gate::authorize('update', $line->account);

        return $line;
    }

    /** The category chosen in a list: one in service that the current user sees, or none for ''. */
    private function chosen(string $id): ?Category
    {
        if ($id === '') {
            return null;
        }
        $category = Str::isUuid($id) ? Category::query()->inService()->with('parent')->find($id) : null;
        abort_if($category === null, 404);

        return $category;
    }

    /**
     * The ticked lines the current user sees and may change.
     *
     * @return Collection<int, Transaction>
     */
    private function ticked(): Collection
    {
        $ids = array_filter($this->selected, fn (mixed $id) => is_string($id) && Str::isUuid($id));
        $lines = Transaction::query()->withNature()->with('account')->whereKey($ids)->get();
        $lines->each(fn (Transaction $line) => Gate::authorize('update', $line->account));

        return $lines;
    }

    /**
     * @param  Collection<int, Transaction>  $lines
     */
    private function setFixed(Collection $lines, bool $fixed): void
    {
        // Only an expense is marked; a mark is taken off any line that has one — its own, or the one
        // of the recurring expense that holds it —, whatever the line has become since (R-23).
        [$expenses, $others] = $lines->partition(fn (Transaction $line) => $fixed
            ? $line->nature() === TransactionNature::Expense
            : $line->fixed_charge === true || $line->isFixedCharge());
        if ($expenses->isEmpty()) {
            throw ValidationException::withMessages(['register' => $fixed ? 'Seule une dépense se marque comme charge fixe.' : 'Aucune de ces opérations n’est marquée charge fixe.']);
        }
        $expenses->each(function (Transaction $line) use ($fixed) {
            Gate::authorize('update', $line->account);
            $this->attempt('register', fn () => $line->markFixed($fixed));
        });
        $this->notice = $expenses->count().($fixed ? ' opération(s) marquée(s) charge fixe.' : ' opération(s) ne sont plus des charges fixes.')
            .($fixed && $others->isNotEmpty() ? ' '.$others->count().' laissée(s) : ce ne sont pas des dépenses.' : '');
    }

    /**
     * Says of lines that they are exceptional expenses, or takes that back (R-25): by hand, and only
     * of what counts as an expense. They stay in every total; the syntheses show them apart.
     *
     * @param  Collection<int, Transaction>  $lines
     */
    private function setExceptional(Collection $lines, bool $exceptional): void
    {
        [$expenses, $others] = $lines->partition(fn (Transaction $line) => $exceptional ? $line->nature() === TransactionNature::Expense : $line->exceptional);
        if ($expenses->isEmpty()) {
            throw ValidationException::withMessages(['register' => $exceptional ? 'Seule une dépense se marque comme exceptionnelle.' : 'Aucune de ces opérations n’est marquée exceptionnelle.']);
        }
        $expenses->each(function (Transaction $line) use ($exceptional) {
            Gate::authorize('update', $line->account);
            $line->exceptional = $exceptional;
            $this->attempt('register', fn () => $line->save());
        });
        $this->notice = $expenses->count().($exceptional ? ' opération(s) marquée(s) dépense exceptionnelle.' : ' opération(s) ne sont plus des dépenses exceptionnelles.')
            .($exceptional && $others->isNotEmpty() ? ' '.$others->count().' laissée(s) : ce ne sont pas des dépenses.' : '');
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
