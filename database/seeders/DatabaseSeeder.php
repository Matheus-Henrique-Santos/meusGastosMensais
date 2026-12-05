<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * A demo login for local development (demo@meusgastos.test / password) with a month
     * of history, plus the development login (Matheus / 123) outside production.
     */
    public function run(DemoFinances $demo): void
    {
        $user = User::query()->firstOrCreate(
            ['email' => 'demo@meusgastos.test'],
            ['name' => 'Conta Demo', 'password' => 'password'],
        );

        $demo->seed($user);

        $this->call(DevUserSeeder::class);
    }
}
