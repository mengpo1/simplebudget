<?php

namespace App\Finance;

use App\Enums\CategoryKind;
use App\Enums\TransactionKind;
use App\Households\Sharing;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The filters and the sort of the register, defined once: the page (App\Livewire\Transactions) and
 * the export of its lines (App\Exports\RegisterExport) read the register through this one query —
 * same conditions, same order (docs/FINANCE.md R-10 to R-13).
 *
 * Every condition bears on lines the reader may see: a filter naming an account, an amount or a
 * text of someone else simply matches nothing. A filter that cannot be read is left out, or matches
 * nothing, as the page always did; nothing here raises an error.
 */
final class RegisterFilter
{
    /** The name each filter has in the address of the register, by the name it has here. */
    public const ADDRESS = [
        'account' => 'compte', 'from' => 'du', 'to' => 'au', 'min' => 'min', 'max' => 'max', 'type' => 'type',
        'category' => 'categorie', 'fixed' => 'fixe', 'exceptional' => 'exceptionnelle', 'future' => 'futur',
        'sharing' => 'repartition', 'label' => 'libelle', 'search' => 'q', 'sort' => 'tri', 'direction' => 'sens',
    ];

    /** The types that list what a total is made of: lines that count, hence none dated after today. */
    private const COUNTED_TYPES = ['expense', 'income', 'funds_in', 'funds_out', 'adjustment'];

    /** @var list<string> the bounds — min, max — whose amount the last query() could not read: left out, for the page to say */
    public array $unreadable = [];

    /**
     * What the last query() kept of the filters, by name: dates and bounds it could read, choices it
     * knows, and — of the accounts named — the identifiers of those the reader sees. The export says
     * it of its file; an identifier nobody checked is never repeated.
     *
     * @var array<string, mixed>
     */
    public array $applied = [];

    /**
     * @param  string  $account  one account, or several separated by commas (the perimeter of a synthesis)
     * @param  string  $type  '', expense, income, transfer, funds_in, funds_out, adjustment or deleted
     * @param  string  $category  '', none (uncategorised), or the identifier of a category (with its sub-categories) or of a sub-category
     * @param  string  $sharing  '', none for the common expenses that are not split, or corrected for those split by hand (AD-024)
     * @param  string  $label  the lines of one label key
     * @param  string  $sort  date, amount or label
     */
    public function __construct(
        private readonly string $account = '',
        private readonly string $from = '',
        private readonly string $to = '',
        private readonly string $min = '',
        private readonly string $max = '',
        private readonly string $type = '',
        private readonly string $category = '',
        private readonly string $fixed = '',
        private readonly string $exceptional = '',
        private readonly string $future = '',
        private readonly string $sharing = '',
        private readonly string $label = '',
        private readonly string $search = '',
        private readonly string $sort = 'date',
        private readonly string $direction = 'desc',
    ) {}

    /**
     * The filters given by name. Anything that is not text in valid UTF-8 is no filter: it cannot match anything.
     *
     * @param  array<array-key, mixed>  $filters
     */
    public static function from(array $filters): self
    {
        $text = fn (string $name, string $default = ''): string => is_string($value = $filters[$name] ?? null) && mb_check_encoding($value, 'UTF-8') ? $value : $default;

        return new self(
            $text('account'), $text('from'), $text('to'), $text('min'), $text('max'), $text('type'), $text('category'), $text('fixed'),
            $text('exceptional'), $text('future'), $text('sharing'), $text('label'), $text('search'), $text('sort', 'date'), $text('direction', 'desc'),
        );
    }

    /**
     * The filters given under the names they have in the address of the register (compte, du, au…).
     *
     * @param  array<array-key, mixed>  $input
     */
    public static function fromAddress(array $input): self
    {
        $filters = [];
        foreach (self::ADDRESS as $name => $as) {
            $filters[$name] = $input[$as] ?? null;
        }

        return self::from($filters);
    }

    /**
     * The lines matching the filters, in the order asked for.
     *
     * @return Builder<Transaction>
     */
    public function query(): Builder
    {
        $this->unreadable = [];
        $this->applied = [];
        $query = ($this->type === 'deleted' ? Transaction::onlyTrashed() : Transaction::query())->withNature()->with(['account', 'category.parent']);

        $perimeter = null;
        if ($this->account !== '') {
            // One account, or several separated by commas (the perimeter of a synthesis).
            $ids = explode(',', $this->account);
            $wellFormed = collect($ids)->every(fn (string $id) => Str::isUuid($id));
            $wellFormed ? $query->whereIn('transactions.account_id', $ids) : $query->whereRaw('1 = 0');
            $perimeter = Account::query()->whereKey(array_filter($ids, Str::isUuid(...)))->get();
            $this->applied['account'] = $wellFormed ? $perimeter->map(fn (Account $account) => $account->id)->sort()->values()->all() : [];
        }
        if (self::isDate($this->from)) {
            $query->where('booked_on', '>=', $this->from);
            $this->applied['from'] = $this->from;
        }
        if (self::isDate($this->to)) {
            $query->where('booked_on', '<=', $this->to);
            $this->applied['to'] = $this->to;
        }
        foreach ([['min', $this->min, '>='], ['max', $this->max, '<=']] as [$bound, $text, $operator]) {
            if (trim($text) !== '') {
                try {
                    $cents = abs(Money::parse($text));
                    $query->whereRaw("abs(amount_cents) {$operator} ?", [$cents]);
                    $this->applied[$bound.'_cents'] = $cents;
                } catch (InvalidArgumentException) {
                    $this->unreadable[] = $bound;
                }
            }
        }
        if ($this->category === 'none') {
            // What the reader sees as uncategorised among the lines that may have a category.
            $query->ordinary()->where(fn (Builder $line) => $line
                ->whereNull('transactions.category_id')->orWhereNotIn('transactions.category_id', Category::query()->select('id')));
            $this->applied['category'] = 'none';
        } elseif ($this->category !== '') {
            // Like the totals: the line of a confirmed transfer has no category that counts (R-17).
            Str::isUuid($this->category)
                ? $query->ordinary()->whereIn('transactions.category_id', Category::query()->where(fn (Builder $set) => $set->whereKey($this->category)->orWhere('parent_id', $this->category))->select('id'))
                : $query->whereRaw('1 = 0');
            // Well formed, no more: whoever repeats it checks first that the reader sees that category.
            $this->applied['category'] = Str::isUuid($this->category) ? $this->category : null;
        }
        if ($this->fixed === '1') {
            // What the indicator counts: a mark only holds while its line is an expense (R-20).
            $query->whereRaw(Transaction::fixedSql())->countedAs(CategoryKind::Expense);
            $this->applied['fixed'] = true;
        }
        if ($this->exceptional === '1') {
            $query->where('transactions.exceptional', true)->countedAs(CategoryKind::Expense);
            $this->applied['exceptional'] = true;
        }
        if ($this->future === '1') {
            $query->futureDated();
            $this->applied['future'] = true;
        }
        // Among the lines that are split at all — the expenses that count on the joint accounts of the household of
        // the reader: those that no key covers, or those a person split by hand (AD-024). Anything else lists nothing.
        match ($this->sharing) {
            '' => null,
            'none' => Sharing::unassigned($query),
            'corrected' => Sharing::corrected($query),
            default => $query->whereRaw('1 = 0'),
        };
        if ($this->sharing !== '') {
            $this->applied['sharing'] = in_array($this->sharing, ['none', 'corrected'], true) ? $this->sharing : null;
        }
        // A filter that lists what a figure is made of lists lines that count: none dated after today,
        // so that every figure leads to exactly its lines (AD-022). Asked with the filter above, nothing matches.
        if (in_array($this->type, self::COUNTED_TYPES, true) || $this->category !== '' || $this->fixed === '1' || $this->exceptional === '1') {
            $query->effective();
        }
        if ($this->label !== '') {
            $query->where('transactions.label_key', $this->label);
            $this->applied['label'] = $this->label;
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
        if ($this->type === 'deleted' || $this->type === 'transfer' || in_array($this->type, self::COUNTED_TYPES, true)) {
            $this->applied['type'] = $this->type;
        }
        if (trim($this->search) !== '') {
            // One field finds a line by its label or by its amount: a text that reads as an amount also
            // matches the lines of exactly that amount, whichever way the money goes.
            // An amount copied from the screen comes with its « € ».
            try {
                $cents = abs(Money::parse((string) preg_replace('/\s*€$/u', '', trim($this->search))));
            } catch (InvalidArgumentException) {
                $cents = null;
            }
            $query->where(fn (Builder $line) => $line
                ->where('label', 'ilike', '%'.addcslashes(trim($this->search), '%_\\').'%')
                ->when($cents !== null, fn (Builder $line) => $line->orWhereRaw('abs(amount_cents) = ?', [$cents])));
            $this->applied['search'] = trim($this->search);
        }

        return $this->sorted($query);
    }

    /**
     * The lines a person ticked, among those the reader sees and in the order asked for — whatever
     * the filters: like every action on ticked lines. An identifier that is malformed, unknown or
     * out of reach names nothing, without a word.
     *
     * @param  array<array-key, mixed>  $ids
     * @return Builder<Transaction>
     */
    public function ticked(array $ids): Builder
    {
        $this->unreadable = [];
        $this->applied = [];

        return $this->sorted(Transaction::query()->withNature()->with(['account', 'category.parent'])
            ->whereKey(array_values(array_unique(array_filter($ids, fn (mixed $id) => is_string($id) && Str::isUuid($id))))));
    }

    /**
     * @param  Builder<Transaction>  $query
     * @return Builder<Transaction>
     */
    private function sorted(Builder $query): Builder
    {
        $direction = $this->direction === 'asc' ? 'asc' : 'desc';
        match ($this->sort) {
            'amount' => $query->orderBy('amount_cents', $direction),
            'label' => $query->orderBy('label', $direction),
            default => $query->orderBy('booked_on', $direction),
        };
        $this->applied['sort'] = in_array($this->sort, ['amount', 'label'], true) ? $this->sort : 'date';
        $this->applied['direction'] = $direction;

        // Identifiers are random: the creation time breaks ties, so that pages are stable.
        return $query->orderBy('transactions.created_at', $direction)->orderBy('transactions.id');
    }

    /** Whether a text is a calendar day as the address of the register writes it. */
    public static function isDate(string $text): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1 && checkdate((int) substr($text, 5, 2), (int) substr($text, 8, 2), (int) substr($text, 0, 4));
    }
}
