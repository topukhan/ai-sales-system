<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderDraft;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeGemini;

/** The customer changes a pending order: a new quote, and accepting it replaces the old order in one step. */
class OrderChangeTest extends OrderedByChatTestCase
{
    /** @return array<string, array{bool}> */
    public static function howTheyAgree(): array
    {
        return ['the button' => [true], 'a typed yes' => [false]];
    }

    #[DataProvider('howTheyAgree')]
    public function test_accepting_the_changed_quote_replaces_the_old_order(bool $isPressed): void
    {
        $old = $this->placeOrder();
        $this->changesTo($old, 2);

        $this->assertStringContainsString("This will replace your order #{$old->id}.", $this->lastSent());
        $this->assertSame('pending', $old->fresh()->status);
        $count = count($this->meta->texts());

        $isPressed ? $this->press('confirm', $this->newestQuote()->id) : $this->says2('yes', [[['acceptQuote']]]);

        $new = Order::query()->whereKeyNot($old->id)->sole();
        $this->assertSame(['pending', $old->id], [$new->status, $new->replaces_order_id]);
        $this->assertSame('1770.00', $new->grand_total);
        $old = $old->fresh();
        $this->assertSame(['cancelled', 'customer', 'replaced', 2], [$old->status, $old->cancelled_by_type, $old->cancellation_code, $old->version]);
        // One message about what happened, and none about the old order.
        $this->assertCount($count + 1, $this->meta->texts());
        $this->assertStringContainsString("Order number #{$new->id}.", $this->lastSent());
        $this->assertNull(OrderDraft::query()->sole()->replaces_order_id);
        $this->assertSame('replaced', $this->audit('order.cancelled')[0]['cancellation_code']);
    }

    public function test_loading_the_order_twice_keeps_what_was_changed_since(): void
    {
        $old = $this->placeOrder();
        $start = ['startOrderChange', ['order_id' => $old->id]];

        $this->says2('make it two please', [[$start], [$this->item(quantity: 2)], [$start]]);

        $draft = OrderDraft::query()->sole();
        $this->assertSame([$old->id, 2], [$draft->replaces_order_id, $draft->items[0]['quantity']]);
    }

    public function test_without_the_change_tool_the_quote_says_it_is_a_separate_order(): void
    {
        $old = $this->placeOrder();

        $this->says2('one more', [[$this->item()], [['quoteOrder']]]);

        $this->assertStringContainsString("Order #{$old->id} stays as it is.", $this->lastSent());
        $this->press('confirm', $this->newestQuote()->id);
        $this->assertSame(['pending', 'pending'], Order::query()->orderBy('id')->pluck('status')->all());
    }

    public function test_an_order_of_another_chat_cannot_be_changed(): void
    {
        $old = $this->placeOrder();
        $this->messenger(self::says('bob', 'mid.bob', 'Hello'))->assertOk();
        $this->travel(5)->seconds();
        $this->gemini->plan(FakeGemini::calls(['startOrderChange', ['order_id' => $old->id]]), FakeGemini::reply('Sorry.'));

        $this->messenger(self::says('bob', 'mid.bob2', 'change order'))->assertOk();

        $this->assertNull(OrderDraft::query()->whereNotNull('replaces_order_id')->first());
    }

    /** @return array<string, array{string, string}> */
    public static function goesToAPerson(): array
    {
        return ['approved' => ['approve', 'order_not_pending'], 'a payment is claimed' => ['claim', 'order_has_payment']];
    }

    #[DataProvider('goesToAPerson')]
    public function test_an_order_that_cannot_be_replaced_goes_to_a_person(string $done, string $reason): void
    {
        $old = $this->placeOrder();
        $done === 'approve' ? $this->approveByMember($old)->assertOk() : $this->claimPayment($old);

        $this->says2('make it two please', [[['startOrderChange', ['order_id' => $old->id]]]]);

        $this->assertSame([1, 'human', $reason], [$this->ordered(), $this->chatRow()->handling_mode, $this->chat()['conversation']['handoff_reason']]);
        $this->assertStringStartsWith('Okay, a person', $this->lastSent());
    }

    #[DataProvider('howTheyAgree')]
    public function test_an_order_approved_after_the_new_quote_is_not_replaced(bool $isPressed): void
    {
        $old = $this->placeOrder();
        $this->changesTo($old, 2);
        $this->approveByMember($old)->assertOk();
        $count = count($this->meta->texts());

        $isPressed ? $this->press('confirm', $this->newestQuote()->id) : $this->says2('yes', [[['acceptQuote']]]);

        $this->assertSame([1, 'confirmed'], [$this->ordered(), $old->fresh()->status]);
        $this->assertSame(['human', 'order_already_handled'], [$this->chatRow()->handling_mode, $this->chat()['conversation']['handoff_reason']]);
        // The customer was told that it is approved, and that is the one message about it.
        $this->assertCount($count, $this->meta->texts());
    }

    public function test_a_claim_after_the_new_quote_stops_the_replacement(): void
    {
        $old = $this->placeOrder();
        $this->changesTo($old, 2);
        $this->claimPayment($old);

        $this->press('confirm', $this->newestQuote()->id);

        $this->assertSame([1, 'pending', 'order_has_payment'], [$this->ordered(), $old->fresh()->status, $this->chat()['conversation']['handoff_reason']]);
        $this->assertStringStartsWith('Okay, a person', $this->lastSent());
    }

    public function test_after_the_conflict_a_person_can_still_order_as_a_separate_order(): void
    {
        $old = $this->placeOrder();
        $this->changesTo($old, 2);
        $this->approveByMember($old)->assertOk();
        $this->press('confirm', $this->newestQuote()->id);
        $url = "/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$this->chatRow()->id}";
        $this->signIn($this->a['user'], $this->a['tenant']->id);
        $this->postJson("{$url}/orders", ['quote_id' => $this->newestQuote()->id, 'customer_yes' => 'by phone'])->assertStatus(422);

        $this->putJson("{$url}/order-draft", ['items' => [['product_id' => $this->a['product']->id, 'quantity' => 2]]])->assertOk();
        $quote = $this->postJson("{$url}/order-quotes", ['send' => false])->assertCreated()->json('id');
        $this->postJson("{$url}/orders", ['quote_id' => $quote, 'customer_yes' => 'by phone'])->assertCreated();

        $this->assertSame(['confirmed', 'pending'], Order::query()->orderBy('id')->pluck('status')->all());
    }

    public function test_the_mark_of_a_change_that_cannot_happen_is_gone_when_the_chat_goes_back(): void
    {
        $old = $this->placeOrder();
        $this->changesTo($old, 2);
        $this->approveByMember($old)->assertOk();
        $this->press('confirm', $this->newestQuote()->id);

        $this->setChat('ai');

        $this->assertNull(OrderDraft::query()->sole()->replaces_order_id);
    }
}
