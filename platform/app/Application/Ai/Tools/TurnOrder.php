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

    /** @return list<string> What a quote still needs, in the words of setOrderDetail. */
    public static function missing(OrderDraft $draft): array
    {
        $names = ['items' => 'items', 'customer_name' => 'name', 'phone' => 'phone', 'delivery_address' => 'address'];

        return array_map(static fn (string $field): string => $names[$field], $draft->missing());
    }
}
