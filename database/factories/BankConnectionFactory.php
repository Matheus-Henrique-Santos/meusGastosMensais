<?php

namespace Database\Factories;

use App\Enums\ConnectionStatus;
use App\Models\BankConnection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BankConnection>
 */
class BankConnectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'provider' => 'demo',
            'external_id' => 'fake-'.fake()->unique()->bothify('????########'),
            'status' => ConnectionStatus::Active,
        ];
    }

    public function broken(): static
    {
        return $this->state(fn () => ['external_id' => 'broken-'.fake()->unique()->bothify('????####')]);
    }
}
