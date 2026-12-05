<?php

use App\Finance\AccountBalances;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;

it('seeds a demo login with a month of history, and can run twice', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    $user = User::query()->where('email', 'demo@meusgastos.test')->sole();
    $balances = app(AccountBalances::class)->for($user);

    expect($user->accounts()->count())->toBe(4)
        ->and(Transaction::count())->toBe(19)
        ->and($balances[$user->accounts()->where('name', 'Poupança')->value('id')]->format())->toBe('R$ 9.000,00')
        ->and($balances[$user->accounts()->where('name', 'Cartão Roxo')->value('id')]->format())->toBe('-R$ 2.438,90');

    $this->actingAs($user)->get(route('transactions.index'))->assertOk()->assertSee('Reserva de emergência');
});
