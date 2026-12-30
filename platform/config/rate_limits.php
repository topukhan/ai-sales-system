<?php

// Per-minute limits. Widget limits are two-layer: per IP + widget public_id,
// plus a per-widget global cap (all IPs) so a distributed flood against one
// merchant is bounded without blocking other merchants. Login is keyed by
// IP + email; register by IP.
return [
    'widget_bootstrap' => (int) env('RATE_WIDGET_BOOTSTRAP_PER_MINUTE', 60),
    'widget_conversations' => (int) env('RATE_WIDGET_CONVERSATIONS_PER_MINUTE', 10),
    'widget_messages' => (int) env('RATE_WIDGET_MESSAGES_PER_MINUTE', 30),
    'widget_fetch' => (int) env('RATE_WIDGET_FETCH_PER_MINUTE', 120),
    'widget_bootstrap_global' => (int) env('RATE_WIDGET_BOOTSTRAP_GLOBAL_PER_MINUTE', 600),
    'widget_conversations_global' => (int) env('RATE_WIDGET_CONVERSATIONS_GLOBAL_PER_MINUTE', 100),
    'widget_messages_global' => (int) env('RATE_WIDGET_MESSAGES_GLOBAL_PER_MINUTE', 300),
    'widget_fetch_global' => (int) env('RATE_WIDGET_FETCH_GLOBAL_PER_MINUTE', 1200),
    // The website chat of version 2.
    'chat_widget_sessions' => (int) env('RATE_CHAT_WIDGET_SESSIONS_PER_MINUTE', 10),
    'chat_widget_sessions_total' => (int) env('RATE_CHAT_WIDGET_SESSIONS_TOTAL_PER_MINUTE', 120),
    'chat_widget_messages' => (int) env('RATE_CHAT_WIDGET_MESSAGES_PER_MINUTE', 20),
    'chat_widget_messages_address' => (int) env('RATE_CHAT_WIDGET_MESSAGES_ADDRESS_PER_MINUTE', 120),
    'chat_widget_messages_total' => (int) env('RATE_CHAT_WIDGET_MESSAGES_TOTAL_PER_MINUTE', 600),
    'chat_widget_reads' => (int) env('RATE_CHAT_WIDGET_READS_PER_MINUTE', 120),
    'chat_widget_reads_address' => (int) env('RATE_CHAT_WIDGET_READS_ADDRESS_PER_MINUTE', 600),
    'chat_widget_reads_total' => (int) env('RATE_CHAT_WIDGET_READS_TOTAL_PER_MINUTE', 3000),
    'messenger_webhook' => (int) env('RATE_MESSENGER_WEBHOOK_PER_MINUTE', 300),
    // Each reply brings several status reports.
    'whatsapp_webhook' => (int) env('RATE_WHATSAPP_WEBHOOK_PER_MINUTE', 1200),
    'auth_login' => (int) env('RATE_AUTH_LOGIN_PER_MINUTE', 10),
    'auth_register' => (int) env('RATE_AUTH_REGISTER_PER_MINUTE', 5),
    'auth_forgot' => (int) env('RATE_AUTH_FORGOT_PER_MINUTE', 5),
    'tenant_create' => (int) env('RATE_TENANT_CREATE_PER_MINUTE', 5),
    'invitation_create' => (int) env('RATE_INVITATION_CREATE_PER_MINUTE', 10),
    'invitation_accept' => (int) env('RATE_INVITATION_ACCEPT_PER_MINUTE', 20),
    'auth_reset' => (int) env('RATE_AUTH_RESET_PER_MINUTE', 10),
];
