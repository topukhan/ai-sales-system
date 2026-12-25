<?php
// Messenger secrets live only in server env/vault, never DB/dashboard/repo.
// One app/page token pair in v1; per-merchant encrypted tokens are a gap.
return [
 'verify_token' => env('MESSENGER_VERIFY_TOKEN'),
 'app_secret' => env('MESSENGER_APP_SECRET'),
 'page_access_token' => env('MESSENGER_PAGE_ACCESS_TOKEN'),
 'graph_version' => env('MESSENGER_GRAPH_VERSION', 'v21.0'),
 'graph_base_url' => env('MESSENGER_GRAPH_BASE_URL', 'https://graph.facebook.com'),
];
