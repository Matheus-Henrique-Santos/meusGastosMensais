<?php

namespace Database\Factories;

use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Transaction;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Raw rows for tests that need history quickly. Application code writes through the Ledger.
 *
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
            'user_id' => fn (array $attributes) => Account::query()->whereKey($attributes['account_id'])->value('user_id'),
            'category_id' => null,
            'type' => TransactionType::Expense,
            'amount' => Money::fromCents(-fake()->numberBetween(100, 50_000)),
            'occurred_on' => today(),
            'description' => fake()->sentence(3),
            'paid' => true,
        ];
    }
}
