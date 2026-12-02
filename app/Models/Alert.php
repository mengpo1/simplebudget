<?php

namespace App\Models;

use App\Enums\AlertState;
use App\Enums\AlertType;
use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * Something the detection found on one account, for a person who sees that account to check
 * (docs/FINANCE.md R-26): a recurring expense, a subscription, a price that went up, a payment or a
 * month of a category out of the ordinary. It stays inside the application (DF-023): no mail, no
 * message, no outside service.
 *
 * It belongs to its account: who sees the account sees it, and nobody else; it is worked out from
 * the lines of that account alone. Its fingerprint names the fact it is about, so that the same
 * fact never makes two alerts, whatever is imported or worked out again.
 *
 * @property string $id
 * @property string $account_id
 * @property AlertType $type
 * @property string $fingerprint
 * @property string|null $recurrence_id
 * @property string|null $transaction_id
 * @property string|null $category_id
 * @property CarbonImmutable $occurred_on
 * @property int $amount_cents
 * @property array<string, mixed> $details
 * @property AlertState $state
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class Alert extends Model
{
    use IdentifiedByUuid;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AlertType::class,
            'state' => AlertState::class,
            'details' => 'array',
            'occurred_on' => 'immutable_date',
            'amount_cents' => 'integer',
            'decided_at' => 'immutable_datetime',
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
     * @return BelongsTo<Recurrence, $this>
     */
    public function recurrence(): BelongsTo
    {
        return $this->belongsTo(Recurrence::class);
    }

    /**
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * The alerts that still stand: one about a line that was removed is not shown while the line
     * is — it comes back with the line.
     *
     * @param  Builder<Alert>  $query
     */
    public function scopeStanding(Builder $query): void
    {
        $query->where(fn (Builder $alert) => $alert
            ->whereNull($this->qualifyColumn('transaction_id'))
            ->orWhereIn($this->qualifyColumn('transaction_id'), Transaction::query()->select('transactions.id')));
    }

    /**
     * What a person made of it; the decision keeps its author and its moment.
     */
    public function decide(AlertState $state): void
    {
        $author = Auth::user();
        $this->state = $state;
        $this->decided_by = $state === AlertState::Open || ! $author instanceof User ? null : $author->id;
        $this->decided_at = $state === AlertState::Open ? null : CarbonImmutable::now();
        $this->save();
    }
}
