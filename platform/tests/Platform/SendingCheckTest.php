<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MessageDelivery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeMeta;

/** The last check directly before the request: what changed while a message waited. */
class SendingCheckTest extends MessagingTestCase
{
    /** @return array<string, array{string, string, string}> What happens while the reply waits, and what the merchant sees. */
    public static function outdated(): array
    {
        return [
            'a person takes over' => ['human', 'skipped', 'Not sent: a person took over the chat'],
            'the chat is closed' => ['closed', 'skipped', 'Not sent: the chat was closed'],
        ];
    }

    #[DataProvider('outdated')]
    public function test_an_automatic_reply_that_waits_is_skipped_when(string $status, string $state, string $label): void
    {
        $this->replyWaits();
        $this->setChat($status);
        // Given back at once: the old reply must not come back to life.
        $this->setChat('ai');

        $this->timePasses();
        $this->assertSame([[$state], [null, $label]], [$this->states(), $this->labels()]);
        $this->assertCount(1, $this->meta->texts());
    }

    /** The check of the sender itself, for a takeover that did not touch the waiting reply. */
    public function test_the_last_check_comes_directly_before_the_request(): void
    {
        foreach ([['handling_mode' => 'human'], ['inbox_status' => 'closed'], ['last_customer_message_at' => now()->subDay()]] as $number => $change) {
            $this->meta->plan(FakeMeta::refuse(613));
            $this->messenger(self::says("customer-{$number}", "mid.{$number}"))->assertOk();
            Conversation::query()->latest('id')->first()->update($change);
        }
        $this->timePasses();

        $this->assertCount(3, $this->meta->texts());
        $this->assertSame(['skipped', 'skipped', 'skipped'], $this->states());
        $this->assertSame(['human_takeover', 'chat_closed', 'window_closed'], MessageDelivery::query()->orderBy('id')->pluck('reason')->all());
    }

    public function test_a_new_message_replaces_the_waiting_reply_with_one_that_covers_both(): void
    {
        $this->replyWaits();
        $this->messenger(self::says('ann', 'mid.2', 'One more thing'))->assertOk();
        $this->timePasses();

        $this->assertSame(['skipped', 'sent'], $this->states());
        $this->assertSame('Not sent: the customer wrote again first', $this->labels()[1]);
        $replies = MessageDelivery::query()->with('message')->orderBy('id')->get();
        // The second one starts where the skipped one had started.
        $this->assertSame($replies[0]->message->read_after_message_id, $replies[1]->message->read_after_message_id);
        $this->assertGreaterThan($replies[0]->message->read_through_message_id, $replies[1]->message->read_through_message_id);
        $this->assertCount(2, $this->meta->texts());
    }

    public function test_a_reply_of_a_person_is_sent_although_the_customer_wrote_again_and_the_ai_took_over(): void
    {
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->setChat('human');
        $this->meta->plan(FakeMeta::refuse(613));
        $this->replyAsPerson('From a person');
        $this->messenger(self::says('ann', 'mid.2', 'Hello?'))->assertOk();
        $this->setChat('ai');
        $this->timePasses();

        $this->assertSame([self::REPLY, 'From a person', 'From a person'], $this->meta->texts());
        $this->assertSame(['sent', 'sent'], $this->states());
    }

    public function test_after_24_hours_nothing_is_sent_and_the_merchant_sees_why(): void
    {
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->setChat('human');
        $this->travel(25)->hours();

        $this->replyAsPerson('Too late')->assertJsonPath('delivery.label', 'Not sent: the customer last wrote more than 24 hours ago');
        $this->assertSame([self::REPLY], $this->meta->texts());
        $this->assertSame(['human', 'waiting_merchant', 'window_closed'], $this->summary());
    }

    public function test_a_waiting_reply_is_not_sent_after_automatic_replies_were_switched_off(): void
    {
        $this->replyWaits();
        config()->set('messaging.auto_reply', 'off');
        $this->timePasses();

        $this->assertCount(1, $this->meta->texts());
        $this->assertSame([['skipped'], ['ai', 'waiting_merchant', 'auto_reply_off']], [$this->states(), $this->summary()]);
    }

    public function test_a_channel_that_cannot_send_says_so(): void
    {
        $this->a['channel']->update(['type' => 'whatsapp']);
        $payload = ['entry' => [['changes' => [['value' => ['metadata' => ['phone_number_id' => $this->page], 'messages' => [
            ['id' => 'wamid.1', 'from' => '8801', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Hello']],
        ]]]]]]];
        $this->webhook('whatsapp', $payload)->assertOk();
        $this->timePasses();

        $this->assertSame([[null, 'Not sent: this channel cannot send yet'], 'channel_cannot_send', []], [$this->labels(), $this->summary()[2], $this->meta->requests()]);
    }

    public function test_a_retry_stops_when_the_page_is_switched_off(): void
    {
        $this->replyWaits();
        $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->patchJson("/merchant/shops/{$this->a['shop']->id}/channels/{$this->a['channel']->id}", ['status' => 'inactive'])->assertOk();
        $this->timePasses();

        $this->assertCount(1, $this->meta->texts());
        $this->assertSame([['skipped'], ['ai', 'waiting_merchant', 'channel_off']], [$this->states(), $this->summary()]);
    }
}
