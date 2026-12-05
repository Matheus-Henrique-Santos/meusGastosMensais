<?php

use App\Banking\Drivers\FakeAggregator;

return [

    /*
    |--------------------------------------------------------------------------
    | Account aggregators
    |--------------------------------------------------------------------------
    |
    | Each provider has a driver implementing App\Banking\BankAggregator and the
    | secret it signs webhooks with. A provider without a secret has its webhooks
    | refused. The demo provider needs no credentials and is meant for development.
    |
    */

    'providers' => [
        'demo' => [
            'label' => 'Banco Demonstração',
            'driver' => FakeAggregator::class,
            'webhook_secret' => env('BANKING_DEMO_WEBHOOK_SECRET'),
        ],
    ],

    // Days re-read before the last sync, so late-posted movements are not missed.
    // The import keys make the overlap free of duplicates.
    'sync_overlap_days' => 7,

];
