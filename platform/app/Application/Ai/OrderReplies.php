<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Application\Orders\OrderDrafts;
use App\Application\Orders\OrderQuotes;
use App\Domain\Ai\Models\ToolCallRecord;
use App\Domain\Catalog\Models\Product;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;

/** Looks up what the order tools of a turn stored. The model carries no amount and no text of the server. */
final class OrderReplies
{
    private const TOOLS = ['setOrderItem', 'quoteOrder', 'acceptQuote'];

    public function __construct(private readonly OrderQuotes $quotes, private readonly OrderDrafts $drafts) {}

    public function storedBy(Turn $turn): StoredOrderReply
    {
        $calls = ToolCallRecord::query()->where('tenant_id', $turn->tenantId)->where('conversation_id', $turn->conversationId)
            ->where('turn_message_id', $turn->throughMessageId)->where('caller', 'ai')->whereIn('tool', self::TOOLS)->get();
        // A yes of this turn, pressed or typed, has its order already.
        $isOrdered = Order::query()->where('tenant_id', $turn->tenantId)->where('conversation_id', $turn->conversationId)
            ->where('customer_yes_message_id', '>', $turn->afterMessageId)->where('customer_yes_message_id', '<=', $turn->throughMessageId)->exists();
        if ($calls->isEmpty()) {
            return new StoredOrderReply(isOrdered: $isOrdered);
        }
        $chat = Conversation::query()->where('tenant_id', $turn->tenantId)->findOrFail($turn->conversationId);
        $quote = $calls->contains('code', 'quote_will_be_sent') ? $this->openQuote($chat) : null;
        [$text, $metadata] = $quote === null ? [null, []] : $this->quotes->message($chat, $quote);

        return new StoredOrderReply(
            $this->questions($turn, $calls->pluck('product_ids')->flatten()->filter()->unique()->values()->all()),
            $text, $metadata, $isOrdered || $calls->contains('code', 'order_received'),
        );
    }

    /** The newest one, unless the draft has changed again since. */
    private function openQuote(Conversation $chat): ?OrderQuote
    {
        $quote = $this->quotes->newest($chat);

        return $quote?->result === OrderQuote::OPEN && $quote->draft_version === $this->drafts->of($chat)->version ? $quote : null;
    }

    /**
     * @param  list<int>  $productIds  Those without a price.
     * @return list<string>
     */
    private function questions(Turn $turn, array $productIds): array
    {
        return Product::query()->where('tenant_id', $turn->tenantId)->where('shop_id', $turn->shopId)->whereKey($productIds)->orderBy('id')
            ->pluck('name')->map(static fn (string $name): string => "The customer wants to order \"{$name}\", which has no price yet. What does it cost?")
            ->values()->all();
    }
}
