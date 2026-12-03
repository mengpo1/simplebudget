<?php

namespace App\Models;

use App\Enums\AssetType;
use App\Finance\Money;
use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Something owned that is no bank account (DF-018, DF-030, AD-024): a financial investment, a life
 * insurance policy, a securities portfolio, real estate, or anything else worth something. Its value
 * is what a person says it is, on the days they say it (AssetValuation): nothing is quoted, fetched
 * or revalued here, and no detail of what it holds is kept.
 *
 * A bank account followed in the application — current or savings — is never entered as an asset:
 * it is in the wealth already, by its balance. A loan is no asset either, nor a debt entered here:
 * it is in the wealth by what is left to repay of it (App\Loans\Overview).
 *
 * Private to one person, who alone sees it, or common to a household, whose members all see it and
 * may all change it: like a category, this is chosen at creation and never changes. A common asset
 * stays with its household when a member leaves; who leaves loses it, who arrives reads it whole.
 * An asset is archived, never removed, and is brought back when need be.
 *
 * It is part of the wealth from the day it is followed (followed_from) until the day before it was
 * archived (ended_on) — on a day outside, it is neither counted nor missing. On a day within, its
 * value is its last valuation of that day or before, never a later one; without any, its value is
 * not known — never zero (INV-16).
 *
 * A valuation is no line of the register and makes none: no income, no expense, no flow, no effect
 * on any total of App\Finance. Every change — of the asset, of a valuation — keeps its author, its
 * moment and what was said before and after, readable by whoever sees the asset.
 *
 * @property string $id
 * @property int|null $user_id
 * @property int|null $household_id
 * @property string $name
 * @property AssetType $type
 * @property CarbonImmutable $followed_from
 * @property CarbonImmutable|null $ended_on
 * @property list<array{at: string, by: ?int, name: ?string, action: string}> $history
 * @property int $created_by
 * @property-read Collection<int, AssetValuation> $valuations
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class Asset extends Model
{
    use IdentifiedByUuid;

    /** No value goes beyond 100 000 000 000,00: every sum of a perimeter stays a whole number. */
    public const MAX_CENTS = 10_000_000_000_000;

    /** The same answer whether an asset or a valuation is unknown or out of reach of the person acting. */
    public const NOT_FOUND = 'Cet actif ou cette valorisation n’existe pas, ou ne vous est pas accessible.';

    /** @var array<string, mixed> */
    protected $attributes = ['history' => '[]'];

    protected static function booted(): void
    {
        static::saving(function (Asset $asset) {
            if ($asset->exists && $asset->isDirty(['user_id', 'household_id'])) {
                throw new DomainException('Un actif reste privé à une personne ou commun à un foyer, comme à sa création.');
            }
        });
        static::deleting(fn () => throw new DomainException('Un actif ne se supprime pas : archivez-le.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AssetType::class,
            'followed_from' => 'immutable_date',
            'ended_on' => 'immutable_date',
            'history' => 'array',
        ];
    }

    /**
     * What a person said it was worth, on the days they said it: oldest first.
     *
     * @return HasMany<AssetValuation, $this>
     */
    public function valuations(): HasMany
    {
        return $this->hasMany(AssetValuation::class)->orderBy('asset_valuations.valued_on');
    }

    public function isCommon(): bool
    {
        return $this->household_id !== null;
    }

    public function isArchived(): bool
    {
        return $this->ended_on !== null;
    }

    /**
     * Whether it is part of the wealth on a day, as YYYY-MM-DD: from the day it is followed, until
     * the day before it was archived.
     */
    public function isHeldOn(string $day): bool
    {
        return $day >= $this->followed_from->toDateString() && ($this->ended_on === null || $day < $this->ended_on->toDateString());
    }

    /**
     * Its last valuation of a day, as YYYY-MM-DD, or before — never a later one. None: its value on
     * that day is not known, which is never zero.
     */
    public function valuationOn(string $day): ?AssetValuation
    {
        return $this->valuations->last(fn (AssetValuation $valuation) => $valuation->valued_on->toDateString() <= $day);
    }

    /**
     * A person starts following an asset: their own, or one common to the household they belong to.
     * The household is the one of the moment, read again and held: a change of household comes
     * before or after, never in between (App\Households\Transition).
     */
    public static function open(string $name, AssetType $type, CarbonImmutable $followedFrom, bool $common): self
    {
        return DB::transaction(function () use ($name, $type, $followedFrom, $common) {
            $author = self::actor();
            $household = DB::table('users')->where('id', $author->id)->lock('for share')->value('household_id');
            if ($common && $household === null) {
                throw new DomainException('Un actif commun appartient à un foyer : vous n’appartenez à aucun foyer.');
            }

            $asset = new self;
            $asset->user_id = $common ? null : $author->id;
            $asset->household_id = $common ? (int) $household : null;
            $asset->created_by = $author->id;
            $asset->take($name, $type, $followedFrom);
            $said = $asset->described();
            $asset->remember("actif créé : {$said['nom']}, {$said['nature']}, suivi à partir du {$said['début du suivi']}".($common ? ', commun au foyer' : ', privé'));
            $asset->save();

            return $asset;
        });
    }

    /**
     * Its name, what it is or the day it is followed from, corrected by a person. What it was
     * before stays in the history.
     */
    public function amend(string $name, AssetType $type, CarbonImmutable $followedFrom): void
    {
        $this->changing(function () use ($name, $type, $followedFrom) {
            $before = $this->described();
            $this->take($name, $type, $followedFrom);
            $changes = [];
            foreach ($this->described() as $what => $now) {
                if ($before[$what] !== $now) {
                    $changes[] = "{$what} : {$before[$what]} devient {$now}";
                }
            }
            if ($changes !== []) {
                $this->remember('actif modifié : '.implode(' ; ', $changes));
                $this->save();
            }
        });
    }

    /**
     * A person says that it is no longer part of the wealth from a day on — sold, closed, given
     * away. It is kept, with its valuations and its history, and is brought back when need be.
     */
    public function archive(CarbonImmutable $on): void
    {
        $this->changing(function () use ($on) {
            $day = $on->toDateString();
            $problem = match (true) {
                $this->ended_on !== null => 'Cet actif est déjà archivé depuis le '.$this->ended_on->format('d/m/Y').' : réactivez-le d’abord pour changer ce jour.',
                $day > CarbonImmutable::today()->toDateString() => 'Un actif s’archive à partir d’aujourd’hui au plus tard.',
                $day < $this->followed_from->toDateString() => 'Un actif ne s’archive pas avant le début de son suivi ('.$this->followed_from->format('d/m/Y').').',
                default => null,
            };
            if ($problem !== null) {
                throw new DomainException($problem);
            }
            $this->ended_on = $on;
            $this->remember('actif archivé à partir du '.$on->format('d/m/Y'));
            $this->save();
        });
    }

    public function reactivate(): void
    {
        $this->changing(function () {
            if ($this->ended_on === null) {
                throw new DomainException('Cet actif n’est pas archivé.');
            }
            $was = $this->ended_on->format('d/m/Y');
            $this->ended_on = null;
            $this->remember("actif réactivé : il était archivé à partir du {$was}");
            $this->save();
        });
    }

    /**
     * A person says what it was worth at the end of a day: one valuation for a day, today at the
     * latest and never before it is followed; zero is a value. No line of the register is written,
     * and no total reads it.
     */
    public function addValuation(CarbonImmutable $on, int $cents): AssetValuation
    {
        return $this->changing(function () use ($on, $cents) {
            $this->valuable($on, $cents, null);
            $valuation = new AssetValuation;
            $valuation->forceFill(['asset_id' => $this->id, 'valued_on' => $on->toDateString(), 'value_cents' => $cents, 'created_by' => self::actor()->id])->save();
            $this->remember('valorisation ajoutée : '.Money::format($cents).' au '.$on->format('d/m/Y'));
            $this->save();

            return $valuation;
        });
    }

    /**
     * A person corrects a valuation — its day, its amount. What it said before stays in the history.
     */
    public function correctValuation(AssetValuation $valuation, CarbonImmutable $on, int $cents): void
    {
        $this->changing(function () use ($valuation, $on, $cents) {
            $own = $this->ownValuation($valuation);
            $this->valuable($on, $cents, $own);
            $before = Money::format($own->value_cents).' au '.$own->valued_on->format('d/m/Y');
            $own->forceFill(['valued_on' => $on->toDateString(), 'value_cents' => $cents]);
            if ($own->isDirty()) {
                $own->save();
                $this->remember("valorisation corrigée : {$before} devient ".Money::format($cents).' au '.$on->format('d/m/Y'));
                $this->save();
            }
        });
    }

    /**
     * A person takes back a valuation entered by mistake: the value of the asset is read again
     * without it. What it said stays in the history.
     */
    public function removeValuation(AssetValuation $valuation): void
    {
        $this->changing(function () use ($valuation) {
            $own = $this->ownValuation($valuation);
            $own->delete();
            $this->remember('valorisation retirée : '.Money::format($own->value_cents).' au '.$own->valued_on->format('d/m/Y'));
            $this->save();
        });
    }

    /**
     * What a person entered of the asset, checked before it is kept.
     */
    private function take(string $name, AssetType $type, CarbonImmutable $followedFrom): void
    {
        $from = $followedFrom->toDateString();
        $first = $this->exists ? $this->valuations()->first() : null;
        $problem = match (true) {
            trim($name) === '' => 'Un actif a un nom.',
            $from > CarbonImmutable::today()->toDateString() => 'Le suivi d’un actif commence aujourd’hui au plus tard : rien n’est suivi pour un jour à venir.',
            $first !== null && $from > $first->valued_on->toDateString() => 'Le début du suivi ne suit pas une valorisation déjà saisie ('.$first->valued_on->format('d/m/Y').') : corrigez ou retirez d’abord cette valorisation.',
            $this->ended_on !== null && $from > $this->ended_on->toDateString() => 'Le début du suivi ne suit pas le jour à partir duquel l’actif est archivé ('.$this->ended_on->format('d/m/Y').').',
            default => null,
        };
        if ($problem !== null) {
            throw new DomainException($problem);
        }
        $this->name = trim($name);
        $this->type = $type;
        $this->followed_from = $followedFrom;
    }

    /**
     * What the history says of the asset, each part under its name: compared before and after a change.
     *
     * @return array<string, string>
     */
    private function described(): array
    {
        return [
            'nom' => "« {$this->name} »",
            'nature' => mb_strtolower($this->type->label()),
            'début du suivi' => $this->followed_from->format('d/m/Y'),
        ];
    }

    /**
     * What a valuation must be to be kept — entered, or corrected ($own is then the one corrected).
     * The asset is locked by whoever writes one: two valuations of the same day never both pass.
     */
    private function valuable(CarbonImmutable $on, int $cents, ?AssetValuation $own): void
    {
        $day = $on->toDateString();
        $others = $this->valuations()->where('asset_valuations.valued_on', $day);
        if ($own !== null) {
            $others->whereKeyNot($own->id);
        }
        $problem = match (true) {
            $cents < 0 || $cents > self::MAX_CENTS => 'Une valorisation est positive ou nulle, et de '.Money::format(self::MAX_CENTS).' au plus.',
            $day > CarbonImmutable::today()->toDateString() => 'Une valorisation porte sur aujourd’hui au plus tard : une valeur à venir ne se constate pas.',
            $day < $this->followed_from->toDateString() => 'Une valorisation ne précède pas le début du suivi de l’actif ('.$this->followed_from->format('d/m/Y').').',
            $others->exists() => 'Une valorisation existe déjà au '.$on->format('d/m/Y').' : corrigez-la, ou retirez-la d’abord.',
            default => null,
        };
        if ($problem !== null) {
            throw new DomainException($problem);
        }
    }

    /**
     * The valuation given, read again within this asset and locked: one of another asset is none.
     */
    private function ownValuation(AssetValuation $valuation): AssetValuation
    {
        $own = $this->valuations()->whereKey($valuation->id)->lockForUpdate()->first();
        if ($own === null) {
            throw new DomainException(self::NOT_FOUND);
        }

        return $own;
    }

    /**
     * Every change of an asset or of one of its valuations: in one database transaction, on the
     * asset read again through the visibility filter and locked — two people who decide at once
     * write one after the other, and neither loses what the other wrote in the history. Whoever
     * sees an asset may change it: its holder when it is private, any member of its household when
     * it is common, and nobody else — for anybody else it does not exist.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    private function changing(Closure $change): mixed
    {
        return DB::transaction(function () use ($change) {
            $current = self::query()->whereKey($this->id)->lockForUpdate()->first();
            if ($current === null) {
                throw new DomainException(self::NOT_FOUND);
            }
            $this->setRawAttributes($current->getAttributes(), true);
            $this->unsetRelation('valuations');

            return $change();
        });
    }

    /**
     * Each decision keeps its author and its moment: on a common asset, everybody reads who decided what.
     */
    private function remember(string $action): void
    {
        $author = Auth::user();
        $this->history = [...$this->history, [
            'at' => CarbonImmutable::now()->toIso8601String(),
            'by' => $author instanceof User ? $author->id : null,
            'name' => $author instanceof User ? $author->name : null,
            'action' => $action,
        ]];
    }

    private static function actor(): User
    {
        $author = Auth::user();
        if (! $author instanceof User) {
            throw new AuthorizationException;
        }

        return $author;
    }
}
