<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Models\MessageDelivery;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Orders\Models\Order;
use App\Domain\Tenancy\Models\ShopPolicy;
use Tests\Support\FakeGemini;

/** A customer orders by chat: signed webhooks in, the Gemini and Meta stand-ins on both sides. */
abstract class ChatOrderTestCase extends AiTestCase
{
    /** Said by the model after its tools; the server says what was done, so this is not sent. */
    protected const FILLER = 'All noted.';

    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $shop = ['tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id];
        ShopPolicy::query()->create($shop + ['policy_version' => 1, 'cod_enabled' => true, 'cod_fee' => '10.00']);
        DeliveryZone::query()->create($shop + ['name' => 'Inside Dhaka', 'charge' => '60.00', 'is_active' => true]);
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    protected function item(?int $productId = null, int $quantity = 1): array
    {
        return ['setOrderItem', ['product_id' => $productId ?? $this->a['product']->id, 'quantity' => $quantity]];
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> */
    protected function details(bool $withArea = true): array
    {
        $details = ['name' => 'Rahim', 'phone' => '০১৭১১০০০০০৯', 'address' => 'House 1, Mirpur'] + ($withArea ? ['area' => 'inside dhaka'] : []);

        return array_map(static fn (string $field, string $value): array => ['setOrderDetail', ['field' => $field, 'value' => $value]], array_keys($details), $details);
    }

    /** The next message of the customer, and what the model does with it: rounds of tools, then its answer. */
    protected function says2(string $text, array $rounds = [], string $reply = self::FILLER, string $topic = 'other', ?int $atMs = null): void
    {
        $this->travel(5)->seconds();
        $plan = array_map(static fn (array $calls): array => FakeGemini::calls(...$calls), $rounds);
        $this->gemini->plan(...$plan, ...[FakeGemini::reply($reply, $topic)]);
        $number = ++$this->number;
        $this->messenger(self::says('ann', "mid.{$number}", $text, atMs: $atMs))->assertOk();
    }

    /** Everything in one message, and the quote goes out. */
    protected function asksForQuote(string $text = 'I want to order', bool $withArea = true): void
    {
        $this->says2($text, [[$this->item(), ...$this->details($withArea)], [['quoteOrder']]]);
    }

    protected function press(string $action, int $quoteId, string $title = 'Confirm'): void
    {
        $this->travel(5)->seconds();
        $number = ++$this->number;
        $this->messenger(self::says('ann', "mid.{$number}", $title, ['quick_reply' => ['payload' => "quote:{$quoteId}:{$action}"]]))->assertOk();
    }

    protected function lastSent(): string
    {
        $texts = $this->meta->texts();

        return (string) end($texts);
    }

    /** @return list<array{title: string, payload: string}> Under the last message at Meta. */
    protected function lastButtons(): array
    {
        $requests = $this->meta->requests('/messages');

        return end($requests)['body']['message']['quick_replies'] ?? [];
    }

    /** The state of what was last written to the customer is what a test wants it to be. */
    protected function lastDeliveryBecomes(string $state): void
    {
        MessageDelivery::query()->latest('id')->firstOrFail()->update(['state' => $state]);
    }

    protected function ordered(): int
    {
        return Order::query()->where('conversation_id', Message::query()->latest('id')->value('conversation_id'))->count();
    }
}
