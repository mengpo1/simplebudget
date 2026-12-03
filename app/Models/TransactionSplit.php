<?php

namespace App\Models;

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
 * The split a person gave one line of a joint account, in place of the key of its day (DF-027,
 * AD-024, D2): a share for each member of the household of the moment, in hundredths of a percent,
 * 10 000 in all. A line that no key covers takes one as well.
 *
 * Shares, never amounts: it holds whatever the amount or the day of its line becomes. It counts
 * while its line is split at all — an effective expense of a joint account (Sharing::among()) —
 * and sleeps otherwise: a line removed, turned into income or tied into a certain transfer is no
 * longer split, and finds this split again when it comes back. Taking it back gives the line the
 * key of its day again.
 *
 * One stands for a line at most. The one taken back, or replaced by another, stays in the history
 * with who did it and when. It follows its line: who sees the line reads it, and nobody else.
 * Neither it nor its removal writes anything in the register: no version, no amount, no balance.
 *
 * @property string $id
 * @property string $transaction_id
 * @property int $created_by
 * @property CarbonImmutable|null $removed_at
 * @property int|null $removed_by
 * @property CarbonImmutable $created_at
 * @property-read Collection<int, TransactionSplitShare> $shares
 * @property-read User|null $author
 * @property-read User|null $remover
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class TransactionSplit extends Model
{
    use IdentifiedByUuid;

    public const UPDATED_AT = null;

    /** The same answer whether the line is unknown, out of reach, or one that is not split at all. */
    public const NOT_SPLIT = 'Cette opération est introuvable, ou ne se répartit pas : seule une dépense effective d’un compte joint de votre foyer se répartit.';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['removed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /**
     * @return HasMany<TransactionSplitShare, $this>
     */
    public function shares(): HasMany
    {
        return $this->hasMany(TransactionSplitShare::class)->orderBy('transaction_split_shares.user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Who took it back, or replaced it by another one.
     *
     * @return BelongsTo<User, $this>
     */
    public function remover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by');
    }

    /**
     * The splits that stand: one for a line at most; those taken back are history.
     *
     * @param  Builder<TransactionSplit>  $query
     */
    public function scopeStanding(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('removed_at'));
    }

    /**
     * @return array<int, int> hundredths of a percent by identifier of member
     */
    public function byMember(): array
    {
        return $this->shares->mapWithKeys(fn (TransactionSplitShare $share) => [$share->user_id => $share->share])->all();
    }

    /**
     * A person gives a line its own split: a share for each member of the household of the moment,
     * a whole in all. The split the line had by hand, if any, goes to the history. The line is read
     * again here, among the lines that are split for the person who acts: lines of a joint account
     * of their household, on which every member may write.
     *
     * @param  array<int, int>  $shares  hundredths of a percent by identifier of member
     */
    public static function correct(Transaction $line, array $shares): self
    {
        $author = self::actor();

        return DB::transaction(function () use ($author, $line, $shares) {
            [, $members] = SplitKey::hold($author);
            self::splitOrFail($line);
            Split::check($shares, $members);

            $now = CarbonImmutable::now();
            self::query()->standing()->where('transaction_id', $line->id)->toBase()->update(['removed_at' => $now, 'removed_by' => $author->id]);
            $split = new self;
            $split->forceFill(['transaction_id' => $line->id, 'created_by' => $author->id, 'created_at' => $now])->save();
            ksort($shares);
            DB::table('transaction_split_shares')->insert(array_map(fn (int $member, int $share) => ['transaction_split_id' => $split->id, 'user_id' => $member, 'share' => $share], array_keys($shares), $shares));

            return $split;
        });
    }

    /**
     * A person takes back the split a line had by hand: the line follows the key of its day again,
     * or is unsplit when none covers it. What was said stays in the history.
     */
    public static function revert(Transaction $line): void
    {
        $author = self::actor();

        DB::transaction(function () use ($author, $line) {
            SplitKey::hold($author);
            self::splitOrFail($line);
            $taken = self::query()->standing()->where('transaction_id', $line->id)->toBase()->update(['removed_at' => CarbonImmutable::now(), 'removed_by' => $author->id]);
            if ($taken === 0) {
                throw new DomainException('La répartition de cette opération n’est pas corrigée : elle suit déjà la clé de sa date.');
            }
        });
    }

    /**
     * The line must be one that is split, for the person who acts: read through the visibility filter.
     */
    private static function splitOrFail(Transaction $line): void
    {
        if (! Sharing::eligible()->whereKey($line->id)->exists()) {
            throw new DomainException(self::NOT_SPLIT);
        }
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
