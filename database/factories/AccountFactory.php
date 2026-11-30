<?php

namespace Database\Factories;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Account>
 */
class AccountFactory extends Factory
{
    /**
     * A private account with a known opening balance of zero on 1 January 2026.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'owner_id' => User::factory(),
            'name' => 'Compte '.fake()->unique()->numerify('####'),
            'type' => AccountType::Checking,
            'opening_balance_cents' => 0,
            'opening_balance_on' => '2026-01-01',
        ];
    }

    public function ownedBy(User $owner): static
    {
        return $this->state(fn () => ['owner_id' => $owner->id]);
    }

    /**
     * Joint account of the owner's household.
     */
    public function joint(): static
    {
        return $this->state(fn (array $attributes) => [
            'household_id' => User::query()->findOrFail($attributes['owner_id'])->household_id,
        ]);
    }

    public function opening(?int $cents, ?string $on): static
    {
        return $this->state(fn () => ['opening_balance_cents' => $cents, 'opening_balance_on' => $on]);
    }
}
