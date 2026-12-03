<?php

namespace App\Models;

use App\Models\Scopes\VisibleToCurrentUser;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The share of one member in a key (App\Models\SplitKey): hundredths of a percent, from 0 to
 * 10 000. Written with its key and never changed; it follows its key: who reads the key reads it.
 * The member it names may have left the household since: their name stays with the past keys.
 *
 * @property string $split_key_id
 * @property int $user_id
 * @property int $share
 * @property-read User|null $member
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class SplitKeyShare extends Model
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
