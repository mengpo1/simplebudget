<?php

namespace App\Models;

use App\Enums\CategorySource;
use App\Enums\HealthPayer;
use App\Enums\TransactionNature;
use App\Finance\Money;
use App\Health\Coverage;
use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * A health refund set against a medical expense (REQ-19, AD-022): a relation between two lines that
 * are already in the register — the expense paid, the money received back — with the part of the
 * second that covers the first. It writes no movement and changes neither the amount nor the day of
 * any line: this is no split between categories (DF-001). An expense may receive several refunds;
 * a refund may cover several expenses.
 *
 * It is visible to whoever sees both lines, and to nobody else (VisibleToCurrentUser, DF-016): what
 * is left to pay of an expense is worked out by each reader from the refunds that reader sees. Two
 * rules keep what one person cannot see out of every answer given to them:
 * - on the side of the refund, the accounts allowed (allowedBetween()) make every relation of a
 *   refund visible to whoever may act on that refund: the check that a refund is never set against
 *   more than was received reads all of them, and tells nothing new;
 * - on the side of the expense, no check depends on a relation the person acting does not see:
 *   an expense is set against refunds up to what is left of it as that person sees it, and is
 *   changed, removed and restored whatever is set against it.
 *
 * Undone, a relation is marked, never erased: the history stays, with its authors. One undoing has
 * no author: when a person changes household, the relations between their private lines and lines
 * they no longer see are undone with the change itself (App\Households\Transition, AD-024).
 *
 * @property string $id
 * @property string $expense_id
 * @property string $refund_id
 * @property int $amount_cents
 * @property int $created_by
 * @property CarbonImmutable|null $undone_at
 * @property int|null $undone_by null while the relation holds, and when a change of household undid it
 * @property CarbonImmutable $created_at
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class Reimbursement extends Model
{
    use IdentifiedByUuid;

    /** The same answer whether a line is unknown, removed, or on an account the person acting does not see. */
    private const NOT_FOUND = 'La dépense et le remboursement à associer doivent exister et vous être accessibles.';

    /**
     * What attach() wrote in the register beside the relation, told once to the person who set it and
     * never stored: null when it wrote the category of neither line; otherwise how many other lines
     * of the same labels followed the categories it turned into choices made by hand (R-18).
     */
    public ?int $followed = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'undone_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /**
     * The expense, even removed since: its relations are kept, and shown on the refund they still take from.
     *
     * @return BelongsTo<Transaction, $this>
     */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'expense_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Transaction, $this>
     */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'refund_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function undoer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by');
    }

    /**
     * The relations that hold: those nobody undid.
     *
     * @param  Builder<Reimbursement>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('undone_at'));
    }

    /**
     * The accounts a medical expense and its refund may be on, among accounts one person acts on
     * (AD-022): two private accounts of one owner; two joint accounts of one household; or a joint
     * account for the expense and a private one — of the person acting — for the refund. An expense
     * of a private account refunded on a joint account is not handled: put off by the owner of the project.
     */
    public static function allowedBetween(Account $expenseOn, Account $refundOn): bool
    {
        return $expenseOn->sharesAudienceWith($refundOn) || ($expenseOn->isJoint() && ! $refundOn->isJoint());
    }

    /**
     * A person sets a refund received against a medical expense, for an amount — or corrects the
     * amount already set between these two lines: there is never a second relation for one pair,
     * the earlier one is marked as undone by whoever corrects it, and stays in the history.
     *
     * Everything is read again under the lock of both lines, taken in the order of their identifiers.
     * The refund then says what it is: unless it already is in a category of health expenses, it
     * takes the category of the expense (R-18, R-19) — from then on it lowers the health expenses of
     * the month it was received in, and is no income. Its day does not move.
     *
     * Setting one line against the other is a person saying what both are: the category each of them
     * then carries becomes a choice made by hand, with its version, when it was only learned or named
     * by the dictionary. Otherwise a choice made later for another line of the same label would take
     * it away from this one, of which nobody said anything: the refund would be income again, or the
     * expense would leave the follow-up. Like any choice made by hand, this one teaches (R-18): the
     * other lines of the same label that nobody classified follow, and $followed counts them.
     *
     * One line is left as it is: the expense of a joint account set against a refund received on a
     * private account. Its other readers do not see that relation (DF-016), and nothing of it is
     * written on a line they read — not even a version.
     *
     * Classified elsewhere afterwards by a person, a refund no longer counts as a refund of anything
     * (Coverage::refunded()) while its relations still take their part of it, until they are undone.
     */
    public static function attach(Transaction $expense, Transaction $refund, int $cents, ?HealthPayer $payer = null): self
    {
        $author = self::actor();

        return DB::transaction(function () use ($expense, $refund, $cents, $payer, $author) {
            // Through the visibility filter: a line the current user does not see does not exist for them.
            Transaction::query()->whereKey([$expense->id, $refund->id])->orderBy('transactions.id')->lockForUpdate()->get(['transactions.id']);
            $lines = Transaction::query()->withNature()->with(['account', 'category'])->whereKey([$expense->id, $refund->id])->get()->keyBy('id');
            [$expense, $refund] = [$lines->get($expense->id), $lines->get($refund->id)];
            if ($expense === null || $refund === null || $expense->is($refund)) {
                throw new DomainException(self::NOT_FOUND);
            }
            Gate::authorize('update', $expense->account);
            Gate::authorize('update', $refund->account);
            if (! self::allowedBetween($expense->account, $refund->account)) {
                throw new DomainException('Ces deux opérations ne peuvent pas être associées : une dépense d’un compte privé ne s’associe pas à un remboursement reçu sur un compte joint.');
            }

            // What happened only: a line dated after today justifies nothing before its day (AD-022).
            if ($expense->isFutureDated() || $refund->isFutureDated()) {
                throw new DomainException('Une opération datée après aujourd’hui ne s’associe pas avant son jour : elle ne justifie encore ni une dépense, ni un remboursement reçu.');
            }
            if ($expense->amount_cents >= 0 || $expense->nature() !== TransactionNature::Expense) {
                throw new DomainException('Seule une dépense — une sortie d’argent ordinaire, hors virement — reçoit un remboursement.');
            }
            // Care that may be paid back: not the premium of a mutual insurance, which is a health expense of the bank side only.
            if ($expense->category !== null && $expense->category->code === Coverage::PREMIUMS) {
                throw new DomainException('Une cotisation de mutuelle n’est pas une dépense de soin : elle ne reçoit pas de remboursement.');
            }
            if (! Coverage::care()->whereKey($expense->category_id)->exists()) {
                throw new DomainException('Classez d’abord cette opération en Santé : seule une dépense de santé reçoit un remboursement.');
            }
            if ($refund->amount_cents <= 0 || ! in_array($refund->nature(), [TransactionNature::Income, TransactionNature::Expense], true)) {
                throw new DomainException('Un remboursement est une somme reçue : une entrée d’argent ordinaire, hors virement confirmé.');
            }
            if ($cents <= 0) {
                throw new DomainException('Le montant associé est strictement positif.');
            }

            // The relation these two lines already have, if any: whoever sees both lines sees it.
            $current = self::query()->active()->where('expense_id', $expense->id)->where('refund_id', $refund->id)->lockForUpdate()->first();
            $already = $current === null ? 0 : $current->amount_cents;
            // Never more than was received: every relation of the refund counts, whatever became of its expense.
            $available = $refund->amount_cents - self::consumed($refund->id) + $already;
            if ($cents > $available) {
                throw new DomainException('Ce remboursement n’a que '.Money::format(max(0, $available)).' de disponible : il ne s’associe jamais au-delà du montant reçu.');
            }
            // Never more than is left of the expense — as the person acting sees it, and no further. What is already
            // set between the two is in that count only while the refund is classified as health (Coverage::refunded()).
            $classified = Coverage::family()->whereKey($refund->category_id)->exists();
            $left = -$expense->amount_cents - Coverage::refunded(Transaction::query()->whereKey($expense->id))->get($expense->id, 0) + ($classified ? $already : 0);
            if ($cents > $left) {
                throw new DomainException($left <= 0
                    ? 'Cette dépense est déjà entièrement remboursée.'
                    : 'Le reste à charge de cette dépense est de '.Money::format($left).' : seul ce montant s’associe, le surplus du remboursement reste disponible.');
            }

            if ($current !== null && $current->amount_cents === $cents) {
                $relation = $current;
            } else {
                // A corrected amount: the earlier relation is marked as undone by whoever corrects it, and the new one takes its place.
                $current?->markUndone($author);
                $relation = new self;
                $relation->forceFill(['expense_id' => $expense->id, 'refund_id' => $refund->id, 'amount_cents' => $cents, 'created_by' => $author->id])->save();
            }

            // A person says that this sum is a refund: it is classified as one, or it would count as income too (INV-14).
            // And what each line is classified as is from now on that person's choice, which no later choice made for
            // another line of the same label undoes (R-18).
            $ofExpense = 'La catégorie de cette dépense est archivée : remettez-la en service, ou reclassez la dépense, avant d’y associer un remboursement.';
            $choices = $classified
                ? [[$refund, $refund->category, 'La catégorie de ce remboursement est archivée : remettez-la en service, ou reclassez-le, avant de l’associer.']]
                : [[$refund, $expense->category, $ofExpense]];
            // Never on a joint expense for a refund its other readers do not see: no trace of it there (DF-016).
            if ($expense->account->sharesAudienceWith($refund->account)) {
                $choices[] = [$expense, $expense->category, $ofExpense];
            }
            $followed = null;
            foreach ($choices as [$line, $category, $archived]) {
                if ($category !== null && $line->category_id === $category->id && $line->category_source === CategorySource::Manual) {
                    continue;
                }
                // A category out of service is chosen for no line (R-17): the refusal undoes the relation written above.
                if ($category === null || $category->isArchived()) {
                    throw new DomainException($archived);
                }
                $followed = ($followed ?? 0) + $line->categorise($category);
            }
            $relation->followed = $followed;
            if ($payer !== null) {
                HealthFollowup::paidBy($refund, $payer);
            }

            return $relation;
        });
    }

    /**
     * A person undoes the relation: it is marked, with its author and its moment, and takes nothing
     * more from the refund. The lines stay what they are — the refund keeps its category.
     */
    public function undo(): void
    {
        $author = self::actor();

        DB::transaction(function () use ($author) {
            // Lines first, in the order of their identifiers, then the relation: the order of attach().
            $lines = Transaction::withTrashed()->with('account')->whereKey([$this->expense_id, $this->refund_id])->orderBy('transactions.id')->lockForUpdate()->get();
            $own = self::query()->active()->whereKey($this->id)->lockForUpdate()->first();
            if ($own === null || $lines->count() !== 2) {
                throw new DomainException('Cette association n’existe pas, ou le remboursement a déjà été dissocié.');
            }
            $lines->each(fn (Transaction $line) => Gate::authorize('update', $line->account));
            $own->markUndone($author);
            $this->setRawAttributes($own->getAttributes(), true);
        });
    }

    /**
     * What is already set against expenses of a refund: every relation that holds, whatever became
     * of its expense — removed, or no longer a medical expense, it takes its part until it is undone.
     *
     * Read without the visibility filter: a refund is never set against more than was received,
     * whoever looks (AD-022). Under the rule of accounts (allowedBetween()), whoever may act on a
     * refund sees every relation of it: the figure tells them nothing they cannot read. Not an entry
     * point: called for a refund the current user is acting on.
     *
     * @internal
     */
    public static function consumed(string $refundId): int
    {
        return (int) self::withoutGlobalScope(VisibleToCurrentUser::class)->active()->where('refund_id', $refundId)->sum('amount_cents');
    }

    /**
     * The same figure for each line of an outer query on the register (see consumed()).
     *
     * @return string an SQL expression giving cents for the "transactions" row at hand
     */
    public static function consumedSql(): string
    {
        return 'coalesce((select sum(reimbursements.amount_cents) from reimbursements where reimbursements.refund_id = transactions.id and reimbursements.undone_at is null), 0)';
    }

    /**
     * A refund received keeps at least what is set against expenses, and its sign, while these
     * relations hold: otherwise more would be set against expenses than was received. Whoever
     * changes a refund sees every relation of it (allowedBetween()): the refusal tells nothing new.
     * Called by Transaction when an amount changes, once the line is locked.
     *
     * @internal
     */
    public static function holdRefund(Transaction $line): void
    {
        $consumed = self::consumed($line->id);
        if ($consumed > 0 && $line->amount_cents < $consumed) {
            throw new DomainException('Cette somme est associée à des dépenses de santé pour '.Money::format($consumed).' : dissociez-la d’abord de ces dépenses (page « Santé et remboursements »), ou gardez un montant d’au moins '.Money::format($consumed).'.');
        }
    }

    private function markUndone(User $author): void
    {
        $this->forceFill(['undone_at' => CarbonImmutable::now(), 'undone_by' => $author->id])->save();
    }

    private static function actor(): User
    {
        $author = Auth::user();
        if (! $author instanceof User) {
            throw new AuthorizationException;
        }

        return $author;
    }
}
