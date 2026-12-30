<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use App\Domain\Conversations\Models\Message;

/** A button under a total that was filled in later. It names the order and the message that told the total. */
final readonly class TotalButton
{
    private function __construct(public int $orderId, public int $totalMessageId) {}

    public static function of(int $orderId, int $totalMessageId): self
    {
        return new self($orderId, $totalMessageId);
    }

    public static function fromPayload(string $payload): ?self
    {
        return preg_match('/\Atotal:([1-9][0-9]{0,17}):([1-9][0-9]{0,17})\z/', $payload, $parts) === 1
            ? new self((int) $parts[1], (int) $parts[2])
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
        return "total:{$this->orderId}:{$this->totalMessageId}";
    }
}
