<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Application\Conversations\ServerTexts;
use App\Application\Orders\OrderTexts;
use App\Domain\Conversations\CustomerLanguage;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Conversations\Turns\TurnResult;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;

/**
 * A question about an order gets its state in the words of the server. What the state does not tell, such as when an
 * approved order arrives, the team is asked; without an order the team is asked only.
 */
final class OrderStatusReply
{
    /**
     * @param  list<string>  $questions  Of the AI, for the team.
     * @param  array<string, mixed>  $metadata
     */
    public function for(Turn $turn, array $questions, array $metadata): TurnResult
    {
        $order = $this->orderAskedAbout($turn);
        if ($order === null) {
            return TurnResult::answered(null, $metadata, $questions ?: [$turn->text()]);
        }
        if ($order->status === OrderStatus::Confirmed->value) {
            $questions = $questions ?: [$turn->text()];
        }

        return TurnResult::answered(
            self::textOf($order, ServerTexts::languageOf($turn->tenantId, $turn->conversationId)), $metadata, $questions,
        );
    }

    public static function textOf(Order $order, CustomerLanguage $language): string
    {
        $text = match ($order->status) {
            OrderStatus::Pending->value => OrderTexts::STATUS_PENDING,
            OrderStatus::Confirmed->value => OrderTexts::APPROVED,
            default => OrderTexts::CANCELLED,
        };

        return OrderTexts::get($text, $language, [':order' => (string) $order->id]);
    }

    /** The newest order of the chat that is not cancelled, else the newest. */
    private function orderAskedAbout(Turn $turn): ?Order
    {
        $orders = Order::query()->where('tenant_id', $turn->tenantId)->where('conversation_id', $turn->conversationId)->orderByDesc('id');

        return (clone $orders)->where('status', '!=', OrderStatus::Cancelled->value)->first() ?? $orders->first();
    }
}
