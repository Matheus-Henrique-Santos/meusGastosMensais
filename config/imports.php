<?php

return [

    /*
    | Who reads OFX statements: "local" (App\Import\OfxParser, the default) or
    | "extrato-api" (the statements service). CSV files are always read here,
    | with the columns the person maps on screen. See App\Import\StatementReader.
    */
    'driver' => env('IMPORT_DRIVER', 'local'),

    'extrato_api' => [
        'url' => rtrim((string) env('EXTRATO_API_URL', 'http://localhost:8130'), '/'),
        'key' => env('EXTRATO_API_KEY'),
        'timeout' => (int) env('EXTRATO_API_TIMEOUT', 10),
        // Budget for the whole read (upload, waiting for the queue, listing the lines);
        // keep it, plus the timeout, well under PHP's max_execution_time.
        'wait_seconds' => (int) env('EXTRATO_API_WAIT_SECONDS', 15),
        'poll_ms' => 250,
        // When the service is down, slow or refuses the key, read the file locally
        // instead of failing the import. Turn off to see such problems (CI does).
        'fallback' => (bool) env('IMPORT_FALLBACK', true),
    ],

];
