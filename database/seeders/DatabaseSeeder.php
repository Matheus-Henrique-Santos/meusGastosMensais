<?php

namespace Database\Seeders;

use App\Actions\CreateDefaultCategories;
use App\Enums\AccountType;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * A demo login for local development: demo@meusgastos.test / password.
     */
    public function run(CreateDefaultCategories $createDefaultCategories): void
    {
        $user = User::query()->firstOrCreate(
            ['email' => 'demo@meusgastos.test'],
            ['name' => 'Conta Demo', 'password' => 'password'],
        );

        $createDefaultCategories->handle($user);

        foreach ([
            ['Banco Digital', AccountType::Checking, '2.350,00'],
            ['Poupança', AccountType::Savings, '8.000,00'],
            ['Carteira', AccountType::Wallet, '120,00'],
            ['Cartão Roxo', AccountType::CreditCard, '0,00'],
        ] as [$name, $type, $openingBalance]) {
            $user->accounts()->firstOrCreate(['name' => $name], ['type' => $type, 'opening_balance' => Money::parse($openingBalance)]);
        }
    }
}
