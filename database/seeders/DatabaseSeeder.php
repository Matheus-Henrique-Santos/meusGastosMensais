<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * A demo login (demo@meusgastos.test / password) with a month of history, plus the
     * development login (Matheus / 123). Neither is ever created in production: a known
     * password there would be an open door.
     */
    public function run(DemoFinances $demo): void
    {
        if (app()->isProduction()) {
            return;
        }

        $user = User::query()->firstOrCreate(
            ['email' => 'demo@meusgastos.test'],
            ['name' => 'Conta Demo', 'password' => 'password'],
        );

        $demo->seed($user);

        $this->call(DevUserSeeder::class);
    }
}
