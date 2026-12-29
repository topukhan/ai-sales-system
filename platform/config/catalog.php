<?php

declare(strict_types=1);

return [
    // Lets a merchant choose their own website or system as the source of products and prices.
    'external_mode_enabled' => (bool) env('CATALOG_EXTERNAL_MODE_ENABLED', false),
];
