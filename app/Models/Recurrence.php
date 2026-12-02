<?php

namespace App\Models;

use App\Enums\Frequency;
use App\Enums\RecurrenceState;
use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Recurring\Patterns;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * A recurring expense: the payments that one label makes on one account at a frequency one can
 * name (docs/FINANCE.md R-22). Found by the detection and waiting for a person to decide, or
 * followed — as a fixed charge, as a subscription, as both or as neither —, or refused, or no
 * longer followed.
 *
 * It belongs to its account: who sees the account sees it, and nobody else. Its payments are not
 * stored with it: they are the lines of the register that its account, its label and — when one
 * label carries several things — its amount designate, whoever looks. Importing a statement again,
 * cancelling an import, removing or restoring a line therefore leave nothing to put right here.
 * And it never makes a line: nothing is forecast, nothing is written in the register (R-22).
 *
 * @property string $id
 * @property string $account_id
 * @property string $label_key
 * @property int|null $amount_cents
 * @property string $name
 * @property Frequency $frequency
 * @property RecurrenceState $state
 * @property bool $fixed_charge
 * @property bool $subscription
 * @property string $origin
 * @property CarbonImmutable|null $stopped_on
 * @property list<array{at: string, by: ?int, name: ?string, action: string}> $history
 */
#[Fillable(['name', 'frequency', 'fixed_charge', 'subscription'])]
#[ScopedBy(VisibleToCurrentUser::class)]
class Recurrence extends Model
{
    use IdentifiedByUuid;

    /** @var array<string, mixed> */
    protected $attributes = ['fixed_charge' => false, 'subscription' => false, 'history' => '[]'];

    protected static function booted(): void
    {
        static::saving(function (Recurrence $recurrence) {
            if ($recurrence->exists && $recurrence->isDirty(['account_id', 'label_key', 'amount_cents', 'origin'])) {
                throw new DomainException('Une dépense récurrente garde son compte, son libellé et son montant de référence.');
            }
            if (trim($recurrence->name) === '') {
                throw new DomainException('Une dépense récurrente a un nom.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'frequency' => Frequency::class,
            'state' => RecurrenceState::class,
            'fixed_charge' => 'boolean',
            'subscription' => 'boolean',
            'stopped_on' => 'immutable_date',
            'history' => 'array',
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
     * The recurring expenses that hold the line of the register an outer query is on: same account,
     * same label, a payment, of about their amount when they have one, and not after the day they
     * stopped being followed. The one rule of belonging, shared by every total that needs it.
     */
    public static function holding(): QueryBuilder
    {
        return DB::table('recurrences')
            ->whereColumn('recurrences.account_id', 'transactions.account_id')
            ->whereColumn('recurrences.label_key', 'transactions.label_key')
            ->whereRaw('transactions.amount_cents < 0')
            ->whereRaw('(recurrences.amount_cents is null or abs(transactions.amount_cents - recurrences.amount_cents) * 1000 <= abs(recurrences.amount_cents) * '.Patterns::TOLERANCE_PER_THOUSAND.')')
            ->whereRaw('(recurrences.stopped_on is null or transactions.booked_on <= recurrences.stopped_on)');
    }

    /**
     * Its payments, oldest first: the ordinary lines of its account that it holds. Holding the
     * instance means access was granted when it was loaded: the lines are those of its account,
     * the same for every reader.
     *
     * @return Builder<Transaction>
     */
    public function payments(): Builder
    {
        return Transaction::withoutGlobalScope(VisibleToCurrentUser::class)
            ->where('transactions.account_id', $this->account_id)
            ->where('transactions.label_key', $this->label_key)
            ->where('transactions.amount_cents', '<', 0)
            ->ordinary()
            ->when($this->amount_cents !== null, fn (Builder $lines) => $lines
                ->whereRaw('abs(transactions.amount_cents - ?) * 1000 <= ?', [$this->amount_cents, abs($this->amount_cents) * Patterns::TOLERANCE_PER_THOUSAND]))
            ->when($this->stopped_on !== null, fn (Builder $lines) => $lines->where('transactions.booked_on', '<=', $this->stopped_on?->toDateString()))
            ->orderBy('transactions.booked_on')->orderBy('transactions.created_at')->orderBy('transactions.id');
    }

    /**
     * A person follows it: as a fixed charge, as a subscription, as both or as a plain recurring expense.
     */
    public function confirm(bool $fixedCharge, bool $subscription): void
    {
        $this->fill(['fixed_charge' => $fixedCharge, 'subscription' => $subscription]);
        $this->move(RecurrenceState::Confirmed, null, 'confirmée'.$this->nature());
    }

    /**
     * A person refuses it: it is kept, so that the detection does not propose it again.
     */
    public function reject(): void
    {
        $this->fill(['fixed_charge' => false, 'subscription' => false]);
        $this->move(RecurrenceState::Rejected, null, 'refusée');
    }

    /**
     * It is no longer followed from this day on: what was paid until then stays what it was.
     */
    public function stop(CarbonImmutable $on): void
    {
        $this->move(RecurrenceState::Stopped, $on, 'suivi arrêté');
    }

    public function resume(): void
    {
        $this->move(RecurrenceState::Confirmed, null, 'suivi repris');
    }

    /**
     * Its name, its frequency or what it is, corrected by a person.
     */
    public function amend(string $name, Frequency $frequency, bool $fixedCharge, bool $subscription): void
    {
        $this->fill(['name' => trim($name), 'frequency' => $frequency, 'fixed_charge' => $fixedCharge, 'subscription' => $subscription]);
        if ($this->isDirty()) {
            $this->remember('modifiée : « '.$this->name.' », '.$this->frequency->label().$this->nature());
            $this->save();
        }
    }

    /**
     * Whether it still seems to run: a payment not seen for longer than its frequency allows makes
     * it uncertain, never ended — only a person says that it has stopped (R-22).
     *
     * @param  string|null  $lastPaidOn  the day of its latest payment, as YYYY-MM-DD
     * @return 'active'|'uncertain'|'ended'
     */
    public function standing(?string $lastPaidOn, CarbonImmutable $today): string
    {
        if ($this->state === RecurrenceState::Stopped) {
            return 'ended';
        }
        if ($lastPaidOn === null) {
            return 'uncertain';
        }
        $overdue = $lastPaidOn < $today->toDateString() && Patterns::gap($lastPaidOn, $today->toDateString()) > $this->frequency->window()[1];

        return $overdue ? 'uncertain' : 'active';
    }

    private function nature(): string
    {
        return match (true) {
            $this->fixed_charge && $this->subscription => ', charge fixe et abonnement',
            $this->fixed_charge => ', charge fixe',
            $this->subscription => ', abonnement',
            default => ', simple récurrence',
        };
    }

    private function move(RecurrenceState $state, ?CarbonImmutable $stoppedOn, string $action): void
    {
        $this->state = $state;
        $this->stopped_on = $stoppedOn;
        $this->remember($action);
        $this->save();
    }

    /**
     * Each decision keeps its author and its moment: on a joint account, everybody reads who decided what.
     */
    private function remember(string $action): void
    {
        $author = Auth::user();
        $this->history = [...$this->history, [
            'at' => CarbonImmutable::now()->toIso8601String(),
            'by' => $author instanceof User ? $author->id : null,
            'name' => $author instanceof User ? $author->name : null,
            'action' => $action,
        ]];
    }
}
