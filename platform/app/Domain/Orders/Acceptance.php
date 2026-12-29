<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;

/** What a yes came to: an order, or the reason why not and the quote that counts now. */
final readonly class Acceptance
{
    private function __construct(
        public ?Order $order = null,
        public ?string $refused = null,
        public ?OrderQuote $quote = null,
    ) {}

    public static function ordered(Order $order): self
    {
        return new self(order: $order);
    }

    public static function refused(string $reason, ?OrderQuote $current = null): self
    {
        return new self(refused: $reason, quote: $current);
    }
}
