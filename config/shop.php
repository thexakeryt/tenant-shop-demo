<?php

declare(strict_types=1);

return [
    // Unpaid card orders hold stock this long, then orders:release-expired fails them.
    'card_hold_minutes' => (int) env('SHOP_CARD_HOLD_MINUTES', 30),
];
