<?php

namespace App\Models;

use App\Categories\Categorizer;
use App\Categories\LabelKey;
use App\Enums\CategoryKind;
use App\Enums\CategorySource;
use App\Enums\TransactionChange;
use App\Enums\TransactionKind;
use App\Enums\TransactionNature;
use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Recurring\Detector;
use Carbon\CarbonImmutable;
use Database\Factories\TransactionFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One line of a bank account: a signed amount in integer cents (positive = money in).
 *
 * Removing a line hides it and takes it out of every balance and total; it can be restored, and
 * is never erased. Each creation, change, removal and restoration leaves a version (AD-011).
 *
 * The register holds what happened, never what is planned (AD-022). No line is written on a day
 * after today, and no line is moved to one. A line dated after today that is already there stays,
 * can be corrected and removed, and counts nowhere before its day: effective() is the one rule
 * every balance, total and analysis reads the register through. On its day it counts, with no
 * write at all.
 *
 * @property string $id
 * @property string $account_id
 * @property string|null $transfer_id
 * @property TransactionKind $kind
 * @property int $amount_cents
 * @property CarbonImmutable $booked_on
 * @property string $label
 * @property string $label_key
 * @property string|null $category_id
 * @property CategorySource|null $category_source
 * @property bool|null $fixed_charge said by a person to be a fixed charge (true) or not to be one (false); null when nobody said: the line then follows the recurring expense that holds it (R-23)
 * @property bool $exceptional said by a person not to be an ordinary expense (R-25)
 */
#[Fillable(['amount_cents', 'booked_on', 'label'])]
#[Hidden(['transfer_id'])]
#[ScopedBy(VisibleToCurrentUser::class)]
class Transaction extends Model
{
    /** @use HasFactory<TransactionFactory> */
    use HasFactory, IdentifiedByUuid;

    use SoftDeletes {
        restore as private restoreSoftDeleted;
    }

    /** Said on every path that would write a line on a day after today (AD-022). */
    public const NOT_AFTER_TODAY = 'La date d’une opération ne peut pas être postérieure à aujourd’hui : SimpleBudget suit les opérations réelles, pas les prévisions.';

    /** What a choice answers when one of its lines was removed while it waited for its turn. */
    public const GONE = 'L’une de ces opérations n’existe plus : rien n’a été modifié.';

    /** @var array<string, mixed> */
    protected $attributes = ['kind' => TransactionKind::Ordinary->value, 'exceptional' => false];

    /**
     * A line of a confirmed transfer keeps its amount and its account, and cannot be removed:
     * otherwise the two lines would stop cancelling each other without any trace. Only the author
     * of the transfer can undo it first. A hypothesis locks nothing: the change drops it.
     * The link itself is never written through this model, at creation or later: Transfer alone
     * writes it, with direct queries.
     */
    protected static function booted(): void
    {
        // A day after today is refused when a line is created and when its day changes (AD-022).
        // A line that already has such a day keeps it while everything else of it is corrected;
        // its day only moves to today or before.
        static::saving(function (Transaction $line) {
            if ((! $line->exists || $line->isDirty('booked_on')) && $line->isFutureDated()) {
                throw new DomainException(self::NOT_AFTER_TODAY);
            }
        });

        static::creating(function (Transaction $line) {
            if ($line->transfer_id !== null) {
                throw new DomainException('Le lien entre une ligne et un virement ne se modifie que par le virement.');
            }
            $line->arriveOn(null);
            // The key of the label it starts with, kept whatever the label becomes; and, for an
            // ordinary line nobody categorised, the category the rules give it (R-18).
            $line->label_key = LabelKey::of((string) $line->label);
            if ($line->kind === TransactionKind::Ordinary && $line->category_id === null) {
                $account = Account::withoutGlobalScope(VisibleToCurrentUser::class)->findOrFail($line->account_id);
                [$line->category_id, $line->category_source] = Categorizer::forLines($account, [[$line->label_key, (int) $line->amount_cents]])[0];
            }
        });

        static::updating(function (Transaction $line) {
            if ($line->isDirty('transfer_id')) {
                throw new DomainException('Le lien entre une ligne et un virement ne se modifie que par le virement.');
            }
            if ($line->isDirty('kind')) {
                throw new DomainException('Une opération ordinaire ne devient pas un ajustement, ni l’inverse.');
            }
            if ($line->kind === TransactionKind::Adjustment && $line->isDirty(['amount_cents', 'account_id', 'booked_on', 'label'])) {
                // Its amount is the gap of one day, and its label holds the observed balance and the reason.
                throw new DomainException('Un ajustement ne se modifie pas : supprimez-le et refaites le rapprochement.');
            }
            if ($line->kind === TransactionKind::Adjustment && $line->isDirty(['category_id', 'fixed_charge', 'exceptional'])) {
                throw new DomainException('Un ajustement n’a ni catégorie ni caractère de charge fixe ou de dépense exceptionnelle.');
            }
            if ($line->isDirty('account_id')) {
                $line->arriveOn($line->getOriginal('account_id'));
            }
            if ($line->isDirty(['amount_cents', 'account_id'])) {
                $line->leaveHypothesisOrFail();
            }
            // A refund set against medical expenses keeps at least what is set against them, and its sign,
            // until those relations are undone (Reimbursement). Read once the line is locked, just above: a
            // relation being written waits, then counts. An expense, on its side, is never held by its refunds.
            if ($line->isDirty('amount_cents')) {
                Reimbursement::holdRefund($line);
            }
        });

        static::deleting(fn (Transaction $line) => $line->leaveHypothesisOrFail());

        // The history of the line, written in the same database transaction as the change itself.
        static::created(fn (Transaction $line) => $line->recordVersion(TransactionChange::Created));
        static::updated(function (Transaction $line) {
            if ($line->wasChanged(['account_id', 'amount_cents', 'booked_on', 'label', 'category_id', 'category_source', 'fixed_charge', 'exceptional'])) {
                $line->recordVersion(TransactionChange::Updated);
            }
        });
        static::deleted(fn (Transaction $line) => $line->recordVersion(TransactionChange::Deleted));
        static::restored(fn (Transaction $line) => $line->recordVersion(TransactionChange::Restored));

        // Whatever changes the register of an account asks for its recurring expenses and alerts to be worked out again (R-27).
        static::saved(fn (Transaction $line) => Detector::due([$line->account_id, $line->getOriginal('account_id')]));
        static::deleted(fn (Transaction $line) => Detector::due([$line->account_id]));
        static::restored(fn (Transaction $line) => Detector::due([$line->account_id]));
    }

    /**
     * Saving and deleting run in a database transaction: the guard reads the link under a lock
     * that lasts until the write, a dropped hypothesis comes back if the write fails, and a line
     * never changes without its version.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        return DB::transaction(fn () => parent::save($options));
    }

    public function delete(): ?bool
    {
        return DB::transaction(fn () => parent::delete());
    }

    /**
     * A line removed with its transfer does not come back alone: the transfer comes back whole,
     * by its author (Transfer::restoreRemoved()), or not at all. The refusal is the same for
     * everybody and says nothing about the other line.
     */
    public function restore(): bool
    {
        return DB::transaction(function () {
            $transferId = self::withoutGlobalScope(VisibleToCurrentUser::class)->withTrashed()->whereKey($this->id)->lockForUpdate()->value('transfer_id');
            if ($transferId !== null && Transfer::isRemoved($transferId)) {
                throw new DomainException('Cette ligne a été supprimée avec son virement : seule la personne qui a déclaré le virement peut le restaurer, en entier.');
            }

            return (bool) $this->restoreSoftDeleted();
        });
    }

    /**
     * Writes many new ordinary lines of one account at once, each with its first version: exactly
     * what save() writes line by line, for an import that may hold thousands of them (one database
     * transaction, a few statements). None of these lines belongs to a transfer.
     *
     * @param  list<array{amount_cents: int, booked_on: string, label: string}>  $lines
     * @return list<string> their identifiers, in the same order
     */
    public static function recordMany(Account $account, array $lines): array
    {
        return DB::transaction(function () use ($account, $lines) {
            // The same refusal as arriveOn(), read under lock: the account must still take new lines.
            $destination = Account::withoutGlobalScope(VisibleToCurrentUser::class)->whereKey($account->id)->lockForUpdate()->first();
            if ($destination === null || $destination->isArchived()) {
                throw new DomainException('Un compte archivé ou inconnu ne reçoit pas de nouvelle opération.');
            }
            // The same refusal as save(), which is not called here: no line after today (AD-022).
            if ($lines !== [] && self::isFutureDay(max(array_column($lines, 'booked_on')))) {
                throw new DomainException(self::NOT_AFTER_TODAY);
            }
            $author = Auth::user();
            $now = CarbonImmutable::now();
            $ids = [];

            foreach (array_chunk($lines, 500) as $chunk) {
                $keys = array_map(fn (array $line) => LabelKey::of($line['label']), $chunk);
                $categories = Categorizer::forLines($destination, array_map(fn (array $line, string $key) => [$key, $line['amount_cents']], $chunk, $keys));
                $rows = $versions = [];
                foreach ($chunk as $at => $line) {
                    $ids[] = $id = (new self)->newUniqueId();
                    $state = [
                        'account_id' => $destination->id, 'amount_cents' => $line['amount_cents'], 'booked_on' => $line['booked_on'], 'label' => $line['label'],
                        'category_id' => $categories[$at][0], 'category_source' => $categories[$at][1]?->value,
                    ];
                    $rows[] = ['id' => $id, 'kind' => TransactionKind::Ordinary->value, 'label_key' => $keys[$at], 'created_at' => $now, 'updated_at' => $now] + $state;
                    $versions[] = ['transaction_id' => $id, 'user_id' => $author instanceof User ? $author->id : null, 'action' => TransactionChange::Created->value, 'created_at' => $now] + $state;
                }
                DB::table('transactions')->insert($rows);
                DB::table('transaction_versions')->insert($versions);
            }
            Detector::due([$destination->id]);

            return $ids;
        });
    }

    /**
     * Removes many lines at once, each with its version: exactly what delete() does line by line.
     * A hypothesis that held one of them is dropped; a line of a confirmed transfer refuses the
     * whole removal, like delete().
     *
     * @param  list<string>  $ids  lines the current user sees
     */
    public static function removeMany(array $ids): void
    {
        DB::transaction(function () use ($ids) {
            $author = Auth::user();
            $now = CarbonImmutable::now();

            foreach (array_chunk($ids, 500) as $chunk) {
                $lines = self::query()->whereKey($chunk)->orderBy('id')->lockForUpdate()->get();
                if (! Transfer::dropHypotheses($lines->pluck('transfer_id')->all())) {
                    throw new DomainException('Cette ligne fait partie d’un virement confirmé : ni son montant ni son compte ne changent, et elle ne se supprime pas.');
                }
                self::query()->whereKey($lines->modelKeys())->toBase()->update(['deleted_at' => $now, 'updated_at' => $now]);
                DB::table('transaction_versions')->insert($lines->map(fn (Transaction $line) => [
                    'transaction_id' => $line->id, 'user_id' => $author instanceof User ? $author->id : null, 'action' => TransactionChange::Deleted->value,
                    'account_id' => $line->account_id, 'amount_cents' => $line->amount_cents, 'booked_on' => $line->booked_on->toDateString(),
                    'label' => $line->label, 'created_at' => $now,
                ] + $line->categoryState())->all());
                Detector::due($lines->pluck('account_id')->unique()->all());
            }
        });
    }

    /**
     * Gives many lines one category at once — or none — each with its version: what changing them
     * one by one would write. The caller has checked that each line may take this category.
     *
     * @param  iterable<Transaction>  $lines
     * @return int how many lines changed
     */
    public static function categoriseMany(iterable $lines, ?string $categoryId, ?CategorySource $source): int
    {
        $changing = collect($lines)->filter(fn (Transaction $line) => $line->category_id !== $categoryId || $line->category_source !== $source)->values();
        if ($changing->isEmpty()) {
            return 0;
        }

        return DB::transaction(function () use ($changing, $categoryId, $source) {
            $author = Auth::user();
            $now = CarbonImmutable::now();
            foreach ($changing->chunk(500) as $chunk) {
                self::withoutGlobalScope(VisibleToCurrentUser::class)->whereKey($chunk->map(fn (Transaction $line) => $line->id)->all())->toBase()
                    ->update(['category_id' => $categoryId, 'category_source' => $source?->value, 'updated_at' => $now]);
                DB::table('transaction_versions')->insert($chunk->map(fn (Transaction $line) => [
                    'transaction_id' => $line->id, 'user_id' => $author instanceof User ? $author->id : null, 'action' => TransactionChange::Updated->value,
                    'account_id' => $line->account_id, 'amount_cents' => $line->amount_cents, 'booked_on' => $line->booked_on->toDateString(),
                    'label' => $line->label, 'created_at' => $now,
                    'category_id' => $categoryId, 'category_source' => $source?->value, 'fixed_charge' => $line->fixed_charge, 'exceptional' => $line->exceptional,
                ])->values()->all());
            }
            Detector::due($changing->pluck('account_id')->unique()->all());

            return $changing->count();
        });
    }

    /**
     * Whether a person may choose this category for this line — or give the choice back to the
     * rules (null): the line is an ordinary one outside any confirmed transfer, and the category is
     * in service and seen by everyone who sees the account (R-17).
     */
    public function mayTake(?Category $category): bool
    {
        return self::mayAllTake([$this], $category);
    }

    /**
     * Whether every one of these lines may take this category (mayTake()), asked once for all of them: a group of
     * thousands of lines is not asked about line by line.
     *
     * @param  iterable<Transaction>  $lines
     */
    private static function mayAllTake(iterable $lines, ?Category $category): bool
    {
        $lines = collect($lines);
        if ($lines->contains(fn (Transaction $line) => $line->kind !== TransactionKind::Ordinary)) {
            return false;
        }
        foreach ($lines->pluck('id')->chunk(5000) as $ids) {
            if (self::withoutGlobalScope(VisibleToCurrentUser::class)->whereKey($ids->all())->inConfirmedTransfer()->exists()) {
                return false;
            }
        }
        if ($category === null) {
            return true;
        }
        $accounts = Account::withoutGlobalScope(VisibleToCurrentUser::class)->findOrFail($lines->pluck('account_id')->unique()->values()->all());

        return ! $category->isArchived()
            && $accounts->every(fn (Account $account) => Category::withoutGlobalScope(VisibleToCurrentUser::class)->usableOn($account)->whereKey($category->id)->exists());
    }

    /**
     * A person chooses the category of these lines, or gives the choice back to the rules (null),
     * for all of them or none. Lines of the same labels that nobody chose by hand follow (R-18).
     *
     * @param  iterable<Transaction>  $lines
     * @return int how many other lines followed
     */
    public static function choose(iterable $lines, ?Category $category, bool $learn = true): int
    {
        $chosen = collect($lines);
        $ids = $chosen->map(fn (Transaction $line) => $line->id)->unique()->values()->all();

        return DB::transaction(function () use ($chosen, $ids, $category, $learn) {
            // Everything this choice may write is held first, in the order everybody follows (AD-034). The lines
            // are then read again: what was read before they were held may be older than what is held.
            Categorizer::hold($chosen->map(fn (Transaction $line) => (string) $line->label_key)->unique()->values()->all(), $ids);
            $lines = self::withoutGlobalScope(VisibleToCurrentUser::class)->whereKey($ids)->get();
            if ($lines->count() !== count($ids)) {
                throw new DomainException(self::GONE);
            }
            if (! self::mayAllTake($lines, $category)) {
                throw new DomainException('Cette catégorie n’est pas utilisable ici : une opération ordinaire prend une catégorie en service que voient tous ceux qui voient son compte ; un ajustement et une ligne de virement confirmé n’en ont pas.');
            }
            // Given back to the rules, a choice made by hand is taken back. A line the rules already decide has
            // nothing to take back: they work it out again with the others of its label, and take an archived
            // category from no line (R-17, R-18).
            self::categoriseMany(
                $category === null ? $lines->filter(fn (Transaction $line) => $line->category_source?->isManual() === true) : $lines,
                $category?->id, $category === null ? null : ($learn ? CategorySource::Manual : CategorySource::ManualIsolated),
            );
            if (! $learn && $category !== null) {
                return 0;
            }
            $accounts = Account::withoutGlobalScope(VisibleToCurrentUser::class)->whereKey($lines->pluck('account_id')->unique()->all())->get()->keyBy('id');

            // Label by label, where the accounts these lines are on teach.
            return $lines->groupBy('label_key')->sum(fn (Collection $sameLabel, string|int $key) => Categorizer::recompute(
                (string) $key, $sameLabel->map(fn (Transaction $line) => $accounts->get($line->account_id))->filter()->unique('id'),
                $learn ? null : $ids,
            ));
        });
    }

    /**
     * @return int how many other lines followed
     */
    public function categorise(?Category $category): int
    {
        $followed = self::choose([$this], $category);
        $this->refresh();

        return $followed;
    }

    /**
     * @return array{category_id: ?string, category_source: ?string, fixed_charge: ?bool, exceptional: bool} as a version keeps them
     */
    private function categoryState(): array
    {
        return ['category_id' => $this->category_id, 'category_source' => $this->category_source?->value, 'fixed_charge' => $this->fixed_charge, 'exceptional' => $this->exceptional];
    }

    /**
     * A line arrives on an account when it is created there or moved there. An archived account
     * takes no new line. And a line only moves between two accounts that exactly the same people
     * see: otherwise its history would tell one of them that an account they cannot see exists,
     * or the line would vanish from the other's register without a trace. To change the account
     * in such a case, the line is removed here and entered again there.
     */
    private function arriveOn(?string $previousAccountId): void
    {
        $accounts = Account::withoutGlobalScope(VisibleToCurrentUser::class)->whereKey(array_filter([$this->account_id, $previousAccountId]))->get()->keyBy('id');
        $destination = $accounts->get($this->account_id);

        if ($destination === null || $destination->isArchived()) {
            throw new DomainException('Un compte archivé ou inconnu ne reçoit pas de nouvelle opération.');
        }
        $origin = $previousAccountId === null ? $destination : $accounts->get($previousAccountId);
        if ($origin === null || ! $destination->sharesAudienceWith($origin)) {
            throw new DomainException('Une opération ne se déplace qu’entre deux comptes vus par les mêmes personnes : supprimez-la ici et saisissez-la sur l’autre compte.');
        }
    }

    /**
     * The link is read in the database, not on this instance, which may be older than the link.
     * The refusal is the same for everybody, whoever declared the transfer and whether or not its
     * other line is visible: it says nothing about that other line.
     */
    private function leaveHypothesisOrFail(): void
    {
        $transferId = self::withoutGlobalScope(VisibleToCurrentUser::class)->withTrashed()->whereKey($this->id)->lockForUpdate()->value('transfer_id');

        if ($transferId === null || Transfer::isRemoved($transferId)) {
            // A transfer being removed takes its lines with it, still tied: it may come back whole.
            return;
        }
        if (! Transfer::dropHypotheses([$transferId])) {
            throw new DomainException('Cette ligne fait partie d’un virement confirmé : ni son montant ni son compte ne changent, et elle ne se supprime pas.');
        }
        $this->transfer_id = null;
    }

    private function recordVersion(TransactionChange $action): void
    {
        $author = Auth::user();

        $version = new TransactionVersion;
        $version->transaction_id = $this->id;
        $version->user_id = $author instanceof User ? $author->id : null;
        $version->action = $action;
        $version->account_id = $this->account_id;
        $version->amount_cents = $this->amount_cents;
        $version->booked_on = $this->booked_on;
        $version->label = $this->label;
        $version->forceFill($this->categoryState());
        $version->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => TransactionKind::class,
            'amount_cents' => 'integer',
            'booked_on' => 'immutable_date',
            'category_source' => CategorySource::class,
            'fixed_charge' => 'boolean',
            'exceptional' => 'boolean',
        ];
    }

    /**
     * Its category, when the current user sees it: a category someone else kept private, or of
     * another household, reads as none (R-17).
     *
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * The transfer this line belongs to, for its author only (the record is hidden from anyone else).
     *
     * @return BelongsTo<Transfer, $this>
     */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    /**
     * The history of the line, oldest first, limited to what the current user may see.
     *
     * @return HasMany<TransactionVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(TransactionVersion::class)->with('user')->orderBy('id');
    }

    /**
     * Whether a day, as YYYY-MM-DD, is after today: the calendar day of the installation.
     */
    public static function isFutureDay(string $day): bool
    {
        return $day > CarbonImmutable::today()->toDateString();
    }

    /**
     * Whether this line is dated after today: it then counts nowhere yet (AD-022).
     */
    public function isFutureDated(): bool
    {
        return self::isFutureDay($this->booked_on->toDateString());
    }

    /**
     * The lines that count: those dated today or before (AD-022). Every balance, total, list of
     * what makes a figure and analysis goes through this one rule; a line dated after today is
     * only shown, in the register, until its day.
     *
     * @param  Builder<Transaction>  $query
     */
    public function scopeEffective(Builder $query): void
    {
        $query->where($this->qualifyColumn('booked_on'), '<=', CarbonImmutable::today()->toDateString());
    }

    /**
     * The lines dated after today: what effective() leaves out, for the register to list them.
     *
     * @param  Builder<Transaction>  $query
     */
    public function scopeFutureDated(Builder $query): void
    {
        $query->where($this->qualifyColumn('booked_on'), '>', CarbonImmutable::today()->toDateString());
    }

    /**
     * Lines of a transfer that is certain, whoever declared it (docs/FINANCE.md R-06).
     *
     * @param  Builder<Transaction>  $query
     */
    public function scopeInConfirmedTransfer(Builder $query): void
    {
        $query->whereIn($this->qualifyColumn('transfer_id'), self::confirmedTransfers());
    }

    /**
     * Income and expense: everything but adjustments and the lines of a confirmed transfer.
     * The lines of a transfer that is only suspected are ordinary.
     *
     * @param  Builder<Transaction>  $query
     */
    public function scopeOrdinary(Builder $query): void
    {
        $query->where($this->qualifyColumn('kind'), TransactionKind::Ordinary)
            ->where(fn (Builder $line) => $line
                ->whereNull($this->qualifyColumn('transfer_id'))
                ->orWhereNotIn($this->qualifyColumn('transfer_id'), self::confirmedTransfers()));
    }

    /**
     * Adds to each line what nature() needs: whether it belongs to a confirmed transfer, and
     * whether the other line of that transfer is in an account the current user may see.
     * Both answers only describe lines the reader sees; neither tells a hidden line from none.
     *
     * @param  Builder<Transaction>  $query
     */
    public function scopeWithNature(Builder $query): void
    {
        $confirmed = self::confirmedTransfers()->whereColumn('transfers.id', 'transactions.transfer_id');
        $counterpart = DB::table('transactions as other')
            ->whereColumn('other.transfer_id', 'transactions.transfer_id')
            ->whereColumn('other.id', '!=', 'transactions.id')
            ->whereNull('other.deleted_at')
            ->whereIn('other.account_id', Account::query()->select('id'));

        [$countedAs, $bindings] = self::countedAsSql();

        $query->select('transactions.*')
            ->selectRaw('exists('.$confirmed->toSql().') as in_confirmed_transfer', $confirmed->getBindings())
            ->selectRaw('exists('.$counterpart->toSql().') as counterpart_is_visible', $counterpart->getBindings())
            ->selectRaw($countedAs.' as counted_as', $bindings)
            ->selectRaw(self::fixedSql().' as held_as_fixed');
    }

    /**
     * Whether a line is a fixed charge (docs/FINANCE.md R-23): what a person said of it, by hand —
     * yes or no —, or else whether a recurring expense followed as a fixed charge holds it. The
     * mark only counts while the line counts as an expense: that is for the caller to ask.
     *
     * @return string an SQL expression giving true or false for the "transactions" row at hand
     */
    public static function fixedSql(): string
    {
        return 'coalesce(transactions.fixed_charge, '.self::heldSql('fixed_charge').')';
    }

    /**
     * Whether a recurring expense that a person follows — or followed until it stopped — as a fixed
     * charge, or as a subscription, holds the line (R-22). A proposal holds nothing; neither does a refusal.
     *
     * @param  'fixed_charge'|'subscription'  $as
     * @return string an SQL expression giving true or false for the "transactions" row at hand
     */
    public static function heldSql(string $as): string
    {
        $nature = $as === 'fixed_charge' ? '(recurrences.fixed_charge or recurrences.subscription)' : 'recurrences.subscription';
        $following = Recurrence::holding()->selectRaw('1')->whereRaw("{$nature} and recurrences.state in ('confirmed', 'stopped')");

        return 'exists('.$following->toSql().')';
    }

    /**
     * Whether this line is a fixed charge for the syntheses. The query must have used withNature().
     */
    public function isFixedCharge(): bool
    {
        if (! array_key_exists('held_as_fixed', $this->attributes)) {
            throw new LogicException('Load the line with withNature() before asking whether it is a fixed charge.');
        }

        return (bool) $this->attributes['held_as_fixed'] && $this->nature() === TransactionNature::Expense;
    }

    /**
     * Whether an ordinary line counts as an expense or as income for the current user: the kind of
     * its category when that reader sees one, its sign otherwise (docs/FINANCE.md R-19). A positive
     * line in a category of expenses is a refund: it counts as an expense, and lowers them.
     *
     * @return array{0: string, 1: list<mixed>} an SQL expression giving 'expense' or 'income', and its bindings
     */
    public static function countedAsSql(): array
    {
        $kind = Category::query()->toBase()->select('categories.kind')->whereColumn('categories.id', 'transactions.category_id');

        return [
            'coalesce(('.$kind->toSql()."), case when transactions.amount_cents < 0 then 'expense' else 'income' end)",
            $kind->getBindings(),
        ];
    }

    /**
     * Ordinary lines that count as expenses, or as income (R-19); lines of zero count as neither.
     *
     * @param  Builder<Transaction>  $query
     */
    public function scopeCountedAs(Builder $query, CategoryKind $kind): void
    {
        [$countedAs, $bindings] = self::countedAsSql();

        $query->ordinary()->where($this->qualifyColumn('amount_cents'), '!=', 0)->whereRaw($countedAs.' = ?', [...$bindings, $kind->value]);
    }

    /**
     * How this line counts for the current user. The query must have used withNature().
     */
    public function nature(): TransactionNature
    {
        if (! array_key_exists('in_confirmed_transfer', $this->attributes)) {
            throw new LogicException('Load the line with withNature() before asking for its nature.');
        }

        return match (true) {
            $this->kind === TransactionKind::Adjustment => TransactionNature::Adjustment,
            (bool) $this->attributes['in_confirmed_transfer'] => match (true) {
                (bool) $this->attributes['counterpart_is_visible'] => TransactionNature::InternalTransfer,
                $this->amount_cents > 0 => TransactionNature::FundsIn,
                default => TransactionNature::FundsOut,
            },
            $this->amount_cents === 0 => TransactionNature::Nil,
            $this->attributes['counted_as'] === CategoryKind::Income->value => TransactionNature::Income,
            default => TransactionNature::Expense,
        };
    }

    /**
     * A person says that this line is a fixed charge, or takes that back (R-23). Said to be one, it
     * is one, whatever becomes of the recurring expense that may hold it. Taking it back leaves
     * nothing said — unless a recurring expense followed as a fixed charge holds the line: the line
     * is then said not to be one, and stays out whatever that recurring expense becomes.
     */
    public function markFixed(bool $fixed): void
    {
        $held = ! $fixed && self::withoutGlobalScope(VisibleToCurrentUser::class)->whereKey($this->id)->whereRaw(self::heldSql('fixed_charge'))->exists();
        $this->fixed_charge = match (true) {
            $fixed => true,
            default => $held ? false : null,
        };
        $this->save();
    }

    /**
     * @return Builder<Transfer>
     */
    private static function confirmedTransfers(): Builder
    {
        return Transfer::withoutGlobalScope(VisibleToCurrentUser::class)->whereNotNull('confirmed_at')->select('transfers.id');
    }
}
