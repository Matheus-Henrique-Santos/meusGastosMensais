<?php

use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InvitationController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/painel');

Route::middleware('guest')->group(function () {
    Route::get('/cadastro', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/cadastro', [RegisteredUserController::class, 'store'])
        ->middleware('throttle:registration')
        ->name('register.store');

    Route::get('/entrar', [SessionController::class, 'create'])->name('login');
    Route::post('/entrar', [SessionController::class, 'store'])
        ->middleware('throttle:login')
        ->name('login.store');
});

// Not for guests only: the link in the e-mail, and asking for another when it expired,
// must work in a browser that is signed in.
Route::get('/esqueci-minha-senha', [ForgotPasswordController::class, 'create'])->name('password.request');
Route::post('/esqueci-minha-senha', [ForgotPasswordController::class, 'store'])
    ->middleware('throttle:password-email')
    ->name('password.email');
Route::get('/redefinir-senha/{token}', [ResetPasswordController::class, 'edit'])->name('password.reset');
Route::post('/redefinir-senha', [ResetPasswordController::class, 'update'])
    ->middleware('throttle:password-reset')
    ->name('password.update');

Route::middleware('auth')->group(function () {
    Route::post('/sair', [SessionController::class, 'destroy'])->name('logout');

    Route::get('/painel', DashboardController::class)->name('dashboard');

    Route::view('/contas', 'accounts.index')->name('accounts.index');
    Route::view('/categorias', 'categories.index')->name('categories.index');
    Route::view('/lancamentos', 'transactions.index')->name('transactions.index');
    Route::view('/importar', 'imports.index')->name('imports.index');
    Route::view('/conexoes', 'banking.index')->name('banking.index');
    Route::view('/regras', 'rules.index')->name('rules.index');
    Route::view('/orcamentos', 'budgets.index')->name('budgets.index');
    Route::view('/recorrencias', 'recurring.index')->name('recurring.index');
    Route::view('/metas', 'goals.index')->name('goals.index');
    Route::view('/simulador', 'credit.simulator')->name('credit.simulator');
    Route::view('/cartoes/{account}', 'cards.show')->whereNumber('account')->name('cards.show');
    Route::view('/familia', 'households.index')->name('households.index');
    Route::view('/familia/contas/{account}', 'households.account')->whereNumber('account')->name('households.account');

    Route::view('/perfil/avisos', 'profile.alerts')->name('profile.alerts');
    Route::view('/perfil/tokens', 'profile.tokens')->name('profile.tokens');
    Route::get('/perfil/senha', [PasswordController::class, 'edit'])->name('account.password.edit');
    Route::put('/perfil/senha', [PasswordController::class, 'update'])
        ->middleware('throttle:password-change')
        ->name('account.password.update');

    Route::get('/convites/{token}', [InvitationController::class, 'show'])->name('invitations.show');
    Route::post('/convites/{token}', [InvitationController::class, 'accept'])
        ->middleware('throttle:10,1')
        ->name('invitations.accept');
});
