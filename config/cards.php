<?php

return [

    /*
    | Card purchases recorded before this moment were refunded by cancelling only the
    | unbilled instalments; since then the billed ones come back as a credit. Refunding
    | an older purchase asks first whether that credit was already typed in by hand.
    */
    'refund_credit_since' => env('CARDS_REFUND_CREDIT_SINCE', '2026-12-06T02:35:00-03:00'),

];
