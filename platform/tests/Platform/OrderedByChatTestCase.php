<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use Illuminate\Testing\TestResponse;

/** A customer who has ordered one piece by chat, and what they and a member may do with that order afterwards. */
abstract class OrderedByChatTestCase extends ChatOrderTestCase
{
    protected function placeOrder(string $wish = 'I want to order', string $yes = 'yes'): Order
    {
        $this->asksForQuote($wish);
        $this->says2($yes, [[['acceptQuote']]]);

        return Order::query()->sole();
    }

    /** The model asks to cancel: the first time the server asks back, after a yes it cancels. */
    protected function saysCancel(Order $order, string $text = 'cancel my order', string $reply = self::FILLER): void
    {
        $this->says2($text, [[['cancelPendingOrder', ['order_id' => $order->id]]]], $reply);
    }

    /** The model changes a pending order to the given number of pieces, and the new quote goes out. */
    protected function changesTo(Order $order, int $pieces, string $text = 'make it two please'): void
    {
        $this->says2($text, [[['startOrderChange', ['order_id' => $order->id]]], [$this->item(quantity: $pieces)], [['quoteOrder']]]);
    }

    protected function pressCancel(Order $order, string $action = 'cancel'): void
    {
        $this->travel(5)->seconds();
        $this->messenger(self::says('ann', "mid.{$action}{$order->id}", 'Yes, cancel', [
            'quick_reply' => ['payload' => "order:{$order->id}:{$action}"],
        ]))->assertOk();
    }

    protected function newestQuote(): OrderQuote
    {
        return OrderQuote::query()->orderByDesc('id')->firstOrFail();
    }

    protected function approveByMember(Order $order): TestResponse
    {
        return $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->postJson("/merchant/shops/{$this->a['shop']->id}/orders/{$order->id}/confirm", ['version' => $order->fresh()->version]);
    }

    protected function claimPayment(Order $order): void
    {
        $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->postJson("/merchant/shops/{$this->a['shop']->id}/orders/{$order->id}/payments", ['method' => 'bkash'])->assertCreated();
    }

    protected function chatRow(): Conversation
    {
        return Conversation::query()->sole();
    }
}
