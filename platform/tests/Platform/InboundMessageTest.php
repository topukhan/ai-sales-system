<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Audit\Models\SystemAuditLog;
use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Customers\Models\ChannelIdentity;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/** From a signed webhook to what the merchant sees in the inbox. */
class InboundMessageTest extends MessagingTestCase
{
    public function test_a_repeated_webhook_gives_one_message_and_one_reply_whether_or_not_the_first_is_finished(): void
    {
        $webhook = self::says('ann', 'mid.1', 'Price?');

        // The queue takes the job, but nobody works on it yet.
        config()->set('queue.default', 'database');
        $this->messenger($webhook)->assertOk()->assertJsonPath('saved', 1);
        $this->assertSame(0, Message::query()->count());

        config()->set('queue.default', 'sync');
        $this->messenger($webhook)->assertOk()->assertJsonPath('duplicates', 1);
        $this->assertSame(['customer: Price?', 'assistant: '.self::REPLY], $this->lines());

        $this->messenger($webhook)->assertOk()->assertJsonPath('duplicates', 1);
        $this->assertSame(['customer: Price?', 'assistant: '.self::REPLY], $this->lines());
        $this->assertSame(1, $this->inbox()['meta']['total']);

        // The job of the first one finally runs. There is nothing left to do.
        $this->work();
        $this->assertSame([0, 2], [DB::table('jobs')->count(), Message::query()->count()]);
    }

    public function test_the_ids_of_two_messages_may_differ_only_in_upper_and_lower_case(): void
    {
        $this->messenger(self::says('ann', 'm_AbC', 'One'), self::says('ann', 'm_aBc', 'Two'))->assertJsonPath('saved', 2);

        $this->assertSame(2, Message::query()->where('role', 'customer')->count());
    }

    public function test_the_queue_gets_only_the_id_of_the_event(): void
    {
        config()->set('queue.default', 'database');
        $this->messenger(self::says('ann-psid', 'mid.secret', 'My phone is 01711000009'))->assertOk();

        $payload = (string) DB::table('jobs')->sole()->payload;
        $command = unserialize(json_decode($payload, true)['data']['command']);
        $this->assertSame(WebhookEvent::query()->sole()->id, $command->recordId);
        foreach (['ann-psid', 'mid.secret', '01711000009', $this->page, 'tenantId', 'tenant_id'] as $private) {
            $this->assertStringNotContainsString($private, $payload);
        }
    }

    public function test_a_message_after_the_chat_was_closed_starts_a_new_chat_that_gets_a_reply(): void
    {
        $this->messenger(self::says('ann', 'mid.1', 'First'))->assertOk();
        $old = Conversation::query()->sole();
        $this->setChat('closed');

        $this->messenger(self::says('ann', 'mid.2', 'Second'))->assertOk();

        $new = Conversation::query()->whereKeyNot($old->id)->sole();
        $this->assertSame(['customer: Second', 'assistant: '.self::REPLY], $this->lines($new->id));
        $this->assertSame(['customer: First', 'assistant: '.self::REPLY], $this->lines($old->id));
        $this->assertSame('closed', $this->chat($old->id)['conversation']['inbox_status']);
        $this->assertSame(1, ChannelIdentity::query()->where('external_user_id', 'ann')->count());

        // The new chat goes on. A message does not start one each time.
        $this->messenger(self::says('ann', 'mid.3', 'Third'))->assertOk();
        $this->assertSame(2, Conversation::query()->count());
    }

    /** @return array<string, array{mixed}> */
    public static function brokenEvents(): array
    {
        return [
            'not an object' => ['text'],
            'no sender' => [['message' => ['mid' => 'mid.x', 'text' => 'Hello']]],
            'a list as the sender ID' => [['sender' => ['id' => ['a']], 'message' => ['mid' => 'mid.x', 'text' => 'Hello']]],
            'no message ID' => [['sender' => ['id' => 'bob'], 'message' => ['text' => 'Hello']]],
            'an object as the message ID' => [['sender' => ['id' => 'bob'], 'message' => ['mid' => ['x' => 1], 'text' => 'Hello']]],
        ];
    }

    #[DataProvider('brokenEvents')]
    public function test_one_broken_event_does_not_stop_the_others(mixed $broken): void
    {
        $this->messenger(self::says('ann', 'mid.1', 'Before'), $broken, self::says('cem', 'mid.2', 'After'))
            ->assertOk()->assertJsonPath('saved', 2)->assertJsonPath('broken', 1);

        $this->assertEqualsCanonicalizing(['Before', 'After'], Message::query()->where('role', 'customer')->pluck('body')->all());
        $this->assertSame(2, $this->inbox()['meta']['total']);
        $this->assertSame(2, $this->replies());
    }

    public function test_an_event_that_cannot_be_processed_does_not_stop_the_others(): void
    {
        config()->set(['queue.default' => 'database', 'messaging.max_attempts' => 1]);
        $this->messenger(self::says('ann', 'mid.1', 'Broken later'), self::says('cem', 'mid.2', 'Good'))->assertJsonPath('saved', 2);
        DB::table('webhook_events')->where('external_event_id', 'mid.1')->update(['encrypted_content' => 'not readable']);

        $this->work();

        $this->assertSame(['customer: Good', 'assistant: '.self::REPLY], $this->lines());
        $failed = WebhookEvent::query()->where('external_event_id', 'mid.1')->sole();
        $this->assertSame(['failed_permanent', 'DecryptException'], [$failed->status, $failed->error_code]);
        $this->assertSame(1, $this->inbox()['unprocessed_messages']);
        $this->assertSame(['attempts' => 1, 'error_code' => 'DecryptException'], AuditLog::query()->where('event', 'webhook.event_failed')->sole()->metadata);
    }

    /** @return array<string, array{string}> */
    public static function channelsNobodyUses(): array
    {
        return ['unknown' => ['unknown-page'], 'inactive' => ['page-msg']];
    }

    #[DataProvider('channelsNobodyUses')]
    public function test_a_webhook_for_an_unknown_or_inactive_channel_keeps_nothing_but_one_record_without_content(string $page): void
    {
        $this->a['channel']->update(['status' => 'inactive']);
        $audits = AuditLog::query()->count();

        $this->webhook('messenger', self::page($page, self::says('ann-psid', 'mid.1', 'Secret text'), self::says('ann-psid', 'mid.2')))
            ->assertOk()->assertJsonPath('dropped_unknown', 1);

        $record = SystemAuditLog::query()->sole();
        $this->assertSame('webhook.channel_unknown_or_inactive', $record->event);
        $this->assertEquals(['channel_type' => 'messenger', 'external_identifier' => $page, 'events' => 2], $record->metadata);
        $this->assertSame([0, 0, 0, $audits], [WebhookEvent::query()->count(), Message::query()->count(), Conversation::query()->count(), AuditLog::query()->count()]);
        $this->assertSame(0, $this->inbox()['meta']['total']);
        $this->artisan('messages:check')->expectsOutputToContain("1 webhooks came for messenger {$page}");
    }

    public function test_whatsapp_messages_take_the_same_way(): void
    {
        $channel = Channel::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'type' => 'whatsapp', 'name' => 'WA', 'external_identifier' => '555',
            'status' => 'active', 'connection' => 'confirmed',
        ]);
        $message = static fn (string $id, array $content): array => ['id' => $id, 'from' => '8801', 'timestamp' => (string) now()->timestamp] + $content;
        $payload = ['entry' => [['changes' => [['value' => ['metadata' => ['phone_number_id' => '555'], 'messages' => [
            $message('wamid.1', ['type' => 'text', 'text' => ['body' => 'Hello']]),
            $message('wamid.2', ['type' => 'image', 'image' => ['id' => 'media-1', 'caption' => 'This one']]),
            ['id' => 'wamid.3'],
        ]]]]]]];

        $this->webhook('whatsapp', $payload)->assertOk()->assertJsonPath('saved', 2)->assertJsonPath('broken', 1);
        $this->webhook('whatsapp', $payload)->assertOk()->assertJsonPath('duplicates', 2);

        $messages = array_values(array_filter($this->chat()['messages'], static fn (array $m): bool => $m['role'] === 'customer'));
        $this->assertSame([['Hello', []], ['This one', [['type' => 'image']]]], array_map(static fn (array $m): array => [$m['body'], $m['attachments']], $messages));
        $this->assertSame([$channel->id], Conversation::query()->pluck('channel_id')->all());
    }

    public function test_messages_are_shown_in_the_order_of_the_channel_and_a_time_that_cannot_be_true_is_replaced(): void
    {
        config()->set('messaging.auto_reply', 'off');
        $now = now()->getTimestampMs();
        $this->messenger(self::says('ann', 'mid.2', 'Second', atMs: $now - 1000))->assertOk();
        $this->messenger(self::says('ann', 'mid.1', 'First', atMs: $now - 5000))->assertOk();
        $this->messenger(self::says('ann', 'mid.3', 'From the future', atMs: $now + 86_400_000))->assertOk();
        $this->messenger(self::says('ann', 'mid.4', 'From 1970', atMs: 1))->assertOk();

        $this->assertSame(['customer: First', 'customer: Second', 'customer: From the future', 'customer: From 1970'], $this->lines());
        $this->assertTrue(Conversation::query()->sole()->last_customer_message_at->lessThanOrEqualTo(now()->addSecond()));

        // Older messages are found page by page, in the same order.
        $url = "/merchant/shops/{$this->a['shop']->id}/inbox/conversations/".Conversation::query()->value('id').'?limit=2';
        $page = $this->getJson($url)->assertOk();
        $this->assertSame(['From the future', 'From 1970'], array_column($page->json('messages'), 'body'));
        $older = $this->getJson("{$url}&before_id={$page->json('history_meta.next_before_id')}")->assertOk();
        $this->assertSame([['First', 'Second'], false], [array_column($older->json('messages'), 'body'), $older->json('history_meta.has_more')]);
    }
}
