<?php

namespace App\Livewire;

use App\Enums\AccountType;
use App\Enums\TransactionKind;
use App\Finance\Money;
use App\Livewire\Concerns\ParsesAmounts;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The accounts of the signed-in user (AD-010): creating, changing, archiving and bringing back
 * one's own accounts, comparing an account with the balance observed at the bank, and handing a
 * joint account over to another member of the household (AD-024).
 *
 * Every action finds its account through the visibility filter and checks the policy: an account
 * that is not visible answers "not found", whatever its identifier.
 */
#[Layout('components.layout')]
#[Title('Gestion des comptes')]
class Accounts extends Component
{
    use ParsesAmounts;

    /** @var array{name: string, type: string, joint: bool, opening_balance: string, opening_on: string} */
    public array $new = ['name' => '', 'type' => 'checking', 'joint' => false, 'opening_balance' => '', 'opening_on' => ''];

    public ?string $editingId = null;

    /** @var array{name: string, type: string, available: bool, opening_balance: string, opening_on: string} */
    public array $edit = ['name' => '', 'type' => 'checking', 'available' => true, 'opening_balance' => '', 'opening_on' => ''];

    public ?string $reconcilingId = null;

    /** @var array{on: string, observed: string, reason: string} */
    public array $reconciliation = ['on' => '', 'observed' => '', 'reason' => ''];

    /** Result of the last comparison: cents, or null while nothing was compared. */
    public ?int $gap = null;

    public ?int $computed = null;

    public ?string $handingOverId = null;

    /** @var array<string, mixed> the member chosen (to) and the explicit confirmation (confirmed), as the browser sends them */
    public array $handover = ['to' => '', 'confirmed' => false];

    public bool $showArchived = false;

    /** What the last action did, shown once at the top of the page. */
    public ?string $notice = null;

    public function create(): void
    {
        $this->resetErrorBag();
        $this->notice = null;
        $this->validate([
            'new.name' => ['required', 'string', 'max:255'],
            'new.type' => ['required', Rule::enum(AccountType::class)],
        ]);
        $user = $this->user();
        if ($this->new['joint'] && $user->household_id === null) {
            throw ValidationException::withMessages(['new.joint' => 'Un compte joint suppose d’appartenir à un foyer.']);
        }

        $account = new Account(['name' => trim($this->new['name']), 'type' => $this->new['type']] + $this->opening('new'));
        $account->owner_id = $user->id;
        $account->household_id = $this->new['joint'] ? $user->household_id : null;
        $account->save();

        $this->reset('new');
        $this->notice = "Compte « {$account->name} » créé.";
    }

    public function startEditing(string $id): void
    {
        $account = $this->managed($id);
        $this->resetErrorBag();
        $this->editingId = $account->id;
        $this->edit = [
            'name' => $account->name,
            'type' => $account->type->value,
            'available' => $account->available,
            'opening_balance' => $account->opening_balance_cents === null ? '' : $this->plain($account->opening_balance_cents),
            'opening_on' => $account->opening_balance_on?->toDateString() ?? '',
        ];
    }

    public function update(): void
    {
        $account = $this->managed($this->editingId);
        $this->resetErrorBag();
        $this->validate([
            'edit.name' => ['required', 'string', 'max:255'],
            'edit.type' => ['required', Rule::enum(AccountType::class)],
            'edit.available' => ['boolean'],
        ]);

        $account->update(['name' => trim($this->edit['name']), 'type' => $this->edit['type'], 'available' => (bool) Arr::get($this->edit, 'available', $account->available)] + $this->opening('edit', $account));

        $this->reset('editingId', 'edit');
        $this->notice = "Compte « {$account->name} » modifié.";
    }

    public function archive(string $id): void
    {
        $account = $this->managed($id);
        $account->forceFill(['archived_at' => $account->archived_at ?? now()])->save();
        $this->reset('editingId', 'reconcilingId', 'gap', 'computed');
    }

    public function unarchive(string $id): void
    {
        $this->managed($id)->forceFill(['archived_at' => null])->save();
    }

    public function startHandingOver(string $id): void
    {
        $account = $this->handedOver($id);
        $this->resetErrorBag();
        $this->notice = null;
        $this->reset('editingId', 'reconcilingId', 'gap', 'computed', 'handover');
        $this->handingOverId = $account->id;
    }

    /**
     * The holder of a joint account hands it over to another active member of the household, once
     * they confirmed it (Account::handOverTo()). Whatever is wrong with the person named — unknown,
     * of another household, disabled, the holder — the answer is "not found", like for an account.
     */
    public function handOver(): void
    {
        $account = $this->handedOver($this->handingOverId);
        $this->resetErrorBag();
        $this->validate(
            ['handover.to' => ['required'], 'handover.confirmed' => ['accepted']],
            ['handover.to.required' => 'Choisissez le membre du foyer à qui transmettre ce compte.', 'handover.confirmed.accepted' => 'Cochez la case pour confirmer la transmission.'],
        );
        $to = Arr::get($this->handover, 'to');
        abort_unless((is_string($to) || is_int($to)) && ctype_digit((string) $to), 404);
        try {
            $account->handOverTo((int) $to);
        } catch (DomainException) {
            abort(404);
        }

        $this->reset('handingOverId', 'handover');
        $this->notice = "Compte « {$account->name} » transmis à {$account->owner?->name} : cette personne en est désormais titulaire.";
    }

    public function startReconciling(string $id): void
    {
        $account = $this->recordable($id);
        $this->resetErrorBag();
        $this->reconcilingId = $account->id;
        $this->reconciliation = ['on' => now()->toDateString(), 'observed' => '', 'reason' => ''];
        $this->reset('gap', 'computed');
    }

    /**
     * Compares the balance observed at the bank with the balance computed on the same day.
     * Nothing is written.
     */
    public function compare(): void
    {
        [, $this->computed, $this->gap] = $this->comparison();
    }

    /**
     * Records the gap as an adjustment, only on this explicit request and with a reason: a line of
     * its own kind, neither income nor expense, with its author and history like any other line.
     */
    public function adjust(): void
    {
        [$account, $computed, $gap, $observed, $on] = $this->comparison();
        if ($gap !== $this->gap) {
            // The form or the account changed since the last comparison: what is recorded must be
            // the gap the user has seen. Show the new one and record nothing.
            [$this->computed, $this->gap] = [$computed, $gap];
            throw ValidationException::withMessages(['reconciliation.observed' => 'L’écart a changé depuis la dernière comparaison : vérifiez le montant affiché, puis demandez de nouveau l’ajustement.']);
        }
        $this->validate(['reconciliation.reason' => ['required', 'string', 'max:150']]);
        if ($gap === 0) {
            throw ValidationException::withMessages(['reconciliation.observed' => 'Aucun écart à cette date : il n’y a rien à ajuster.']);
        }

        $line = new Transaction([
            'amount_cents' => $gap,
            'booked_on' => $on,
            'label' => 'Ajustement, solde constaté '.Money::format($observed).' : '.trim($this->reconciliation['reason']),
        ]);
        $line->account_id = $account->id;
        $line->kind = TransactionKind::Adjustment;
        $line->save();

        $this->reset('reconcilingId', 'reconciliation', 'gap', 'computed');
        $this->notice = 'Ajustement de '.Money::format($gap)." enregistré sur « {$account->name} ».";
    }

    public function render(): View
    {
        $accounts = Account::query()->with('owner')->orderBy('name')->get();
        $user = $this->user();
        // Shown to its holder only, whatever identifier the browser put there.
        $handingOver = $this->handingOverId === null ? null
            : $accounts->first(fn (Account $account) => $account->id === $this->handingOverId && $account->isJoint() && $account->owner_id === $user->id);

        return view('livewire.accounts', [
            'handingOver' => $handingOver,
            // Who may receive it: the other members of its household whose access is not closed.
            'members' => $handingOver === null ? new Collection
                : User::query()->where('household_id', $handingOver->household_id)->whereKeyNot($user->id)->whereNull('disabled_at')->orderBy('name')->orderBy('id')->get(),
            'active' => $accounts->reject->isArchived(),
            'archived' => $accounts->filter->isArchived(),
            'types' => AccountType::cases(),
            'hasHousehold' => $user->household_id !== null,
            'editing' => $this->editingId === null ? null : $accounts->firstWhere('id', $this->editingId),
            'reconciling' => $this->reconcilingId === null ? null : $accounts->firstWhere('id', $this->reconcilingId),
        ]);
    }

    /**
     * @return array{0: Account, 1: int, 2: int, 3: int, 4: CarbonImmutable} account, computed balance, gap, observed balance, day
     */
    private function comparison(): array
    {
        $account = $this->recordable($this->reconcilingId);
        $this->resetErrorBag();
        // A balance is observed at the bank: never on a day that has not come yet.
        $this->validate(['reconciliation.on' => $this->day(), 'reconciliation.observed' => ['required', 'string']]);
        $observed = $this->cents('reconciliation.observed', $this->reconciliation['observed']);
        $on = CarbonImmutable::parse($this->reconciliation['on']);

        // A balance is only known after the opening balance; on that very day, the opening balance
        // itself is the observed balance, and correcting it is the owner's business.
        if ($account->opening_balance_on === null || ! $on->isAfter($account->opening_balance_on)) {
            throw ValidationException::withMessages(['reconciliation.on' => 'Le solde calculé n’est connu qu’après la date du solde initial du compte. Avant, ou ce jour-là, c’est le solde initial qu’il faut renseigner ou corriger.']);
        }
        $computed = (int) $account->balanceOn($on);

        return [$account, $computed, $observed - $computed, $observed, $on];
    }

    /**
     * The opening balance typed in a form. Its day is today or before (AD-022); the day the account
     * already has may stay, even after today, while the rest of the account is corrected.
     *
     * @return array{opening_balance_cents: int|null, opening_balance_on: string|null}
     */
    private function opening(string $form, ?Account $account = null): array
    {
        $this->validate(["{$form}.opening_balance" => ['nullable', 'string'], "{$form}.opening_on" => ['nullable', 'string']]);
        $balance = trim((string) $this->{$form}['opening_balance']);
        $on = trim((string) $this->{$form}['opening_on']);
        if ($balance === '' && $on === '') {
            return ['opening_balance_cents' => null, 'opening_balance_on' => null];
        }
        if ($balance === '' || $on === '') {
            throw ValidationException::withMessages(["{$form}.opening_on" => 'Un solde initial a un montant et une date : renseignez les deux, ou aucun.']);
        }
        $this->validate(
            ["{$form}.opening_on" => $this->day(upToToday: $on !== $account?->opening_balance_on?->toDateString())],
            ["{$form}.opening_on.before_or_equal" => Account::OPENING_NOT_AFTER_TODAY],
        );

        return ['opening_balance_cents' => $this->cents("{$form}.opening_balance", $balance), 'opening_balance_on' => $on];
    }

    /** An account the current user owns: only its owner changes or archives it. */
    private function managed(?string $id): Account
    {
        $account = Account::findOrNotFound($id);
        Gate::authorize('manage', $account);

        return $account;
    }

    /** A joint account the current user holds: only such an account is handed over, archived or not. */
    private function handedOver(?string $id): Account
    {
        $account = $this->managed($id);
        abort_unless($account->isJoint(), 404);

        return $account;
    }

    /** An account in use on which the current user may record lines. */
    private function recordable(?string $id): Account
    {
        $account = Account::findOrNotFound($id);
        Gate::authorize('update', $account);
        abort_if($account->isArchived(), 404);

        return $account;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
