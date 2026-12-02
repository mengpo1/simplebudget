<?php

namespace App\Models;

use App\Categories\Nomenclature;
use App\Enums\CategoryKind;
use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A category of expenses or of income, or a sub-category of one (docs/FINANCE.md R-17).
 *
 * Common to a household — every member sees it and may change it — or private to one person, who
 * alone sees it: like an account, this is chosen at creation and never changes. A category is
 * archived, never removed: the lines that carry it keep it.
 *
 * @property string $id
 * @property int|null $household_id
 * @property int|null $user_id
 * @property string|null $parent_id
 * @property CategoryKind $kind
 * @property string $name
 * @property string|null $code
 * @property CarbonImmutable|null $archived_at
 */
#[Fillable(['name'])]
#[ScopedBy(VisibleToCurrentUser::class)]
class Category extends Model
{
    use IdentifiedByUuid;

    protected static function booted(): void
    {
        static::saving(function (Category $category) {
            if ($category->exists && $category->isDirty(['household_id', 'user_id', 'kind', 'parent_id', 'code'])) {
                throw new DomainException('Le partage, le genre et la place d’une catégorie ne changent pas après sa création.');
            }
            if (trim($category->name) === '') {
                throw new DomainException('Une catégorie a un nom.');
            }
            if ($category->exists || $category->parent_id === null) {
                return;
            }
            // Read without the visibility filter: the rule holds whoever writes.
            $parent = self::withoutGlobalScope(VisibleToCurrentUser::class)->find($category->parent_id);
            if ($parent === null || $parent->parent_id !== null || $parent->kind !== $category->kind) {
                throw new DomainException('Une sous-catégorie se range sous une catégorie du même genre, sur deux niveaux au plus.');
            }
            // A common sub-category under a private category would show the private one to the household.
            $sameOwner = $parent->household_id === $category->household_id && $parent->user_id === $category->user_id;
            $privateUnderCommon = $category->user_id !== null && $parent->household_id !== null
                && $parent->household_id === User::query()->whereKey($category->user_id)->value('household_id');
            if (! $sameOwner && ! $privateUnderCommon) {
                throw new DomainException('Une sous-catégorie se range sous une catégorie que voient les mêmes personnes.');
            }
        });

        static::deleting(fn () => throw new DomainException('Une catégorie ne se supprime pas : archivez-la.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => CategoryKind::class,
            'archived_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Category, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('name');
    }

    public function isCommon(): bool
    {
        return $this->household_id !== null;
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * "Category › sub-category", as shown wherever one line names its category.
     */
    public function path(): string
    {
        return $this->parent_id === null ? $this->name : ($this->parent->name ?? '…').' › '.$this->name;
    }

    /**
     * @param  Builder<Category>  $query
     */
    public function scopeInService(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('archived_at'));
    }

    /**
     * The categories a line of this account may take: those that everyone who sees the account
     * sees too. On a joint account, the common categories of its household; on a private account,
     * the common categories of the household of its owner and the private categories of that owner.
     *
     * Built from the account alone, not from who asks: the answer is the same for every reader.
     *
     * @param  Builder<Category>  $query
     */
    public function scopeUsableOn(Builder $query, Account $account): void
    {
        $household = $account->household_id ?? User::query()->whereKey($account->owner_id)->value('household_id');

        $query->where(function (Builder $usable) use ($account, $household) {
            $usable->whereRaw('1 = 0');
            if ($household !== null) {
                $usable->orWhere($this->qualifyColumn('household_id'), $household);
            }
            if (! $account->isJoint()) {
                $usable->orWhere($this->qualifyColumn('user_id'), $account->owner_id);
            }
        });
    }

    /**
     * Gives a household its common categories, or a person without household their private ones:
     * the initial nomenclature, once. Entries that exist already are left as they are.
     */
    public static function seedFor(Household|User $owner): void
    {
        $column = $owner instanceof Household ? 'household_id' : 'user_id';
        // One owner, the other column empty.
        $owners = ['household_id' => $owner instanceof Household ? $owner->id : null, 'user_id' => $owner instanceof User ? $owner->id : null];
        DB::transaction(function () use ($owner, $column, $owners) {
            $existing = DB::table('categories')->where($column, $owner->id)->whereNotNull('code')->pluck('id', 'code');
            $now = CarbonImmutable::now();
            $ids = $rows = [];
            foreach (Nomenclature::entries() as [$code, $parent, $kind, $name]) {
                $ids[$code] = $existing[$code] ?? (new self)->newUniqueId();
                if (! isset($existing[$code])) {
                    $rows[] = [
                        'id' => $ids[$code], ...$owners,
                        'parent_id' => $parent === null ? null : $ids[$parent], 'kind' => $kind, 'name' => $name, 'code' => $code,
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                }
            }
            // Categories first, then sub-categories: a parent exists before its children.
            usort($rows, fn (array $a, array $b) => ($a['parent_id'] !== null) <=> ($b['parent_id'] !== null));
            DB::table('categories')->insert($rows);
        });
    }
}
