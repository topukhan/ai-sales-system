<?php

declare(strict_types=1);

return [
    // Not a secret. MESSENGER_APP_ID is its older name.
    'app_id' => env('META_APP_ID') ?: env('MESSENGER_APP_ID'),

    'graph_version' => env('MESSENGER_GRAPH_VERSION') ?: 'v25.0',

    /*
     * From which hosts, and their subdomains, the picture of a payment claim is fetched. Meta's webhook reference
     * names no host for attachment addresses: these two domains of Meta are an assumption, to be confirmed with a real
     * page. A picture from another host is not fetched, and the claim says to look in the channel's inbox.
     */
    'attachment_hosts' => ['fbcdn.net', 'fbsbx.com'],

    // A server on this computer that stands in for Meta. See MetaAddress.
    'test_url' => env('META_GRAPH_TEST_URL'),
];
