<?php

declare(strict_types=1);

namespace App\Application\Messaging;

/**
 * The only reader of config/messaging.php. A missing number gets its default. A wrong value never takes effect:
 * the default is used and problems() says so, in words for the person who runs the server.
 */
final class MessagingSettings
{
    /** [environment variable, default, smallest, largest] */
    private const NUMBERS = [
        'quiet_seconds' => ['AUTO_REPLY_QUIET_SECONDS', 6, 0, 120],
        'max_wait_seconds' => ['AUTO_REPLY_MAX_WAIT_SECONDS', 30, 0, 600],
        'claim_seconds' => ['AUTO_REPLY_CLAIM_SECONDS', 120, 1, 3600],
        'max_attempts' => ['MESSAGE_MAX_ATTEMPTS', 5, 1, 20],
        'retry_seconds' => ['MESSAGE_RETRY_SECONDS', 60, 0, 3600],
        'meta_timeout_seconds' => ['META_TIMEOUT_SECONDS', 10, 2, 30],
        'keep_processed_days' => ['MESSAGE_CONTENT_KEEP_DAYS', 7, 0, 90],
        'keep_failed_days' => ['MESSAGE_CONTENT_KEEP_FAILED_DAYS', 30, 0, 90],
    ];

    public function quietSeconds(): int
    {
        return $this->number('quiet_seconds');
    }

    public function maxWaitSeconds(): int
    {
        return $this->number('max_wait_seconds');
    }

    public function claimSeconds(): int
    {
        return $this->number('claim_seconds');
    }

    public function maxAttempts(): int
    {
        return $this->number('max_attempts');
    }

    /** Doubles with every failed attempt: one minute, two, four and so on, at most an hour. */
    public function retryDelaySeconds(int $failedAttempts): int
    {
        return min(3600, $this->number('retry_seconds') * 2 ** max(0, min(10, $failedAttempts - 1)));
    }

    public function metaTimeoutSeconds(): int
    {
        return $this->number('meta_timeout_seconds');
    }

    public function keepProcessedDays(): int
    {
        return $this->number('keep_processed_days');
    }

    public function keepFailedDays(): int
    {
        return $this->number('keep_failed_days');
    }

    public function autoReplyText(): string
    {
        return trim((string) config('messaging.auto_reply_text'));
    }

    /** What is really in effect. Anything that is not clearly safe means Off. */
    public function autoReply(): AutoReply
    {
        $wanted = $this->wantedAutoReply();

        return match (true) {
            $wanted === AutoReply::Fixed && $this->autoReplyText() === '' => AutoReply::Off,
            $wanted === AutoReply::Ai && $this->aiIsBuiltInTest() && ! app()->environment('local', 'testing') => AutoReply::Off,
            default => $wanted ?? AutoReply::Off,
        };
    }

    /** @return list<string> One sentence for each setting that is wrong or missing. */
    public function problems(): array
    {
        $problems = [];
        foreach (['meta_app_secret' => ['META_APP_SECRET', 'Every Messenger webhook is refused with 403.'], 'meta_verify_token' => ['META_VERIFY_TOKEN', 'Meta cannot confirm the webhook address.']] as $key => [$variable, $effect]) {
            if (trim((string) config("webhooks.{$key}")) === '') {
                $problems[] = "{$variable} is not set. {$effect}";
            }
        }
        if (trim((string) config('meta.app_id')) === '') {
            $problems[] = 'META_APP_ID is not set. It is only known that an access token belongs to a page, not that it was made for your app and may send.';
        }
        foreach (self::NUMBERS as $key => [$variable, $default, $min, $max]) {
            if ($this->hasValue($key) && $this->valid($key) === null) {
                $problems[] = "{$variable} must be a whole number from {$min} to {$max}. {$default} is used.";
            }
        }

        return [...$problems, ...$this->autoReplyProblems()];
    }

    /** @return list<string> */
    private function autoReplyProblems(): array
    {
        $wanted = $this->wantedAutoReply();

        return match (true) {
            $wanted === null => ['AUTO_REPLY must be off, fixed or ai. Nobody is answered automatically.'],
            $wanted === $this->autoReply() => [],
            $wanted === AutoReply::Fixed => ['AUTO_REPLY is fixed, but AUTO_REPLY_TEXT is empty. Nobody is answered automatically.'],
            default => ['AUTO_REPLY is ai, but AI_PROVIDER is the built-in test answers. They never answer customers on this server. Nobody is answered automatically.'],
        };
    }

    private function wantedAutoReply(): ?AutoReply
    {
        $value = config('messaging.auto_reply');

        // An empty value, and the word off without quotes, which some tools read as false, mean off.
        return in_array($value, [null, false, ''], true) ? AutoReply::Off : AutoReply::tryFrom(strtolower(trim((string) $value)));
    }

    private function aiIsBuiltInTest(): bool
    {
        return config('ai.provider') !== 'gemini';
    }

    private function number(string $key): int
    {
        return $this->valid($key) ?? self::NUMBERS[$key][1];
    }

    private function valid(string $key): ?int
    {
        [, , $min, $max] = self::NUMBERS[$key];
        $value = config("messaging.{$key}");
        $number = is_bool($value) ? false : filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

        return $number === false ? null : $number;
    }

    private function hasValue(string $key): bool
    {
        return ! in_array(config("messaging.{$key}"), [null, ''], true);
    }
}
