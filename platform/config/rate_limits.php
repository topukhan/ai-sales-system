<?php
// Per-minute limits. Widget limits are keyed by IP + widget public_id, so one
// merchant's widget being hammered does not block another merchant's widget
// from the same IP. Login is keyed by IP + email; register by IP.
return [
 'widget_bootstrap' => (int) env('RATE_WIDGET_BOOTSTRAP_PER_MINUTE', 60),
 'widget_conversations' => (int) env('RATE_WIDGET_CONVERSATIONS_PER_MINUTE', 10),
 'widget_messages' => (int) env('RATE_WIDGET_MESSAGES_PER_MINUTE', 30),
 'widget_fetch' => (int) env('RATE_WIDGET_FETCH_PER_MINUTE', 120),
 'auth_login' => (int) env('RATE_AUTH_LOGIN_PER_MINUTE', 10),
 'auth_register' => (int) env('RATE_AUTH_REGISTER_PER_MINUTE', 5),
];
