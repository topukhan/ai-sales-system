<?php

declare(strict_types=1);

namespace App\Domain\Channels\Sending;

/** What one attempt to send proved. Codes are the numbers of the channel; its texts may repeat private data and stay out. */
final readonly class SendResult
{
    private function __construct(
        public SendOutcome $outcome,
        public ?string $code = null,
        public ?string $messageId = null,
    ) {}

    public static function accepted(string $messageId): self
    {
        return new self(SendOutcome::Accepted, messageId: $messageId);
    }

    public static function of(SendOutcome $outcome, ?string $code): self
    {
        return new self($outcome, $code);
    }
}
