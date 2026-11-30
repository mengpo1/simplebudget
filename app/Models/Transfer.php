<?php

namespace App\Models;

use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * An internal transfer between the user's own accounts (AD-003): one or two transactions ("legs").
 *
 * Two legs: one per account, opposite amounts. One leg: the other account is not tracked, or its
 * line is not known yet. A transfer is certain once confirmed_at is set; until then it is only a
 * hypothesis and its legs still count as income or expense (docs/FINANCE.md, R-05 and R-06).
 *
 * @property int $id
 * @property CarbonImmutable|null $confirmed_at
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class Transfer extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['confirmed_at' => 'immutable_datetime'];
    }

    /**
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    /**
     * Records a transfer entered by the user: both legs are created together, so it is certain.
     */
    public static function between(Account $from, Account $to, int $amountCents, DateTimeInterface $bookedOn, string $label): self
    {
        if ($amountCents <= 0) {
            throw new DomainException('Le montant d’un virement est strictement positif.');
        }
        if ($from->is($to)) {
            throw new DomainException('Un virement relie deux comptes différents.');
        }
        Gate::authorize('update', $from);
        Gate::authorize('update', $to);

        return DB::transaction(function () use ($from, $to, $amountCents, $bookedOn, $label) {
            $transfer = new self;
            $transfer->confirmed_at = CarbonImmutable::now();
            $transfer->save();

            foreach ([[$from, -$amountCents], [$to, $amountCents]] as [$account, $signedAmount]) {
                $leg = new Transaction(['amount_cents' => $signedAmount, 'booked_on' => $bookedOn, 'label' => $label]);
                $leg->account_id = $account->id;
                $leg->transfer_id = $transfer->id;
                $leg->save();
            }

            return $transfer;
        });
    }

    /**
     * Links two existing transactions as the two legs of one transfer.
     * $confirmed is false when the link is a proposal that the user has not validated yet.
     */
    public static function link(Transaction $first, Transaction $second, bool $confirmed): self
    {
        return DB::transaction(function () use ($first, $second, $confirmed) {
            // Re-read both lines under lock, through the visibility scope: a line the current user
            // cannot see does not exist for them.
            $legs = Transaction::query()->whereKey([$first->id, $second->id])->lockForUpdate()->get();

            if ($legs->count() !== 2) {
                throw new DomainException('Les deux transactions à relier doivent exister et être accessibles.');
            }
            [$a, $b] = [$legs[0], $legs[1]];
            if ($a->transfer_id !== null || $b->transfer_id !== null) {
                throw new DomainException('Une transaction ne peut appartenir qu’à un seul virement.');
            }
            if ($a->account_id === $b->account_id) {
                throw new DomainException('Un virement relie deux comptes différents.');
            }
            if ($a->amount_cents === 0 || $a->amount_cents !== -$b->amount_cents) {
                throw new DomainException('Les deux lignes d’un virement ont des montants opposés et non nuls.');
            }
            Gate::authorize('update', $a->account);
            Gate::authorize('update', $b->account);

            $transfer = new self;
            $transfer->confirmed_at = $confirmed ? CarbonImmutable::now() : null;
            $transfer->save();
            Transaction::query()->whereKey([$a->id, $b->id])->update(['transfer_id' => $transfer->id]);

            return $transfer;
        });
    }

    /**
     * Marks one transaction as a transfer whose other leg is unknown (account not tracked, or line
     * not imported yet). Unless $confirmed, it remains a hypothesis and still counts in the flows.
     */
    public static function ofSingleLeg(Transaction $leg, bool $confirmed): self
    {
        return DB::transaction(function () use ($leg, $confirmed) {
            $leg = Transaction::query()->whereKey($leg->id)->lockForUpdate()->first();

            if ($leg === null) {
                throw new DomainException('La transaction doit exister et être accessible.');
            }
            if ($leg->transfer_id !== null) {
                throw new DomainException('Une transaction ne peut appartenir qu’à un seul virement.');
            }
            Gate::authorize('update', $leg->account);

            $transfer = new self;
            $transfer->confirmed_at = $confirmed ? CarbonImmutable::now() : null;
            $transfer->save();
            Transaction::query()->whereKey($leg->id)->update(['transfer_id' => $transfer->id]);

            return $transfer;
        });
    }

    /**
     * The user validates a suspected transfer: from now on its legs are neither income nor expense.
     */
    public function confirm(): void
    {
        $this->authorizeOnEveryLeg();
        $this->confirmed_at ??= CarbonImmutable::now();
        $this->save();
    }

    /**
     * Undoes the link: the transactions remain and count again as ordinary income or expense.
     */
    public function dissolve(): void
    {
        $this->authorizeOnEveryLeg();
        $this->delete();
    }

    /**
     * Acting on a transfer requires access to all its legs, including one in an account the
     * current user cannot see: then the action is refused without revealing why.
     */
    private function authorizeOnEveryLeg(): void
    {
        $everyLeg = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('transfer_id', $this->id)->count();
        $visibleLegs = $this->transactions()->with('account')->get();

        if ($visibleLegs->count() !== $everyLeg) {
            throw new DomainException('Ce virement ne peut pas être modifié.');
        }
        $visibleLegs->each(fn (Transaction $leg) => Gate::authorize('update', $leg->account));
    }
}
