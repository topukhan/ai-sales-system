<?php

declare(strict_types=1);

return [
    // Not a secret. MESSENGER_APP_ID is its older name.
    'app_id' => env('META_APP_ID') ?: env('MESSENGER_APP_ID'),

    'graph_version' => env('MESSENGER_GRAPH_VERSION') ?: 'v25.0',

    // A server on this computer that stands in for Meta. See MetaAddress.
    'test_url' => env('META_GRAPH_TEST_URL'),
];
