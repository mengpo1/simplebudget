<?php

namespace App\Livewire\Admin;

use App\Models\Account;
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
 * the role appears in no access rule. An administrator manages access, though: joining a household
 * (its joint accounts) or resetting someone's password remain possible, as documented in
 * docs/SECURITY.md.
 */
#[Layout('components.layout')]
#[Title('Utilisateurs')]
class Users extends Component
{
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
        $user = new User(['name' => trim($this->name), 'username' => $this->username, 'password' => $password]);
        $user->is_admin = $this->isAdmin;
        $user->household_id = $this->householdId;
        $user->password_change_required = true;
        $user->save();

        $this->reset('name', 'username', 'isAdmin', 'householdId');
        $this->showTemporaryPassword($user, $password);
    }

    public function resetPassword(int $userId): void
    {
        $this->beginAction();
        $user = User::query()->findOrFail($userId);

        $password = Str::password(16);
        $user->forceFill(['password' => $password, 'password_change_required' => true])->save();
        $this->endSessionsOf($user);
        $this->showTemporaryPassword($user, $password);
    }

    public function resetTwoFactor(int $userId): void
    {
        $this->beginAction();
        User::query()->findOrFail($userId)->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
    }

    public function disable(int $userId): void
    {
        $this->beginAction();
        $user = User::query()->findOrFail($userId);
        if ($user->is(auth()->user())) {
            throw ValidationException::withMessages(['users' => 'Vous ne pouvez pas désactiver votre propre compte.']);
        }
        $this->ensureAnotherActiveAdministratorRemains($user);

        $user->forceFill(['disabled_at' => now()])->save();
        $this->endSessionsOf($user);
    }

    public function enable(int $userId): void
    {
        $this->beginAction();
        User::query()->findOrFail($userId)->forceFill(['disabled_at' => null])->save();
    }

    public function toggleAdmin(int $userId): void
    {
        $this->beginAction();
        $user = User::query()->findOrFail($userId);
        if ($user->is_admin) {
            $this->ensureAnotherActiveAdministratorRemains($user);
        }

        $user->forceFill(['is_admin' => ! $user->is_admin])->save();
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
     * Refused while the user holds a joint account: what happens to it when a member leaves is a
     * financial rule that is not defined yet (docs/FINANCE.md, later lot).
     */
    public function assignHousehold(int $userId, int|string|null $householdId): void
    {
        $this->beginAction();
        $user = User::query()->findOrFail($userId);
        $household = $householdId === null || $householdId === '' ? null : Household::query()->findOrFail((int) $householdId);

        $holdsJointAccount = Account::withoutGlobalScope(VisibleToCurrentUser::class)
            ->where('owner_id', $user->id)->whereNotNull('household_id')->exists();
        if ($holdsJointAccount && $household?->id !== $user->household_id) {
            throw ValidationException::withMessages(['users' => "Le foyer de {$user->username} ne peut pas être modifié pour le moment."]);
        }

        $user->forceFill(['household_id' => $household?->id])->save();
    }

    public function render(): View
    {
        Gate::authorize('admin');

        return view('livewire.admin.users', [
            'users' => User::query()->with('household')->orderBy('username')->get(),
            'households' => Household::query()->withCount('members')->orderBy('name')->get(),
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
