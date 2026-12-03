<?php

namespace App\Models;

use App\Enums\SplitKeyReason;
use App\Households\Sharing;
use App\Households\Split;
use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * One entry in the keys by which a household splits its common expenses (DF-017, AD-024, D2 and D4):
 * a first day, and the share of each member — in hundredths of a percent, 10 000 in all.
 *
 * The key of a line is the one in force on the day the bank booked it: the entry of the latest
 * first day that is not after that day. Before the first key, nothing applies; and an entry
 * without any share — written, by nobody, when a member arrived or left — closes the key before
 * it: from that day on, lines are unsplit until a member defines a key again. There is no implied
 * key, ever. Nothing is copied on any line: the part of each member is worked out when it is read
 * (App\Households\Sharing).
 *
 * A key is never changed nor erased. Defining a key for a first day that has one records a new key
 * that replaces it; the one replaced stays readable, with when and by whom. Each key keeps its
 * author and the moment it was decided, and the members and shares it had — those of a person who
 * left since as well: no past part is ever shared out again.
 *
 * The members of the household of the moment read its keys, and nobody else: who left reads none
 * of them any more, who arrives reads them all (A3).
 *
 * @property string $id
 * @property int $household_id
 * @property CarbonImmutable $starts_on
 * @property SplitKeyReason $reason
 * @property int|null $created_by nobody for an entry that closes a key
 * @property CarbonImmutable|null $replaced_at
 * @property int|null $replaced_by nobody when a member arriving or leaving replaced it
 * @property CarbonImmutable $created_at
 * @property-read Collection<int, SplitKeyShare> $shares
 * @property-read User|null $author
 * @property-read User|null $replacer
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class SplitKey extends Model
{
    use IdentifiedByUuid;

    public const UPDATED_AT = null;

    /** The same answer whether the person who writes has no household, or is no longer where they were when the page was shown. */
    public const NO_HOUSEHOLD = 'Vous n’appartenez à aucun foyer, ou votre foyer vient de changer : rien n’est enregistré.';

    /** Said when a key would change the split of lines that are there, and what it would change was not confirmed as it now stands. */
    public const UNCONFIRMED = 'Cette clé modifie la répartition d’opérations existantes, et ses conséquences ne sont pas celles qui ont été confirmées : rien n’est enregistré. Relisez les conséquences, puis confirmez.';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'reason' => SplitKeyReason::class,
            'replaced_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * The share of each member it lists, in the order of their identifiers. None for an entry that closes a key.
     *
     * @return HasMany<SplitKeyShare, $this>
     */
    public function shares(): HasMany
    {
        return $this->hasMany(SplitKeyShare::class)->orderBy('split_key_shares.user_id');
    }

    /**
     * Who defined it.
     *
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Who defined the key that replaced it.
     *
     * @return BelongsTo<User, $this>
     */
    public function replacer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replaced_by');
    }

    /**
     * The entries that stand: one for a first day at most; those replaced are history.
     *
     * @param  Builder<SplitKey>  $query
     */
    public function scopeStanding(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('replaced_at'));
    }

    /**
     * Whether it shares nothing out: the key before it is closed, and lines from its day on are unsplit.
     */
    public function isClosing(): bool
    {
        return $this->reason !== SplitKeyReason::Defined;
    }

    /**
     * @return array<int, int> hundredths of a percent by identifier of member
     */
    public function byMember(): array
    {
        return $this->shares->mapWithKeys(fn (SplitKeyShare $share) => [$share->user_id => $share->share])->all();
    }

    /**
     * A member defines the key of their household from a day on: today at the latest, with a share
     * for each member of the moment, a whole in all.
     *
     * A key that changes how lines that are there are split — those booked from its first day until
     * the day before the next key, but for the lines a person split by hand — is written only when
     * what it changes was confirmed: $confirmed is what Sharing::consequences() said when the
     * person read it. Should it say anything else by now, nothing is written. Past splits never
     * change without it.
     *
     * The household is held for the length of the database transaction, and its members read
     * again: a member who arrives or leaves at the same moment comes before — the key must then
     * list the members as they now are — or after, and closes it (App\Households\Transition).
     *
     * @param  array<int, int>  $shares  hundredths of a percent by identifier of member
     */
    public static function define(CarbonImmutable $startsOn, array $shares, ?string $confirmed = null): self
    {
        $author = Auth::user();
        if (! $author instanceof User) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($author, $startsOn, $shares, $confirmed) {
            [$household, $members] = self::hold($author);
            $day = $startsOn->toDateString();
            if ($day > CarbonImmutable::today()->toDateString()) {
                throw new DomainException('Une clé de répartition prend effet aujourd’hui au plus tard : rien n’est décidé pour un jour à venir.');
            }
            Split::check($shares, $members);
            $consequences = Sharing::consequences($startsOn, $shares);
            if ($consequences['lines'] > 0 && $confirmed !== $consequences['token']) {
                throw new DomainException(self::UNCONFIRMED);
            }

            $now = CarbonImmutable::now();
            // Through the visibility filter: the entry of this household that stood for that day, if any, is history from now on.
            self::query()->standing()->where('starts_on', $day)->toBase()->update(['replaced_at' => $now, 'replaced_by' => $author->id]);

            $key = new self;
            $key->forceFill(['household_id' => $household, 'starts_on' => $day, 'reason' => SplitKeyReason::Defined, 'created_by' => $author->id, 'created_at' => $now])->save();
            ksort($shares);
            DB::table('split_key_shares')->insert(array_map(fn (int $member, int $share) => ['split_key_id' => $key->id, 'user_id' => $member, 'share' => $share], array_keys($shares), $shares));

            return $key;
        });
    }

    /**
     * Takes the household of the person who writes a key or the split of a line, for the length of
     * the database transaction, and reads its members again: every such write of a household, and
     * every arrival and departure of a member (App\Households\Transition), follow each other.
     *
     * @return array{0: int, 1: list<int>} the household, and the identifiers of its members
     */
    public static function hold(User $author): array
    {
        $household = DB::table('users')->where('id', $author->id)->value('household_id');
        // What the person reads is filtered by the household they were in when they signed in: both must still be one.
        if ($household === null || (int) $household !== $author->household_id) {
            throw new DomainException(self::NO_HOUSEHOLD);
        }
        // A lock that lets the references to the row be checked: what else is written for the household does not wait.
        DB::table('households')->where('id', $household)->lock('for no key update')->value('id');
        $members = array_map(intval(...), DB::table('users')->where('household_id', $household)->orderBy('id')->pluck('id')->all());
        if (! in_array($author->id, $members, true)) {
            throw new DomainException(self::NO_HOUSEHOLD);
        }

        return [(int) $household, $members];
    }
}
