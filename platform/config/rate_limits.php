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
 'messenger_webhook' => (int) env('RATE_MESSENGER_WEBHOOK_PER_MINUTE', 300),
 'auth_login' => (int) env('RATE_AUTH_LOGIN_PER_MINUTE', 10),
 'auth_register' => (int) env('RATE_AUTH_REGISTER_PER_MINUTE', 5),
 'auth_forgot' => (int) env('RATE_AUTH_FORGOT_PER_MINUTE', 5),
 'tenant_create' => (int) env('RATE_TENANT_CREATE_PER_MINUTE', 5),
 'invitation_create' => (int) env('RATE_INVITATION_CREATE_PER_MINUTE', 10),
 'invitation_accept' => (int) env('RATE_INVITATION_ACCEPT_PER_MINUTE', 20),
 'auth_reset' => (int) env('RATE_AUTH_RESET_PER_MINUTE', 10),
];
