<?php
return [
 // Visitor conversation token lifetime. Expired tokens are denied (404,
 // same as a wrong token); the visitor starts a new conversation.
 'visitor_token_ttl_days' => (int) env('VISITOR_TOKEN_TTL_DAYS', 30),
];
