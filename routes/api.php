<?php

use App\Enums\ApiAbility;
use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\BudgetController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\TransactionController;
use Illuminate\Support\Facades\Route;

/*
| Public API v1, documented in docs/openapi.json (a test keeps both in sync).
| Every route needs a bearer token with the listed ability; the same policies as the
| app apply, so someone else's record is a 404 and household roles still count.
*/

$ability = fn (ApiAbility $ability): string => 'abilities:'.$ability->value;

Route::prefix('v1')->name('api.v1.')->middleware(['auth:sanctum', 'throttle:api'])->group(function () use ($ability) {
    Route::middleware($ability(ApiAbility::AccountsRead))->group(function () {
        Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
        Route::get('/accounts/{account}', [AccountController::class, 'show'])->whereNumber('account')->name('accounts.show');
    });

    Route::middleware($ability(ApiAbility::TransactionsRead))->group(function () {
        Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::get('/transactions', [TransactionController::class, 'index'])->name('transactions.index');
        Route::get('/transactions/{transaction}', [TransactionController::class, 'show'])->whereNumber('transaction')->name('transactions.show');
    });

    Route::post('/transactions', [TransactionController::class, 'store'])
        ->middleware($ability(ApiAbility::TransactionsWrite))
        ->name('transactions.store');

    Route::get('/budgets', [BudgetController::class, 'index'])
        ->middleware($ability(ApiAbility::BudgetsRead))
        ->name('budgets.index');
});
