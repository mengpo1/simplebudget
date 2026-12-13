<?php

namespace App\Models;

use App\Enums\RowMatch;
use App\Enums\RowOutcome;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an imported statement: what the bank said (kept as it was, whatever happens to the
 * transaction later), how it compares with the register, what the user decided and what was done.
 * Visible like its import.
 *
 * @property int $id
 * @property string $import_id
 * @property int $position
 * @property CarbonImmutable|null $booked_on
 * @property int|null $amount_cents
 * @property string $label
 * @property string|null $reference
 * @property array<string, string> $raw
 * @property string|null $error
 * @property RowMatch|null $classification
 * @property list<string>|null $candidates
 * @property string|null $decision
 * @property RowOutcome|null $outcome
 * @property string|null $transaction_id
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class ImportRow extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'booked_on' => 'immutable_date',
            'amount_cents' => 'integer',
            'raw' => 'array',
            'candidates' => 'array',
            'classification' => RowMatch::class,
            'outcome' => RowOutcome::class,
        ];
    }

    /**
     * The transaction this line created or was tied to, even removed since.
     *
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class)->withTrashed();
    }

    /**
     * What confirming the import does with this line: the default of its classification, unless
     * the user chose otherwise. Null while a choice is required and missing.
     */
    public function planned(): ?RowOutcome
    {
        return self::plan($this->classification, $this->decision, $this->tiedToRemoved());
    }

    /**
     * Whether the user tied this ambiguous line to a transaction that is removed: the operation the
     * bank gives again was deleted before, and is not recreated (R-16). Read as the register is now.
     */
    public function tiedToRemoved(): bool
    {
        return $this->classification === RowMatch::Ambiguous && $this->decision === 'match' && $this->transaction_id !== null
            && $this->transaction?->trashed() === true;
    }

    /**
     * The one rule behind planned(), usable on plain values (a summary over thousands of lines).
     * $removed: the transaction an ambiguous line is tied to is removed (tiedToRemoved()).
     */
    public static function plan(?RowMatch $classification, ?string $decision, bool $removed = false): ?RowOutcome
    {
        return match ($classification) {
            RowMatch::Invalid => RowOutcome::Invalid,
            RowMatch::Certain => RowOutcome::Duplicate,
            // Never recreated silently: only when asked.
            RowMatch::Deleted => $decision === 'create' ? RowOutcome::Created : RowOutcome::Skipped,
            RowMatch::Probable => match ($decision) {
                'create' => RowOutcome::Created,
                'skip' => RowOutcome::Skipped,
                default => RowOutcome::Matched,
            },
            RowMatch::Ambiguous => match ($decision) {
                'create' => RowOutcome::Created,
                'skip' => RowOutcome::Skipped,
                // Tied to a transaction deleted before: like a line deleted before and not recreated, set aside (R-16).
                'match' => $removed ? RowOutcome::Skipped : RowOutcome::Matched,
                default => null,
            },
            RowMatch::New => $decision === 'skip' ? RowOutcome::Skipped : RowOutcome::Created,
            null => null,
        };
    }

    /**
     * The existing transaction the line will be tied to, when it creates none. An ambiguous line keeps
     * the transaction its user chose, removed or not: set aside, it still says which operation it was.
     */
    public function target(): ?string
    {
        if ($this->classification === RowMatch::Ambiguous && $this->decision === 'match') {
            return $this->transaction_id;
        }

        return match ($this->planned()) {
            RowOutcome::Duplicate => $this->candidates[0] ?? null,
            RowOutcome::Matched => $this->candidates[0] ?? null,
            default => null,
        };
    }
}
