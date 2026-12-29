<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Orders\OrderAcceptance;
use App\Domain\Channels\Inbound\InboundEvent;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Acceptance;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use App\Domain\Tenancy\Models\ShopPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeMeta;
use Tests\Support\OrdersByAPerson;

/** The buttons under a quote: what Meta gets, and what a press that comes back by signed webhook counts for. */
class MessengerButtonTest extends MessagingTestCase
{
    use OrdersByAPerson;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stockProduct();
        ShopPolicy::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'policy_version' => 1, 'cod_enabled' => true, 'cod_fee' => '10.00',
        ]);
        // No key is saved, so no AI is asked: a press needs none.
        config()->set('messaging.auto_reply', 'ai');
    }

    /** @return array<string, array{string, string, string}> What the customer wrote, and the titles. */
    public static function languages(): array
    {
        return [
            'Bangla' => ['আমি অর্ডার করতে চাই', 'নিশ্চিত করছি', 'বদলাতে চাই'],
            'Banglish' => ['Ami order korte chai', 'Confirm korchi', 'Bodlate chai'],
            'English' => ['I want to order this please', 'Confirm', 'Change'],
        ];
    }

    #[DataProvider('languages')]
    public function test_a_quote_goes_to_meta_with_two_quick_replies(string $wrote, string $confirm, string $change): void
    {
        $chat = $this->customerWrote('ann', $wrote);
        $quote = $this->sentQuote($chat);

        $message = $this->lastSent()['body']['message'];
        $this->assertSame([
            ['content_type' => 'text', 'title' => $confirm, 'payload' => "quote:{$quote->id}:confirm"],
            ['content_type' => 'text', 'title' => $change, 'payload' => "quote:{$quote->id}:change"],
        ], $message['quick_replies']);
        // Meta shows at most 20 characters of a title.
        $this->assertLessThanOrEqual(20, max(mb_strlen($confirm), mb_strlen($change)));

        $this->replyAsPerson('One moment');
        $this->assertArrayNotHasKey('quick_replies', $this->lastSent()['body']['message']);
    }

    public function test_a_quote_that_is_tried_again_keeps_its_buttons(): void
    {
        $chat = $this->customerWrote('ann', 'Hello');
        $this->meta->plan(FakeMeta::refuse(613));
        $quote = $this->sentQuote($chat);
        $this->timePasses();

        $requests = $this->meta->requests('/messages');
        $this->assertCount(2, $requests);
        $this->assertSame("quote:{$quote->id}:confirm", $requests[1]['body']['message']['quick_replies'][0]['payload']);
    }

    public function test_a_press_from_a_signed_webhook_makes_one_order(): void
    {
        $chat = $this->customerWrote('ann', 'Hello');
        $quote = $this->sentQuote($chat);
        $this->giveBackToAi($chat);

        $press = $this->press('ann', 'mid.press', "quote:{$quote->id}:confirm");
        $this->assertSame(['Confirm', "quote:{$quote->id}:confirm"], [$press->body, $press->metadata['button']]);

        $order = $this->byButton($press)->order;
        $this->assertSame(
            ['button', (int) $press->id, (int) $quote->id, null],
            array_values($order->only(['customer_yes_source', 'customer_yes_message_id', 'quote_id', 'customer_yes_member_id'])),
        );

        // The same webhook again, and a second press.
        $this->assertSame($press->id, $this->press('ann', 'mid.press', "quote:{$quote->id}:confirm")->id);
        $this->assertSame($order->id, $this->byButton($this->press('ann', 'mid.press.2', "quote:{$quote->id}:confirm"))->order->id);
        $this->assertSame(1, Order::query()->count());
    }

    public function test_a_press_on_an_old_quote_sends_the_current_one_with_its_buttons(): void
    {
        $chat = $this->customerWrote('ann', 'Hello');
        $old = $this->sentQuote($chat);
        $new = $this->sentQuote($chat, ['customer_name' => 'Rahim']);
        $this->giveBackToAi($chat);

        $result = $this->byButton($this->press('ann', 'mid.press', "quote:{$old->id}:confirm"));

        $this->assertSame(['old_quote', (int) $new->id], [$result->refused, (int) $result->quote->id]);
        $this->assertSame("quote:{$new->id}:confirm", $this->lastSent()['body']['message']['quick_replies'][0]['payload']);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_the_change_button_is_no_yes(): void
    {
        $chat = $this->customerWrote('ann', 'Hello');
        $quote = $this->sentQuote($chat);
        $this->giveBackToAi($chat);

        $this->assertSame('no_evidence', $this->byButton($this->press('ann', 'mid.press', "quote:{$quote->id}:change", 'Change'))->refused);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_the_quote_of_another_chat_orders_nothing(): void
    {
        $annQuote = $this->sentQuote($this->customerWrote('ann', 'Hello'));
        $bob = $this->customerWrote('bob', 'Hello');
        $this->giveBackToAi($bob);

        $press = $this->press('bob', 'mid.press', "quote:{$annQuote->id}:confirm");

        $this->assertSame('unknown_quote', $this->byButton($press)->refused);
        $this->assertSame([0, 'open'], [Order::query()->count(), $annQuote->fresh()->result]);
    }

    /** @return array<string, array{mixed}> */
    public static function inventedPayloads(): array
    {
        return [
            'another button' => ['GET_STARTED'], 'unknown action' => ['quote:1:approve'], 'no number' => ['quote:x:confirm'],
            'zero' => ['quote:0:confirm'], 'more behind it' => ['quote:1:confirm:2'], 'very long' => [str_repeat('quote:1', 200)],
            'a list' => [['quote:1:confirm']], 'nothing' => [''],
        ];
    }

    #[DataProvider('inventedPayloads')]
    public function test_an_invented_payload_is_a_plain_message(mixed $payload): void
    {
        $this->customerWrote('ann', 'Hello');

        $press = $this->press('ann', 'mid.press', $payload);

        $this->assertSame('Confirm', $press->body);
        $this->assertArrayNotHasKey('button', $press->metadata);
        $this->assertSame('no_evidence', $this->byButton($press)->refused);
    }

    public function test_in_a_chat_with_a_person_the_press_orders_nothing_and_is_the_evidence_of_the_persons_order(): void
    {
        $chat = $this->customerWrote('ann', 'Hello');
        $quote = $this->sentQuote($chat);
        $this->getJson($this->chatUrl($chat).'/order-draft')->assertJsonPath('quote.pressed', null);

        $press = $this->press('ann', 'mid.press', "quote:{$quote->id}:confirm");

        $this->assertSame(0, Order::query()->count());
        $this->getJson($this->chatUrl($chat).'/order-draft')->assertJsonPath('quote.pressed.button', 'confirm')
            ->assertJsonPath('quote.pressed.message_id', $press->id);
        $this->orderQuote((int) $quote->id, $chat, 'He pressed the button')->assertCreated()
            ->assertJsonPath('customer_yes_source', 'button')->assertJsonPath('customer_yes_message_id', $press->id)
            ->assertJsonPath('customer_yes_member_id', $this->a['user']->id)->assertJsonPath('customer_yes_note', 'He pressed the button');
    }

    public function test_a_later_press_of_change_takes_the_confirm_back(): void
    {
        $chat = $this->customerWrote('ann', 'Hello');
        $quote = $this->sentQuote($chat);
        $this->press('ann', 'mid.1st', "quote:{$quote->id}:confirm");
        $this->travel(1)->seconds();
        $this->press('ann', 'mid.2nd', "quote:{$quote->id}:change", 'Change');

        $this->orderQuote((int) $quote->id, $chat)->assertCreated()->assertJsonPath('customer_yes_source', 'member');
    }

    public function test_an_event_stored_before_buttons_were_read_is_still_read(): void
    {
        $stored = '{"kind":"message","key":"mid.1","customerId":"ann","sentAtMs":1,"text":"Hi","attachments":[],'
            .'"referral":null,"messageId":null,"reference":null,"throughMs":null,"messageIds":[]}';

        $this->assertNull(InboundEvent::fromJson($stored)->buttonPayload);
    }

    private function customerWrote(string $customer, string $text): Conversation
    {
        $this->messenger(self::says($customer, "mid.first.{$customer}", $text))->assertOk();

        return Conversation::query()->latest('id')->firstOrFail();
    }

    /** @param  array<string, mixed>  $fields */
    private function sentQuote(Conversation $chat, array $fields = []): OrderQuote
    {
        $this->takeOver($chat);
        $this->signIn($this->a['user'], $this->a['tenant']->id);
        $this->draft($fields, $chat)->assertOk();

        return OrderQuote::query()->findOrFail($this->quote(true, $chat)->assertCreated()->json('id'));
    }

    private function giveBackToAi(Conversation $chat): void
    {
        $chat->fresh()->update(['handling_mode' => 'ai']);
    }

    /** As Meta sends a pressed quick reply: a message with the title as its text and the payload beside it. */
    private function press(string $customer, string $mid, mixed $payload, string $title = 'Confirm'): Message
    {
        $event = self::says($customer, $mid, $title);
        $event['message']['quick_reply'] = ['payload' => $payload];
        $this->messenger($event)->assertOk();

        return Message::query()->where('role', 'customer')->where('channel_message_id', $mid)->firstOrFail();
    }

    private function byButton(Message $press): Acceptance
    {
        return app(OrderAcceptance::class)->byButton(
            (int) $press->tenant_id, (int) $press->shop_id, (int) $press->conversation_id, (int) $press->id,
        );
    }

    /** @return array{body: array<string, mixed>} */
    private function lastSent(): array
    {
        $requests = $this->meta->requests('/messages');

        return end($requests);
    }
}
