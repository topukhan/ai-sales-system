<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Conversations\HandoffTimeoutService;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\Order;
use App\Domain\Tenancy\Models\AiProviderConfig;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/**
 * Each test reads what the page says about a missing setting, then does the thing and checks that the application
 * really behaves that way. After saving the setting through the page, the warning is gone and the behaviour differs.
 */
class SetupStatusTest extends ShopSetupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'product_id' => $this->a['product']->id, 'status' => 'in_stock',
        ]);
    }

    public function test_a_new_shop_misses_every_setting(): void
    {
        $shopId = $this->postJson('/merchant/shops', ['name' => 'New'])->assertCreated()->json('id');

        $status = $this->getJson("/merchant/shops/{$shopId}/setup")->assertOk()->json('status');

        $this->assertSame(
            ['channel', 'channel_connection', 'delivery_areas', 'cod_fee', 'free_delivery', 'advance_rule', 'refund_policy', 'handoff_timeout', 'ai_key'],
            array_column($status, 'key'),
        );
        foreach ($status as $row) {
            $this->assertSame(['key', 'label', 'is_missing', 'default', 'blocks'], array_keys($row));
            $this->assertTrue($row['is_missing'], $row['key']);
            $this->assertNotSame('', trim($row['default']));
        }
    }

    public function test_without_a_channel_no_message_is_received(): void
    {
        Queue::fake();
        config()->set('webhooks.meta_app_secret', 'fake-app-secret');
        $this->patchJson("{$this->shop}/channels/{$this->a['channel']->id}", ['status' => 'inactive'])->assertOk();
        $this->assertMissing('channel', 'Customers cannot write to this shop.', 'Receiving messages');

        $this->inboundMessenger('100200300')->assertJsonPath('dropped_unknown', 1);
        $this->assertSame(0, WebhookEvent::query()->count());

        $this->postJson("{$this->shop}/channels", ['type' => 'messenger', 'name' => 'Page', 'external_identifier' => '100200300'])->assertCreated();
        // Entered, but without its token nobody knows whose page it is.
        $this->assertTrue($this->statusRow('channel')['is_missing']);
        $this->inboundMessenger('100200300')->assertJsonPath('dropped_unknown', 1);

        $this->meta->knowsPage('100200300', 'fake-page-token-000002');
        $id = Channel::query()->where('external_identifier', '100200300')->value('id');
        $this->patchJson("{$this->shop}/channels/{$id}", ['access_token' => 'fake-page-token-000002'])->assertOk();
        $this->assertSet('channel');
        $this->inboundMessenger('100200300')->assertJsonPath('saved', 1);
        $this->assertSame(1, WebhookEvent::query()->count());
    }

    public function test_without_a_working_connection_a_reply_waits(): void
    {
        $this->a['conversation']->update(['handling_mode' => 'human', 'last_customer_message_at' => now()]);
        $this->assertSet('channel_connection');
        $this->meta->knowsPage('page-setup', 'fake-token-setup', ['is_expired' => true]);

        $this->postJson("{$this->shop}/inbox/conversations/{$this->a['conversation']->id}/replies", ['body' => 'Hello'])->assertCreated();
        $this->assertMissing('channel_connection', 'Messages of that page do not arrive, or replies wait until it is connected again. See the channel below.', 'Receiving messages or sending replies');
        $this->assertSame('pending', $this->getJson("{$this->shop}/inbox/conversations/{$this->a['conversation']->id}")->json('messages.0.delivery.state'));

        $this->patchJson("{$this->shop}/channels/{$this->a['channel']->id}", ['access_token' => 'fake-page-token-000001'])->assertOk();
        $this->assertSet('channel_connection');
        $this->artisan('messages:sweep');
        $this->assertSame(['Hello', 'Hello'], $this->meta->texts());

        // A channel that was never connected says so itself. It is not one that stopped working.
        $this->postJson("{$this->shop}/channels", ['type' => 'whatsapp', 'name' => 'Second', 'external_identifier' => '5551234567'])->assertCreated();
        $this->assertSet('channel_connection');
    }

    public function test_without_delivery_areas_the_total_leaves_delivery_out(): void
    {
        $this->assertMissing('delivery_areas', 'Orders get a delivery charge of 0.00, so the total leaves delivery out.', null);
        $this->order()->assertCreated()->assertJsonPath('delivery_zone_name', null)->assertJsonPath('delivery_charge', '0.00')->assertJsonPath('grand_total', '850.00');

        $zoneId = $this->postJson("{$this->shop}/delivery-zones", ['name' => 'Dhaka', 'charge' => '60'])->assertCreated()->json('id');
        $this->assertSet('delivery_areas');
        $this->order(['delivery_zone_id' => $zoneId])->assertCreated()->assertJsonPath('delivery_charge', '60.00')->assertJsonPath('grand_total', '910.00');

        // An area that is switched off cannot be used, so it does not count.
        $this->patchJson("{$this->shop}/delivery-zones/{$zoneId}", ['is_active' => false])->assertOk();
        $this->assertTrue($this->statusRow('delivery_areas')['is_missing']);
        $this->order(['delivery_zone_id' => $zoneId])->assertUnprocessable();
    }

    public function test_without_a_fee_cash_on_delivery_is_free_and_available(): void
    {
        $this->assertMissing('cod_fee', 'Cash on delivery is available and costs the customer nothing extra.', null);
        $this->order()->assertCreated()->assertJsonPath('cod_fee', '0.00')->assertJsonPath('grand_total', '850.00');

        // Saving other settings does not make the fee look chosen.
        $this->putJson("{$this->shop}/policy", ['refund_policy_text' => '7 days'])->assertOk();
        $this->assertTrue($this->statusRow('cod_fee')['is_missing']);
        $this->order()->assertCreated()->assertJsonPath('cod_fee', '0.00');

        $this->putJson("{$this->shop}/policy", ['cod_fee' => '20'])->assertOk();
        $this->assertSet('cod_fee');
        $this->order()->assertCreated()->assertJsonPath('cod_fee', '20.00')->assertJsonPath('grand_total', '870.00');
        $this->putJson("{$this->shop}/policy", ['cod_fee' => '0'])->assertOk();
        $this->assertSet('cod_fee');
    }

    public function test_a_shop_without_cash_on_delivery_needs_no_fee(): void
    {
        $this->putJson("{$this->shop}/policy", ['cod_enabled' => false])->assertOk();

        $this->assertSet('cod_fee');
        $this->order()->assertUnprocessable();
    }

    public function test_without_a_limit_every_order_pays_for_delivery(): void
    {
        $zoneId = $this->postJson("{$this->shop}/delivery-zones", ['name' => 'Dhaka', 'charge' => '60'])->json('id');
        $this->assertMissing('free_delivery', 'No order gets free delivery, whatever its total.', null);
        $this->order(['delivery_zone_id' => $zoneId], quantity: 900)->assertCreated()->assertJsonPath('delivery_charge', '60.00');

        $this->putJson("{$this->shop}/policy", ['free_delivery_enabled' => true, 'free_delivery_threshold' => '1700'])->assertOk();
        $this->assertSet('free_delivery');
        $this->order(['delivery_zone_id' => $zoneId])->assertCreated()->assertJsonPath('delivery_charge', '60.00');
        $this->order(['delivery_zone_id' => $zoneId], quantity: 2)->assertCreated()->assertJsonPath('delivery_charge', '0.00');

        $this->putJson("{$this->shop}/policy", ['free_delivery_enabled' => false])->assertOk();
        $this->assertSet('free_delivery');
        $this->order(['delivery_zone_id' => $zoneId], quantity: 900)->assertCreated()->assertJsonPath('delivery_charge', '60.00');
    }

    public function test_without_an_advance_rule_orders_do_not_wait(): void
    {
        $this->assertMissing('advance_rule', 'Off. Cash-on-delivery orders do not wait for a payment.', null);
        $order = $this->order()->assertCreated()->assertJsonPath('payment_status', 'not_required')->json('id');
        $this->postJson("{$this->shop}/orders/{$order}/confirm")->assertOk();

        $this->putJson("{$this->shop}/policy", ['advance_rule' => 'off'])->assertOk();
        $this->assertSet('advance_rule');
    }

    public function test_without_a_refund_policy_questions_with_the_word_refund_go_to_a_person(): void
    {
        config()->set('ai.provider', 'gemini');
        $this->putJson("{$this->shop}/secrets", ['provider' => 'gemini', 'api_key' => 'fake-ai-key-0000000001'])->assertOk();
        $this->assertMissing('refund_policy', 'Questions with the word "refund" go to a person. The AI may answer others, such as those in Bangla, without a policy.', null);

        $this->assertSame('handoff_policy_missing', $this->customerAsks('What is your refund policy?'));
        $this->assertSame('human', $this->a['conversation']->fresh()->handling_mode);
        Http::assertNothingSent();
        // The check knows a few words in Latin letters only. This gap is in the AI part; the page must not hide it.
        $this->fakeAiAnswer();
        $this->assertSame('reply_saved', $this->customerAsks('ফেরত দেওয়া যাবে?'));

        $this->putJson("{$this->shop}/policy", ['refund_policy_text' => 'Exchange within 7 days.'])->assertOk();
        $this->assertSet('refund_policy');
        $this->assertSame('reply_saved', $this->customerAsks('What is your refund policy?'));
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->body(), 'Exchange within 7 days.'));

        $this->putJson("{$this->shop}/policy", ['refund_policy_text' => ''])->assertOk();
        $this->assertTrue($this->statusRow('refund_policy')['is_missing']);
    }

    public function test_without_a_time_limit_no_apology_is_sent(): void
    {
        $this->assertMissing('handoff_timeout', 'No apology is sent when a person takes long to reply.', null);
        $this->customerAsks('Give me a refund');
        $this->travel(30)->days();
        $this->assertSame('skipped_not_due', $this->processHandoff());

        $this->putJson("{$this->shop}/policy", ['handoff_timeout_minutes' => 15])->assertOk();
        $this->assertSet('handoff_timeout');
        HandoffEpisode::query()->delete();
        $this->customerAsks('Give me a refund');
        $this->travel(16)->minutes();
        $this->assertNotSame('skipped_not_due', $this->processHandoff());
        $this->assertSame(1, Message::query()->where('body', HandoffTimeoutService::APOLOGY_TEXT)->count());
    }

    public function test_without_an_ai_key_the_ai_is_off_and_people_handle_the_chats(): void
    {
        config()->set('ai.provider', 'gemini');
        config()->set('ai.gemini.key', null);
        config()->set('messaging.auto_reply', 'ai');
        $this->assertMissing('ai_key', 'The AI is off. People handle the chats.', 'AI replies');

        $this->assertSame('handoff_ai_missing_credentials', $this->customerAsks('How much is it?'));
        $this->assertSame('human', $this->a['conversation']->fresh()->handling_mode);
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        Http::assertNothingSent();
        // Everything else works.
        $this->postJson("{$this->shop}/inbox/conversations/{$this->a['conversation']->id}/replies", ['body' => 'Hello'])->assertCreated();
        $this->order()->assertCreated();

        $this->putJson("{$this->shop}/secrets", ['provider' => 'gemini', 'api_key' => 'fake-ai-key-0000000001'])->assertOk();
        $this->assertSet('ai_key');
        $this->fakeAiAnswer();
        $this->assertSame('reply_saved', $this->customerAsks('How much is it?'));
        Http::assertSent(fn (ClientRequest $request): bool => $request->hasHeader('x-goog-api-key', 'fake-ai-key-0000000001'));
    }

    /** Two server settings make the AI answer without a merchant key. The page must not claim that it is off then. */
    public function test_the_page_says_when_something_else_answers_without_a_key(): void
    {
        config()->set('ai.provider', 'fake');
        config()->set('messaging.auto_reply', 'ai');
        $this->assertMissing('ai_key', 'Built-in test answers are used. No real AI is connected.', 'Real AI replies');
        $this->assertSame('reply_saved', $this->customerAsks("How much is {$this->a['product']->name}?"));
        Http::assertNothingSent();

        config()->set('ai.provider', 'gemini');
        config()->set('ai.gemini.key', 'fake-platform-key');
        $this->assertMissing('ai_key', 'The AI answers with the key of this platform.', null);
        $this->fakeAiAnswer();
        $this->assertSame('reply_saved', $this->customerAsks('How much is it?'));
        Http::assertSent(fn (ClientRequest $request): bool => $request->hasHeader('x-goog-api-key', 'fake-platform-key'));
        $this->assertStringNotContainsString('fake-platform-key', (string) $this->setupPage()->getContent());
    }

    public function test_the_page_says_when_this_server_does_not_let_the_ai_answer(): void
    {
        $this->assertMissing('ai_key', 'Automatic replies are switched off on this server. People handle the chats.', 'AI replies');

        config()->set(['messaging.auto_reply' => 'fixed', 'messaging.auto_reply_text' => 'We will answer soon.']);
        $this->assertMissing('ai_key', 'Every customer gets the same fixed text of this server. The AI is off.', 'AI replies');
    }

    public function test_only_a_key_the_ai_can_use_counts(): void
    {
        $other = $this->seedTenantFixture('other');
        $key = ['provider' => 'gemini', 'encrypted_api_key' => 'fake-ai-key-0000000001'];
        AiProviderConfig::query()->create(['tenant_id' => $other['tenant']->id] + $key);
        $this->assertTrue($this->statusRow('ai_key')['is_missing']);

        $shared = AiProviderConfig::query()->create(['tenant_id' => $this->a['tenant']->id] + $key);
        $this->assertSet('ai_key');
        $shared->update(['is_active' => false]);
        $this->assertTrue($this->statusRow('ai_key')['is_missing']);
    }

    private function assertMissing(string $key, string $default, ?string $blocks): void
    {
        $row = $this->statusRow($key);
        $this->assertSame([true, $default, $blocks], [$row['is_missing'], $row['default'], $row['blocks']]);
    }

    private function assertSet(string $key): void
    {
        $this->assertFalse($this->statusRow($key)['is_missing'], "{$key} is still reported as missing.");
    }

    /** @param  array<string, mixed>  $extra */
    private function order(array $extra = [], int $quantity = 1): TestResponse
    {
        return $this->postJson("{$this->shop}/orders", $extra + [
            'conversation_id' => $this->a['conversation']->id, 'idempotency_key' => 'order-'.Order::query()->count(), 'customer_name' => 'Buyer',
            'phone' => '01711000009', 'delivery_address' => 'Dhaka', 'payment_method' => 'cod',
            'items' => [['product_id' => $this->a['product']->id, 'quantity' => $quantity]],
        ]);
    }

    private function customerAsks(string $text): string
    {
        $this->patchJson("{$this->shop}/inbox/conversations/{$this->a['conversation']->id}/status", ['status' => 'ai'])->assertOk();
        Message::query()->create([
            ...$this->a['conversation']->only(['tenant_id', 'shop_id', 'channel_id']), 'conversation_id' => $this->a['conversation']->id,
            'role' => 'customer', 'body' => $text,
        ]);

        return $this->aiAnswers($this->a['conversation'])['outcome'];
    }

    private function processHandoff(): string
    {
        return app(HandoffTimeoutService::class)->processEpisode($this->a['tenant']->id, $this->a['shop']->id, HandoffEpisode::query()->sole()->id);
    }

    private function fakeAiAnswer(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode(['reply_text' => 'An answer.', 'intent' => 'general'])]]]]],
        ])]);
    }

    private function inboundMessenger(string $pageId): TestResponse
    {
        $body = (string) json_encode(['entry' => [[
            'id' => $pageId, 'messaging' => [['sender' => ['id' => 'visitor'], 'message' => ['mid' => 'mid.1', 'text' => 'Hello']]],
        ]]]);

        return $this->call('POST', '/webhooks/messenger', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'fake-app-secret'),
        ], $body)->assertSuccessful();
    }
}
