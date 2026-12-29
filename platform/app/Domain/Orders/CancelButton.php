<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use App\Domain\Conversations\Models\Message;

/** A button under "cancel order?". It comes back from the channel as it was sent, so anything else is no button. */
final readonly class CancelButton
{
    private function __construct(public int $orderId, public bool $isKeep) {}

    public static function of(int $orderId, bool $isKeep = false): self
    {
        return new self($orderId, $isKeep);
    }

    public static function fromPayload(string $payload): ?self
    {
        return preg_match('/\Aorder:([1-9][0-9]{0,17}):(cancel|keep)\z/', $payload, $parts) === 1
            ? new self((int) $parts[1], $parts[2] === 'keep')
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
        return "order:{$this->orderId}:".($this->isKeep ? 'keep' : 'cancel');
    }
}
