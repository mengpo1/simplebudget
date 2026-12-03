<?php

namespace App\Models;

use App\Enums\TransactionKind;
use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Recurring\Detector;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * An internal transfer (AD-003): one or two transactions ("legs") linked by the person who declared it.
 *
 * Two legs: one per account, opposite amounts. One leg: the other account is not tracked, or its
 * line is not known yet. A transfer is certain once confirmed_at is set. Until then it is only a
 * hypothesis: its legs stay ordinary lines, nothing is locked, and changing a leg or linking it
 * elsewhere simply drops the hypothesis.
 *
 * How a leg of a confirmed transfer counts depends on the accounts under analysis, not on this
 * record (App\Finance\Flows; docs/FINANCE.md R-06, R-07, R-10). The record itself is visible to
 * its author only, who alone may confirm or undo it. For anyone else, a line they see behaves the
 * same whether its other leg is hidden from them, untracked or unknown: no answer of this class
 * tells these cases apart.
 *
 * A record never stays with an author who lost access to one of its lines: when a person changes
 * household, their transfers that reach an account they no longer see are split or handed to the
 * holder of that account, with the change itself (App\Households\Transition, AD-024).
 *
 * @property string $id
 * @property int $created_by
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $removed_at
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class Transfer extends Model
{
    use IdentifiedByUuid;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['confirmed_at' => 'immutable_datetime', 'removed_at' => 'immutable_datetime'];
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
     * Both legs carry the label given by the user, and nothing else: no text is derived from the
     * other account.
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
            $legs = [];
            foreach ([[$from, -$amountCents], [$to, $amountCents]] as [$account, $signedAmount]) {
                $leg = new Transaction(['amount_cents' => $signedAmount, 'booked_on' => $bookedOn, 'label' => $label]);
                $leg->account_id = $account->id;
                $leg->save();
                $legs[] = $leg->id;
            }

            return self::declare(true, $legs);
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
            self::assertPair($a, $b);
            Gate::authorize('update', $a->account);
            Gate::authorize('update', $b->account);
            if (! self::dropHypotheses([$a->transfer_id, $b->transfer_id])) {
                throw new DomainException('Une de ces transactions fait déjà partie d’un virement confirmé.');
            }

            return self::declare($confirmed, [$a->id, $b->id]);
        });
    }

    /**
     * Marks one transaction as a transfer whose other leg is unknown (account not tracked, or line
     * not imported yet). Unless $confirmed, it remains a hypothesis and the line stays ordinary.
     */
    public static function ofSingleLeg(Transaction $leg, bool $confirmed): self
    {
        return DB::transaction(function () use ($leg, $confirmed) {
            $leg = Transaction::query()->whereKey($leg->id)->lockForUpdate()->first();

            if ($leg === null) {
                throw new DomainException('La transaction doit exister et être accessible.');
            }
            if ($leg->amount_cents === 0) {
                throw new DomainException('La ligne d’un virement a un montant non nul.');
            }
            if ($leg->kind !== TransactionKind::Ordinary) {
                throw new DomainException('Un ajustement ne fait pas partie d’un virement.');
            }
            Gate::authorize('update', $leg->account);
            if (! self::dropHypotheses([$leg->transfer_id])) {
                throw new DomainException('Cette transaction fait déjà partie d’un virement confirmé.');
            }

            return self::declare($confirmed, [$leg->id]);
        });
    }

    /**
     * The author validates a suspected transfer: from now on its legs are neither income nor expense.
     */
    public function confirm(): void
    {
        DB::transaction(function () {
            // What held when the hypothesis was made must still hold when it becomes binding.
            $legs = $this->authorizeManaging();
            if ($legs->count() === 2) {
                self::assertPair($legs[0], $legs[1]);
            } elseif ($legs->count() !== 1 || $legs[0]->amount_cents === 0) {
                throw new DomainException('Un virement relie une ou deux transactions de montant non nul.');
            }
            $this->confirmed_at ??= CarbonImmutable::now();
            $this->save();
            Detector::due($legs->pluck('account_id')->all());
        });
    }

    /**
     * Undoes the link: the transactions remain and count again as ordinary income or expense.
     */
    public function dissolve(): void
    {
        DB::transaction(function () {
            $this->authorizeManaging();
            $this->unlink();
        });
    }

    /**
     * The author corrects a transfer: amount and label change on both lines at once, or not at
     * all (AD-012). A date, when given, is set on both lines; without one, each line keeps its own
     * date, which may differ from the other's. The lines keep their history; the transfer record
     * is replaced by a new one.
     */
    public function amend(int $amountCents, ?DateTimeInterface $bookedOn, string $label): self
    {
        if ($amountCents <= 0) {
            throw new DomainException('Le montant d’un virement est strictement positif.');
        }

        return DB::transaction(function () use ($amountCents, $bookedOn, $label) {
            $legs = $this->authorizeManaging();
            if (! $this->isConfirmed() || $legs->count() !== 2) {
                throw new DomainException('Seul un virement confirmé entre deux comptes se corrige ainsi.');
            }

            $this->unlink();   // both lines become ordinary for a moment
            foreach ($legs as $leg) {
                $leg->refresh()->update([
                    'amount_cents' => $leg->amount_cents > 0 ? $amountCents : -$amountCents,
                    'booked_on' => $bookedOn ?? $leg->booked_on,
                    'label' => $label,
                ]);
            }

            return self::declare(true, $legs->modelKeys());
        });
    }

    /**
     * The author adds the missing line to a transfer that had only one: the line of the other
     * account, once it is known (imported, for instance). The transfer record is replaced by a
     * new one, certain or suspected like the first.
     */
    public function complete(Transaction $other): self
    {
        return DB::transaction(function () use ($other) {
            $legs = $this->authorizeManaging();
            if ($legs->count() !== 1) {
                throw new DomainException('Ce virement a déjà ses deux lignes.');
            }
            $confirmed = $this->isConfirmed();
            $this->unlink();

            return self::link($legs[0]->refresh(), $other, $confirmed);
        });
    }

    /**
     * The author removes a transfer: its lines are removed together, or nothing changes. A
     * confirmed transfer stays on record, marked as removed, with its lines still tied to it:
     * restoreRemoved() brings back the transfer whole. A hypothesis is simply dropped.
     */
    public function remove(): void
    {
        DB::transaction(function () {
            $legs = $this->authorizeManaging();
            if ($this->isConfirmed()) {
                self::query()->whereKey($this->id)->toBase()->update(['removed_at' => CarbonImmutable::now()]);
            } else {
                $this->unlink();
            }
            $legs->each(fn (Transaction $leg) => $leg->refresh()->delete());
        });
    }

    /**
     * The author brings back a transfer they removed: both lines return together, still tied and
     * still certain, or nothing changes. A line of a removed transfer never comes back alone.
     */
    public function restoreRemoved(): void
    {
        DB::transaction(function () {
            $everyLeg = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->onlyTrashed()->where('transfer_id', $this->id)->orderBy('id')->lockForUpdate()->pluck('id');
            $own = self::query()->whereKey($this->id)->whereNotNull('removed_at')->lockForUpdate()->first();
            $visibleLegs = Transaction::onlyTrashed()->where('transfer_id', $this->id)->with('account')->orderBy('id')->get();

            if ($own === null || $visibleLegs->isEmpty() || $visibleLegs->count() !== $everyLeg->count()) {
                throw new DomainException('Ce virement n’existe pas ou ne peut pas être modifié.');
            }
            $visibleLegs->each(fn (Transaction $leg) => Gate::authorize('update', $leg->account));

            self::query()->whereKey($this->id)->toBase()->update(['removed_at' => null]);
            $visibleLegs->each(fn (Transaction $leg) => $leg->restore());
        });
    }

    /**
     * Whether this transfer was removed with its lines. Like dropHypotheses(), not an entry point:
     * Transaction asks it about the link of a line the current user is changing.
     *
     * @internal
     */
    public static function isRemoved(string $transferId): bool
    {
        return self::withoutGlobalScope(VisibleToCurrentUser::class)->whereKey($transferId)->whereNotNull('removed_at')->exists();
    }

    /**
     * Removes the transfer record; the database then unlinks its lines. By a query, not through
     * this instance: what it remembers of an earlier, cancelled attempt must not matter.
     */
    private function unlink(): void
    {
        Detector::due(Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('transfer_id', $this->id)->toBase()->pluck('account_id')->all());
        self::query()->whereKey($this->id)->delete();
    }

    /**
     * Frees lines from the hypotheses that hold them: a hypothesis never locks anything.
     * False when one of these transfers is confirmed; then the caller must refuse.
     *
     * Works on every transfer, visible or not: it is not an entry point. Only Transfer and
     * Transaction call it, with identifiers read from lines the current user is changing; no
     * screen may hand it an identifier chosen by a user.
     *
     * @internal
     *
     * @param  array<string|null>  $transferIds
     */
    public static function dropHypotheses(array $transferIds): bool
    {
        $ids = array_values(array_unique(array_filter($transferIds)));
        if ($ids === []) {
            return true;
        }

        self::withoutGlobalScope(VisibleToCurrentUser::class)->whereKey($ids)->whereNull('confirmed_at')->delete();

        // Whatever is left is confirmed.
        return ! self::withoutGlobalScope(VisibleToCurrentUser::class)->whereKey($ids)->exists();
    }

    /**
     * The only place where lines are tied to a transfer. A plain query writes the link, so the
     * dates of a line never change with it: nothing on a line tells when, or whether, it was linked.
     *
     * @param  array<int, string>  $legs  lines the caller has just created or holds under lock
     */
    private static function declare(bool $confirmed, array $legs): self
    {
        $author = Auth::user();
        if (! $author instanceof User) {
            throw new AuthorizationException;
        }

        $transfer = new self;
        $transfer->created_by = $author->id;
        $transfer->confirmed_at = $confirmed ? CarbonImmutable::now() : null;
        $transfer->save();
        Transaction::query()->whereKey($legs)->toBase()->update(['transfer_id' => $transfer->id]);
        // Lines of a transfer are no expense: what is read in the register of their accounts is due again (R-27).
        Detector::due(Transaction::query()->whereKey($legs)->toBase()->pluck('account_id')->all());

        return $transfer;
    }

    private static function assertPair(Transaction $a, Transaction $b): void
    {
        if ($a->account_id === $b->account_id) {
            throw new DomainException('Un virement relie deux comptes différents.');
        }
        if ($a->amount_cents === 0 || $a->amount_cents !== -$b->amount_cents) {
            throw new DomainException('Les deux lignes d’un virement ont des montants opposés et non nuls.');
        }
        if ($a->kind !== TransactionKind::Ordinary || $b->kind !== TransactionKind::Ordinary) {
            throw new DomainException('Un ajustement ne fait pas partie d’un virement.');
        }
    }

    /**
     * Only the author may confirm or undo a transfer, and only while all its legs are in accounts
     * they still have access to. Every refusal is the same one, whatever its reason.
     * Returns the legs, locked until the end of the current database transaction.
     *
     * @return Collection<int, Transaction>
     */
    private function authorizeManaging(): Collection
    {
        // Lines first, then the transfer: the same order as every other write, so that two of them
        // wait for each other instead of blocking each other.
        $everyLeg = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('transfer_id', $this->id)->orderBy('id')->lockForUpdate()->pluck('id');
        // Scoped read under lock: for anyone but its author, the transfer does not exist.
        $own = self::query()->whereKey($this->id)->whereNull('removed_at')->lockForUpdate()->first();
        $visibleLegs = $this->transactions()->with('account')->orderBy('id')->get();

        if ($own === null || $visibleLegs->count() !== $everyLeg->count()) {
            throw new DomainException('Ce virement n’existe pas ou ne peut pas être modifié.');
        }
        $visibleLegs->each(fn (Transaction $leg) => Gate::authorize('update', $leg->account));

        return $visibleLegs;
    }
}
