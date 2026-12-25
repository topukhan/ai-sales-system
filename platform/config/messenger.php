<?php
// Platform-level only: one Meta app (secret + verify token) in env.
// Per-merchant page tokens live encrypted in DB; page_access_token here is
// only a migration fallback for the first single page. See
// docs/architecture/SECRETS_AND_TENANCY.md.
return [
 'verify_token' => env('MESSENGER_VERIFY_TOKEN'),
 // App ID is not secret; with app_secret it forms the app access token
 // for Graph debug_token validation of merchant page tokens.
 'app_id' => env('MESSENGER_APP_ID'),
 'app_secret' => env('MESSENGER_APP_SECRET'),
 'page_access_token' => env('MESSENGER_PAGE_ACCESS_TOKEN'),
 'graph_version' => env('MESSENGER_GRAPH_VERSION', 'v25.0'),
 'graph_base_url' => env('MESSENGER_GRAPH_BASE_URL', 'https://graph.facebook.com'),
];
