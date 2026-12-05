<?php

namespace Database\Factories;

use App\Models\SavingsGoal;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SavingsGoal>
 */
class SavingsGoalFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->randomElement(['Viagem', 'Reserva de emergência', 'Notebook novo', 'Entrada do apartamento']),
            'target' => Money::fromCents(fake()->numberBetween(100_000, 5_000_000)),
            'due_on' => null,
            'account_id' => null,
        ];
    }
}
