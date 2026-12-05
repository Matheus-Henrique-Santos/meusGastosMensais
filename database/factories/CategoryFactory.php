<?php

namespace Database\Factories;

use App\Enums\CategoryKind;
use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Category>
 */
class CategoryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'parent_id' => null,
            'name' => ucfirst(fake()->unique()->word()),
            'kind' => CategoryKind::Expense,
        ];
    }

    public function income(): static
    {
        return $this->state(fn () => ['kind' => CategoryKind::Income]);
    }

    public function childOf(Category $parent): static
    {
        return $this->state(fn () => [
            'user_id' => $parent->user_id,
            'parent_id' => $parent->id,
            'kind' => $parent->kind,
        ]);
    }
}
