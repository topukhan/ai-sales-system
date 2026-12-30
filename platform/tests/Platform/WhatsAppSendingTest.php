<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Deliveries\Outbox;
use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MessageDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeMeta;

/** What reaches Meta when the customer writes on WhatsApp, and what the merchant sees of the answer. */
class WhatsAppSendingTest extends MessagingTestCase
{
    private const NUMBER = '555000111';

    private const TOKEN = 'fake-token-wa';

    private const USER_ID = 'BD.1A2B3C4D5E';

    private const BUTTONS = [['title' => 'নিশ্চিত করছি', 'payload' => 'quote:7:confirm'], ['title' => 'Change', 'payload' => 'quote:7:change']];

    private Channel $number;

    protected function setUp(): void
    {
        parent::setUp();

        $this->number = Channel::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'type' => 'whatsapp', 'name' => 'WA Shop',
            'external_identifier' => self::NUMBER, 'encrypted_credentials' => self::TOKEN, 'status' => 'active', 'connection' => 'confirmed',
        ]);
        $this->meta->knowsAccount('700800900', [self::NUMBER], self::TOKEN);
    }

    public function test_a_reply_goes_to_the_user_id_of_the_customer_with_our_reference(): void
    {
        $this->whatsapp('wamid.in1')->assertOk();

        [$request] = $this->meta->requests('/messages');
        $delivery = MessageDelivery::query()->sole();
        $this->assertSame(['POST', self::NUMBER.'/messages', self::TOKEN], [$request['method'], $request['path'], $request['token']]);
        $this->assertSame([
            'messaging_product' => 'whatsapp', 'recipient_type' => 'individual',
            'biz_opaque_callback_data' => $delivery->reference, 'recipient' => self::USER_ID, 'type' => 'text', 'text' => ['body' => self::REPLY],
        ], $request['body']);
        $this->assertSame([['sent'], $request['message_id']], [$this->states(), $delivery->provider_message_id]);
        $this->assertSame([null, 'Sent'], $this->labels());
    }

    public function test_a_customer_known_by_phone_number_only_is_answered_at_that_number(): void
    {
        $this->whatsapp('wamid.in1', ['from_user_id' => null])->assertOk();

        $body = $this->meta->requests('/messages')[0]['body'];
        $this->assertSame(['+8801700000001', false], [$body['to'], isset($body['recipient'])]);
    }

    public function test_buttons_go_under_a_text_of_at_most_1024_characters(): void
    {
        $this->whatsapp('wamid.in1');
        $text = str_repeat('আ', 1024);
        $this->say($text, self::BUTTONS);

        $body = $this->meta->requests('/messages')[1]['body'];
        $this->assertSame(['interactive', [
            'type' => 'button',
            'body' => ['text' => $text],
            'action' => ['buttons' => [
                ['type' => 'reply', 'reply' => ['id' => 'quote:7:confirm', 'title' => 'নিশ্চিত করছি']],
                ['type' => 'reply', 'reply' => ['id' => 'quote:7:change', 'title' => 'Change']],
            ]],
        ]], [$body['type'], $body['interactive']]);
    }

    public function test_a_longer_text_goes_as_plain_text_and_is_never_cut(): void
    {
        $this->whatsapp('wamid.in1');
        $text = str_repeat('আ', 1025);
        $this->say($text, self::BUTTONS);

        $body = $this->meta->requests('/messages')[1]['body'];
        $this->assertSame(['text', ['body' => $text], false], [$body['type'], $body['text'], isset($body['interactive'])]);
        $this->assertSame(['sent', 'sent'], $this->states());
    }

    /** @return array<string, array{int, string}> */
    public static function refusals(): array
    {
        return [
            'window over, says Meta' => [131047, 'More than 24 hours have passed since the customer wrote. (Meta error 131047)'],
            'no payment method' => [131042, 'The WhatsApp account has a problem with its payment method. (Meta error 131042)'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_clear_refusal_is_final_and_says_why(int $code, string $words): void
    {
        $this->meta->plan(FakeMeta::refuse($code));
        $this->whatsapp('wamid.in1');
        $this->timePasses();

        $this->assertSame([['failed_permanent'], 1], [$this->states(), count($this->meta->texts())]);
        $this->assertStringContainsString($words, (string) $this->labels()[1]);
        $this->assertSame(['ai', 'waiting_merchant', 'delivery_failed'], $this->summary());
    }

    /** @return array<string, array{int}> */
    public static function refusalsForNow(): array
    {
        return ['throughput' => [130429], 'too many to one customer' => [131056], 'account limit' => [80007]];
    }

    #[DataProvider('refusalsForNow')]
    public function test_a_refusal_for_now_is_tried_again(int $code): void
    {
        $this->meta->plan(FakeMeta::refuse($code));
        $this->whatsapp('wamid.in1');
        $this->assertSame(['failed_retryable'], $this->states());

        $this->timePasses();
        $this->assertSame([['sent'], 2], [$this->states(), count($this->meta->texts())]);
    }

    public function test_an_expired_token_asks_for_a_new_one_and_the_reply_waits(): void
    {
        $this->meta->plan(FakeMeta::refuse(190, null, 401));
        $this->whatsapp('wamid.in1');
        $this->timePasses();

        $this->assertSame('needs_reconnect', $this->number->refresh()->connection->value);
        $this->assertSame([['pending'], 1], [$this->states(), count($this->meta->texts())]);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unclearAnswers(): array
    {
        return [
            'unknown error' => [FakeMeta::refuse(131000)],
            'service unavailable' => [FakeMeta::refuse(131016)],
            'no answer' => [['do' => 'close']],
            'yes without an ID' => [['do' => 'say', 'status' => 200, 'body' => '{"messaging_product":"whatsapp"}']],
        ];
    }

    /** @param  array<string, mixed>  $answer */
    #[DataProvider('unclearAnswers')]
    public function test_an_unclear_answer_is_never_sent_again(array $answer): void
    {
        $this->meta->plan($answer);
        $this->whatsapp('wamid.in1');
        $this->timePasses(10);

        $this->assertSame([['unknown'], 1], [$this->states(), count($this->meta->texts())]);
        $this->assertSame(['ai', 'waiting_merchant', 'delivery_unknown'], $this->summary());
    }

    public function test_after_24_hours_nothing_is_sent(): void
    {
        $this->whatsapp('wamid.in1');
        $this->setChat('human');
        $this->travel(25)->hours();

        $this->replyAsPerson('Too late')->assertJsonPath('delivery.label', 'Not sent: the customer last wrote more than 24 hours ago');
        $this->assertCount(1, $this->meta->texts());
    }

    public function test_messenger_and_whatsapp_send_side_by_side_each_in_its_own_way(): void
    {
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->whatsapp('wamid.in1')->assertOk();

        [$page, $number] = $this->meta->requests('/messages');
        $this->assertSame(["{$this->page}/messages", 'fake-token-msg', 'ann'], [$page['path'], $page['token'], $page['body']['recipient']['id']]);
        $this->assertSame([self::NUMBER.'/messages', self::TOKEN, self::USER_ID], [$number['path'], $number['token'], $number['body']['recipient']]);
        $this->assertSame(['sent', 'sent'], $this->states());
    }

    /** @param  list<array{title: string, payload: string}>  $buttons  A message of the team with buttons under it. */
    private function say(string $text, array $buttons): void
    {
        DB::transaction(fn () => app(Outbox::class)->add(
            Conversation::query()->latest('id')->lockForUpdate()->firstOrFail(), MessageOrigin::Member, $text,
            ['metadata' => ['quick_replies' => $buttons]],
        ));
    }

    /** @param  array<string, mixed>  $replaced  Null removes a field. */
    private function whatsapp(string $id, array $replaced = []): TestResponse
    {
        $message = array_filter(array_merge([
            'id' => $id, 'from' => '8801700000001', 'from_user_id' => self::USER_ID, 'type' => 'text', 'text' => ['body' => 'Hi'],
            'timestamp' => (string) now()->getTimestamp(),
        ], $replaced));

        return $this->webhook('whatsapp', ['object' => 'whatsapp_business_account', 'entry' => [['id' => '700800900', 'changes' => [[
            'field' => 'messages',
            'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => self::NUMBER], 'messages' => [$message]],
        ]]]]]);
    }
}
