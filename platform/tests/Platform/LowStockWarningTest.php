<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Models\Order;

/** Nothing is reserved. The merchant sees that a product runs out and how many other pending orders want it. */
class LowStockWarningTest extends ApprovalTestCase
{
    public function test_two_orders_of_the_last_item_both_warn_and_both_stay_pending(): void
    {
        $first = $this->order();
        $this->assertSame([], $this->warnings($first));
        $this->setAvailability('low_stock');
        $this->messenger(self::says('bob', 'mid.bob', 'Hello'))->assertOk();
        $this->customerChat = Conversation::query()->latest('id')->firstOrFail();
        $second = $this->order(['phone' => '01811000002']);
        $this->assertNotSame($first->customer_id, $second->customer_id);

        foreach ([$first, $second] as $order) {
            $this->assertSame([['low_stock', 1]], $this->warnings($order));
            $this->assertSame('pending', $order->fresh()->status);
        }
        $list = $this->getJson("/merchant/shops/{$this->a['shop']->id}/orders")->assertOk()->json('data');
        $this->assertSame([1, 1], array_map(static fn (array $o): int => $o['warnings'][0]['other_pending_orders'], $list));

        $this->setAvailability('out_of_stock');
        $this->assertSame([['out_of_stock', 1]], $this->warnings($first));
        $this->cancel($second)->assertOk();
        $this->assertSame([['out_of_stock', 0]], $this->warnings($first));
        $this->assertSame([], $this->warnings($second), 'A cancelled order wants nothing.');
    }

    private function setAvailability(string $status): void
    {
        $this->patchJson("/merchant/shops/{$this->a['shop']->id}/products/{$this->a['product']->id}/availability", ['availability_status' => $status])
            ->assertOk();
    }

    /** @return list<array{string, int}> */
    private function warnings(Order $order): array
    {
        return array_map(static fn (array $w): array => [$w['code'], $w['other_pending_orders']], $this->getJson($this->orderUrl($order))->assertOk()->json('warnings'));
    }
}
