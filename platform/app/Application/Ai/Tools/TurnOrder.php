<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Application\Orders\OrderLock;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolCaller;
use App\Domain\Conversations\Enums\HandlingMode;
use App\Domain\Conversations\Enums\InboxStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderDraft;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * How an order tool writes during a turn of the AI: under the locks of ordering, and only while the turn is not out
 * of date (ADR 0010 §1.4). A person orders over the order form, which knows who they are.
 */
final class TurnOrder
{
    public function __construct(private readonly OrderLock $lock) {}

    /** @param  Closure(Conversation): ToolResult  $work */
    public function run(ToolContext $context, Closure $work): ToolResult
    {
        if ($context->caller !== ToolCaller::Ai || $context->conversationId === null) {
            return ToolResult::refused('use_the_order_form');
        }

        try {
            return $this->lock->run($context->tenantId, $context->shopId, $context->conversationId, static function (Conversation $chat) use ($context, $work): ToolResult {
                $stale = match (true) {
                    $chat->inbox_status === InboxStatus::Closed->value => 'chat_closed',
                    $chat->handling_mode !== HandlingMode::Ai->value => 'with_person',
                    Message::customerWroteAfter($chat, (int) $context->turnMessageId) => 'out_of_date',
                    default => null,
                };

                return $stale === null ? $work($chat) : ToolResult::refused($stale);
            }, readsPrices: true);
        } catch (ModelNotFoundException) {
            return ToolResult::refused('not_found');
        }
    }

    /**
     * What the model is told after a change of the draft. An order that was placed is not changed by it.
     *
     * @return array<string, mixed>
     */
    public static function saved(Conversation $chat, OrderDraft $draft): array
    {
        $placed = $draft->replaces_order_id ?? Order::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->where('status', '!=', OrderStatus::Cancelled->value)->max('id');

        return ['missing' => self::missing($draft)] + ($placed === null ? [] : ['placed_order_unchanged' => (int) $placed]);
    }

    /** @return list<string> What a quote still needs, in the words of setOrderDetail. */
    public static function missing(OrderDraft $draft): array
    {
        $names = ['items' => 'items', 'customer_name' => 'name', 'phone' => 'phone', 'delivery_address' => 'address'];

        return array_map(static fn (string $field): string => $names[$field], $draft->missing());
    }
}
