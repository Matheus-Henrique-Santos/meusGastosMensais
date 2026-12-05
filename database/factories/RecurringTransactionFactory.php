<?php

namespace Database\Factories;

use App\Enums\Frequency;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\RecurringTransaction;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecurringTransaction>
 */
class RecurringTransactionFactory extends Factory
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
            'amount' => Money::fromCents(15_000),
            'description' => 'Conta fixa',
            'frequency' => Frequency::Monthly,
            'starts_on' => today(),
            'ends_on' => null,
            'generated_through' => null,
        ];
    }
}
