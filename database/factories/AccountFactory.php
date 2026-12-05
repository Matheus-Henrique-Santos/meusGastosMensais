<?php

namespace Database\Factories;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Account>
 */
class AccountFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->randomElement(['Nubank', 'Itaú', 'Inter', 'Caixa', 'Bradesco', 'Santander', 'C6', 'BB']).' '.fake()->unique()->numberBetween(1, 9999),
            'type' => AccountType::Checking,
            'opening_balance' => Money::zero(),
        ];
    }

    public function creditCard(int $closingDay = 3, int $dueDay = 10, string $limit = '5.000,00'): static
    {
        return $this->state(fn () => [
            'type' => AccountType::CreditCard,
            'closing_day' => $closingDay,
            'due_day' => $dueDay,
            'credit_limit' => Money::parse($limit),
        ]);
    }

    public function archived(): static
    {
        return $this->state(fn () => ['archived_at' => now()]);
    }
}
