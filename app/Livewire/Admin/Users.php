<?php

namespace App\Livewire\Admin;

use App\Enums\AdminActionType;
use App\Models\Account;
use App\Models\AdminAction;
use App\Models\Household;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Administration of users and households (DF-025). Nothing here reads or shows financial data, and
 * the role appears in no access rule. An administrator manages access, though: putting someone in a
 * household (its joint accounts) or resetting someone's password remain possible. Every such action
 * is therefore written to the journal (App\Models\AdminAction) that the person concerned can read;
 * see docs/SECURITY.md for what this does and does not protect against.
 */
#[Layout('components.layout')]
#[Title('Utilisateurs')]
class Users extends Component
{
    /** Number of journal lines shown on the page, most recent first. */
    private const JOURNAL_LINES = 100;

    public string $name = '';

    public string $username = '';

    public bool $isAdmin = false;

    public ?int $householdId = null;

    public string $householdName = '';

    /** Temporary password of the user just created or reset: shown once, never stored in clear. */
    public ?string $temporaryPassword = null;

    public ?string $temporaryPasswordFor = null;

    public function createUser(): void
    {
        $this->beginAction();
        $this->username = Str::lower(trim($this->username));
        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'username')],
            'householdId' => ['nullable', 'integer', Rule::exists('households', 'id')],
        ]);

        $password = Str::password(16);
        $household = $this->householdId === null ? null : Household::query()->findOrFail($this->householdId);
        $user = new User(['name' => trim($this->name), 'username' => $this->username, 'password' => $password]);
        $user->is_admin = $this->isAdmin;
        $user->household_id = $household?->id;
        $user->password_change_required = true;

        DB::transaction(function () use ($user, $household) {
            $user->save();
            $details = array_filter([$user->is_admin ? 'administrateur' : null, $household ? "foyer « {$household->name} »" : null]);
            AdminAction::record(AdminActionType::UserCreated, $user, $details === [] ? null : implode(' ; ', $details));
            if ($household !== null) {
                AdminAction::recordNewHouseholdMember($household, $user);
            }
        });

        $this->reset('name', 'username', 'isAdmin', 'householdId');
        $this->showTemporaryPassword($user, $password);
    }

    public function resetPassword(int $userId): void
    {
        $this->beginAction();
        $user = User::query()->findOrFail($userId);

        $password = Str::password(16);
        DB::transaction(function () use ($user, $password) {
            $user->forceFill(['password' => $password, 'password_change_required' => true])->save();
            $this->endSessionsOf($user);
            AdminAction::record(AdminActionType::PasswordReset, $user);
        });
        $this->showTemporaryPassword($user, $password);
    }

    public function resetTwoFactor(int $userId): void
    {
        $this->beginAction();
        $user = User::query()->findOrFail($userId);
        if ($user->two_factor_secret === null) {
            return;
        }

        DB::transaction(function () use ($user) {
            $user->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();
            AdminAction::record(AdminActionType::TwoFactorRemoved, $user);
        });
    }

    public function disable(int $userId): void
    {
        $this->beginAction();
        $user = User::query()->findOrFail($userId);
        if ($user->is(auth()->user())) {
            throw ValidationException::withMessages(['users' => 'Vous ne pouvez pas désactiver votre propre compte.']);
        }
        if ($user->isDisabled()) {
            return;
        }
        $this->ensureAnotherActiveAdministratorRemains($user);

        DB::transaction(function () use ($user) {
            $user->forceFill(['disabled_at' => now()])->save();
            $this->endSessionsOf($user);
            AdminAction::record(AdminActionType::UserDisabled, $user);
        });
    }

    public function enable(int $userId): void
    {
        $this->beginAction();
        $user = User::query()->findOrFail($userId);
        if (! $user->isDisabled()) {
            return;
        }

        DB::transaction(function () use ($user) {
            $user->forceFill(['disabled_at' => null])->save();
            AdminAction::record(AdminActionType::UserEnabled, $user);
        });
    }

    public function toggleAdmin(int $userId): void
    {
        $this->beginAction();
        $user = User::query()->findOrFail($userId);
        if ($user->is_admin) {
            $this->ensureAnotherActiveAdministratorRemains($user);
        }

        DB::transaction(function () use ($user) {
            $user->forceFill(['is_admin' => ! $user->is_admin])->save();
            AdminAction::record($user->is_admin ? AdminActionType::AdminGranted : AdminActionType::AdminRevoked, $user);
        });
    }

    public function createHousehold(): void
    {
        $this->beginAction();
        $this->householdName = trim($this->householdName);
        $this->validate(['householdName' => ['required', 'string', 'max:255', Rule::unique('households', 'name')]]);

        Household::query()->create(['name' => $this->householdName]);
        $this->reset('householdName');
    }

    /**
     * Moves a user into a household, or out of any household when $householdId is empty.
     *
     * Never one's own: joining a household opens its joint accounts, so another administrator has
     * to do it. Refused too while the user holds a joint account: what happens to it when a member
     * leaves is a financial rule that is not defined yet (docs/FINANCE.md, later lot).
     */
    public function assignHousehold(int $userId, int|string|null $householdId): void
    {
        $this->beginAction();
        $user = User::query()->findOrFail($userId);
        $household = $householdId === null || $householdId === '' ? null : Household::query()->findOrFail((int) $householdId);

        if ($user->is(auth()->user())) {
            throw ValidationException::withMessages(['users' => 'Vous ne pouvez pas modifier votre propre foyer : un autre administrateur doit le faire.']);
        }
        if ($household?->id === $user->household_id) {
            return;
        }
        $holdsJointAccount = Account::withoutGlobalScope(VisibleToCurrentUser::class)
            ->where('owner_id', $user->id)->whereNotNull('household_id')->exists();
        if ($holdsJointAccount) {
            throw ValidationException::withMessages(['users' => "Le foyer de {$user->username} ne peut pas être modifié pour le moment."]);
        }

        DB::transaction(function () use ($user, $household) {
            $name = fn (?Household $any) => $any === null ? 'aucun foyer' : "« {$any->name} »";
            $details = $name($user->household).' → '.$name($household);

            $user->forceFill(['household_id' => $household?->id])->save();
            AdminAction::record(AdminActionType::HouseholdChanged, $user, $details);
            if ($household !== null) {
                AdminAction::recordNewHouseholdMember($household, $user);
            }
        });
    }

    public function render(): View
    {
        Gate::authorize('admin');

        return view('livewire.admin.users', [
            'users' => User::query()->with('household')->orderBy('username')->get(),
            'households' => Household::query()->withCount('members')->orderBy('name')->get(),
            'journal' => AdminAction::query()->with(['actor', 'subject'])->latest('id')->limit(self::JOURNAL_LINES)->get(),
        ]);
    }

    /**
     * Every action starts here: only an administrator may act, and what the previous action left
     * on screen (messages, temporary password) is cleared.
     */
    private function beginAction(): void
    {
        Gate::authorize('admin');
        $this->resetErrorBag();
        $this->reset('temporaryPassword', 'temporaryPasswordFor');
    }

    private function showTemporaryPassword(User $user, string $password): void
    {
        $this->temporaryPassword = $password;
        $this->temporaryPasswordFor = $user->username;
    }

    private function endSessionsOf(User $user): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
    }

    private function ensureAnotherActiveAdministratorRemains(User $user): void
    {
        $others = User::query()->where('is_admin', true)->whereNull('disabled_at')->whereKeyNot($user->id)->exists();
        if (! $others) {
            throw ValidationException::withMessages(['users' => 'Il doit rester au moins un administrateur actif.']);
        }
    }
}
