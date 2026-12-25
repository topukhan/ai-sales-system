<?php
// Widget CORS is handled per-widget by App\Http\Middleware\WidgetCors
// (reflect only merchant-allowed origins). Framework CORS stays closed:
// no paths, no origins — the Laravel default would allow api/* from *.
return [
 'paths' => [],
 'allowed_methods' => [],
 'allowed_origins' => [],
 'allowed_origins_patterns' => [],
 'allowed_headers' => [],
 'exposed_headers' => [],
 'max_age' => 0,
 'supports_credentials' => false,
];
