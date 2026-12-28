<?php

declare(strict_types=1);

return [
    // Copied from .env.example, an unused name is empty, not missing. That is why these use ?: and not a default.
    'meta_app_secret' => env('META_APP_SECRET') ?: env('MESSENGER_APP_SECRET'),
    'meta_verify_token' => env('META_VERIFY_TOKEN') ?: env('MESSENGER_VERIFY_TOKEN'),
    'whatsapp_app_secret' => env('WHATSAPP_APP_SECRET') ?: env('META_APP_SECRET') ?: env('MESSENGER_APP_SECRET'),
    'whatsapp_verify_token' => env('WHATSAPP_VERIFY_TOKEN') ?: env('META_VERIFY_TOKEN') ?: env('MESSENGER_VERIFY_TOKEN'),
    'replay_window_seconds' => (int) env('WEBHOOK_REPLAY_WINDOW_SECONDS', 300),
    'queue' => env('WEBHOOK_QUEUE', 'default'),
];
