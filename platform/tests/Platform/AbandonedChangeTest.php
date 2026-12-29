<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderDraft;
use PHPUnit\Framework\Attributes\DataProvider;

/** A change of an order that nobody finishes must not make a later order replace that one. */
class AbandonedChangeTest extends OrderedByChatTestCase
{
    public function test_the_customer_can_drop_the_change_and_the_next_order_is_a_separate_one(): void
    {
        $old = $this->placeOrder();
        $this->changesTo($old, 2);

        $this->says2('leave it as it was', [[['dropOrderChange']]]);

        $this->assertDropped();
        $this->assertSame('replaced', $this->newestQuote()->result);
        $this->says2('one more', [[$this->item()], [['quoteOrder']]]);
        $this->assertStringContainsString("Order #{$old->id} stays as it is.", $this->lastSent());
        $this->press('confirm', $this->newestQuote()->id);
        $this->assertSame(['pending', 'pending'], Order::query()->orderBy('id')->pluck('status')->all());
    }

    public function test_a_member_sees_what_is_replaced_and_can_drop_the_change(): void
    {
        $old = $this->placeOrder();
        $this->changesTo($old, 2);
        $this->setChat('human');
        $url = "/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$this->chatRow()->id}/order-draft";
        $this->signIn($this->a['user'], $this->a['tenant']->id)->getJson($url)->assertOk()
            ->assertJsonPath('draft.replaces_order_id', $old->id)->assertJsonPath('quote.facts.replaces_order_id', $old->id);

        $this->putJson($url, ['drop_change' => true])->assertOk()
            ->assertJsonPath('draft.replaces_order_id', null)->assertJsonPath('draft.items', []);

        $this->assertDropped();
        $this->getJson($url)->assertJsonPath('quote.result', 'replaced');
    }

    /** @return array<string, array{string}> */
    public static function whatEndsTheChange(): array
    {
        return ['approved' => ['approve'], 'cancelled by a member' => ['cancel'], 'the chat goes back to the AI' => ['give back']];
    }

    #[DataProvider('whatEndsTheChange')]
    public function test_the_change_is_dropped_on_its_own(string $what): void
    {
        $old = $this->placeOrder();
        $this->changesTo($old, 2);

        match ($what) {
            'approve' => $this->approveByMember($old)->assertOk(),
            'cancel' => $this->signIn($this->a['user'], $this->a['tenant']->id)->postJson(
                "/merchant/shops/{$this->a['shop']->id}/orders/{$old->id}/cancel", ['version' => 1, 'cancellation_reason' => 'No stock'],
            )->assertOk(),
            default => [$this->setChat('human'), $this->setChat('ai')],
        };

        $this->assertDropped();
    }

    #[DataProvider('tools')]
    public function test_a_change_of_the_draft_says_that_the_placed_order_is_unchanged(string $tool, array $arguments): void
    {
        $old = $this->placeOrder();

        $this->says2('make it two please', [[[$tool, $arguments + ($tool === 'setOrderItem' ? ['product_id' => $this->a['product']->id] : [])]]]);

        $this->assertStringContainsString('"placed_order_unchanged":'.$old->id, (string) json_encode($this->gemini->requests()));
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function tools(): array
    {
        return ['a product' => ['setOrderItem', ['quantity' => 2]], 'a detail' => ['setOrderDetail', ['field' => 'name', 'value' => 'Karim']]];
    }

    private function assertDropped(): void
    {
        $draft = OrderDraft::query()->sole();
        $this->assertSame([null, null], [$draft->replaces_order_id, $draft->items]);
    }
}
