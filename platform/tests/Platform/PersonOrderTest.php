<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use App\Domain\Tenancy\Models\ShopPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\OrdersByAPerson;

/** A member orders for a customer who writes on Messenger. No AI is needed; every step is a request. */
class PersonOrderTest extends MessagingTestCase
{
    use OrdersByAPerson;

    private DeliveryZone $zone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stockProduct();
        $owner = ['tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id];
        ShopPolicy::query()->create($owner + ['policy_version' => 1, 'cod_enabled' => true, 'cod_fee' => '10.00']);
        $this->zone = DeliveryZone::query()->create($owner + ['name' => 'Inside Dhaka', 'charge' => '60.00']);
    }

    /** @return array<string, array{string}> */
    public static function starts(): array
    {
        return ['AI on' => ['ai'], 'replies off' => ['off'], 'AI out' => ['outage'], 'closed chat' => ['closed'], 'after 24 hours' => ['late']];
    }

    #[DataProvider('starts')]
    public function test_from_the_form_to_the_order_without_an_ai_key(string $start): void
    {
        $chat = $this->customerWrote('Amar ekta order chai');
        match ($start) {
            'off' => config()->set('messaging.auto_reply', 'off'),
            'outage' => $chat->update(['ai_outage_id' => '5b0c1c3e-9d1f-4d0e-8a53-0f6f3f1f7a10', 'ai_outage_reason' => 'outage', 'ai_outage_since' => now()]),
            'closed' => $this->setChat('closed'),
            'late' => $this->travel(25)->hours(),
            default => null,
        };
        if ($start === 'closed') {
            $this->draft([], $chat)->assertUnprocessable();
            $this->setChat('ai');
        }
        $this->setChat('human');
        $this->signIn($this->a['user'], $this->a['tenant']->id);
        $sent = count($this->meta->texts());

        $this->draft(['delivery_zone_id' => $this->zone->id], $chat)->assertOk()->assertJsonPath('missing', []);
        $quote = $this->quote(true, $chat)->assertCreated()->assertJsonPath('facts.grand_total', '920.00')
            ->assertJsonPath('not_sent', $start === 'late' ? 'window_closed' : null);
        $order = $this->orderQuote((int) $quote->json('id'), $chat, 'He said yes on the phone')->assertCreated()
            ->assertJsonPath('status', 'pending')->assertJsonPath('grand_total', '920.00')
            ->assertJsonPath('customer_yes_source', 'member')->assertJsonPath('customer_yes_note', 'He said yes on the phone')
            ->assertJsonPath('customer_yes_member_id', $this->a['user']->id);
        $this->assertNotNull($order->json('customer_confirmed_at'));

        $texts = array_slice($this->meta->texts(), $sent);
        match ($start) {
            // Nothing leaves on its own with replies off, and nothing at all after 24 hours.
            'off' => $this->assertCount(1, $texts),
            'late' => $this->assertSame([], $texts),
            default => $this->assertSame([2, true], [count($texts), str_contains($texts[1], "Order number #{$order->json('id')}.")]),
        };
        $this->assertSame(1, Message::query()->where('client_message_id', "order_received:{$order->json('id')}")->count());
    }

    public function test_the_form_needs_a_chat_that_a_person_handles_and_a_text_for_the_yes(): void
    {
        $chat = $this->customerWrote('Hello');
        $this->signIn($this->a['user'], $this->a['tenant']->id);
        $this->draft([], $chat)->assertUnprocessable()->assertJsonStructure(['error']);
        $this->quote(false, $chat)->assertUnprocessable();
        $this->assertSame(2, AuditLog::query()->where('event', 'order.request_rejected')->count());

        $this->takeOver($chat);
        $this->draft([], $chat)->assertOk();
        $quote = (int) $this->quote(false, $chat)->assertCreated()->json('id');
        $this->postJson($this->chatUrl($chat).'/orders', ['quote_id' => $quote, 'customer_yes' => '  '])->assertUnprocessable();
        $this->assertSame(0, Order::query()->count());
    }

    public function test_staff_order_as_their_role_allows_and_others_do_not(): void
    {
        $chat = $this->customerWrote('Hello');
        $this->takeOver($chat);
        $this->signIn($this->member($this->a['tenant']->id, 'staff', 'staff')->user, $this->a['tenant']->id);
        $this->orderByForm([], $chat)->assertCreated();

        $other = $this->seedTenantFixture('other');
        $this->signIn($other['user'], $other['tenant']->id);
        $this->getJson($this->chatUrl($chat).'/order-draft')->assertNotFound();
    }

    public function test_the_draft_versions_its_changes_and_is_cleared_by_an_order(): void
    {
        $chat = $this->chatForForm();
        $this->getJson($this->chatUrl($chat).'/order-draft')->assertOk()->assertJsonPath('draft.version', 0)
            ->assertJsonPath('missing', ['items', 'customer_name', 'phone', 'delivery_address'])->assertJsonPath('quote', null);
        $this->draft([], $chat)->assertJsonPath('draft.version', 1)->assertJsonPath('draft.phone', '+8801711000009');
        $this->draft([], $chat)->assertJsonPath('draft.version', 1);
        $this->draft(['phone' => '০১৭১১-০০০০০৯'], $chat)->assertJsonPath('draft.version', 1);
        $this->draft(['phone' => '123'], $chat)->assertUnprocessable();
        $this->draft(['customer_name' => 'Rahim'], $chat)->assertJsonPath('draft.version', 2);

        $this->orderQuote((int) $this->quote(false, $chat)->json('id'), $chat)->assertCreated();
        $this->getJson($this->chatUrl($chat).'/order-draft')->assertJsonPath('draft.items', [])->assertJsonPath('draft.version', 3)
            ->assertJsonPath('draft.customer_name', 'Rahim')->assertJsonPath('draft.phone', '+8801711000009')
            ->assertJsonPath('quote.result', 'accepted');
    }

    public function test_a_quote_names_what_is_missing_and_the_same_draft_gives_the_same_quote(): void
    {
        $chat = $this->chatForForm();
        $this->draft(['customer_name' => null, 'delivery_address' => ''], $chat)->assertOk();
        $this->quote(false, $chat)->assertUnprocessable()->assertJsonPath('error', 'Missing for a quote: customer name, delivery address.');

        $this->draft([], $chat);
        $first = $this->quote(true, $chat)->assertCreated()->json('id');
        $this->assertSame($first, $this->quote(true, $chat)->assertCreated()->json('id'));
        $this->assertSame(1, Message::query()->where('metadata->kind', 'order_quote')->count());

        $this->draft(['customer_name' => 'Rahim'], $chat);
        $second = $this->quote(false, $chat)->json('id');
        $this->assertNotSame($first, $second);
        $this->assertSame(['replaced', 'open'], OrderQuote::query()->orderBy('id')->pluck('result')->all());
        $this->orderQuote((int) $first, $chat)->assertUnprocessable()->assertJsonPath('quote.id', $second);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_one_quote_makes_one_order_and_forged_amounts_are_ignored(): void
    {
        $chat = $this->chatForForm();
        $this->draft(['price' => 1, 'grand_total' => 1, 'advance_paid' => 999], $chat)->assertOk();
        $quote = (int) $this->quote(false, $chat)->json('id');
        $first = $this->orderQuote($quote, $chat)->assertCreated()->assertJsonPath('advance_paid', '0.00')->json('id');

        $this->assertSame($first, $this->orderQuote($quote, $chat)->assertCreated()->json('id'));
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, Message::query()->where('client_message_id', "order_received:{$first}")->count());
        $this->assertSame(1, AuditLog::query()->where('event', 'order.created')->count());
    }

    public function test_a_change_of_the_facts_refuses_the_quote_and_offers_a_new_one(): void
    {
        $chat = $this->chatForForm();
        $this->draft([], $chat);
        $old = (int) $this->quote(true, $chat)->json('id');
        $this->a['product']->update(['price' => '900.00']);
        $sent = count($this->meta->texts());

        $answer = $this->orderQuote($old, $chat)->assertUnprocessable()->assertJsonPath('quote.facts.subtotal', '900.00');
        $this->assertSame(['outdated', 'facts_changed'], array_values(OrderQuote::query()->findOrFail($old)->only(['result', 'reason'])));
        $this->assertCount($sent, $this->meta->texts(), 'Nothing is sent in a chat with a person.');
        $this->assertSame(0, Order::query()->count());
        $this->orderQuote((int) $answer->json('quote.id'), $chat)->assertCreated()->assertJsonPath('subtotal', '900.00');
    }

    public function test_a_product_without_a_price_is_not_ordered_and_the_others_are(): void
    {
        $chat = $this->chatForForm();
        $free = $this->postJson("/merchant/shops/{$this->a['shop']->id}/products", ['name' => 'Cap', 'price' => '0'])->assertCreated()->json('id');
        $items = [['product_id' => $this->a['product']->id, 'quantity' => 1], ['product_id' => $free, 'quantity' => 1]];
        $this->draft(['items' => $items], $chat)->assertUnprocessable()
            ->assertJsonPath('error', 'Product [Cap] has no price yet, so it cannot be ordered. Enter its price first.');
        $this->orderByForm([], $chat)->assertCreated()->assertJsonCount(1, 'items');

        // The price is taken away after the draft was saved.
        $this->draft([], $chat)->assertOk();
        $this->a['product']->update(['price' => '0.00']);
        $this->quote(false, $chat)->assertUnprocessable();
        $this->assertSame(1, Order::query()->count());
    }

    public function test_one_customer_for_a_chat_and_a_warning_only_for_the_phone_of_another(): void
    {
        $chat = $this->chatForForm();
        $first = $this->orderByForm([], $chat)->assertCreated()->assertJsonPath('duplicate_phone_warning', false);
        $second = $this->orderByForm([], $chat)->assertCreated()->assertJsonPath('duplicate_phone_warning', false);
        $this->assertSame($first->json('customer_id'), $second->json('customer_id'));
        $this->assertSame($first->json('customer_id'), $chat->fresh()->customer_id);

        $other = $this->orderByForm(['phone' => '01811000002'], $chat)->assertCreated()->assertJsonPath('duplicate_phone_warning', false);
        $this->assertNotSame($first->json('customer_id'), $other->json('customer_id'));
        $again = $this->orderByForm(['phone' => '01811000002'], $chat)->assertCreated()->assertJsonPath('duplicate_phone_warning', false);
        $this->assertSame($other->json('customer_id'), $again->json('customer_id'));

        // The customer of the fixture has this number; nothing is merged.
        $customers = Customer::query()->count();
        $this->orderByForm(['phone' => '01711000001'], $chat)->assertCreated()->assertJsonPath('duplicate_phone_warning', true);
        $this->assertSame($customers + 1, Customer::query()->count());
    }

    public function test_the_phone_of_a_customer_of_another_channel_warns_and_merges_nothing(): void
    {
        $first = $this->orderByForm([], $this->chatForForm())->assertCreated()->json();
        Channel::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'type' => 'whatsapp', 'name' => 'WA', 'external_identifier' => '555',
            'status' => 'active', 'connection' => 'confirmed',
        ]);
        $message = ['id' => 'wamid.1', 'from' => '8801711000009', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Hello']];
        $this->webhook('whatsapp', ['entry' => [['changes' => [['value' => ['metadata' => ['phone_number_id' => '555'], 'messages' => [$message]]]]]]])->assertOk();
        $chat = Conversation::query()->latest('id')->firstOrFail();
        $this->signIn($this->a['user'], $this->a['tenant']->id);
        $customers = Customer::query()->count();

        $second = $this->orderByForm([], $chat)->assertCreated()->assertJsonPath('duplicate_phone_warning', true);

        $this->assertNotSame($first['customer_id'], $second->json('customer_id'));
        $this->assertSame($customers + 1, Customer::query()->count());
        $this->assertSame($first['customer_id'], Order::query()->findOrFail($first['id'])->customer_id);
        $this->assertSame($second->json('customer_id'), $chat->fresh()->customer_id);
        $this->assertSame(1, AuditLog::query()->where('event', 'order.duplicate_phone_warning')->where('subject_id', $second->json('id'))->count());
    }

    public function test_an_order_without_a_request_for_a_quote_cannot_be_made(): void
    {
        $this->signIn($this->a['user'], $this->a['tenant']->id)->postJson("/merchant/shops/{$this->a['shop']->id}/orders", [
            'conversation_id' => 1, 'items' => [['product_id' => $this->a['product']->id, 'quantity' => 1]],
        ])->assertStatus(405);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_approval_keeps_the_evidence_and_an_order_without_it_is_not_approved(): void
    {
        $chat = $this->chatForForm();
        $this->draft(['delivery_zone_id' => $this->zone->id], $chat);
        $id = $this->orderQuote((int) $this->quote(false, $chat)->json('id'), $chat)->assertCreated()->json('id');
        $before = Order::query()->findOrFail($id);

        $this->postJson("/merchant/shops/{$this->a['shop']->id}/orders/{$id}/confirm", ['version' => 1])->assertOk();
        $after = Order::query()->findOrFail($id);
        $fields = ['quote_id', 'customer_yes_source', 'customer_yes_note', 'customer_yes_member_id', 'customer_confirmed_at'];
        $this->assertEquals($before->only($fields), $after->only($fields));

        $bare = Order::query()->create([
            ...$before->only([
                'tenant_id', 'shop_id', 'conversation_id', 'subtotal', 'delivery_charge', 'cod_fee', 'grand_total', 'due_amount',
                'payment_method', 'customer_name', 'normalized_phone', 'delivery_address',
            ]),
            'idempotency_key' => 'bare',
        ]);
        $this->postJson("/merchant/shops/{$this->a['shop']->id}/orders/{$bare->id}/confirm", ['version' => 1])->assertUnprocessable();
        $this->assertNull($bare->fresh()->customer_confirmed_at);
    }

    private function customerWrote(string $text): Conversation
    {
        $this->messenger(self::says('ann', 'mid.'.Message::query()->count(), $text))->assertOk();

        return Conversation::query()->latest('id')->firstOrFail();
    }

    private function chatForForm(): Conversation
    {
        $chat = $this->customerWrote('Hello');
        $this->takeOver($chat);
        $this->signIn($this->a['user'], $this->a['tenant']->id);

        return $chat;
    }
}
