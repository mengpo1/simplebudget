<?php

namespace App\Models;

use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What an asset was worth at the end of a day, as a person said it (DF-018, DF-030): an amount and
 * its day. An asset has as many as were entered, one for a day; each is corrected and removed, and
 * every such decision is kept in the history of the asset with its author, its moment, and the
 * value before and after.
 *
 * It is no line of the register and makes none, and it enters no total of App\Finance: a change of
 * value is neither income nor expense. What it changes is the value kept for its asset from its day
 * on (Asset::valuationOn()). It follows its asset: who sees the asset sees it. Every rule that
 * writes one is in Asset.
 *
 * @property string $id
 * @property string $asset_id
 * @property CarbonImmutable $valued_on
 * @property int $value_cents
 * @property int $created_by
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class AssetValuation extends Model
{
    use IdentifiedByUuid;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['valued_on' => 'immutable_date', 'value_cents' => 'integer'];
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /**
     * Who entered it.
     *
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
