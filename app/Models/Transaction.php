<?php

namespace App\Models;

use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use Database\Factories\TransactionFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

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
#[Hidden(['transfer_id'])]
#[ScopedBy(VisibleToCurrentUser::class)]
class Transaction extends Model
{
    /** @use HasFactory<TransactionFactory> */
    use HasFactory;

    /**
     * A line of a confirmed transfer keeps its amount and its account, and cannot be removed:
     * otherwise the two lines would stop cancelling each other without any trace. Only the author
     * of the transfer can undo it first. A hypothesis locks nothing: the change drops it.
     * The link itself is never written through this model, at creation or later: Transfer alone
     * writes it, with direct queries.
     */
    protected static function booted(): void
    {
        static::creating(function (Transaction $line) {
            if ($line->transfer_id !== null) {
                throw new DomainException('Le lien entre une ligne et un virement ne se modifie que par le virement.');
            }
        });

        static::updating(function (Transaction $line) {
            if ($line->isDirty('transfer_id')) {
                throw new DomainException('Le lien entre une ligne et un virement ne se modifie que par le virement.');
            }
            if ($line->isDirty(['amount_cents', 'account_id'])) {
                $line->leaveHypothesisOrFail();
            }
        });

        static::deleting(fn (Transaction $line) => $line->leaveHypothesisOrFail());
    }

    /**
     * Saving and deleting run in a database transaction: the guard reads the link under a lock
     * that lasts until the write, and a dropped hypothesis comes back if the write fails.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        return DB::transaction(fn () => parent::save($options));
    }

    public function delete(): ?bool
    {
        return DB::transaction(fn () => parent::delete());
    }

    /**
     * The link is read in the database, not on this instance, which may be older than the link.
     * The refusal is the same for everybody, whoever declared the transfer and whether or not its
     * other line is visible: it says nothing about that other line.
     */
    private function leaveHypothesisOrFail(): void
    {
        $transferId = self::withoutGlobalScope(VisibleToCurrentUser::class)->whereKey($this->id)->lockForUpdate()->value('transfer_id');

        if ($transferId === null) {
            return;
        }
        if (! Transfer::dropHypotheses([$transferId])) {
            throw new DomainException('Cette ligne fait partie d’un virement confirmé : ni son montant ni son compte ne changent, et elle ne se supprime pas.');
        }
        $this->transfer_id = null;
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
     * The transfer this line belongs to, for its author only (the record is hidden from anyone else).
     *
     * @return BelongsTo<Transfer, $this>
     */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }
}
