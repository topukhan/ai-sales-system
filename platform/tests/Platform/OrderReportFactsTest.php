<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;

/** What a later report asks is stored: each sent quote with its result, the handoff reason and the cancel reason. */
class OrderReportFactsTest extends OrderedByChatTestCase
{
    public function test_quotes_results_and_reasons_are_kept(): void
    {
        $order = $this->placeOrder();
        $this->changesTo($order, 2);
        $this->changesTo($order, 3, 'make it three please');
        $this->press('confirm', $this->newestQuote()->id);
        $new = Order::query()->whereKeyNot($order->id)->sole();
        $this->saysCancel($new);
        $this->pressCancel($new);
        $this->says2('one more', [[$this->item()], [['quoteOrder']]]);
        $this->press('confirm', $this->newestQuote()->id);
        $last = Order::query()->orderByDesc('id')->firstOrFail();
        $this->approveByMember($last)->assertOk();
        $this->saysCancel($last);

        $quotes = OrderQuote::query()->orderBy('id')->get();
        $this->assertSame(['accepted', 'replaced', 'accepted', 'accepted'], $quotes->pluck('result')->all());
        $this->assertSame([], $quotes->filter(static fn (OrderQuote $quote): bool => $quote->message_id === null || $quote->result_at === null)->all());
        $this->assertSame(['replaced', 'customer_request', null], Order::query()->orderBy('id')->pluck('cancellation_code')->all());
        $this->assertSame(['order_not_pending'], HandoffEpisode::query()->pluck('reason')->all());
    }
}
