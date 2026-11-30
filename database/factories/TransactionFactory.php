<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Transaction>
 */
class TransactionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'amount_cents' => -1000,
            'booked_on' => '2026-02-01',
            'label' => 'Opération de test',
        ];
    }

    public function on(Account $account): static
    {
        return $this->state(fn () => ['account_id' => $account->id]);
    }
}
