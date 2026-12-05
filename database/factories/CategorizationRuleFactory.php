<?php

namespace Database\Factories;

use App\Models\CategorizationRule;
use App\Models\Category;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CategorizationRule>
 */
class CategorizationRuleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'category_id' => Category::factory(),
            'user_id' => fn (array $attributes) => Category::query()->whereKey($attributes['category_id'])->value('user_id'),
            'account_id' => null,
            'contains' => fake()->word(),
            'min_amount' => null,
            'max_amount' => null,
            'priority' => 0,
        ];
    }
}
