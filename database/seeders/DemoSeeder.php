<?php

namespace Database\Seeders;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Synthetic demonstration data for local development: `php artisan db:seed --class=DemoSeeder`.
 * Three users (an administrator and a two-person household), private and joint accounts, a few
 * invented transactions. Refuses to run outside the local environment.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('The demonstration data is for the local environment only.');
        }

        $password = Str::password(16, symbols: false);
        $household = Household::query()->create(['name' => 'Foyer Démo']);
        $admin = $this->user('admin', 'Admin Démo', $password, admin: true);
        $alice = $this->user('alice', 'Alice Démo', $password, household: $household);
        $bob = $this->user('bob', 'Bob Démo', $password, household: $household);

        $aliceChecking = $this->account($alice, 'Compte courant Alice', AccountType::Checking, 152340);
        $aliceSavings = $this->account($alice, 'Livret Alice', AccountType::Savings, 800000);
        $joint = $this->account($alice, 'Compte joint', AccountType::Checking, 64210, joint: true);
        $bobChecking = $this->account($bob, 'Compte courant Bob', AccountType::Checking, null);

        $this->line($aliceChecking, 245000, '2026-10-28', 'VIR SALAIRE EXEMPLE SARL');
        $this->line($aliceChecking, -4290, '2026-11-03', 'CARTE 02/11 SUPERMARCHE EXEMPLE');
        $this->line($joint, -78000, '2026-11-05', 'PRLV LOYER EXEMPLE IMMO');
        $this->line($bobChecking, 198000, '2026-10-30', 'VIR SALAIRE EXEMPLE SAS');

        // Transfers are user actions: record them as Alice.
        Auth::login($alice);
        Transfer::between($aliceChecking, $aliceSavings, 30000, now()->setDate(2026, 11, 6), 'Épargne mensuelle');
        Transfer::between($aliceChecking, $joint, 60000, now()->setDate(2026, 11, 4), 'Alimentation du compte joint');
        Auth::logout();

        $this->command->info("Utilisateurs de démonstration : {$admin->username}, {$alice->username}, {$bob->username}");
        $this->command->info("Mot de passe commun (affiché une seule fois) : {$password}");
    }

    private function user(string $username, string $name, string $password, bool $admin = false, ?Household $household = null): User
    {
        $user = new User(['username' => $username, 'name' => $name, 'password' => $password]);
        $user->is_admin = $admin;
        $user->household_id = $household?->id;
        $user->save();

        return $user;
    }

    private function account(User $owner, string $name, AccountType $type, ?int $openingCents, bool $joint = false): Account
    {
        $account = new Account([
            'name' => $name,
            'type' => $type,
            'opening_balance_cents' => $openingCents,
            'opening_balance_on' => $openingCents === null ? null : '2026-10-01',
        ]);
        $account->owner_id = $owner->id;
        $account->household_id = $joint ? $owner->household_id : null;
        $account->save();

        return $account;
    }

    private function line(Account $account, int $cents, string $bookedOn, string $label): void
    {
        $line = new Transaction(['amount_cents' => $cents, 'booked_on' => $bookedOn, 'label' => $label]);
        $line->account_id = $account->id;
        $line->save();
    }
}
