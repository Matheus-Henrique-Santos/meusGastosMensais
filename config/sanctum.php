<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;

return [

    /*
    | The API serves scripts, spreadsheets and other apps of the person, never a
    | first-party SPA, so no domain gets cookie-based authentication.
    */

    'stateful' => [],

    /*
    | Empty on purpose: a browser session never authenticates an API call. Every
    | request to /api carries a personal access token.
    */

    'guard' => [],

    /*
    | Each token carries its own expiry, chosen when it is created.
    */

    'expiration' => null,

    /*
    | Lets secret scanners (GitHub, GitGuardian) recognise a leaked token.
    */

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', 'mg_'),

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],

];
