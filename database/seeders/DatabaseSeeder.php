<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * A demo login for local development: demo@meusgastos.test / password.
     */
    public function run(): void
    {
        User::query()->firstOrCreate(
            ['email' => 'demo@meusgastos.test'],
            ['name' => 'Conta Demo', 'password' => 'password'],
        );
    }
}
