<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Channels\Inbound\WhatsAppWebhook;
use App\Domain\Channels\Inbound\EventKind;
use App\Domain\Channels\Inbound\InboundEvent;
use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\Message;
use App\Domain\Customers\Models\ChannelIdentity;
use Illuminate\Testing\TestResponse;

/** Signed webhooks as WhatsApp sends them, made up here. No account is needed. */
class WhatsAppReceiveTest extends MessagingTestCase
{
    private const NUMBER = 'wa-number-1';

    private const USER_ID = 'BD.1A2B3C4D5E';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('messaging.auto_reply', 'off');
        Channel::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'type' => 'whatsapp', 'name' => 'WA Shop',
            'external_identifier' => self::NUMBER, 'status' => 'active', 'connection' => 'confirmed',
        ]);
    }

    public function test_a_text_is_saved_under_the_user_id_of_the_customer(): void
    {
        $this->messages(self::text('wamid.1', 'দাম কত?'))->assertOk()->assertJsonPath('saved', 1);

        $this->assertSame(self::USER_ID, ChannelIdentity::query()->where('external_user_id', '!=', '')->latest('id')->value('external_user_id'));
        $message = Message::query()->sole();
        $this->assertSame(['দাম কত?', 'wamid.1', null], [$message->body, $message->channel_message_id, $message->attachments]);
    }

    public function test_a_customer_without_a_phone_number_is_received(): void
    {
        $this->messages(self::text('wamid.1', 'Hi', ['from' => null]))->assertOk()->assertJsonPath('saved', 1);

        $this->assertSame(1, ChannelIdentity::query()->where('external_user_id', self::USER_ID)->count());
    }

    public function test_the_phone_number_is_used_when_there_is_no_user_id(): void
    {
        $this->messages(self::text('wamid.1', 'Hi', ['from_user_id' => null]))->assertOk()->assertJsonPath('saved', 1);

        $this->assertSame(1, ChannelIdentity::query()->where('external_user_id', '8801700000001')->count());
    }

    public function test_a_message_without_any_sender_is_broken_and_does_not_stop_the_others(): void
    {
        $this->messages(self::text('wamid.1', 'No one', ['from' => null, 'from_user_id' => null]), self::text('wamid.2', 'Hi'))
            ->assertOk()->assertJsonPath('broken', 1)->assertJsonPath('saved', 1);
    }

    public function test_a_picture_keeps_its_media_id_and_caption(): void
    {
        $this->messages(self::message('wamid.1', 'image', ['image' => ['id' => 'media-9', 'mime_type' => 'image/jpeg', 'caption' => 'Paid']]))
            ->assertOk();

        $message = Message::query()->sole();
        $this->assertSame(['Paid', 'image', 'media-9'], [$message->body, $message->attachments[0]['type'], $message->attachments[0]['media_id']]);
    }

    public function test_a_pressed_button_gives_its_title_and_payload(): void
    {
        $press = self::message('wamid.1', 'interactive', ['interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'order:abc', 'title' => 'হ্যাঁ']]]);

        $event = self::read(['messages' => [$press]])[0];
        $this->assertSame([EventKind::Message, 'হ্যাঁ', 'order:abc', []], [$event->kind, $event->text, $event->buttonPayload, $event->attachments]);

        $this->messages($press)->assertOk()->assertJsonPath('saved', 1);
        $this->assertSame('হ্যাঁ', Message::query()->sole()->body);
    }

    public function test_a_button_without_a_title_still_says_that_it_was_pressed(): void
    {
        $press = self::message('wamid.1', 'interactive', ['interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'order:abc']]]);

        $this->assertSame('Button pressed', self::read(['messages' => [$press]])[0]->text);
    }

    public function test_delivered_and_read_are_saved_and_sent_and_failed_are_not_kept_yet(): void
    {
        $statuses = array_map(self::report(...), ['sent', 'delivered', 'read', 'failed', 'played']);

        $this->deliver(['statuses' => $statuses])->assertOk()->assertJsonPath('saved', 2)->assertJsonPath('ignored', 3);
        $this->assertSame(0, Message::query()->count());
    }

    public function test_a_status_tells_the_customer_the_message_our_reference_and_the_error(): void
    {
        $events = self::read(['statuses' => [
            self::report('failed', ['biz_opaque_callback_data' => 'ref-1', 'errors' => [['code' => 131047, 'title' => 'Closed']]]),
            self::report('sent', ['recipient_id' => null]),
            self::report('delivered', ['recipient_user_id' => null]),
        ]]);

        $this->assertSame(
            [EventKind::Failed, self::USER_ID, ['wamid.out'], 'ref-1', 131047, 1_790_000_000_000],
            [$events[0]->kind, $events[0]->customerId, $events[0]->messageIds, $events[0]->reference, $events[0]->errorCode, $events[0]->sentAtMs],
        );
        $this->assertSame([EventKind::Sent, self::USER_ID, null], [$events[1]->kind, $events[1]->customerId, $events[1]->errorCode]);
        $this->assertSame('8801700000001', $events[2]->customerId);
    }

    public function test_a_repeated_webhook_is_saved_once(): void
    {
        $this->messages(self::text('wamid.1', 'Hi'))->assertJsonPath('saved', 1);
        $this->messages(self::text('wamid.1', 'Hi'))->assertOk()->assertJsonPath('duplicates', 1);

        $this->assertSame(1, Message::query()->count());
    }

    public function test_foreign_payloads_write_nothing(): void
    {
        foreach ([
            ['object' => 'page', 'entry' => [['id' => $this->page, 'messaging' => [['sender' => ['id' => 'x'], 'message' => ['mid' => 'm', 'text' => 'hi']]]]]],
            ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'w', 'changes' => [['field' => 'account_update', 'value' => ['event' => 'X']]]]]],
            ['entry' => 'nonsense'],
            ['entry' => [['changes' => [['value' => ['metadata' => ['phone_number_id' => self::NUMBER], 'messages' => ['text', 5]]]]]]],
        ] as $payload) {
            $this->webhook('whatsapp', $payload)->assertOk()->assertJsonPath('saved', 0);
        }
        $this->deliver(['metadata' => ['phone_number_id' => 'somebody-else'], 'messages' => [self::text('wamid.1', 'Hi')]])
            ->assertJsonPath('dropped_unknown', 1);

        $this->assertSame([0, 0], [WebhookEvent::query()->count(), Message::query()->count()]);
    }

    public function test_an_event_stored_before_the_newer_fields_existed_can_still_be_read(): void
    {
        $old = InboundEvent::fromJson('{"kind":"message","key":"k","customerId":"8801","sentAtMs":5,"text":"Hi","attachments":[],'
            .'"referral":null,"messageId":null,"reference":null,"throughMs":null,"messageIds":[]}');

        $this->assertSame(['Hi', null, null], [$old->text, $old->buttonPayload, $old->errorCode]);
    }

    public function test_whatsapp_has_its_own_limit_apart_from_messenger(): void
    {
        config()->set(['rate_limits.messenger_webhook' => 1, 'rate_limits.whatsapp_webhook' => 2]);

        $this->postJson('/webhooks/messenger', [])->assertForbidden();
        $this->postJson('/webhooks/messenger', [])->assertTooManyRequests();
        $this->postJson('/webhooks/whatsapp', [])->assertForbidden();
        $this->postJson('/webhooks/whatsapp', [])->assertForbidden();
        $this->postJson('/webhooks/whatsapp', [])->assertTooManyRequests();
    }

    private function messages(array ...$messages): TestResponse
    {
        return $this->deliver(['messages' => $messages]);
    }

    /** @param  array<string, mixed>  $value */
    private function deliver(array $value): TestResponse
    {
        return $this->webhook('whatsapp', self::envelope($value));
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private static function envelope(array $value): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'account-1', 'changes' => [[
            'field' => 'messages',
            'value' => $value + ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => self::NUMBER]],
        ]]]]];
    }

    /**
     * @param  array<string, mixed>  $value
     * @return list<InboundEvent>
     */
    private static function read(array $value): array
    {
        return WhatsAppWebhook::read(self::envelope($value))[0]->events;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function message(string $id, string $type, array $fields): array
    {
        return array_filter($fields + [
            'id' => $id, 'type' => $type, 'from' => '8801700000001', 'from_user_id' => self::USER_ID,
            'timestamp' => (string) now()->getTimestamp(),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $replaced  Null removes a field.
     * @return array<string, mixed>
     */
    private static function text(string $id, string $body, array $replaced = []): array
    {
        return array_filter(
            array_merge(self::message($id, 'text', ['text' => ['body' => $body]]), $replaced),
            static fn (mixed $value): bool => $value !== null,
        );
    }

    /**
     * @param  array<string, mixed>  $replaced  Null removes a field.
     * @return array<string, mixed>
     */
    private static function report(string $status, array $replaced = []): array
    {
        return array_filter(array_merge([
            'id' => 'wamid.out', 'status' => $status, 'timestamp' => '1790000000',
            'recipient_id' => '8801700000001', 'recipient_user_id' => self::USER_ID,
        ], $replaced), static fn (mixed $value): bool => $value !== null);
    }
}
