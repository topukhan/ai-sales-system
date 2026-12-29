<?php

declare(strict_types=1);

namespace App\Domain\Ai\Enums;

/** What an answer of the AI is about, as the model names it. The server decides what may leave by it. */
enum ReplyTopic: string
{
    case Product = 'product';
    case Delivery = 'delivery';
    case Payment = 'payment';
    case Refund = 'refund';
    case Discount = 'discount';
    case OrderStatus = 'order_status';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** Only on these topics the words of the AI reach the customer. */
    public function isWrittenByAi(): bool
    {
        return $this === self::Product || $this === self::Delivery || $this === self::Other;
    }
}
