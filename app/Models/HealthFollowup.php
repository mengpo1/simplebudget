<?php

namespace App\Models;

use App\Enums\HealthPayer;
use App\Enums\TransactionKind;
use App\Health\Coverage;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * What a person says of the health follow-up of one line of the register (REQ-19): of a refund
 * received, who paid it; of a medical expense, what is still expected back and whether its
 * follow-up is over. Nothing else: no diagnosis, no document, no number.
 *
 * What is expected is typed in by a person and stays a note: neither income, nor a claim, nor a
 * line of the register; no rate of refund is ever worked out. A follow-up may be ended while part
 * of the expense is still unpaid back, and opened again.
 *
 * It follows its line: who sees the line sees it, and who may write on the account of the line writes it.
 *
 * @property string $transaction_id
 * @property HealthPayer|null $payer
 * @property int|null $expected_cents
 * @property CarbonImmutable|null $closed_at
 * @property int|null $closed_by
 * @property int $updated_by
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class HealthFollowup extends Model
{
    protected $primaryKey = 'transaction_id';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['payer' => HealthPayer::class, 'expected_cents' => 'integer', 'closed_at' => 'immutable_datetime'];
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    /**
     * What a person still expects back for a medical expense, or nothing (null): a note.
     */
    public static function expect(Transaction $expense, ?int $cents): self
    {
        if ($cents !== null && $cents < 0) {
            throw new DomainException('Un remboursement attendu est un montant positif, ou rien.');
        }

        return self::write($expense, medical: true, say: fn (self $followup) => $followup->forceFill(['expected_cents' => $cents]));
    }

    /**
     * The follow-up of a medical expense is over: nothing more is expected, whatever is left to pay.
     */
    public static function close(Transaction $expense): self
    {
        return self::write($expense, medical: true, say: fn (self $followup, User $author) => $followup->forceFill(['closed_at' => CarbonImmutable::now(), 'closed_by' => $author->id]));
    }

    public static function reopen(Transaction $expense): self
    {
        return self::write($expense, medical: true, say: fn (self $followup) => $followup->forceFill(['closed_at' => null, 'closed_by' => null]));
    }

    /**
     * Who paid back a sum received, as a person says it — or nothing said any more (null).
     */
    public static function paidBy(Transaction $refund, ?HealthPayer $payer): self
    {
        return self::write($refund, medical: false, say: fn (self $followup) => $followup->forceFill(['payer' => $payer]));
    }

    /**
     * Writes what is said of a line the current user sees and may write on, under the lock of that
     * line: two people saying something at once follow each other. A medical expense is one for the
     * person who speaks (Coverage::medical()); a sum received is any ordinary line of a positive amount.
     *
     * @param  callable(self, User): mixed  $say
     */
    private static function write(Transaction $line, bool $medical, callable $say): self
    {
        $author = Auth::user();
        if (! $author instanceof User) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($line, $medical, $say, $author) {
            // Through the visibility filter: a line the current user does not see does not exist for them.
            $own = Transaction::query()->with('account')->whereKey($line->id)->lockForUpdate()->first();
            if ($own === null) {
                throw new DomainException('Cette opération n’existe pas, ou ne vous est pas accessible.');
            }
            if ($medical && ! Coverage::medical()->whereKey($own->id)->exists()) {
                throw new DomainException('Seule une dépense de santé se suit ainsi : classez d’abord cette opération en Santé.');
            }
            if (! $medical && ($own->kind !== TransactionKind::Ordinary || $own->amount_cents <= 0)) {
                throw new DomainException('Un organisme se donne à une somme reçue, pas à une autre opération.');
            }
            Gate::authorize('update', $own->account);

            $followup = self::query()->find($own->id) ?? (new self)->forceFill(['transaction_id' => $own->id]);
            $say($followup, $author);
            $followup->forceFill(['updated_by' => $author->id])->save();

            return $followup;
        });
    }
}
