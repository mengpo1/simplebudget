<?php

namespace App\Models;

use App\Enums\AccountType;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use Database\Factories\AccountFactory;
use DateTimeInterface;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A bank account. Private when household_id is null, joint (shared with that household) otherwise.
 *
 * @property int $id
 * @property int $owner_id
 * @property int|null $household_id
 * @property string $name
 * @property AccountType $type
 * @property int|null $opening_balance_cents
 * @property CarbonImmutable|null $opening_balance_on
 */
#[Fillable(['name', 'type', 'opening_balance_cents', 'opening_balance_on'])]
#[ScopedBy(VisibleToCurrentUser::class)]
class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::saving(function (Account $account) {
            if ($account->household_id !== null && $account->owner?->household_id !== $account->household_id) {
                throw new DomainException('Un compte joint appartient au foyer de son titulaire.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'opening_balance_cents' => 'integer',
            'opening_balance_on' => 'immutable_date',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function isJoint(): bool
    {
        return $this->household_id !== null;
    }

    /**
     * Balance in cents at the end of the given day (today by default): opening balance plus every
     * transaction booked from the opening date onwards. Null when it cannot be known: no opening
     * balance, or a date before it. An unknown balance is never reported as zero (INV-16).
     *
     * Holding the Account instance means access was already granted when it was loaded, so the
     * sum is not filtered again: a balance never depends on who computes it.
     */
    public function balanceOn(?DateTimeInterface $day = null): ?int
    {
        $day = CarbonImmutable::instance($day ?? now())->startOfDay();

        if ($this->opening_balance_cents === null || $day->lt($this->opening_balance_on)) {
            return null;
        }

        $movements = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)
            ->where('account_id', $this->id)
            ->whereBetween('booked_on', [$this->opening_balance_on->toDateString(), $day->toDateString()])
            ->sum('amount_cents');

        return $this->opening_balance_cents + (int) $movements;
    }
}
