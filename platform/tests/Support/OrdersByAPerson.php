<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use Illuminate\Testing\TestResponse;

/** A signed-in member orders for a customer over the order form. Needs $this->a, the business of the fixture. */
trait OrdersByAPerson
{
    protected function chatUrl(?Conversation $chat = null): string
    {
        return "/merchant/shops/{$this->a['shop']->id}/inbox/conversations/".($chat ?? $this->a['conversation'])->id;
    }

    /** The product of the fixture becomes one of the shop's own list, in stock. */
    protected function stockProduct(): void
    {
        $this->a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->firstOrCreate(
            ['tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'product_id' => $this->a['product']->id],
            ['status' => 'in_stock'],
        );
    }

    protected function takeOver(?Conversation $chat = null): void
    {
        ($chat ?? $this->a['conversation'])->update(['handling_mode' => 'human']);
    }

    /** @param  array<string, mixed>  $fields  Over the complete details of one piece of the fixture's product. */
    protected function draft(array $fields = [], ?Conversation $chat = null): TestResponse
    {
        return $this->putJson($this->chatUrl($chat).'/order-draft', $fields + [
            'items' => [['product_id' => $this->a['product']->id, 'quantity' => 1]], 'customer_name' => 'Buyer',
            'phone' => '01711000009', 'delivery_address' => 'Dhaka',
        ]);
    }

    protected function quote(bool $send = false, ?Conversation $chat = null): TestResponse
    {
        return $this->postJson($this->chatUrl($chat).'/order-quotes', ['send' => $send]);
    }

    protected function orderQuote(int $quoteId, ?Conversation $chat = null, string $yes = 'by phone'): TestResponse
    {
        return $this->postJson($this->chatUrl($chat).'/orders', ['quote_id' => $quoteId, 'customer_yes' => $yes]);
    }

    /**
     * Draft, quote and order. The first step that is refused is the answer.
     *
     * @param  array<string, mixed>  $fields
     */
    protected function orderByForm(array $fields = [], ?Conversation $chat = null): TestResponse
    {
        $this->takeOver($chat);
        $draft = $this->draft($fields, $chat);
        if ($draft->status() !== 200) {
            return $draft;
        }
        $quote = $this->quote(false, $chat);

        return $quote->status() === 201 ? $this->orderQuote((int) $quote->json('id'), $chat) : $quote;
    }

    /** Gives an order made directly in the database the quote and yes a confirmed order must have. */
    protected function withCustomerYes(Order $order, int $memberId): void
    {
        $quote = OrderQuote::query()->create([
            ...$order->only(['tenant_id', 'shop_id', 'conversation_id']), 'draft_version' => 1, 'facts' => [], 'result' => OrderQuote::ACCEPTED,
        ]);
        $order->update([
            'quote_id' => $quote->id, 'customer_yes_source' => 'member', 'customer_yes_member_id' => $memberId,
            'customer_yes_note' => 'by phone', 'customer_confirmed_at' => now(),
        ]);
    }
}
