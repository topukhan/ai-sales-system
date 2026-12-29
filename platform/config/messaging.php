<?php

declare(strict_types=1);

/*
 * Values are checked by App\Application\Messaging\MessagingSettings. A wrong one is replaced by the default (or by
 * "off") and reported: see `php artisan messages:check`.
 */
return [
    // Who answers customers: off, fixed (always auto_reply_text) or ai.
    'auto_reply' => env('AUTO_REPLY', 'off'),
    'auto_reply_text' => env('AUTO_REPLY_TEXT'),

    // Seconds without a new message before a reply is prepared, and the longest a customer who keeps writing waits.
    'quiet_seconds' => env('AUTO_REPLY_QUIET_SECONDS'),
    'max_wait_seconds' => env('AUTO_REPLY_MAX_WAIT_SECONDS'),
    // How long one attempt to prepare a reply may take before another one takes over.
    'claim_seconds' => env('AUTO_REPLY_CLAIM_SECONDS'),

    // Attempts for one webhook event, one reply or one message to a customer, and the wait after the first failed one. It doubles each time.
    'max_attempts' => env('MESSAGE_MAX_ATTEMPTS'),
    'retry_seconds' => env('MESSAGE_RETRY_SECONDS'),

    // How long one request to Meta may take. The job that sends a message ends after 60 seconds.
    'meta_timeout_seconds' => env('META_TIMEOUT_SECONDS'),

    // How long all requests to the AI for one reply may take together.
    'ai_turn_seconds' => env('AI_TURN_SECONDS'),

    // How long the encrypted webhook content is kept after it was processed, or after it failed for good.
    'keep_processed_days' => env('MESSAGE_CONTENT_KEEP_DAYS'),
    'keep_failed_days' => env('MESSAGE_CONTENT_KEEP_FAILED_DAYS'),
];
