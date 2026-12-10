<?php

return [

    /*
    | Who delivers budget alerts and household invitations: "mail" (Laravel mail,
    | the default) or "notifica-api" (the notifications service, which also
    | delivers WhatsApp to members who prefer it). See App\Notifications\AlertRouting.
    */
    'driver' => env('ALERTS_DRIVER', 'mail'),

    'notifica_api' => [
        'url' => rtrim((string) env('NOTIFICA_API_URL', 'http://localhost:8090'), '/'),
        'key' => env('NOTIFICA_API_KEY'),
        'timeout' => (int) env('NOTIFICA_API_TIMEOUT', 5),
        // Extra attempts on connection errors and 5xx answers (same Idempotency-Key).
        'retries' => (int) env('NOTIFICA_API_RETRIES', 2),
        'retry_sleep_ms' => 200,
        // Templates registered in notifica-api.
        'templates' => [
            'budget_alert' => env('NOTIFICA_API_BUDGET_TEMPLATE', 'budget_alert'),
            'household_invitation' => env('NOTIFICA_API_INVITATION_TEMPLATE', 'household_invitation'),
        ],
    ],

];
