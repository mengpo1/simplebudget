<?php

namespace App\Models;

use App\Models\Scopes\VisibleToCurrentUser;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The share of one member in the split a person gave a line (App\Models\TransactionSplit):
 * hundredths of a percent, from 0 to 10 000. Written with that split and never changed; it follows
 * it: who reads the split reads it.
 *
 * @property string $transaction_split_id
 * @property int $user_id
 * @property int $share
 * @property-read User|null $member
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class TransactionSplitShare extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['share' => 'integer'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
