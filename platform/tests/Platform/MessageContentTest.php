<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Customers\Models\AdAttribution;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/** Attachments, buttons and advertisements, and how long the content of a webhook is kept. */
class MessageContentTest extends MessagingTestCase
{
    /** @return array<string, array{array<string, mixed>, string, array<string, mixed>}> */
    public static function attachments(): array
    {
        $file = static fn (string $type): array => ['type' => $type, 'payload' => ['url' => "https://cdn.example.test/{$type}?token=abc"]];

        return [
            'image' => [$file('image'), 'image', ['type' => 'image', 'url' => 'https://cdn.example.test/image?token=abc']],
            'voice note' => [$file('audio'), 'audio', ['type' => 'audio', 'url' => 'https://cdn.example.test/audio?token=abc']],
            'video' => [$file('video'), 'video', ['type' => 'video', 'url' => 'https://cdn.example.test/video?token=abc']],
            'file' => [$file('file'), 'file', ['type' => 'file', 'url' => 'https://cdn.example.test/file?token=abc']],
            'sticker' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.test/s', 'sticker_id' => 369]], 'sticker', ['type' => 'sticker', 'url' => 'https://cdn.example.test/s']],
            'location' => [['type' => 'location', 'payload' => ['coordinates' => ['lat' => 23.8, 'long' => 90.4]]], 'location', ['type' => 'location', 'latitude' => 23.8, 'longitude' => 90.4]],
            'a type nobody knows' => [['type' => 'hologram'], 'unknown', ['type' => 'unknown']],
            'not an object' => ['nonsense', 'unknown', ['type' => 'unknown']],
            'http address' => [['type' => 'image', 'payload' => ['url' => 'http://cdn.example.test/i']], 'image', ['type' => 'image']],
            'script address' => [['type' => 'image', 'payload' => ['url' => 'javascript:alert(1)']], 'image', ['type' => 'image']],
            'address with a password' => [['type' => 'image', 'payload' => ['url' => 'https://a:b@cdn.example.test/i']], 'image', ['type' => 'image']],
        ];
    }

    /** @param  array<string, mixed>  $stored */
    #[DataProvider('attachments')]
    public function test_an_attachment_is_shown_as_its_type_and_never_fetched(mixed $attachment, string $shown, array $stored): void
    {
        Http::record();
        $this->messenger(self::says('ann', 'mid.1', '', ['attachments' => [$attachment]]))->assertOk()->assertJsonPath('saved', 1);

        [$message, $reply] = $this->chat()['messages'];
        $this->assertSame([['type' => $shown]], $message['attachments']);
        $this->assertSame(self::REPLY, $reply['body']);
        $this->assertEquals([$stored], Message::query()->where('role', 'customer')->sole()->attachments);
        $this->assertStringNotContainsString('example.test/', (string) json_encode($this->chat()));
        $this->assertSame([], Http::recorded(fn (Request $request): bool => ! str_starts_with($request->url(), $this->meta->url))->all());
    }

    public function test_a_message_without_anything_we_know_is_shown_as_unknown(): void
    {
        $this->messenger(self::says('ann', 'mid.1', ''))->assertJsonPath('saved', 1);

        $this->assertSame([['type' => 'unknown']], $this->chat()['messages'][0]['attachments']);
    }

    /** @return array<string, array{array<string, mixed>, list<string>}> */
    public static function waysThroughAnAd(): array
    {
        $referral = ['ref' => 'summer', 'source' => 'ADS', 'type' => 'OPEN_THREAD', 'ad_id' => '6045', 'ads_context_data' => ['ad_title' => 'Summer sale', 'photo_url' => 'https://x.test/p']];
        $from = ['sender' => ['id' => 'ann'], 'timestamp' => 1];
        $answered = 'assistant: '.self::REPLY;

        return [
            'inside a message' => [$from + ['message' => ['mid' => 'mid.1', 'text' => 'Hello', 'referral' => $referral]], ['customer: Hello', $answered]],
            'with a button' => [$from + ['postback' => ['mid' => 'mid.1', 'title' => 'Get started', 'payload' => 'START', 'referral' => $referral]], ['customer: Get started', $answered]],
            'as an event of its own' => [$from + ['referral' => $referral], []],
        ];
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  list<string>  $lines
     */
    #[DataProvider('waysThroughAnAd')]
    public function test_the_ad_a_customer_came_through_is_kept_with_the_chat(array $event, array $lines): void
    {
        $this->messenger($event)->assertOk()->assertJsonPath('saved', 1);
        $this->messenger($event)->assertOk()->assertJsonPath('duplicates', 1);

        $this->assertSame($lines, $this->lines());
        $this->assertSame(['source' => 'ADS', 'ad_id' => '6045', 'title' => 'Summer sale', 'ref' => 'summer'], $this->chat()['conversation']['ad_reference']);
        $this->assertStringNotContainsString('x.test', (string) json_encode(AdAttribution::query()->sole()->toArray()));

        // What the customer writes next belongs to the same chat.
        $this->messenger(self::says('ann', 'mid.2', 'Size M?'))->assertOk();
        $this->assertSame(1, Conversation::query()->count());
    }

    public function test_a_button_is_a_message_even_without_an_id_or_a_title(): void
    {
        $press = ['sender' => ['id' => 'ann'], 'timestamp' => 5, 'postback' => ['payload' => 'X']];
        $this->messenger($press)->assertJsonPath('saved', 1);
        $this->messenger($press)->assertJsonPath('duplicates', 1);
        $this->messenger(['timestamp' => 6] + $press)->assertJsonPath('saved', 1);

        $this->assertSame(['customer: Button pressed', 'assistant: '.self::REPLY, 'customer: Button pressed', 'assistant: '.self::REPLY], $this->lines());
    }

    public function test_the_content_of_a_webhook_is_readable_nowhere_but_in_the_chat(): void
    {
        $log = storage_path('logs/content-test-'.getmypid().'.log');
        config()->set(['logging.default' => 'single', 'logging.channels.single.path' => $log]);
        try {
            $this->messenger(self::says('ann-psid', 'mid.1', 'Call me: 01711000009', ['attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example.test/private']]]]))->assertOk();
            $written = is_file($log) ? (string) file_get_contents($log) : '';
        } finally {
            @unlink($log);
        }

        $event = WebhookEvent::query()->sole();
        $this->assertStringContainsString('01711000009', (string) $event->encrypted_content);
        $this->assertArrayNotHasKey('encrypted_content', $event->toArray());

        // The chat itself keeps the message, the address of the attachment and who wrote. Nothing else may.
        $chat = ['messages', 'channel_identities'];
        foreach (Schema::getTableListing(DB::getDatabaseName(), schemaQualified: false) as $table) {
            $rows = json_encode(DB::table($table)->get(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            foreach (['01711000009', 'example.test/private', 'ann-psid'] as $private) {
                $this->assertTrue(in_array($table, $chat, true) || ! str_contains($rows, $private), "{$private} can be read in {$table}.");
            }
        }
        $this->assertStringNotContainsString('01711000009', $written);
        $this->assertStringNotContainsString('example.test/private', (string) json_encode([$this->inbox(), $this->chat()], JSON_UNESCAPED_SLASHES));
    }

    public function test_content_is_erased_a_week_after_processing_and_a_month_after_it_failed(): void
    {
        $b = $this->seedTenantFixture('other');
        $this->travelTo('2026-12-01 03:16:00');
        $this->messenger(self::says('ann', 'mid.1'), self::says('ann', 'mid.2'), self::says('ann', 'mid.3'))->assertOk();
        $this->webhook('messenger', self::page($b['channel']->external_identifier, self::says('bob', 'mid.4')))->assertOk();
        config()->set('queue.default', 'database');
        $this->messenger(self::says('ann', 'mid.waiting'))->assertOk();
        config()->set('queue.default', 'sync');
        WebhookEvent::query()->where('external_event_id', 'mid.3')->update(['status' => WebhookEvent::FAILED_PERMANENT]);
        WebhookEvent::query()->where('external_event_id', 'mid.waiting')->update(['next_attempt_at' => null]);
        $withContent = fn (): array => WebhookEvent::query()->whereNotNull('encrypted_content')->orderBy('id')->pluck('external_event_id')->all();

        $this->travelTo('2026-12-08 03:16:00');
        $this->runDueCommands();
        $this->travelTo('2026-12-08 03:15:59');
        $this->artisan('messages:erase-content')->assertSuccessful();
        $this->assertCount(5, $withContent());

        $this->travelTo('2026-12-08 03:17:00');
        $this->runDueCommands();
        $this->assertSame(['mid.3', 'mid.waiting'], $withContent());
        $this->assertSame(1, $this->inbox()['unprocessed_messages']);
        $audited = AuditLog::query()->where('event', 'webhook.content_erased')->orderBy('tenant_id')->get();
        $this->assertEquals([
            [$this->a['tenant']->id, ['events' => 2, 'reason' => 'time_over']],
            [$b['tenant']->id, ['events' => 1, 'reason' => 'time_over']],
        ], $audited->map(fn (AuditLog $row): array => [$row->tenant_id, $row->metadata])->all());

        $this->travelTo('2026-12-31 03:17:00');
        $this->runDueCommands();
        $this->assertSame(['mid.waiting'], $withContent());

        // The IDs stay: the same webhook is still recognised, and the chat keeps its messages.
        $this->messenger(self::says('ann', 'mid.1'))->assertJsonPath('duplicates', 1)->assertJsonPath('saved', 0);
        $this->assertSame(3, Message::query()->where('role', 'customer')->where('tenant_id', $this->a['tenant']->id)->count());
    }

    public function test_the_content_of_one_tenant_can_be_erased_at_once(): void
    {
        $b = $this->seedTenantFixture('other');
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->webhook('messenger', self::page($b['channel']->external_identifier, self::says('bob', 'mid.2')))->assertOk();
        config()->set('queue.default', 'database');
        $this->messenger(self::says('ann', 'mid.3', 'Not seen by anybody yet'))->assertOk();

        $this->artisan('messages:erase-content', ['--tenant' => 'x'])->expectsOutputToContain('There is no tenant with this ID')->assertFailed();
        $this->artisan('messages:erase-content', ['--tenant' => $this->a['tenant']->id])
            ->expectsOutputToContain('Erased the content of 1 events.')->expectsOutputToContain('1 events are not processed yet')->assertSuccessful();

        $this->assertSame(['mid.2', 'mid.3'], WebhookEvent::query()->whereNotNull('encrypted_content')->orderBy('id')->pluck('external_event_id')->all());
        $this->assertSame(['events' => 1, 'reason' => 'requested'], AuditLog::query()->where('event', 'webhook.content_erased')->sole()->metadata);

        // The message nobody had seen still arrives.
        $this->work();
        $this->assertContains('customer: Not seen by anybody yet', $this->lines());
    }
}
