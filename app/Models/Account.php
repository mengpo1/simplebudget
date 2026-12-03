<?php

namespace App\Models;

use App\Enums\AccountType;
use App\Enums\AdminActionType;
use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use Database\Factories\AccountFactory;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * A bank account. Private when household_id is null, joint (shared with that household) otherwise:
 * this is chosen when the account is created and never changes afterwards (AD-010). Its holder does
 * not change either, with one exception: the holder of a joint account may hand it over to another
 * member of the household (handOverTo(), AD-024).
 *
 * @property string $id
 * @property int $owner_id
 * @property int|null $household_id
 * @property string $name
 * @property AccountType $type
 * @property int|null $opening_balance_cents
 * @property CarbonImmutable|null $opening_balance_on
 * @property CarbonImmutable|null $archived_at
 * @property bool $available whether its balance counts as available cash: its owner's choice (docs/FINANCE.md R-20)
 */
#[Fillable(['name', 'type', 'opening_balance_cents', 'opening_balance_on', 'available'])]
#[ScopedBy(VisibleToCurrentUser::class)]
class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory, IdentifiedByUuid;

    public const OPENING_NOT_AFTER_TODAY = 'La date du solde initial ne peut pas être postérieure à aujourd’hui : un solde initial est un solde constaté.';

    /** The one answer of a refused handover, whatever was wrong with the account or with the person named. */
    private const NO_HANDOVER = 'Ce compte ou cette personne est introuvable.';

    protected static function booted(): void
    {
        // Unless its owner says otherwise, a current account counts as available cash and savings do not.
        static::creating(function (Account $account) {
            $account->available ??= $account->type !== AccountType::Savings;
        });
        static::saving(function (Account $account) {
            if ($account->household_id !== null && $account->owner?->household_id !== $account->household_id) {
                throw new DomainException('Un compte joint appartient au foyer de son titulaire.');
            }
            if ($account->exists && $account->isDirty(['owner_id', 'household_id'])) {
                throw new DomainException('Le titulaire et le partage d’un compte ne changent pas après sa création.');
            }
            // An opening balance is a balance that was observed: its day is never set, nor moved, after
            // today (AD-022). One that already is after today stays as it is, with the rest of its account.
            if ($account->isDirty('opening_balance_on') && $account->opening_balance_on !== null && Transaction::isFutureDay($account->opening_balance_on->toDateString())) {
                throw new DomainException(self::OPENING_NOT_AFTER_TODAY);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'opening_balance_cents' => 'integer',
            'opening_balance_on' => 'immutable_date',
            'archived_at' => 'immutable_datetime',
            'available' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function isJoint(): bool
    {
        return $this->household_id !== null;
    }

    /**
     * An archived account keeps its lines, its balance and its place in every total. It only stops
     * receiving new lines, and leaves the lists used for daily entry.
     */
    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Whether exactly the same people see both accounts: two private accounts of one owner, or two
     * joint accounts of one household. A line only moves between such accounts, so that moving it
     * neither shows anybody where it came from nor takes it away from anybody (docs/FINANCE.md R-13).
     */
    public function sharesAudienceWith(Account $other): bool
    {
        return $this->household_id === $other->household_id
            && ($this->household_id !== null || $this->owner_id === $other->owner_id);
    }

    /**
     * The holder of a joint account hands it over to another member of its household, who answers
     * for it from then on (AD-024, the one exception to AD-010): changing it, archiving it, bringing
     * it back — and handing it over in turn. Nothing else changes: neither its household nor its
     * being joint, nor any line, balance, loan, recurring expense, alert or import; no line gets a
     * version. An archived account is handed over too: otherwise its holder could never leave.
     *
     * Only by its holder, to an active member of the same household who is not that holder. Every
     * refusal is the same one: it tells nothing about a person named by a forged identifier. The
     * person who receives is told in their journal (AdminAction), and asked nothing beforehand.
     *
     * The row of the person who receives is held first, then the account, and both are read again:
     * the order of a change of household (App\Households\Transition), which therefore comes before
     * or after, never in between — a joint account is never held outside its household.
     */
    public function handOverTo(int $recipientId): void
    {
        $holder = Auth::user();
        if (! $holder instanceof User) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($holder, $recipientId) {
            $recipient = User::query()->whereKey($recipientId)->lock('for no key update')->first();
            // Through the visibility filter, like every account a person acts on.
            $account = self::query()->whereKey($this->id)->lockForUpdate()->first();
            if ($account === null || ! $account->isJoint() || $account->owner_id !== $holder->id
                || $recipient === null || $recipient->id === $holder->id || $recipient->isDisabled() || $recipient->household_id !== $account->household_id) {
                throw new DomainException(self::NO_HANDOVER);
            }

            // By a plain query: the holder never changes through the model (saving), and nothing else is written.
            self::query()->whereKey($account->id)->toBase()->update(['owner_id' => $recipient->id]);
            // The marks the journal itself is written with are no part of a name quoted in it.
            AdminAction::record(AdminActionType::JointAccountReceived, $recipient, 'compte « '.trim(str_replace(['«', '»', '→'], '', $account->name)).' »');

            $this->setRawAttributes(['owner_id' => $recipient->id] + $this->getAttributes(), true);
            $this->unsetRelation('owner');
        });
    }

    /**
     * @param  Builder<Account>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    /**
     * Balance in cents at the end of the given calendar day (today by default).
     *
     * The opening balance is the balance at the end of its own date, as on a bank statement: the
     * transactions booked strictly after that date are added to it. Null when the balance cannot be
     * known: no opening balance, or a day before it. Unknown is never reported as zero (INV-16).
     * Removed lines do not count; restoring one makes it count again. Lines dated after today do
     * not count either (AD-022): asked for a day to come, the balance holds the lines up to today.
     *
     * Holding the Account instance means access was already granted when it was loaded, so the
     * sum is not filtered again: a balance never depends on who computes it.
     */
    public function balanceOn(?DateTimeInterface $day = null): ?int
    {
        $day = ($day ?? now())->format('Y-m-d');   // a calendar date, whatever the time zone of the instant
        $openedOn = $this->opening_balance_on?->toDateString();

        if ($this->opening_balance_cents === null || $day < $openedOn) {
            return null;
        }

        $movements = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)
            ->effective()
            ->where('account_id', $this->id)
            ->where('booked_on', '>', $openedOn)
            ->where('booked_on', '<=', $day)
            ->sum('amount_cents');

        return $this->opening_balance_cents + (int) $movements;
    }
}
