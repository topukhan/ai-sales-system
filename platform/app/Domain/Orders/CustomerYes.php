<?php

declare(strict_types=1);

namespace App\Domain\Orders;

/** The evidence that the customer agreed. An order is only ever created together with one. */
final readonly class CustomerYes
{
    public const BUTTON = 'button';

    public const MESSAGE = 'message';

    public const MEMBER = 'member';

    private function __construct(
        public string $source,
        public ?int $messageId = null,
        public ?string $note = null,
        public ?int $memberId = null,
    ) {}

    /** A member is named when they created the order from a press, with their own words about it. */
    public static function pressed(int $messageId, ?int $memberId = null, ?string $note = null): self
    {
        return new self(self::BUTTON, $messageId, $note, $memberId);
    }

    public static function written(int $messageId): self
    {
        return new self(self::MESSAGE, $messageId);
    }

    /** A member entered the order and says how the customer agreed. */
    public static function enteredBy(int $memberId, string $note): self
    {
        return new self(self::MEMBER, note: $note, memberId: $memberId);
    }

    /** A person creates the order, whatever the evidence is. */
    public function isByMember(): bool
    {
        return $this->memberId !== null;
    }
}
