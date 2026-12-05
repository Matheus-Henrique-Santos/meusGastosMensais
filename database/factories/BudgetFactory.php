<?php

namespace Database\Factories;

use App\Models\Budget;
use App\Models\Category;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Budget>
 */
class BudgetFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'category_id' => Category::factory(),
            'user_id' => fn (array $attributes) => Category::query()->whereKey($attributes['category_id'])->value('user_id'),
            'month' => today()->startOfMonth(),
            'amount' => Money::fromCents(100_000),
        ];
    }
}
