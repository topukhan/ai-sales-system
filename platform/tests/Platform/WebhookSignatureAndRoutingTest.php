<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Channels\Jobs\ProcessInboundEventJob;
use App\Application\Channels\Jobs\ProcessMerchantSyncWebhookJob;
use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Models\MessageDelivery;
use App\Domain\Customers\Models\ChannelIdentity;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

class WebhookSignatureAndRoutingTest extends PlatformTestCase
{
    public function test_invalid_and_missing_hmac_rejected_403_before_json_parse_zero_writes_zero_jobs(): void
    {
        Queue::fake();
        $a = $this->seedTenantFixture('sig');
        config()->set('webhooks.meta_app_secret', 'meta-secret-abc');
        config()->set('webhooks.whatsapp_app_secret', 'wa-secret-xyz');
        $a['source']->update(['encrypted_webhook_secret' => 'merchant-whsec-123']);

        // Malformed JSON + invalid/missing HMAC MUST fail 403 BEFORE JSON parsing (never 400).
        $brokenRaw = '{not-valid-json';

        $this->postRaw('/webhooks/messenger', $brokenRaw, ['HTTP_X_HUB_SIGNATURE_256' => 'sha256=bad'])->assertForbidden();
        $this->postRaw('/webhooks/messenger', $brokenRaw, [])->assertForbidden();
        $this->postRaw('/webhooks/whatsapp', $brokenRaw, ['HTTP_X_HUB_SIGNATURE_256' => 'sha256=bad'])->assertForbidden();
        $this->postRaw("/webhooks/merchant/{$a['source']->id}", $brokenRaw, [
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) time(),
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=bad',
        ])->assertForbidden();
        $this->postRaw('/webhooks/merchant/999999', $brokenRaw, [
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) time(),
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=bad',
        ])->assertForbidden();

        $this->assertSame(0, WebhookEvent::query()->count());
        $this->assertSame(0, Message::query()->count());
        Queue::assertNothingPushed();

        config()->set('webhooks.meta_verify_token', 'verify-tok-1');
        $this->get('/webhooks/messenger?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=hello')->assertForbidden();
        $this->get('/webhooks/messenger?hub_mode=subscribe&hub_verify_token=verify-tok-1&hub_challenge=hello')
            ->assertOk()
            ->assertSeeText('hello');
    }

    public function test_replay_window_and_duplicate_delivery_prevent_duplicate_business_actions(): void
    {
        Queue::fake();
        $a = $this->seedTenantFixture('dedup');
        $metaSecret = 'meta-dedup-secret';
        $merchantSecret = 'merchant-dedup-secret';
        config()->set('webhooks.meta_app_secret', $metaSecret);
        $a['source']->update(['encrypted_webhook_secret' => $merchantSecret]);

        // Stale timestamp (>300s old) rejected 403 even with valid HMAC (replay protection).
        $merchantBody = (string) json_encode([
            'external_event_id' => 'evt-replay-1', 'external_product_id' => 'sku-r1',
            'name' => 'Replay Item', 'price' => 500, 'stock_count' => 10, 'source_version' => 1,
        ]);
        $staleTs = time() - 600;
        $this->postRaw("/webhooks/merchant/{$a['source']->id}", $merchantBody, [
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $staleTs,
            'HTTP_X_HUB_SIGNATURE_256' => $this->sign("{$staleTs}.{$merchantBody}", $merchantSecret),
        ])->assertForbidden();
        Queue::assertNothingPushed();

        // Valid merchant webhook twice -> 1 queued (202), 2nd ignored_duplicate (200), 1 job total.
        $freshTs = time();
        $merchantHeaders = [
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $freshTs,
            'HTTP_X_HUB_SIGNATURE_256' => $this->sign("{$freshTs}.{$merchantBody}", $merchantSecret),
        ];
        $this->postRaw("/webhooks/merchant/{$a['source']->id}", $merchantBody, $merchantHeaders)
            ->assertStatus(202)->assertJsonPath('status', 'queued');
        $this->postRaw("/webhooks/merchant/{$a['source']->id}", $merchantBody, $merchantHeaders)
            ->assertOk()->assertJsonPath('status', 'ignored_duplicate');
        Queue::assertPushed(ProcessMerchantSyncWebhookJob::class, 1);

        // Valid Messenger mid delivered twice -> always 200, saved once. The first is unfinished, so it is queued again.
        $messengerBody = (string) json_encode([
            'object' => 'page',
            'entry' => [[
                'id' => $a['channel']->external_identifier,
                'messaging' => [[
                    'sender' => ['id' => 'psid-user-1'],
                    'timestamp' => 1766820000000,
                    'message' => ['mid' => 'mid.dup.001', 'text' => 'Price koto?'],
                ]],
            ]],
        ]);
        $sig = $this->sign($messengerBody, $metaSecret);
        $this->postRaw('/webhooks/messenger', $messengerBody, ['HTTP_X_HUB_SIGNATURE_256' => $sig])
            ->assertOk()->assertJsonPath('saved', 1);
        $this->postRaw('/webhooks/messenger', $messengerBody, ['HTTP_X_HUB_SIGNATURE_256' => $sig])
            ->assertOk()->assertJsonPath('saved', 0)->assertJsonPath('duplicates', 1);

        $eventId = (int) WebhookEvent::query()->where('external_event_id', 'mid.dup.001')->sole()->id;
        Queue::assertPushed(ProcessInboundEventJob::class, 2);
        Queue::assertPushed(ProcessInboundEventJob::class, fn (ProcessInboundEventJob $job): bool => $job->recordId === $eventId);
        $this->assertSame(2, WebhookEvent::query()->count());
    }

    public function test_tenant_safe_routing_ignores_forged_payload_tenant_ids_and_drops_unknown_channel(): void
    {
        Queue::fake();
        $a = $this->seedTenantFixture('routea');
        $b = $this->seedTenantFixture('routeb');
        $metaSecret = 'meta-route-secret';
        $merchantSecret = 'merchant-route-secret';
        config()->set('webhooks.meta_app_secret', $metaSecret);
        config()->set('webhooks.whatsapp_app_secret', $metaSecret);
        $a['source']->update(['encrypted_webhook_secret' => $merchantSecret]);

        $messengerBody = (string) json_encode([
            'tenant_id' => $b['tenant']->id, 'shop_id' => $b['shop']->id,
            'entry' => [[
                'id' => $a['channel']->external_identifier,
                'messaging' => [['sender' => ['id' => 'psid-iso'], 'message' => ['mid' => 'mid.forged.1', 'text' => 'Hello']]],
            ]],
        ]);
        $this->postRaw('/webhooks/messenger', $messengerBody, [
            'HTTP_X_HUB_SIGNATURE_256' => $this->sign($messengerBody, $metaSecret),
        ])->assertOk();

        $event = WebhookEvent::query()->where('external_event_id', 'mid.forged.1')->sole();
        $this->assertSame(
            [(int) $a['tenant']->id, (int) $a['shop']->id, (int) $a['channel']->id],
            [$event->tenant_id, $event->shop_id, $event->channel_id],
        );
        Queue::assertPushed(ProcessInboundEventJob::class, fn (ProcessInboundEventJob $job): bool => $job->jobTenantContext()->tenantId === (int) $a['tenant']->id
            && $job->jobTenantContext()->shopId === (int) $a['shop']->id);

        $ts = time();
        $merchantBody = (string) json_encode([
            'tenant_id' => $b['tenant']->id, 'shop_id' => $b['shop']->id,
            'external_event_id' => 'evt-forged-1', 'external_product_id' => 'sku-iso',
            'name' => 'Forged Test', 'price' => 700, 'stock_count' => 5, 'source_version' => 1,
        ]);
        $this->postRaw("/webhooks/merchant/{$a['source']->id}", $merchantBody, [
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $ts,
            'HTTP_X_HUB_SIGNATURE_256' => $this->sign("{$ts}.{$merchantBody}", $merchantSecret),
        ])->assertStatus(202);

        Queue::assertPushed(ProcessMerchantSyncWebhookJob::class, fn (ProcessMerchantSyncWebhookJob $job): bool => $job->tenantId === (int) $a['tenant']->id
            && $job->shopId === (int) $a['shop']->id
            && ! isset($job->payload['tenant_id'])
            && ! isset($job->payload['shop_id']));

        $unknownBody = (string) json_encode([
            'entry' => [['id' => 'unknown-page-999', 'messaging' => [['sender' => ['id' => 'u'], 'message' => ['mid' => 'm1', 'text' => 'hi']]]]],
        ]);
        $this->postRaw('/webhooks/messenger', $unknownBody, [
            'HTTP_X_HUB_SIGNATURE_256' => $this->sign($unknownBody, $metaSecret),
        ])->assertOk()->assertJsonPath('dropped_unknown', 1)->assertJsonPath('saved', 0);

        $this->assertSame(0, WebhookEvent::query()->where('tenant_id', $b['tenant']->id)->count());
    }

    public function test_messenger_echo_and_whatsapp_status_callbacks_create_zero_messages_or_ai_jobs(): void
    {
        $a = $this->seedTenantFixture('noop');
        $secret = 'meta-noop-secret';
        config()->set(['webhooks.meta_app_secret' => $secret, 'webhooks.whatsapp_app_secret' => $secret]);
        $waChannel = Channel::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'type' => 'whatsapp', 'name' => 'WA Shop',
            'external_identifier' => 'wa-phone-100', 'status' => 'active', 'connection' => 'confirmed',
        ]);
        $messenger = $this->sentMessage($a['conversation'], 'mid.out.1');
        $customer = ChannelIdentity::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'channel_id' => $waChannel->id, 'external_user_id' => '8801',
        ]);
        $whatsApp = $this->sentMessage(Conversation::startFor($customer), 'wamid.out.1');

        $page = $a['channel']->external_identifier;
        $echoBody = (string) json_encode(['entry' => [['id' => $page, 'messaging' => [
            ['sender' => ['id' => $page], 'recipient' => ['id' => 'psid-noop'], 'message' => ['mid' => 'mid.out.1', 'text' => 'echo', 'is_echo' => true]],
            ['sender' => ['id' => 'psid-noop'], 'recipient' => ['id' => $page], 'delivery' => ['mids' => ['mid.out.1'], 'watermark' => 1]],
        ]]]]);
        $this->postRaw('/webhooks/messenger', $echoBody, ['HTTP_X_HUB_SIGNATURE_256' => $this->sign($echoBody, $secret)])
            ->assertOk()->assertJsonPath('saved', 2);

        $waStatusBody = (string) json_encode(['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => 'wa-phone-100'],
            'statuses' => [
                ['id' => 'wamid.out.1', 'recipient_id' => '8801', 'status' => 'read'],
                ['id' => 'wamid.out.1', 'recipient_id' => '8801', 'status' => 'delivered'],
                ['id' => 'wamid.out.1', 'recipient_id' => '8801', 'status' => 'sent'],
            ],
        ]]]]]]);
        $this->postRaw('/webhooks/whatsapp', $waStatusBody, ['HTTP_X_HUB_SIGNATURE_256' => $this->sign($waStatusBody, $secret)])
            ->assertOk()->assertJsonPath('saved', 2)->assertJsonPath('ignored', 1);

        // The later, older report does not take "read" back.
        $this->assertSame([DeliveryState::Delivered, DeliveryState::Read], [$messenger->fresh()->state, $whatsApp->fresh()->state]);
        $this->assertSame(2, Message::query()->count());
        $this->assertSame([], Conversation::query()->whereNotNull('needs_reply_since')->pluck('id')->all());
    }

    private function sentMessage(Conversation $chat, string $providerId): MessageDelivery
    {
        $owner = ['tenant_id' => $chat->tenant_id, 'shop_id' => $chat->shop_id, 'conversation_id' => $chat->id, 'channel_id' => $chat->channel_id];
        $message = Message::query()->create($owner + ['role' => 'assistant', 'body' => 'Order confirmed']);

        return MessageDelivery::query()->create($owner + [
            'message_id' => $message->id, 'reference' => "reference-{$providerId}", 'origin' => 'ai', 'state' => 'sent',
            'provider_message_id' => $providerId, 'sent_at_ms' => now()->getTimestampMs(),
        ]);
    }

    /** @param array<string, string> $serverHeaders */
    private function postRaw(string $uri, string $rawBody, array $serverHeaders): TestResponse
    {
        return $this->call('POST', $uri, [], [], [], array_merge([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $serverHeaders), $rawBody);
    }

    private function sign(string $payload, string $secret): string
    {
        return 'sha256='.hash_hmac('sha256', $payload, $secret);
    }

    public function test_webhooks_are_limited_per_minute_and_counting_them_is_not_an_error(): void
    {
        Log::spy();
        config()->set('rate_limits.messenger_webhook', 2);
        $statuses = array_map(fn (): int => $this->postJson('/webhooks/messenger', [])->getStatusCode(), range(1, 3));

        $this->assertSame(429, $statuses[2]);
        $this->assertNotContains(429, array_slice($statuses, 0, 2));
        Log::shouldNotHaveReceived('error');
    }
}
