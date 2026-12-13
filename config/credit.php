<?php

return [

    /*
    | Who builds loan schedules on /simulador: "local" (App\Credit\LocalLoanSimulator,
    | the default: Price/SAC without IOF and CET) or "motor-credito" (the credit
    | service, with IOF and CET). See App\Credit\LoanSimulator.
    */
    'driver' => env('CREDIT_DRIVER', 'local'),

    'motor_credito' => [
        'url' => rtrim((string) env('MOTOR_CREDITO_URL', 'http://localhost:8120'), '/'),
        'key' => env('MOTOR_CREDITO_API_KEY'),
        'timeout' => (int) env('MOTOR_CREDITO_TIMEOUT', 5),
        // When the service is down, slow or refuses the key, calculate locally (without
        // IOF and CET, and the screen says so) instead of failing. Turn off to see such
        // problems. Input the service refuses (422) is shown on the form either way.
        'fallback' => (bool) env('CREDIT_FALLBACK', true),
    ],

];
