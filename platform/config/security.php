<?php

return [
    // Visitor conversation token lifetime. Expired tokens are denied (404,
    // same as a wrong token); the visitor starts a new conversation.
    'visitor_token_ttl_days' => (int) env('VISITOR_TOKEN_TTL_DAYS', 30),

    // The proxies in front of this server: addresses or ranges with commas between them, or * for any. Empty: none.
    // It must be filled behind a proxy, or all visitors share one address and its limits.
    'trusted_proxies' => env('TRUSTED_PROXIES'),
];
