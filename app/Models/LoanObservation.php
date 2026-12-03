<?php

namespace App\Models;

use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What is left to repay of a loan as its lender said it, on one day (AD-024, B): an amount a person
 * read in a document of the lender and entered with its day — the principal owed at the end of that
 * day. A loan has as many as were entered, one for a day; each is corrected and removed, and every
 * such decision is kept in the history of the loan with its author, its moment, and the value
 * before and after.
 *
 * It is no line of the register and makes none, and it enters no total of App\Finance. What it
 * changes is what is kept as left to repay from its day on (App\Loans\Overview::outstandingOn()).
 * It follows its loan: who sees the account of the loan sees it. Every rule that writes one is in Loan.
 *
 * @property string $id
 * @property string $loan_id
 * @property CarbonImmutable $observed_on
 * @property int $principal_cents
 * @property int $created_by
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class LoanObservation extends Model
{
    use IdentifiedByUuid;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['observed_on' => 'immutable_date', 'principal_cents' => 'integer'];
    }

    /**
     * @return BelongsTo<Loan, $this>
     */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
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
