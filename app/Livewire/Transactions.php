<?php

namespace App\Livewire;

use App\Categories\Categorizer;
use App\Categories\Choice;
use App\Categories\LabelKey;
use App\Enums\RowOutcome;
use App\Enums\TransactionKind;
use App\Enums\TransactionNature;
use App\Finance\Money;
use App\Finance\RegisterFilter;
use App\Households\Sharing;
use App\Households\Split;
use App\Livewire\Concerns\EntersShares;
use App\Livewire\Concerns\ParsesAmounts;
use App\Livewire\Concerns\TellsChoices;
use App\Models\Account;
use App\Models\Category;
use App\Models\Import;
use App\Models\ImportRow;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The register: every line of the accounts the signed-in user may see, with quick entry, search,
 * sorting, filters and correction (docs/FINANCE.md R-10 to R-13), and the category of each line,
 * chosen line by line, for several lines at once, or when the line is entered (R-17, R-18).
 *
 * A line is one row; what it has more to say — its whole label, where it comes from, how it is
 * split — and what can be done with it are in its detail, one line at a time (DESIGN.md §4.1).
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
#[Title('Opérations')]
class Transactions extends Component
{
    use EntersShares, ParsesAmounts, TellsChoices, WithPagination;

    private const PER_PAGE = 50;

    private const FILTERS = ['account', 'from', 'to', 'min', 'max', 'type', 'category', 'fixed', 'exceptional', 'future', 'sharing', 'label', 'search', 'sort', 'direction'];

    /** What the entry form warns of when the category chosen is of the other kind than the entry (R-19). */
    private const CROSSING = [
        'refund' => 'Sous une catégorie de dépenses, de l’argent reçu compte comme un remboursement : il diminue les dépenses de cette catégorie, et n’est pas un revenu.',
        'less' => 'Sous une catégorie de revenus, de l’argent dépensé diminue les revenus de cette catégorie, et n’est pas compté dans les dépenses.',
    ];

    /** How many categories the chooser of a line lists for what was typed. */
    private const FOUND = 8;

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

    /** '1' while the entry form is shown: the address opens it, as the « + » of the bottom bar does */
    #[Url(as: 'saisir')]
    public string $entering = '';

    /** @var array<string, mixed> type, on, account, to, amount, label and category of the entry, as the browser sends them — a forged request may send anything; category: '' leaves the choice to the rules */
    public array $entry = ['type' => 'expense', 'on' => '', 'account' => '', 'to' => '', 'amount' => '', 'label' => '', 'category' => ''];

    /**
     * What the entry form last said of the category chosen in it (R-18): how many other lines would take it, how
     * many would be classified otherwise or left without a category, and how many would keep theirs with another
     * provenance; null when it had nothing to say.
     *
     * @var array{0: int, 1: int, 2: int}|null
     */
    #[Locked]
    public ?array $announced = null;

    /** The entry that was counted for — its account, the way its money goes, its label, its category —, as countedFor() names it. */
    #[Locked]
    public ?string $announcedFor = null;

    /** What the entry form last warned of, a category of the other kind than the entry (R-19): a key of CROSSING, as Choice::crossingOf() names it, or null. */
    #[Locked]
    public ?string $warned = null;

    /**
     * What add() found an entry does, when the form had not said it, and for which entry: announce() says it in
     * the same answer. Not kept from one request to the next.
     *
     * @var array{0: array{0: int, 1: int, 2: int}, 1: ?string}|null
     */
    private ?array $found = null;

    /** The line whose detail and actions are shown under it, one at a time. */
    public ?string $detailId = null;

    /** Whether the lines show their tick boxes below 720 px, where they are folded away. */
    public bool $selecting = false;

    public ?string $editingId = null;

    /** line: an ordinary line; locked: date and label only; fixed: nothing (an adjustment); transfer: both lines of one's own transfer */
    public string $editMode = 'line';

    /** @var array{type: string, on: string, account: string, amount: string, label: string} */
    public array $edit = ['type' => 'expense', 'on' => '', 'account' => '', 'amount' => '', 'label' => ''];

    /** The line whose category is being chosen, one at a time. */
    public ?string $categorisingId = null;

    /**
     * What is typed to find a category, by line of the page — every line has its entry from the start, so that the
     * page never takes back a letter typed while it answers. Only the text typed for the line whose category is
     * being chosen is read.
     *
     * @var array<array-key, mixed>
     */
    public array $categorySearch = [];

    /** The category the chooser puts forward whatever is typed — the one a choice told first named —, or « rules »; '' for the first one found. */
    public string $categoryPicked = '';

    /** Explicit opt-in; a choice otherwise concerns only the selected lines. */
    public bool $learnSimilar = false;

    public bool $learnSelected = false;

    /** '1' to list the lines the last choice of a category changed, and no other */
    #[Url(as: 'modifiees')]
    public string $changed = '';

    /** How many lines the choice just made changed: the page links to them. */
    public int $changedCount = 0;

    /** The common expense whose split is being given by hand. */
    public ?string $splittingId = null;

    /** @var array<string, mixed> the percentage of each member of the household ("m" and their identifier), as the browser sends them */
    public array $shares = [];

    /** @var array<int|string, mixed> the lines ticked for an action on several lines: identifiers, as the browser sends them — only those that are identifiers of lines the reader sees are used */
    public array $selected = [];

    /** The category to give the ticked lines: '' while none is chosen, « rules » to give the choice back to the rules */
    public string $bulkCategory = '';

    public ?string $notice = null;

    public function mount(): void
    {
        // Filters come from the address, as the texts they are: read as numbers, « 1e3 » would search a thousand
        // euros and « 12.50 » the label « 12.5 ». Text that is not valid UTF-8 cannot match anything.
        // The « + » of the bottom bar opens the form over the register as the reader left it (REC-008): its link
        // cannot know the filters the page has since written in its address, the browser's Referer can. Read
        // only when the address names no filter, and only from this register; the address then says them, as
        // if the reader had opened the form from the register itself.
        if ($this->entering === '1' && array_intersect_key(request()->query(), array_flip(RegisterFilter::ADDRESS)) === []) {
            $filters = $this->referringRegister();
            if ($filters !== []) {
                $this->redirect(route('transactions', $filters + ['saisir' => '1']));

                return;
            }
        }
        foreach (self::FILTERS as $filter) {
            $written = request()->query(RegisterFilter::ADDRESS[$filter]);
            if (is_string($written)) {
                $this->{$filter} = $written;
            }
            if (! mb_check_encoding($this->{$filter}, 'UTF-8')) {
                $this->{$filter} = '';
            }
        }
        // The address opens the entry form, or says nothing of it.
        $this->entering = $this->entering === '1' ? '1' : '';
        $this->changed = $this->changed === '1' ? '1' : '';
        $this->entry['on'] = now()->toDateString();
        // The account filter may name several accounts (the perimeter of a synthesis): quick entry starts on one only.
        // Without a filter it starts on the account of the last entry of this session, or on the only one in service.
        $this->entry['account'] = Str::isUuid($this->account) ? $this->account : $this->usualAccount();
    }

    /**
     * The filters of the register page the browser came from, as its address wrote them; none when it came from
     * elsewhere — another host, another page. A forged Referer can do no more than an address typed by hand: its
     * filters go through the same reading as those of the address itself. The scheme is not compared, for an
     * application behind a proxy that ends TLS to see its own pages.
     *
     * @return array<string, mixed>
     */
    private function referringRegister(): array
    {
        $referer = request()->headers->get('referer');
        $parts = is_string($referer) ? parse_url($referer) : false;
        if (! is_array($parts) || ! isset($parts['host'], $parts['query'])
            || strtolower($parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '')) !== strtolower(request()->getHttpHost())
            || ($parts['path'] ?? '') !== route('transactions', [], false)) {
            return [];
        }
        parse_str($parts['query'], $filters);

        return array_intersect_key($filters, array_flip(RegisterFilter::ADDRESS));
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
        $this->reset([...self::FILTERS, 'changed']);
        $this->resetPage();
    }

    /**
     * The categories the entry form offers depend on its account (R-17): one chosen for the account
     * before is not kept for the next.
     */
    public function updatedEntryAccount(): void
    {
        $this->entry['category'] = '';
    }

    /** Takes one filter away — the two bounds of the period together. */
    public function clearFilter(string $filter): void
    {
        abort_unless(in_array($filter, ['period', 'changed', ...self::FILTERS], true), 404);
        $this->reset($filter === 'period' ? ['from', 'to'] : [$filter]);
        $this->resetPage();
    }

    /**
     * Month by month: from a whole calendar month, the one before or after; from anything else, the
     * month the period starts in — the current one when there is no period.
     */
    public function showMonth(int $step = 0): void
    {
        [$shown, , $starting] = $this->period();
        $month = $shown === null ? $starting : $shown->addMonthsNoOverflow($step <=> 0);
        $this->from = $month->toDateString();
        $this->to = $month->endOfMonth()->toDateString();
        $this->resetPage();
    }

    /** Opens the detail of a line under it, or closes it. What was being corrected there is left. */
    public function toggleDetail(string $id): void
    {
        $this->begin();
        $this->detailId = $this->detailId === $id ? null : $this->line($id)->id;
        $this->reset('editingId', 'edit', 'editMode', 'splittingId', 'shares', 'categorisingId', 'categorySearch', 'categoryPicked', 'learnSimilar');
    }

    public function updatedSelected(): void
    {
        $this->learnSelected = false;
    }

    /** Unticks every line, and folds the tick boxes away where they are folded. */
    public function cancelSelection(): void
    {
        $this->selected = [];
        $this->learnSelected = false;
        $this->selecting = false;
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
            'entry.category' => ['nullable', 'string'],
        ], ['entry.on.before_or_equal' => Transaction::NOT_AFTER_TODAY]);
        $amount = $this->unsignedCents('entry.amount', $this->entry['amount'], zeroAllowed: $this->entry['type'] !== 'transfer');
        $account = $this->recordable('entry.account', (string) $this->entry['account']);
        $label = trim($this->entry['label']);

        if ($this->entry['type'] === 'transfer') {
            $to = $this->recordable('entry.to', (string) $this->entry['to']);
            // A transfer takes no category: what the form said of one, for the entry it was before, is not what it does.
            $this->asAnnounced(Choice::NONE, null, null);
            $this->attempt('entry.to', fn () => Transfer::between($account, $to, $amount, CarbonImmutable::parse($this->entry['on']), $label));
            $this->notice = "Virement de « {$account->name} » vers « {$to->name} » enregistré.";
        } else {
            $cents = $this->entry['type'] === 'income' ? $amount : -$amount;
            $category = $this->chosen((string) ($this->entry['category'] ?? ''));
            $done = null;
            // A category chosen here is a choice made by hand: it may change other lines of the same label (R-18), and
            // the way the entry counts (R-19). Both are said before they are done: when the form has not said them —
            // a field was typed and sent with the validation, or the lines changed since —, nothing is written, and
            // it says them first. Such an entry gives way to what somebody else is writing (Choice::writing()).
            $write = function () use ($account, $cents, $label, $category) {
                $done = $this->record($account, $cents, $this->entry['on'], $label, $category);
                $this->asAnnounced($done['others'], $category === null ? null : $this->countedFor($account, $cents, $label, $category), Choice::crossingOf($cents, $category));

                return $done;
            };
            $this->attempt('entry.category', function () use ($category, $write, &$done) {
                $done = $category === null ? DB::transaction($write) : Choice::writing($write);
            });
            // Said as the line counts, not as it was typed: money received under a category of expenses is a refund (R-19).
            [$name, $feminine] = match ($done['nature']) {
                TransactionNature::Nil => ['Opération de montant nul enregistrée', true],
                TransactionNature::Income => $cents < 0 ? ['Revenu négatif enregistré', false] : ['Revenu enregistré', false],
                default => $cents > 0 ? ['Remboursement enregistré', false] : ['Dépense enregistrée', true],
            };
            // Without a category chosen, the rules may have given one: the notice names it, says where it comes from as
            // the rows do and, when it is of the other kind than the entry, how the line counts (R-19) — nothing was
            // asked beforehand, and nothing is to be confirmed.
            $given = $category === null ? $done['line']->category : null;
            $this->notice = "{$name} sur « {$account->name} »".match (true) {
                $category !== null => ', classé'.($feminine ? 'e' : '')." en « {$category->path()} ».",
                $given !== null => ', classé'.($feminine ? 'e' : '')." en « {$given->path()} » ({$done['line']->category_source->label()}).".rtrim(' '.(self::CROSSING[Choice::crossingOf($cents, $given)] ?? '')),
                default => '.',
            }.rtrim(' '.Choice::said($done['others'], done: true));
        }

        // Ready for the next line: same type, date and accounts — in this form and, for the account, in this session.
        session(['register.account' => $account->id]);
        $this->entry['amount'] = '';
        $this->entry['label'] = '';
        $this->entry['category'] = '';
    }

    public function startEditing(string $id): void
    {
        $this->begin();
        $line = $this->line($id);
        $transfer = $line->transfer;   // null for anyone but the author of the transfer

        $this->editingId = $line->id;
        $this->detailId = $line->id;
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
     * Opens the chooser of the category of a line: what is typed there finds a category among those the line may
     * take, and a choice changes the line — and the other lines of its label, as the chooser tells first.
     */
    public function startCategorising(string $id): void
    {
        $this->begin();
        $line = $this->line($id);
        if ($this->categorisingId !== $line->id) {
            if ($this->categorisingId !== null) {
                $this->learnSimilar = false;
            }
            $this->categoryPicked = '';
        }
        $this->categorisingId = $line->id;
        // One search at a time: what was typed for another line is forgotten.
        $this->categorySearch = array_intersect_key($this->categorySearch, [$line->id => true]);
    }

    /**
     * What is typed in the chooser of a line opens it, and puts forward the first category found again. A browser
     * names the line typed for; searches sent without naming one open nothing.
     */
    public function updatedCategorySearch(mixed $typed, ?string $id = null): void
    {
        if ($this->categorisingId !== null && $this->categorisingId !== $id) {
            $this->learnSimilar = false;
        }
        $this->categorisingId = $id !== null && Str::isUuid($id) ? $id : null;
        $this->categoryPicked = '';
    }

    public function stopCategorising(): void
    {
        $this->reset('categorisingId', 'categorySearch', 'categoryPicked', 'learnSimilar');
    }

    /**
     * A person chooses the category of a line, or gives the choice back to the rules ('' or « rules »). A choice
     * that changes no other line, of a category of the kind of the line, is made at once. One that changes other
     * lines of the label, or under which the line does not count as its amount says (R-19), is made when the page
     * has told what it does (TellsChoices): otherwise nothing is written, the chooser tells it, and the choice is
     * validated again.
     */
    public function categorise(string $id, string $categoryId): void
    {
        $this->begin();
        $line = $this->line($id);
        Gate::authorize('update', $line->account);
        $category = $this->chosen($categoryId === 'rules' ? '' : $categoryId);
        try {
            $done = $this->choose('line', 'register', new Collection([$line]), $category, toldFirst: false, learn: $this->learnSimilar);
        } catch (ValidationException $refused) {
            if (isset($this->toTell['line'])) {
                // Told first: the chooser of the line stays open on this category, with what choosing it does.
                $this->categorisingId = $line->id;
                $this->categoryPicked = $category->id ?? 'rules';
            }
            throw $refused;
        }

        $this->stopCategorising();
        // Said as the line counts under this category, not as its amount alone would have it (R-19); and what a choice taken back loses (R-17).
        $this->notice = ($category === null ? 'Catégorie rendue aux règles automatiques.' : "Opération classée en « {$category->path()} ».")
            .rtrim(' '.Choice::said($done['others'], done: true)).rtrim(' '.Choice::counted($done['crossing'], $done['alike'], $done['archived']));
        $this->changedCount = count($done['changed']);
    }

    /** Validates the category the chooser of a line puts forward — the key « Entrée » in its search —, or opens the chooser. */
    public function pick(string $id): void
    {
        $line = $this->line($id);
        if ($this->categorisingId !== $line->id) {
            if ($this->categorisingId !== null) {
                $this->learnSimilar = false;
            }
            $this->categoryPicked = '';
        }
        $put = $this->putForward($line);
        // Nothing typed: the key opens the whole list.
        $put === null ? $this->startCategorising($id) : $this->categorise($id, $put === 'rules' ? 'rules' : $put->id);
    }

    /**
     * The same choice for every ticked line that may take it: each becomes a choice made by hand; the others are
     * counted and left alone. Made when the page has told what it does (TellsChoices).
     */
    public function categoriseSelected(): void
    {
        $this->begin();
        [$category, $taking, $left] = $this->tickedFor();
        if ($taking === null) {
            throw ValidationException::withMessages(['register' => 'Choisissez la catégorie à donner aux opérations cochées.']);
        }
        if ($taking->isEmpty()) {
            throw ValidationException::withMessages(['register' => 'Cochez au moins une opération qui peut prendre cette catégorie.']);
        }
        $done = $this->choose('bulk', 'register', $taking, $category, toldFirst: true, learn: $this->learnSelected);

        $this->selected = [];
        $this->learnSelected = false;
        $this->bulkCategory = '';
        $this->notice = self::classifying($done['chosen'], $category, done: true).rtrim(' '.Choice::said($done['others'], done: true))
            .rtrim(' '.Choice::counted($done['crossing'], $done['alike'], $done['archived']))
            .($left > 0 ? " {$left} laissée(s) : cette catégorie n’y est pas utilisable." : '');
        $this->changedCount = count($done['changed']);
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
        $this->learnSelected = false;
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
        $this->learnSelected = false;
    }

    /** Ticks every line of the page shown, or none if they all are. */
    public function tickPage(): void
    {
        $ids = $this->filtered()->paginate(self::PER_PAGE)->pluck('id')->all();
        $this->learnSelected = false;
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
        $this->detailId = $line->id;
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

        // The search of each line of the page, as typed, and of no other line (see the property).
        $this->categorySearch = $lines->getCollection()
            ->mapWithKeys(fn (Transaction $line) => [$line->id => is_string($typed = $this->categorySearch[$line->id] ?? '') ? $typed : ''])->all();

        $categories = Category::query()->with('parent')->get()->sortBy(fn (Category $category) => mb_strtolower($category->path()))->values();
        [$month, $period, $starting] = $this->period();
        // The detail is the one of a line of this page: an identifier put there by the browser shows nothing.
        $detail = $this->detailId === null ? null : $lines->firstWhere('id', $this->detailId);
        $this->announce();
        $this->warn($categories);

        // The chooser of the category of a line of this page, and the category chosen for the ticked lines: what
        // each would do is told before it is validated (TellsChoices).
        $categorising = $this->categorisingId === null ? null : $lines->firstWhere('id', $this->categorisingId);
        $chooser = null;
        $shown = [];
        if ($categorising !== null && ! $categorising->trashed() && $categorising->mayTake(null)) {
            $usable = $this->usableOn($categorising);
            $typed = $this->typedFor($categorising);
            $found = $typed === '' ? $usable : Category::matching($usable, $typed, $categorising->amount_cents);
            $put = $this->putForward($categorising);
            $chooser = ['line' => $categorising, 'typed' => $typed, 'found' => $typed === '' ? $found : $found->take(self::FOUND), 'more' => $typed === '' ? 0 : max(0, $found->count() - self::FOUND), 'put' => $put];
            if ($put !== null) {
                $shown['line'] = [new Collection([$categorising]), $put === 'rules' ? null : $put, $this->learnSimilar];
            }
        }
        [$bulk, $taking, $left] = $this->selected === [] ? [null, null, 0] : $this->tickedFor(orNone: true);
        if ($taking !== null && $taking->isNotEmpty()) {
            $shown['bulk'] = [$taking, $bulk, $this->learnSelected];
        }
        $this->tellChoices($shown);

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
            'chips' => $this->chips($accounts, $categories, $period),
            'month' => $month,
            'period' => $period,
            'starting' => $this->monthName($starting),
            'detail' => $detail,
            'origin' => $detail === null ? [] : $this->origin($detail),
            'following' => $this->announced === null ? null : Choice::said($this->announced, done: false),
            'chooser' => $chooser,
            // What the chooser of a line and the bar of the ticked lines tell of the choice they show: null while nothing can be told of it.
            'lineTold' => isset($this->told['line']) ? Choice::said($this->told['line']['does'][1], done: false) : null,
            'bulkTold' => isset($this->told['bulk']) ? self::classifying($this->told['bulk']['does'][0], $bulk).' '.(Choice::said($this->told['bulk']['does'][1], done: false) ?: 'Aucune autre opération ne changera.') : null,
            // How the lines chosen count under a category of the other kind than their amount (R-19): '' when each counts as its amount says, or while nothing can be told.
            'lineCounted' => $this->countedAt('line'),
            'bulkCounted' => $this->countedAt('bulk'),
            'bulkLeft' => $left,
            'bulkReady' => $taking !== null && $taking->isNotEmpty(),
            'crossing' => $this->warned === null ? null : self::CROSSING[$this->warned],
        ]);
    }

    /** A field of the entry as the browser sends it: one that is missing, or is no text, reads as an empty one. */
    private function typed(string $field): string
    {
        return is_string($value = Arr::get($this->entry, $field)) ? $value : '';
    }

    /**
     * What the open entry form warns of when the category chosen in it is of the other kind than the entry: such
     * a line counts by its category, not by its sign (R-19). Kept, as what is announced is: add() records nothing
     * the form has not said. An amount not typed yet is taken for one that counts.
     *
     * @param  Collection<int, Category>  $categories
     */
    private function warn(Collection $categories): void
    {
        $this->warned = null;
        if ($this->entering !== '1' || ! in_array($this->typed('type'), ['expense', 'income'], true)) {
            return;
        }
        try {
            $nil = Money::parse($this->typed('amount')) === 0;
        } catch (InvalidArgumentException) {
            $nil = false;
        }
        $this->warned = Choice::crossingOf($nil ? 0 : ($this->typed('type') === 'income' ? 1 : -1), $categories->firstWhere('id', $this->typed('category')));
    }

    /**
     * What an entry does is what the form said it would do — to the other lines of its label (R-18), to the way
     * it counts under a category of the other kind (R-19) — or nothing is written: the form says it, and the
     * entry is validated again. That holds for what was said and is no longer so: lines that would not change
     * any more, a warning that no longer applies. Nothing said and nothing done asks for no second validation.
     *
     * What the form said is what an answer of the page showed: only render() writes it down. Refusing does not —
     * a second validation sent in the same request, or one that asks for no rendering, is refused as the first.
     *
     * @param  array{0: int, 1: int, 2: int}  $others  what the entry does to the other lines, as record() counts it
     * @param  string|null  $for  the entry, as countedFor() names it; null without a category
     * @param  string|null  $crossing  how the entry counts, as Choice::crossingOf() names it
     */
    private function asAnnounced(array $others, ?string $for, ?string $crossing): void
    {
        $said = $this->announced ?? Choice::NONE;
        if ($others === $said && ($others === Choice::NONE || $for === $this->announcedFor) && $crossing === $this->warned) {
            return;
        }
        $now = array_filter([
            $others !== Choice::NONE ? Choice::said($others, done: false) : ($said !== Choice::NONE ? 'Aucune autre opération ne changera, contrairement à ce qui était annoncé.' : ''),
            $crossing !== null ? self::CROSSING[$crossing] : ($this->warned !== null ? 'L’avertissement affiché sur la catégorie ne vaut plus pour cette saisie.' : ''),
        ]);
        $this->found = [$others, $for];

        throw ValidationException::withMessages(['entry.category' => implode(' ', $now).' Validez de nouveau pour l’enregistrer.']);
    }

    /**
     * Where a line comes from: the import that created it — even cancelled since, when the line outlived it —
     * and the confirmed imports that met it again, in the order their statements were read, each with what the
     * bank called the line. Read like every import — only those of accounts the reader sees. A line no import
     * created was entered in the application.
     *
     * @return list<array{created: bool, cancelled: bool, on: ?CarbonImmutable, file: string, label: string}>
     */
    private function origin(Transaction $line): array
    {
        // Once an import is confirmed, the rows that point at a line are those that created it or met it again.
        $rows = ImportRow::query()->where('transaction_id', $line->id)->orderBy('id')->get(['id', 'import_id', 'outcome', 'label']);
        $imports = Import::query()->withoutFile()->whereIn('status', ['confirmed', 'cancelled'])->whereKey($rows->pluck('import_id')->unique()->all())->get()->keyBy('id');

        return $rows
            // A cancelled import no longer says anything of the lines it only met: it still made the ones it created.
            ->filter(fn (ImportRow $row) => $imports->has($row->import_id) && ($imports[$row->import_id]->isConfirmed() || $row->outcome === RowOutcome::Created))
            ->map(fn (ImportRow $row) => [
                'created' => $row->outcome === RowOutcome::Created,
                'cancelled' => ! $imports[$row->import_id]->isConfirmed(),
                'on' => $imports[$row->import_id]->confirmed_at,
                'file' => $imports[$row->import_id]->filename,
                'label' => $row->label,
            ])->values()->all();
    }

    /**
     * The filters in force, each in a few words, for the chips that take them away one by one. A filter
     * that names an account or a category the reader does not see says « inconnu », as for one that does
     * not exist. What the register does not read as a filter — a date that is none — has no chip.
     *
     * @param  Collection<int, Account>  $accounts
     * @param  Collection<int, Category>  $categories
     * @return list<array{0: string, 1: string}> the name of each filter and what it says
     */
    private function chips(Collection $accounts, Collection $categories, ?string $period): array
    {
        $amount = function (string $text): string {
            try {
                return Money::format(abs(Money::parse($text)));
            } catch (InvalidArgumentException) {
                // A bound that is no amount filters nothing: its chip says so, and takes it away like any other.
                return '« '.trim($text).' » (illisible, ignoré)';
            }
        };
        $named = $accounts->whereIn('id', explode(',', $this->account))->pluck('name');
        $category = $categories->firstWhere('id', $this->category);

        return array_values(array_filter([
            trim($this->search) === '' ? null : ['search', 'Recherche : '.trim($this->search)],
            $period === null ? null : ['period', $period],
            $this->account === '' ? null : ['account', match ($named->count()) {
                0 => 'Compte inconnu',
                1 => 'Compte : '.$named->first(),
                default => $named->count().' comptes',
            }],
            match ($this->type) {
                'expense' => ['type', 'Dépenses'],
                'income' => ['type', 'Revenus'],
                'transfer' => ['type', 'Virements'],
                'funds_in' => ['type', 'Entrées de fonds'],
                'funds_out' => ['type', 'Sorties de fonds'],
                'adjustment' => ['type', 'Ajustements'],
                'deleted' => ['type', 'Opérations supprimées'],
                default => null,
            },
            match (true) {
                $this->category === '' => null,
                $this->category === 'none' => ['category', 'À catégoriser'],
                default => ['category', $category === null ? 'Catégorie inconnue' : 'Catégorie : '.$category->path()],
            },
            trim($this->min) === '' ? null : ['min', 'Montant ≥ '.$amount($this->min)],
            trim($this->max) === '' ? null : ['max', 'Montant ≤ '.$amount($this->max)],
            $this->fixed === '1' ? ['fixed', 'Charges fixes'] : null,
            $this->exceptional === '1' ? ['exceptional', 'Dépenses exceptionnelles'] : null,
            $this->future === '1' ? ['future', 'Datées dans le futur'] : null,
            match ($this->sharing) {
                '' => null,
                'none' => ['sharing', 'Dépenses communes non réparties'],
                'corrected' => ['sharing', 'Répartition corrigée'],
                default => ['sharing', 'Répartition inconnue'],
            },
            $this->label === '' ? null : ['label', 'Libellé : '.$this->label],
            $this->changed === '1' ? ['changed', 'Modifiées par le dernier classement'] : null,
        ]));
    }

    /**
     * The period of the filters: the whole calendar month it is, when it is one; how it is said, when
     * there is one; and the month shown first when going month by month from anything else — the one
     * the period starts in, the current one without a period.
     *
     * @return array{0: ?CarbonImmutable, 1: ?string, 2: CarbonImmutable}
     */
    private function period(): array
    {
        $from = RegisterFilter::isDate($this->from) ? CarbonImmutable::parse($this->from) : null;
        $to = RegisterFilter::isDate($this->to) ? CarbonImmutable::parse($this->to) : null;
        $month = $from !== null && $to !== null && $from->day === 1 && $from->endOfMonth()->isSameDay($to) ? $from : null;

        return [
            $month,
            match (true) {
                $month !== null => $this->monthName($month),
                $from !== null && $to !== null => 'Du '.$from->format('d/m/Y').' au '.$to->format('d/m/Y'),
                $from !== null => 'Depuis le '.$from->format('d/m/Y'),
                $to !== null => 'Jusqu’au '.$to->format('d/m/Y'),
                default => null,
            },
            ($from ?? $to ?? CarbonImmutable::today())->startOfMonth(),
        ];
    }

    private function monthName(CarbonImmutable $month): string
    {
        return Str::ucfirst($month->locale('fr')->isoFormat('MMMM YYYY'));
    }

    /** The account an entry most likely goes to: the one of the last entry of this session, or the only one in service. */
    private function usualAccount(): string
    {
        $inService = Account::query()->active()->pluck('id');
        $last = session('register.account');

        return match (true) {
            is_string($last) && $inService->contains($last) => $last,
            $inService->count() === 1 => (string) $inService->first(),
            default => '',
        };
    }

    /**
     * Writes the line of the entry form and, when a category was chosen for it, makes that choice — one
     * made by hand, which the lines of the same label that nobody categorised by hand follow (R-18) —,
     * all or nothing.
     *
     * What the choice did to the other lines is looked at, not worked out a second time: the lines of that label
     * the reader sees, before and after. A line whose category changed either took the category chosen, or was
     * classified otherwise or left without a category — two different choices made by hand for one label teach
     * nothing (R-18), and the lines that had learnt the first one lose it. A line that keeps its category may
     * hold it from elsewhere: the dictionary named it, the choice now teaches it. A line that was not there
     * before — another member recorded it meanwhile — cannot be said to have changed: the entry is refused.
     *
     * @return array{line: Transaction, nature: TransactionNature, others: array{0: int, 1: int, 2: int}} the line recorded, how it counts, and what became of the other lines of its label, as Choice::make() counts them
     */
    private function record(Account $account, int $cents, string $on, string $label, ?Category $category): array
    {
        return DB::transaction(function () use ($account, $cents, $on, $label, $category) {
            if ($category !== null) {
                // What the choice may write is held before anything is written, the line included, in the order
                // everybody follows (AD-034): the lines of the label, then their accounts and the one of the entry.
                Categorizer::hold([LabelKey::of($label)], [], [$account->id]);
            }
            $line = new Transaction(['amount_cents' => $cents, 'booked_on' => $on, 'label' => $label]);
            $line->account_id = $account->id;
            $line->save();
            $others = $category === null ? Choice::NONE : Choice::make([$line], $category)['others'];
            $line = Transaction::query()->withNature()->with('category.parent')->findOrFail($line->id);

            return ['line' => $line, 'nature' => $line->nature(), 'others' => $others];
        });
    }

    /**
     * What the open entry form says of the category chosen in it: what it would do to the other lines, and
     * for which entry that was counted — or nothing while the entry cannot be recorded as it stands: no
     * account, no amount, no label.
     *
     * Counted once for an entry, not at each answer of the page: ticking a line or typing in the search leaves
     * what was said as it is. Should the lines change meanwhile, add() says it before anything is written.
     */
    private function announce(): void
    {
        [$said, $for] = [$this->announced, $this->announcedFor];
        $this->announced = null;
        $this->announcedFor = null;
        [$type, $on, $label] = [$this->typed('type'), $this->typed('on'), trim($this->typed('label'))];
        if ($this->entering !== '1' || ! in_array($type, ['expense', 'income'], true) || ! Str::isUuid($this->typed('category')) || ! Str::isUuid($this->typed('account'))
            || $label === '' || mb_strlen($this->typed('label')) > 255 || ! RegisterFilter::isDate($on) || Transaction::isFutureDay($on)) {
            return;
        }
        $account = Account::query()->active()->find($this->typed('account'));
        $category = Category::query()->inService()->with('parent')->find($this->typed('category'));
        try {
            $amount = Money::parse($this->typed('amount'));
        } catch (InvalidArgumentException) {
            return;
        }
        if ($account === null || $category === null || $amount < 0 || Gate::denies('update', $account)) {
            return;
        }

        $cents = $type === 'income' ? $amount : -$amount;
        $this->announcedFor = $this->countedFor($account, $cents, $label, $category);
        $this->announced = match (true) {
            // add() has just refused this entry, and found what it does: said now, without counting it again.
            $this->found !== null && $this->found[1] === $this->announcedFor => $this->found[0],
            $said !== null && $for === $this->announcedFor => $said,
            // The entry is recorded as record() does it, the lines that changed are counted, and everything is undone.
            default => Choice::trying(fn () => $this->record($account, $cents, $on, $label, $category)['others']),
        };
    }

    /**
     * What the other lines were counted for: the account, the way the money goes, the label and the category of
     * an entry. A choice teaches the lines of its own direction only, and a nil amount teaches nothing (R-18).
     */
    private function countedFor(Account $account, int $cents, string $label, Category $category): string
    {
        return hash('sha256', $account->id.'|'.($cents <=> 0).'|'.$category->id.'|'.$label);
    }

    /**
     * The categories a line may take: those in service that everyone who sees its account sees (R-17) — on a
     * joint account, the common ones only.
     *
     * @return Collection<int, Category>
     */
    private function usableOn(Transaction $line): Collection
    {
        return Category::query()->inService()->with('parent')->get()
            ->filter(fn (Category $category) => $category->isCommon() || ! $line->account->isJoint())
            ->sortBy(fn (Category $category) => mb_strtolower($category->path()))->values();
    }

    /** What is typed in the chooser of this line, as text: anything else the browser sends reads as nothing. */
    private function typedFor(Transaction $line): string
    {
        $typed = $this->categorySearch[$line->id] ?? '';

        return is_string($typed) && mb_check_encoding($typed, 'UTF-8') ? mb_substr(trim($typed), 0, 80) : '';
    }

    /**
     * The category the chooser of a line puts forward — the one « Entrée » validates, and of which the chooser
     * tells what choosing it does: the one a choice told first named, else the first found for what is typed.
     * None while nothing is typed; « rules » to give the choice back to the rules.
     */
    private function putForward(Transaction $line): Category|string|null
    {
        if ($this->categoryPicked === 'rules') {
            return 'rules';
        }
        $usable = $this->usableOn($line);
        if ($this->categoryPicked !== '') {
            return $usable->firstWhere('id', $this->categoryPicked);
        }
        $typed = $this->typedFor($line);

        return $typed === '' ? null : Category::matching($usable, $typed, $line->amount_cents)->first();
    }

    /**
     * The category chosen for the ticked lines, those of them that may take it, and how many may not. No lines
     * while no category is chosen — nor, when the page is only drawn, for one that cannot be chosen.
     *
     * @return array{0: ?Category, 1: ?Collection<int, Transaction>, 2: int}
     */
    private function tickedFor(bool $orNone = false): array
    {
        if ($this->bulkCategory === '' || ($orNone && $this->bulkCategory !== 'rules' && (! Str::isUuid($this->bulkCategory) || Category::query()->inService()->whereKey($this->bulkCategory)->doesntExist()))) {
            return [null, null, 0];
        }
        $category = $this->chosen($this->bulkCategory === 'rules' ? '' : $this->bulkCategory);
        [$taking, $left] = $this->ticked()->partition(fn (Transaction $line) => $line->mayTake($category));

        return [$category, $taking->values(), $left->count()];
    }

    /**
     * The lines matching the filters, as App\Finance\RegisterFilter defines them — for this page and
     * for the export of its lines alike. A bound that is no amount is left out, and said.
     *
     * @return Builder<Transaction>
     */
    private function filtered(): Builder
    {
        $filter = RegisterFilter::from($this->only(self::FILTERS));
        $query = $filter->query();
        foreach ($filter->unreadable as $bound) {
            $this->addError($bound, 'Montant invalide.');
        }
        if ($this->changed === '1') {
            // The lines the last choice of a category changed, as the session of the reader keeps them: read like any line, through the visibility filter.
            $query->whereKey(array_filter(Arr::wrap(session('register.changed')), fn (mixed $id) => is_string($id) && Str::isUuid($id)));
        }

        return $query;
    }

    /** Clears what the previous action left on screen. */
    private function begin(): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        $this->changedCount = 0;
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
}
