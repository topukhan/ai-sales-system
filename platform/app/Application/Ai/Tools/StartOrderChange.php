<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Application\Orders\OrderDrafts;
use App\Application\Orders\ReplaceableOrders;
use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolRisk;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Enums\OrderStatus;

/** In the record of a call, product IDs are those without a price: the team is asked about them with the reply. */
final class StartOrderChange implements Tool
{
    public function __construct(
        private readonly TurnOrder $turn,
        private readonly OrderDrafts $drafts,
        private readonly ReplaceableOrders $orders,
    ) {}

    public function name(): string
    {
        return 'startOrderChange';
    }

    public function description(): string
    {
        return 'Only when the customer wants to change an order they placed already, not for one more order: call it first, '
            .'then change with setOrderItem or setOrderDetail, then call quoteOrder.';
    }

    public function rules(): InputRules
    {
        return new InputRules(['order_id' => ['type' => 'number', 'description' => 'From orders_of_this_chat.']]);
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Draft;
    }

    public function run(ToolContext $context, array $arguments): ToolResult
    {
        return $this->turn->run($context, fn (Conversation $chat): ToolResult => $this->start($chat, $arguments['order_id']));
    }

    private function start(Conversation $chat, int $orderId): ToolResult
    {
        $order = $this->orders->lock($chat, $orderId);
        if ($order === null) {
            return ToolResult::refused('not_found');
        }
        if ($order->status === OrderStatus::Cancelled->value) {
            return ToolResult::refused('already_cancelled');
        }
        $conflict = $this->orders->blockedBy($order);
        if ($conflict !== null) {
            return ToolResult::ok('handoff_requested', ['reason' => $conflict]);
        }
        $this->drafts->replace($chat, $order);
        $unpriced = $this->drafts->dropUnorderable($chat);
        $draft = $this->drafts->of($chat);

        return ToolResult::ok('draft_saved', ['items' => $draft->items ?? [], 'missing' => TurnOrder::missing($draft)], $unpriced);
    }
}
