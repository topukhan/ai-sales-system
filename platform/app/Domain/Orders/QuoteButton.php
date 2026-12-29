<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use App\Domain\Conversations\Models\Message;

/** A button under a quote. It comes back from the channel as it was sent, so anything else is no button. */
final readonly class QuoteButton
{
    public const CONFIRM = 'confirm';

    public const CHANGE = 'change';

    private function __construct(public int $quoteId, public string $action) {}

    public static function of(int $quoteId, string $action): self
    {
        return new self($quoteId, $action);
    }

    public static function fromPayload(string $payload): ?self
    {
        return preg_match('/\Aquote:([1-9][0-9]{0,17}):(confirm|change)\z/', $payload, $parts) === 1
            ? new self((int) $parts[1], $parts[2])
            : null;
    }

    /** The button the customer pressed, when the message is a press. */
    public static function pressedIn(?Message $message): ?self
    {
        $payload = $message?->metadata['button'] ?? null;

        return is_string($payload) ? self::fromPayload($payload) : null;
    }

    public function payload(): string
    {
        return "quote:{$this->quoteId}:{$this->action}";
    }
}
