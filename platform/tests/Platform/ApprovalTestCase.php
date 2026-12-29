<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Orders\Models\Order;
use App\Domain\Tenancy\Models\ShopPolicy;
use Illuminate\Testing\TestResponse;
use Tests\Support\OrdersByAPerson;

/**
 * A customer wrote on Messenger and the owner takes the chat over. One piece costs 850, cash on delivery costs 10
 * and the area "Inside Dhaka" 60, so an order with all amounts is 920.
 */
abstract class ApprovalTestCase extends MessagingTestCase
{
    use OrdersByAPerson;

    protected DeliveryZone $zone;

    protected Conversation $customerChat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stockProduct();
        $owner = ['tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id];
        ShopPolicy::query()->create($owner + ['policy_version' => 1, 'cod_enabled' => true, 'cod_fee' => '10.00']);
        $this->zone = DeliveryZone::query()->create($owner + ['name' => 'Inside Dhaka', 'charge' => '60.00']);
        $this->messenger(self::says('ann', 'mid.first', 'Hello'))->assertOk();
        $this->customerChat = Conversation::query()->latest('id')->firstOrFail();
        $this->takeOver($this->customerChat);
        $this->signIn($this->a['user'], $this->a['tenant']->id);
    }

    /**
     * A pending order of the chat, with the delivery charge unless the fields say otherwise.
     *
     * @param  array<string, mixed>  $fields
     */
    protected function order(array $fields = []): Order
    {
        $id = $this->orderByForm($fields + ['delivery_zone_id' => $this->zone->id], $this->customerChat)->assertCreated()->json('id');

        return Order::query()->findOrFail($id);
    }

    protected function orderUrl(Order $order): string
    {
        return "/merchant/shops/{$this->a['shop']->id}/orders/{$order->id}";
    }

    /** @param  array<string, mixed>  $data  Over the version the order has now. */
    protected function approve(Order $order, array $data = []): TestResponse
    {
        return $this->postJson($this->orderUrl($order).'/confirm', $data + ['version' => $order->fresh()->version]);
    }

    /** @param  array<string, mixed>  $data */
    protected function cancel(Order $order, array $data = []): TestResponse
    {
        return $this->postJson($this->orderUrl($order).'/cancel', $data + ['version' => $order->fresh()->version, 'cancellation_reason' => 'Out of cloth']);
    }

    /** @param  array<string, mixed>  $data */
    protected function setCharges(Order $order, array $data): TestResponse
    {
        return $this->postJson($this->orderUrl($order).'/charges', $data + ['version' => $order->fresh()->version]);
    }

    protected function claim(Order $order, string $reference = 'TRX1'): int
    {
        return (int) $this->postJson($this->orderUrl($order).'/payments', ['method' => 'bkash', 'reference' => $reference])
            ->assertCreated()->json('id');
    }

    /** @param  array<string, mixed>  $data */
    protected function verify(Order $order, int $claim, array $data): TestResponse
    {
        return $this->postJson($this->orderUrl($order)."/payments/{$claim}/verify", $data);
    }

    /** @return list<string> What the channel was asked to send from the given count on. */
    protected function textsAfter(int $count): array
    {
        return array_slice($this->meta->texts(), $count);
    }
}
