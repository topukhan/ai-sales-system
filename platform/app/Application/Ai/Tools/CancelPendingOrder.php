<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Application\Orders\CancelQuestions;
use App\Application\Orders\CustomerCancellation;
use App\Application\Orders\ReplaceableOrders;
use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolRisk;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;

/** The first call has the server ask the customer. Only a call in the turn of their yes to that cancels. */
final class CancelPendingOrder implements Tool
{
    public function __construct(
        private readonly TurnOrder $turn,
        private readonly ReplaceableOrders $orders,
        private readonly CancelQuestions $questions,
        private readonly CustomerCancellation $cancellation,
    ) {}

    public function name(): string
    {
        return 'cancelPendingOrder';
    }

    public function description(): string
    {
        return 'When the customer wants to cancel an order: the server asks them to say yes. Call it again when '
            .'cancel_question_waiting_for_a_yes names the order and the customer now says yes. Only the server says that it is cancelled.';
    }

    public function rules(): InputRules
    {
        return new InputRules(['order_id' => ['type' => 'number', 'description' => 'From orders_of_this_chat.']]);
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Commit;
    }

    public function run(ToolContext $context, array $arguments): ToolResult
    {
        return $this->turn->run($context, function (Conversation $chat) use ($context, $arguments): ToolResult {
            $order = $this->orders->lock($chat, $arguments['order_id']);

            return $order === null ? ToolResult::refused('not_found') : $this->cancel($chat, $order, (int) $context->turnMessageId);
        });
    }

    private function cancel(Conversation $chat, Order $order, int $turnMessageId): ToolResult
    {
        $wasAsked = $this->questions->wasJustAsked($chat, $order);
        if ($order->status === OrderStatus::Cancelled->value) {
            // After the question a member came first, and has told the customer: nothing more is said.
            return $wasAsked ? ToolResult::ok(CustomerCancellation::ALREADY) : ToolResult::refused('already_cancelled');
        }
        $conflict = $this->orders->blockedBy($order);
        if ($conflict !== null) {
            return ToolResult::ok('handoff_requested', ['reason' => $wasAsked ? ReplaceableOrders::handoffReason($conflict) : $conflict]);
        }
        if ($this->questions->isAnsweredWithYes($chat, $order, $turnMessageId)) {
            $this->cancellation->cancel($chat, $order);

            return ToolResult::ok(CustomerCancellation::CANCELLED);
        }
        $order->update(['cancel_requested_message_id' => $turnMessageId]);

        return ToolResult::ok('cancel_question_will_be_sent');
    }
}
