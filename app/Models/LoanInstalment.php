<?php

namespace App\Models;

use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One instalment of the schedule of a loan (REQ-20, AD-022): the day it is due, what part of it
 * repays the principal, what part is interest, insurance or fees, and what is left to repay after
 * it. It is a line of a schedule, never a line of the register: it may be due on a day to come, it
 * counts in no total, and it is never paid without a real payment — one line of the register, of
 * the account of its loan, that a person set against it (Loan::match()).
 *
 * Where its figures come from is kept with it: worked out here — an estimate —, read from a file of
 * the lender, or entered by hand. It follows its loan: who sees the account of the loan sees it.
 * Every rule that writes one is in Loan.
 *
 * @property string $id
 * @property string $loan_id
 * @property int $number
 * @property CarbonImmutable $due_on
 * @property int $principal_cents
 * @property int $interest_cents
 * @property int $insurance_cents
 * @property int $fees_cents
 * @property int $balance_after_cents
 * @property string $source computed, imported or manual
 * @property string|null $transaction_id
 * @property int|null $matched_by
 * @property CarbonImmutable|null $matched_at
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class LoanInstalment extends Model
{
    use IdentifiedByUuid;

    /** Where the figures of an instalment come from, as the screens say it. */
    public const SOURCES = ['computed' => 'calculée (estimation)', 'imported' => 'fournie par le prêteur', 'manual' => 'corrigée à la main'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'due_on' => 'immutable_date',
            'principal_cents' => 'integer',
            'interest_cents' => 'integer',
            'insurance_cents' => 'integer',
            'fees_cents' => 'integer',
            'balance_after_cents' => 'integer',
            'matched_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Loan, $this>
     */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    /**
     * What is expected to be paid for it: its four parts.
     */
    public function total(): int
    {
        return $this->principal_cents + $this->interest_cents + $this->insurance_cents + $this->fees_cents;
    }
}
