<?php

namespace App\Livewire;

use App\Enums\AlertState;
use App\Enums\AlertType;
use App\Enums\RecurrenceState;
use App\Enums\TransactionNature;
use App\Models\Alert;
use App\Models\Transaction;
use App\Recurring\Detector;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The alerts of the accounts the signed-in user sees (docs/FINANCE.md R-26, DF-023): what the
 * detection found and asks a person to check — never more than a question. They are read, and
 * answered, here and nowhere else: no mail, no message, no outside service.
 *
 * An alert is found through the visibility filter and belongs to an account: one that is not
 * visible answers "not found", and only who may write on the account answers it.
 */
#[Layout('components.layout')]
#[Title('Alertes')]
class Alerts extends Component
{
    /** '' for the alerts still to deal with, all for every alert */
    #[Url(as: 'etat')]
    public string $state = '';

    public ?string $notice = null;

    public function mount(): void
    {
        if (! mb_check_encoding($this->state, 'UTF-8')) {
            $this->state = '';
        }
        // The register may have changed since alerts were last worked out (R-27).
        Detector::refreshVisible();
    }

    /**
     * A person answers an alert: it was right, it was wrong, or it is simply dealt with. An alert
     * about a proposed recurring expense answers the proposal too.
     */
    public function decide(string $id, string $answer): void
    {
        $alert = $this->answerable($id);
        $state = AlertState::tryFrom($answer);
        abort_if($state === null || $state === AlertState::Open, 404);

        try {
            DB::transaction(function () use ($alert, $state) {
                $proposal = in_array($alert->type, [AlertType::Recurrence, AlertType::Subscription], true) ? $alert->recurrence : null;
                if ($proposal !== null && $proposal->state === RecurrenceState::Proposed && $state !== AlertState::Handled) {
                    $state === AlertState::Confirmed ? $proposal->confirm(fixedCharge: false, subscription: $proposal->subscription) : $proposal->reject();
                }
                $alert->decide($state);
            });
        } catch (DomainException $refusal) {
            throw ValidationException::withMessages(['alerts' => $refusal->getMessage()]);
        }
        $this->notice = 'Alerte '.$state->label().'.';
    }

    /**
     * The payment of an alert is said to be an exceptional expense (R-25), and the alert is confirmed.
     */
    public function exceptional(string $id): void
    {
        $alert = $this->answerable($id);
        abort_if($alert->type !== AlertType::UnusualPayment || $alert->transaction_id === null, 404);
        // As in the register: only what counts as an expense is an exceptional expense (R-25).
        $line = Transaction::query()->withNature()->find($alert->transaction_id);
        abort_if($line === null, 404);
        if ($line->nature() !== TransactionNature::Expense) {
            throw ValidationException::withMessages(['alerts' => 'Seule une dépense se marque comme exceptionnelle : cette opération n’en est plus une.']);
        }
        try {
            DB::transaction(function () use ($alert, $line) {
                $line->exceptional = true;
                $line->save();
                $alert->decide(AlertState::Confirmed);
            });
        } catch (DomainException $refusal) {
            throw ValidationException::withMessages(['alerts' => $refusal->getMessage()]);
        }
        $this->notice = 'Dépense marquée exceptionnelle : elle reste comptée dans vos dépenses, et à part dans les analyses.';
    }

    public function render(): View
    {
        $alerts = Alert::query()->standing()->with(['account', 'recurrence', 'transaction', 'category.parent', 'decider'])
            ->when($this->state !== 'all', fn ($query) => $query->where('state', AlertState::Open))
            ->orderByRaw("state = 'open' desc")->orderByDesc('occurred_on')->orderByDesc('created_at')->orderBy('id')->limit(200)->get();

        return view('livewire.alerts', [
            'alerts' => $alerts,
            'open' => Alert::query()->standing()->where('state', AlertState::Open)->count(),
        ]);
    }

    /** An alert the current user sees and may answer — one that still waits: an answer is given once —, or "not found". */
    private function answerable(string $id): Alert
    {
        $this->resetErrorBag();
        $this->notice = null;
        $alert = Str::isUuid($id) ? Alert::query()->standing()->where('state', AlertState::Open)->with(['account', 'recurrence'])->find($id) : null;
        abort_if($alert === null, 404);
        Gate::authorize('update', $alert->account);

        return $alert;
    }
}
