<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Conversations\InboxActionService;
use App\Application\Conversations\Jobs\ProcessHandoffTimeoutJob;
use App\Domain\Ai\Contracts\AiGatewayContract;
use App\Domain\Ai\DTOs\AiCredentials;
use App\Domain\Ai\DTOs\AiGenerationRequest;
use App\Domain\Ai\DTOs\AiGenerationResponse;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Conversations\Models\Message;
use App\Domain\Tenancy\Context\ContextStore;
use Illuminate\Support\Str;
use Tests\Support\SendsWebhooks;

class HandoffAndPreSendRecheckTest extends PlatformTestCase
{
    use SendsWebhooks;

    public function test_ch02_ch03_human_and_closed_block_ai_and_in_flight_takeover_or_close_aborts_send(): void
    {
        $a = $this->seedTenantFixture('race');
        $a['source']->update(['authority_mode' => 'internal']);
        AvailabilityRecord::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id,
            'product_id' => $a['product']->id, 'source_type' => 'status', 'status' => 'in_stock',
        ]);

        // CH-02: HUMAN and CLOSED conversations NEVER call AI gateway.
        $aiCalls = 0;
        $this->app->instance(AiGatewayContract::class, new class($aiCalls) implements AiGatewayContract
        {
            public function __construct(public int &$calls) {}

            public function generate(AiGenerationRequest $request, ?AiCredentials $credentials = null): AiGenerationResponse
            {
                $this->calls++;

                return new AiGenerationResponse(replyText: 'Should not run');
            }
        });

        $a['conversation']->update(['handling_mode' => 'human']);
        $this->customerMsg($a, 'Hello?');
        $r1 = $this->aiAnswers($a['conversation']);
        $this->assertSame('blocked_human', $r1['outcome']);
        $this->assertSame(0, $aiCalls);

        $a['conversation']->update(['handling_mode' => 'ai', 'inbox_status' => 'closed']);
        $this->customerMsg($a, 'Reopen?');
        $r2 = $this->aiAnswers($a['conversation']);
        $this->assertSame('blocked_closed', $r2['outcome']);
        $this->assertSame(0, $aiCalls);

        // CH-03 (Takeover race): Admin switches AI->HUMAN WHILE AI generation is in flight -> pre-send lockForUpdate ABORTS send!
        $a['conversation']->update(['handling_mode' => 'ai', 'inbox_status' => 'open']);
        $this->app->instance(AiGatewayContract::class, new class($a) implements AiGatewayContract
        {
            /** @param array<string, mixed> $a */
            public function __construct(private readonly array $a) {}

            public function generate(AiGenerationRequest $request, ?AiCredentials $credentials = null): AiGenerationResponse
            {
                app(InboxActionService::class)->updateStatus($this->a['tenant']->id, $this->a['shop']->id, $this->a['conversation']->id, 'human', $this->a['user']->id);

                return new AiGenerationResponse(replyText: 'In-flight AI reply that must abort');
            }
        });

        $this->customerMsg($a, 'Price?');
        $r3 = $this->aiAnswers($a['conversation']);
        $this->assertSame('aborted_human_takeover', $r3['outcome']);
        $this->assertSame(0, Message::query()->where('conversation_id', $a['conversation']->id)->where('role', 'assistant')->count());
        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'ai.reply_aborted_human_takeover')->exists());

        // CH-03 (Close race): Admin closes chat WHILE AI generation is in flight -> pre-send lockForUpdate ABORTS send!
        $a['conversation']->refresh()->update(['handling_mode' => 'ai', 'inbox_status' => 'open']);
        $this->app->instance(AiGatewayContract::class, new class($a) implements AiGatewayContract
        {
            /** @param array<string, mixed> $a */
            public function __construct(private readonly array $a) {}

            public function generate(AiGenerationRequest $request, ?AiCredentials $credentials = null): AiGenerationResponse
            {
                app(InboxActionService::class)->updateStatus($this->a['tenant']->id, $this->a['shop']->id, $this->a['conversation']->id, 'closed', $this->a['user']->id);

                return new AiGenerationResponse(replyText: 'In-flight AI reply after close');
            }
        });

        $this->customerMsg($a, 'Price?');
        $r4 = $this->aiAnswers($a['conversation']);
        $this->assertSame('aborted_closed', $r4['outcome']);
        $this->assertSame(0, Message::query()->where('conversation_id', $a['conversation']->id)->where('role', 'assistant')->count());
        $this->assertTrue(AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'ai.reply_aborted_closed')->exists());
    }

    public function test_ch04_ch05_ch06_p03_timeout_single_idempotent_apology_never_reopens_ai_and_human_reply_suppresses(): void
    {
        $a = $this->seedTenantFixture('p03');
        $a['conversation']->update([
            'handling_mode' => 'human',
            'conversation_mode' => 'handoff',
            'inbox_status' => 'waiting_merchant',
            'last_customer_message_at' => now()->subMinutes(30),
        ]);

        $ep1 = HandoffEpisode::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'conversation_id' => $a['conversation']->id,
            'episode_id' => (string) Str::uuid(), 'reason' => 'unknown_query', 'triggered_by' => 'ai',
            'started_at' => now()->subMinutes(20), 'timeout_at' => now()->subMinutes(5),
        ]);

        // CH-04 & CH-05: Timeout job saves exactly ONE idempotent apology, NEVER reopens HUMAN->AI, clears ContextStore.
        $job = new ProcessHandoffTimeoutJob($a['tenant']->id, $a['shop']->id, $ep1->id, 'corr-p03-1');
        $this->runThroughMiddleware($job);
        $this->runThroughMiddleware($job);

        $this->assertSame(1, Message::query()->where('conversation_id', $a['conversation']->id)->where('role', 'system')->count());
        $this->assertSame('human', $a['conversation']->fresh()->handling_mode, 'P03: timeout MUST NEVER auto-switch HUMAN -> AI.');
        $this->assertNull($ep1->fresh()->apology_sent_at, 'Saved is not sent.');
        $this->assertSame(1, AuditLog::query()->where('tenant_id', $a['tenant']->id)->where('event', 'handoff.apology_saved')->count());
        $this->assertNull(app(ContextStore::class)->tenant());

        // CH-06: Human manual reply BEFORE timeout suppresses apology completely.
        $ep1->update(['resolved_at' => now()]);
        $ep2 = HandoffEpisode::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'conversation_id' => $a['conversation']->id,
            'episode_id' => (string) Str::uuid(), 'reason' => 'manual_takeover', 'triggered_by' => 'merchant',
            'started_at' => now()->subMinutes(20), 'timeout_at' => now()->subMinutes(1),
        ]);

        app(InboxActionService::class)->sendManualReply($a['tenant']->id, $a['shop']->id, $a['conversation']->id, 'Hi, I am here!', $a['user']->id);
        $this->assertNotNull($ep2->fresh()->first_human_reply_at);

        $this->runThroughMiddleware(new ProcessHandoffTimeoutJob($a['tenant']->id, $a['shop']->id, $ep2->id, 'corr-p03-2'));
        $this->assertNull($ep2->fresh()->apology_sent_at);
        $this->assertSame(1, Message::query()->where('conversation_id', $a['conversation']->id)->where('role', 'system')->count());
        $this->assertSame('human', $a['conversation']->fresh()->handling_mode);
    }

    /** @param array<string, mixed> $fixture */
    private function customerMsg(array $fixture, string $body): Message
    {
        return Message::query()->create([
            'tenant_id' => $fixture['tenant']->id, 'shop_id' => $fixture['shop']->id,
            'conversation_id' => $fixture['conversation']->id, 'channel_id' => $fixture['channel']->id,
            'role' => 'customer', 'body' => $body, 'delivery_status' => 'received',
        ]);
    }
}
