<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Turns;

/** Exactly one of: a reply for the customer, a reason to hand over to a person, or nothing. */
final readonly class TurnResult
{
    /** @param  array<string, mixed>  $metadata */
    private function __construct(
        public ?string $replyText = null,
        public ?string $handoffReason = null,
        public string $handoffEvent = 'handoff.triggered',
        public array $metadata = [],
        public string $waitingReason = 'auto_reply_off',
    ) {}

    /** @param  array<string, mixed>  $metadata  Stored with the reply. */
    public static function reply(string $text, array $metadata = []): self
    {
        return new self(replyText: $text, metadata: $metadata);
    }

    /** @param  string  $auditEvent  How the audit log names it. */
    public static function handoff(string $reason, string $auditEvent = 'handoff.triggered'): self
    {
        return new self(handoffReason: mb_substr($reason, 0, 128), handoffEvent: $auditEvent);
    }

    /** Nobody answers automatically. The chat waits for a person, but the AI is not switched off for it. */
    public static function nothing(string $reason = 'auto_reply_off'): self
    {
        return new self(waitingReason: $reason);
    }
}
