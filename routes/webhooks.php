<?php

use App\Http\Controllers\Webhooks\BankWebhookController;
use Illuminate\Support\Facades\Route;

// Server-to-server calls: no session, no CSRF; authenticity comes from the HMAC signature.
Route::post('/webhooks/bancos/{provider}', BankWebhookController::class)
    ->where('provider', '[a-z0-9-]+')
    ->middleware('throttle:120,1')
    ->name('webhooks.banking');
