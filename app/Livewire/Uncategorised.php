<?php

namespace App\Livewire;

use App\Categories\Categorizer;
use App\Categories\Choice;
use App\Enums\CategorySource;
use App\Finance\RegisterFilter;
use App\Livewire\Concerns\TellsChoices;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection as Items;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;
use stdClass;

/**
 * The lines to categorise, label by label (DESIGN.md §4.2; docs/FINANCE.md R-17, R-18; AD-034): the lines without
 * a category that the signed-in user sees — those the register lists under « À catégoriser », and no other —,
 * grouped by label key and by the way the money goes, the largest group first. Money in and money out are never
 * in one group: a choice teaches the lines of its own direction only (R-18).
 *
 * A group says how many lines it holds, what they add up to, when and on which accounts — figures of the lines
 * the reader sees, and of nothing else. Its lines take a category together: each becomes a choice made by hand,
 * and the other lines of the label follow as the rules have it. What that does is told before it is validated —
 * how the lines count under a category of the other kind than their amount included (R-19) —, and nothing else
 * is done (TellsChoices).
 *
 * A category is put forward for a group in one case only: the reader already made that choice for the label on
 * a private account of theirs, where the rules do not let it reach a joint account. It is what the rules give
 * such a line on that private account (Categorizer::forLines()) — nothing is worked out anew —, it is shown to
 * that reader alone, and it is applied by nothing but the button of the group.
 */
#[Layout('components.layout')]
#[Title('Opérations à catégoriser')]
class Uncategorised extends Component
{
    use TellsChoices, WithPagination;

    private const PER_PAGE = 20;

    /** @var array<array-key, mixed> the category chosen for each group, by the name of the group (named()), as the browser sends them: '' for none */
    public array $picked = [];

    public ?string $notice = null;

    /** How many lines the choice just made changed: the page links to them. */
    public int $changedCount = 0;

    /**
     * The lines of a group take the category chosen for it, each as a choice made by hand — those that may take
     * it; the others are counted and left alone. Made when the page has told what it does.
     */
    public function classify(mixed $key, mixed $direction): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        $this->changedCount = 0;
        abort_unless(is_string($key) && $key !== '' && mb_check_encoding($key, 'UTF-8') && in_array($direction, [-1, 0, 1], true), 404);
        $group = self::named($key, $direction);
        $field = 'group.'.$group;

        // Nothing of that label is to be classified any more — somebody did it meanwhile — or never was for this
        // reader: said in the same words, of a group the page no longer lists.
        $lines = $this->lines($key, $direction);
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['queue' => 'Ces opérations ne sont plus à catégoriser : rien n’a été enregistré.']);
        }
        $category = $this->pickedFor($group);
        if ($category === null) {
            throw ValidationException::withMessages([$field => 'Choisissez la catégorie à donner à ces opérations.']);
        }
        [$taking, $left] = self::taking($lines, $category);
        if ($taking->isEmpty()) {
            throw ValidationException::withMessages([$field => 'Aucune opération de ce groupe ne peut prendre cette catégorie.']);
        }
        $taking->each(fn (Transaction $line) => Gate::authorize('update', $line->account));
        $done = $this->choose('group:'.$group, $field, $taking, $category, toldFirst: true, unclassified: true);

        unset($this->picked[$group]);
        $this->notice = self::classifying($done['chosen'], $category, done: true).rtrim(' '.Choice::said($done['others'], done: true))
            .rtrim(' '.Choice::counted($done['crossing'], $done['alike'])).self::left($left);
        $this->changedCount = count($done['changed']);
    }

    public function render(): View
    {
        $groups = $this->groups()->paginate(self::PER_PAGE);
        if ($groups->isEmpty() && $groups->currentPage() > 1) {
            // The page asked for no longer exists: its last group was classified.
            $this->resetPage();
            $groups = $this->groups()->paginate(self::PER_PAGE);
        }
        $categories = Category::query()->inService()->with('parent')->get()->sortBy(fn (Category $category) => mb_strtolower($category->path()))->values();
        $accounts = Account::query()->get()->keyBy('id');

        // On which accounts the lines of each group are.
        $on = [];
        foreach ($groups->isEmpty() ? [] : $this->uncategorised()->whereIn('transactions.label_key', $groups->pluck('key')->unique()->all())->toBase()
            ->select(DB::raw('distinct transactions.label_key as key, sign(transactions.amount_cents)::int as direction, transactions.account_id'))->get() as $where) {
            $on[self::named($where->key, $where->direction)][] = $accounts[$where->account_id];
        }

        // What the reader already chose for these labels on a private account of theirs, where that choice does not
        // reach a joint account (R-18): put forward once, for a group the reader has not chosen anything for.
        $proposed = $this->proposals($groups->getCollection(), $categories);
        $shown = [];
        $listed = [];
        foreach ($groups as $found) {
            $name = self::named($found->key, $found->direction);
            if (isset($proposed[$name]) && ! array_key_exists($name, $this->picked)) {
                $this->picked[$name] = $proposed[$name]->id;
            }
            $category = $this->pickedFor($name);
            [$taking, $left] = $category === null ? [null, 0] : self::taking($this->lines($found->key, $found->direction), $category);
            if ($taking !== null && $taking->isNotEmpty()) {
                $shown['group:'.$name] = [$taking, $category];
            }
            $listed[] = [
                'name' => $name, 'key' => $found->key, 'direction' => $found->direction, 'lines' => $found->lines, 'cents' => $found->cents,
                'from' => CarbonImmutable::parse($found->first_on), 'to' => CarbonImmutable::parse($found->last_on),
                'accounts' => collect($on[$name] ?? [])->sortBy('name')->values(),
                'proposed' => $proposed[$name] ?? null, 'category' => $category, 'taking' => $taking?->count(), 'left' => $left,
            ];
        }
        $this->tellChoices($shown);
        // Only what this page shows is kept of what was chosen: a group that is gone leaves nothing behind — but
        // what was refused of it, which is then said at the top of the page.
        $this->picked = array_intersect_key($this->picked, array_flip(array_column($listed, 'name')));
        foreach ($this->getErrorBag()->keys() as $field) {
            if (str_starts_with($field, 'group.') && ! in_array(substr($field, 6), array_column($listed, 'name'), true)) {
                $this->addError('queue', $this->getErrorBag()->first($field));
            }
        }

        return view('livewire.uncategorised', [
            'groups' => $groups,
            'listed' => array_map(function (array $group) {
                $does = $this->told['group:'.$group['name']]['does'] ?? null;

                return $group + [
                    'told' => $does === null ? null
                        : self::classifying($does[0], $group['category']).' '.(Choice::said($does[1], done: false) ?: 'Aucune autre opération ne changera.').self::left($group['left']),
                    // How the lines of the group count under a category of the other kind than their amount (R-19).
                    'counted' => $this->countedAt('group:'.$group['name']),
                ];
            }, $listed),
            'categories' => $categories,
            'total' => $this->uncategorised()->count(),
            'unnamed' => $this->uncategorised(named: false)->count(),
        ]);
    }

    /** What is said of the lines of a group that the category chosen cannot be given to (R-17): they are left as they are. */
    private static function left(int $left): string
    {
        return $left > 0 ? " {$left} opération(s) du groupe laissée(s) telle(s) quelle(s) : cette catégorie n’y est pas utilisable." : '';
    }

    /** The name of a group in the state of the page and in its fields: its label key and its direction, digested. */
    private static function named(string $key, int $direction): string
    {
        return 'g'.substr(hash('sha256', $direction.'|'.$key), 0, 20);
    }

    /**
     * The lines without a category that the reader sees, as the register lists them under « À catégoriser » —
     * those of a label key that groups them, or (named: false) those whose label gives none.
     *
     * @return Builder<Transaction>
     */
    private function uncategorised(bool $named = true): Builder
    {
        return (new RegisterFilter(category: 'none'))->query()->reorder()->where('transactions.label_key', $named ? '!=' : '=', '');
    }

    /**
     * The groups: by label key and by the way the money goes — out, in, or neither for a nil amount —, the most
     * numerous first. The total of a group is the sum, in cents, of the lines of that group the reader sees.
     */
    private function groups(): QueryBuilder
    {
        return $this->uncategorised()->toBase()
            ->select(DB::raw('transactions.label_key as key, sign(transactions.amount_cents)::int as direction, count(*) as lines, sum(transactions.amount_cents)::bigint as cents,'
                .' min(transactions.booked_on) as first_on, max(transactions.booked_on) as last_on'))
            ->groupByRaw('transactions.label_key, sign(transactions.amount_cents)')
            ->orderByRaw('count(*) desc, transactions.label_key, sign(transactions.amount_cents)');
    }

    /**
     * The lines of one group, as the reader sees them now.
     *
     * @return Collection<int, Transaction>
     */
    private function lines(string $key, int $direction): Collection
    {
        return $this->uncategorised()->where('transactions.label_key', $key)->whereRaw('sign(transactions.amount_cents) = ?', [$direction])->orderBy('transactions.id')->get();
    }

    /**
     * Those of these lines that may take a category — it is usable on their account (R-17) —, and how many may not.
     *
     * @param  Collection<int, Transaction>  $lines
     * @return array{0: Collection<int, Transaction>, 1: int}
     */
    private static function taking(Collection $lines, Category $category): array
    {
        $usable = $lines->pluck('account')->unique('id')
            ->mapWithKeys(fn (Account $account) => [$account->id => Category::query()->inService()->usableOn($account)->whereKey($category->id)->exists()]);
        [$taking, $left] = $lines->partition(fn (Transaction $line) => $usable[$line->account_id]);

        return [$taking->values(), $left->count()];
    }

    /** The category chosen for a group: one in service that the reader sees, or none. */
    private function pickedFor(string $group): ?Category
    {
        $chosen = $this->picked[$group] ?? '';

        return is_string($chosen) && Str::isUuid($chosen) ? Category::query()->inService()->with('parent')->find($chosen) : null;
    }

    /**
     * For each group that has lines on a joint account: the category the rules give a line of that label going
     * that way on a private account of the reader, when they learnt it from choices made by hand (R-18), the
     * reader made that choice on a private account of theirs, and it can be given on a joint account. Read from
     * the choices the reader sees; nothing of anybody else's.
     *
     * @param  Items<int, stdClass>  $groups  rows of the database
     * @param  Items<int, Category>  $categories
     * @return array<string, Category> by name of group
     */
    private function proposals(Items $groups, Items $categories): array
    {
        $private = Account::query()->whereNull('household_id')->where('owner_id', auth()->id())->orderBy('id')->first();
        $asked = $groups->filter(fn (object $group) => $group->direction !== 0)->values();
        if ($private === null || $asked->isEmpty()) {
            return [];
        }
        $jointHere = $this->uncategorised()->whereIn('transactions.label_key', $asked->pluck('key')->unique()->all())
            ->whereIn('transactions.account_id', Account::query()->whereNotNull('household_id')->select('id'))->toBase()
            ->select(DB::raw('distinct transactions.label_key as key, sign(transactions.amount_cents)::int as direction'))->get()
            ->mapWithKeys(fn (object $group) => [self::named($group->key, $group->direction) => true]);
        $learnt = Categorizer::forLines($private, $asked->map(fn (object $group) => [$group->key, $group->direction])->all());
        // What the reader chose by hand on a private account of theirs for these labels. A choice made on a joint
        // account teaches the private accounts too: a category learnt from one is not put forward as the reader's.
        $chosenPrivately = Transaction::query()->where('transactions.category_source', CategorySource::Manual)
            ->whereIn('transactions.label_key', $asked->pluck('key')->unique()->all())
            ->whereIn('transactions.account_id', Account::query()->whereNull('household_id')->where('owner_id', auth()->id())->select('id'))->toBase()
            ->select(DB::raw('distinct transactions.label_key as key, sign(transactions.amount_cents)::int as direction, transactions.category_id'))->get()
            ->mapWithKeys(fn (object $choice) => [self::named($choice->key, $choice->direction).'|'.$choice->category_id => true]);

        $proposed = [];
        foreach ($asked as $at => $group) {
            $name = self::named($group->key, $group->direction);
            [$id, $source] = $learnt[$at];
            $category = $source === CategorySource::Learned ? $categories->firstWhere('id', $id) : null;
            if ($category !== null && $category->isCommon() && $jointHere->has($name) && $chosenPrivately->has($name.'|'.$category->id)) {
                $proposed[$name] = $category;
            }
        }

        return $proposed;
    }
}
