<?php

namespace App\Models;

use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use Database\Factories\TransactionFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a bank account: a signed amount in integer cents (positive = money in).
 *
 * @property int $id
 * @property int $account_id
 * @property int|null $transfer_id
 * @property int $amount_cents
 * @property CarbonImmutable $booked_on
 * @property string $label
 */
#[Fillable(['amount_cents', 'booked_on', 'label'])]
#[ScopedBy(VisibleToCurrentUser::class)]
class Transaction extends Model
{
    /** @use HasFactory<TransactionFactory> */
    use HasFactory;

    /**
     * A line that is part of a transfer keeps its amount and its account, and cannot be removed:
     * otherwise the two lines would stop cancelling each other without any trace. Dissolve the
     * transfer first. (Guard at model level: Transfer itself changes the link with direct queries.)
     */
    protected static function booted(): void
    {
        static::updating(function (Transaction $line) {
            $linked = $line->getOriginal('transfer_id') !== null;
            if (($linked && $line->isDirty(['amount_cents', 'account_id'])) || $line->isDirty('transfer_id')) {
                throw new DomainException('Une ligne de virement ne se modifie pas : défaire d’abord le virement.');
            }
        });

        static::deleting(function (Transaction $line) {
            if ($line->transfer_id !== null) {
                throw new DomainException('Une ligne de virement ne se supprime pas : défaire d’abord le virement.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'booked_on' => 'immutable_date',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Transfer, $this>
     */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    /**
     * Transactions that count as income or expense: everything except the legs of a confirmed
     * internal transfer. A transfer that is only suspected still counts (docs/FINANCE.md, R-06).
     *
     * @param  Builder<Transaction>  $query
     */
    public function scopeCountedInFlows(Builder $query): void
    {
        $query->where(function (Builder $query) {
            $query->whereNull('transfer_id')
                ->orWhereIn('transfer_id', Transfer::withoutGlobalScope(VisibleToCurrentUser::class)
                    ->whereNull('confirmed_at')
                    ->select('id'));
        });
    }
}
