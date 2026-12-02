<?php

namespace App\Models;

use App\Enums\CategorySource;
use App\Enums\TransactionChange;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a line of the register was after one creation, change, removal or restoration, and who did
 * it (AD-011, INV-17). Written by Transaction itself, never changed afterwards.
 *
 * A version is visible to whoever may see the account it was on at that time: the earlier states
 * of a line moved from a private account stay private.
 *
 * @property int $id
 * @property string $transaction_id
 * @property int|null $user_id
 * @property TransactionChange $action
 * @property string $account_id
 * @property int $amount_cents
 * @property CarbonImmutable $booked_on
 * @property string $label
 * @property string|null $category_id
 * @property CategorySource|null $category_source
 * @property bool|null $fixed_charge
 * @property bool $exceptional
 * @property CarbonImmutable $created_at
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class TransactionVersion extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => TransactionChange::class,
            'category_source' => CategorySource::class,
            'fixed_charge' => 'boolean',
            'exceptional' => 'boolean',
            'amount_cents' => 'integer',
            'booked_on' => 'immutable_date',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * The category the line had then, when the current user sees it.
     *
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
