<?php

namespace App\Livewire;

use App\Enums\AlertState;
use App\Enums\AlertType;
use App\Enums\Frequency;
use App\Enums\RecurrenceState;
use App\Enums\TransactionNature;
use App\Models\Alert;
use App\Models\Recurrence;
use App\Models\Transaction;
use App\Recurring\Detector;
use App\Recurring\Overview;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Fixed charges and subscriptions (docs/FINANCE.md R-22 to R-24): the recurring expenses the
 * detection proposes, for a person to confirm — as a fixed charge, a subscription, both or
 * neither — or to refuse; those that are followed, with their payments, their real cost and the
 * changes of their price; those that are no longer followed, whose history stays.
 *
 * Every recurring expense is found through the visibility filter and belongs to an account: one
 * that is not visible answers "not found", and only who may write on the account decides about it.
 * Nothing here writes a line in the register: no payment is ever forecast.
 */
#[Layout('components.layout')]
#[Title('Charges et abonnements')]
class Recurrences extends Component
{
    public const VIEWS = ['' => 'Tout ce qui est suivi', 'fixed' => 'Charges fixes', 'subscriptions' => 'Abonnements', 'stopped' => 'Suivi arrêté', 'rejected' => 'Propositions refusées'];

    /** '', fixed, subscriptions, stopped or rejected */
    #[Url(as: 'vue')]
    public string $view = '';

    /** A line of the register to follow as a recurring expense, when one comes from there. */
    #[Url(as: 'depuis')]
    public string $from = '';

    /** The recurring expense whose payments and history are shown. */
    #[Url(as: 'detail')]
    public string $openId = '';

    /** @var array<string, mixed> name, frequency, fixed and subscription of the recurring expense being corrected or created, as the browser sends them */
    public array $form = ['name' => '', 'frequency' => 'monthly', 'kind' => 'plain', 'only_amount' => false];

    public ?string $editingId = null;

    public ?string $notice = null;

    public function mount(): void
    {
        foreach (['view', 'from', 'openId'] as $text) {
            if (! mb_check_encoding($this->{$text}, 'UTF-8')) {
                $this->{$text} = '';
            }
        }
        // The register may have changed since recurring expenses were last worked out (R-27).
        Detector::refreshVisible();
        if (($line = $this->lineToFollow()) !== null) {
            $this->form = ['name' => Str::title(Str::lower($line->label_key)), 'frequency' => 'monthly', 'kind' => 'subscription', 'only_amount' => false];
        }
    }

    /**
     * A person confirms a proposal: as a fixed charge, a subscription, both, or a plain recurring expense.
     */
    public function confirm(string $id, string $as): void
    {
        $recurrence = $this->decidable($id);
        if (! in_array($as, ['fixed', 'subscription', 'both', 'plain'], true)) {
            abort(404);
        }
        $this->decided(fn () => DB::transaction(function () use ($recurrence, $as) {
            $recurrence->confirm(fixedCharge: in_array($as, ['fixed', 'both'], true), subscription: in_array($as, ['subscription', 'both'], true));
            $this->settle($recurrence, AlertState::Confirmed);
        }));
        $this->notice = "« {$recurrence->name} » est suivie".match ($as) {
            'fixed' => ' comme charge fixe : ses paiements comptent dans le reste à vivre.',
            'subscription' => ' comme abonnement : ses paiements comptent dans le reste à vivre.',
            'both' => ' comme abonnement : ses paiements comptent dans le reste à vivre.',
            default => ' comme simple récurrence.',
        };
    }

    /**
     * A person refuses a proposal, or stops considering a followed one as recurring at all: it is
     * kept as refused, so that it is not proposed again.
     */
    public function reject(string $id): void
    {
        $recurrence = $this->decidable($id);
        DB::transaction(function () use ($recurrence) {
            $recurrence->reject();
            $this->settle($recurrence, AlertState::Rejected);
        });
        $this->reset('editingId');
        $this->notice = "« {$recurrence->name} » est refusée : elle ne sera plus proposée, et ses paiements ne comptent ni comme charge fixe ni comme abonnement.";
    }

    /**
     * No longer followed from today on: its payments so far stay what they were (R-22).
     */
    public function stop(string $id): void
    {
        $recurrence = $this->decidable($id);
        if ($recurrence->state !== RecurrenceState::Confirmed) {
            abort(404);
        }
        $recurrence->stop(CarbonImmutable::today());
        $this->reset('editingId');
        $this->notice = "Le suivi de « {$recurrence->name} » est arrêté : son historique est conservé, et ses paiements à venir ne lui seront plus rattachés.";
    }

    public function resume(string $id): void
    {
        $recurrence = $this->decidable($id);
        if (! in_array($recurrence->state, [RecurrenceState::Stopped, RecurrenceState::Rejected], true)) {
            abort(404);
        }
        $this->decided(fn () => $recurrence->resume());
        $this->notice = "« {$recurrence->name} » est de nouveau suivie.";
    }

    public function startEditing(string $id): void
    {
        $recurrence = $this->decidable($id);
        $this->resetErrorBag();
        $this->editingId = $recurrence->id;
        $this->form = ['name' => $recurrence->name, 'frequency' => $recurrence->frequency->value, 'kind' => $recurrence->subscription ? 'subscription' : ($recurrence->fixed_charge ? 'fixed' : 'plain'), 'only_amount' => false];
    }

    /**
     * Its name, its frequency or what it is, corrected by a person.
     */
    public function amend(): void
    {
        $recurrence = $this->decidable((string) $this->editingId);
        [$name, $frequency] = $this->checkedForm();
        $recurrence->amend($name, $frequency, $this->form['kind'] === 'fixed', $this->form['kind'] === 'subscription');
        $this->reset('editingId');
        $this->notice = "« {$recurrence->name} » est corrigée.";
    }

    /**
     * A person follows, by hand, the payments of the label of a line of the register (R-22): all of
     * them, or only those of exactly its amount. A payment is followed once: a label already
     * followed otherwise is refused, with the name of what follows it.
     */
    public function follow(): void
    {
        $line = $this->lineToFollow();
        abort_if($line === null, 404);
        Gate::authorize('update', $line->account);
        $this->notice = null;
        [$name, $frequency] = $this->checkedForm();
        $amount = Arr::get($this->form, 'only_amount') ? $line->amount_cents : null;

        $recurrence = Recurrence::query()->where('account_id', $line->account_id)->where('label_key', $line->label_key)
            ->where(fn ($same) => $amount === null ? $same->whereNull('amount_cents') : $same->where('amount_cents', $amount))->first();
        try {
            DB::transaction(function () use (&$recurrence, $line, $amount, $name, $frequency) {
                if ($recurrence === null) {
                    $recurrence = new Recurrence(['name' => $name, 'frequency' => $frequency]);
                    $recurrence->forceFill(['account_id' => $line->account_id, 'label_key' => $line->label_key, 'amount_cents' => $amount, 'state' => RecurrenceState::Proposed, 'origin' => 'manual']);
                }
                $recurrence->fill(['name' => $name, 'frequency' => $frequency]);
                $recurrence->confirm($this->form['kind'] === 'fixed', $this->form['kind'] === 'subscription');
                $this->settle($recurrence, AlertState::Confirmed);
            });
        } catch (DomainException $refusal) {
            throw ValidationException::withMessages(['recurrences' => $refusal->getMessage()]);
        }
        $this->from = '';
        $this->openId = $recurrence->id;
        $this->notice = "« {$recurrence->name} » est suivie : ".$recurrence->payments()->count().' paiement(s) de ce libellé lui sont rattachés.';
    }

    /**
     * Works out again the recurring expenses and the alerts of every account the reader sees, on request.
     */
    public function detect(): void
    {
        $accounts = Detector::refreshVisible(all: true);
        $this->notice = "Détections relancées sur {$accounts} compte(s).";
    }

    public function render(): View
    {
        $rows = collect(Overview::of(null, CarbonImmutable::today()));
        $is = fn (RecurrenceState $state) => fn (array $row): bool => $row['recurrence']->state === $state;
        $followed = $rows->filter($is(RecurrenceState::Confirmed));
        $listed = match ($this->view) {
            'fixed' => $followed->filter(fn (array $row) => $row['recurrence']->fixed_charge || $row['recurrence']->subscription),
            'subscriptions' => $followed->filter(fn (array $row) => $row['recurrence']->subscription),
            'stopped' => $rows->filter($is(RecurrenceState::Stopped)),
            'rejected' => $rows->filter($is(RecurrenceState::Rejected)),
            default => $followed,
        };
        $open = $rows->first(fn (array $row) => $row['recurrence']->id === $this->openId);
        // A price that went up lately, on what is followed — what R-24 calls a rise, read as the Detector reads it: the
        // latest increase that was no one-off, of the last ALERT_DAYS days, while what is paid now is still more than the
        // old price. Nothing more is read than the changes of the payments (Patterns::priceChanges).
        $since = CarbonImmutable::today()->subDays(Detector::ALERT_DAYS)->toDateString();
        $rise = function (array $row) use ($since): ?array {
            if ($row['recurrence']->amount_cents !== null || $row['last'] === null) {
                return null;
            }
            // Paying more is a lower amount in the register: lines of money going out are negative.
            $increases = array_filter($row['changes'], fn (array $change) => $change['to'] < $change['from'] && $change['lasting'] !== false);
            $latest = end($increases);

            return $latest === false || $latest['on'] < $since || -$row['last'] >= $latest['from'] ? null : $latest;
        };

        return view('livewire.recurrences', [
            'proposals' => $rows->filter($is(RecurrenceState::Proposed))->values(),
            'listed' => $listed->values(),
            'counts' => [
                '' => $followed->count(),
                'fixed' => $followed->filter(fn (array $row) => $row['recurrence']->fixed_charge || $row['recurrence']->subscription)->count(),
                'subscriptions' => $followed->filter(fn (array $row) => $row['recurrence']->subscription)->count(),
                'stopped' => $rows->filter($is(RecurrenceState::Stopped))->count(),
                'rejected' => $rows->filter($is(RecurrenceState::Rejected))->count(),
            ],
            // Of what the view lists and is followed: a view never names what it leaves out.
            'rises' => $listed->filter($is(RecurrenceState::Confirmed))->map(fn (array $row) => $rise($row) === null ? null : $row + ['rise' => $rise($row)])->filter()->values(),
            'open' => $open,
            'payments' => $open === null ? collect() : $open['recurrence']->payments()
                ->reorder()->orderByDesc('transactions.booked_on')->orderBy('transactions.amount_cents')->orderByDesc('transactions.created_at')->limit(24)->get(),
            'toFollow' => $this->lineToFollow(),
            'frequencies' => Frequency::cases(),
            // Equivalents of what is followed, whether its last payment is recent or late: estimates, never payments.
            'monthly' => [
                'subscriptions' => (int) $followed->filter(fn (array $row) => $row['recurrence']->subscription)->sum('monthly'),
                'fixed' => (int) $followed->filter(fn (array $row) => $row['recurrence']->fixed_charge || $row['recurrence']->subscription)->sum('monthly'),
            ],
        ]);
    }

    /** What the model refuses — a payment followed twice — is said on the page. */
    private function decided(callable $decision): void
    {
        try {
            $decision();
        } catch (DomainException $refusal) {
            throw ValidationException::withMessages(['recurrences' => $refusal->getMessage()]);
        }
    }

    /** A recurring expense the current user sees and may decide about, or "not found". */
    private function decidable(string $id): Recurrence
    {
        $this->resetErrorBag();
        $this->notice = null;
        $recurrence = Str::isUuid($id) ? Recurrence::query()->with('account')->find($id) : null;
        abort_if($recurrence === null, 404);
        Gate::authorize('update', $recurrence->account);

        return $recurrence;
    }

    /** The line named in the address, when it is an expense the reader sees: what a recurring expense is made of. */
    private function lineToFollow(): ?Transaction
    {
        $line = Str::isUuid($this->from) ? Transaction::query()->withNature()->with('account')->find($this->from) : null;

        return $line !== null && $line->amount_cents < 0 && $line->label_key !== '' && $line->nature() === TransactionNature::Expense ? $line : null;
    }

    /**
     * @return array{0: string, 1: Frequency} the name and the frequency typed in the form
     */
    private function checkedForm(): array
    {
        $name = is_string($typed = Arr::get($this->form, 'name')) ? trim($typed) : '';
        $frequency = is_string($chosen = Arr::get($this->form, 'frequency')) ? Frequency::tryFrom($chosen) : null;
        $this->form['name'] = $name;
        $this->form['frequency'] = $frequency === null ? '' : $frequency->value;
        $this->validate(['form.name' => ['required', 'string', 'max:80'], 'form.frequency' => ['required', Rule::enum(Frequency::class)], 'form.kind' => ['required', 'string', Rule::in(['fixed', 'subscription', 'plain'])]], ['form.name.required' => 'Donnez un nom.']);

        return [$name, $frequency ?? Frequency::Monthly];
    }

    /** The alerts that proposed this recurring expense are answered with it. */
    private function settle(Recurrence $recurrence, AlertState $state): void
    {
        Alert::query()->where('recurrence_id', $recurrence->id)->whereIn('type', [AlertType::Recurrence, AlertType::Subscription])
            ->where('state', AlertState::Open)->get()->each->decide($state);
    }
}
