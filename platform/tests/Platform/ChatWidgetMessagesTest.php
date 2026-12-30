<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeGemini;
use Tests\Support\HoldsLocks;
use Tests\Support\RequestProcess;

/** A customer writes and orders in the chat of the shop's website, over its public addresses only. */
class ChatWidgetMessagesTest extends ChatOrderTestCase
{
    use HoldsLocks;

    private const SITE = 'https://shop.example';

    private Channel $website;

    private string $token;

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->website = Channel::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'type' => 'website', 'name' => 'Website',
            'external_identifier' => 'web-a', 'status' => 'active', 'connection' => 'confirmed',
            'config_json' => ['allowed_addresses' => [self::SITE]],
        ]);
        $this->token = $this->newVisitor();
    }

    /** @return array<string, array{bool}> */
    public static function waysToSayYes(): array
    {
        return ['typed' => [false], 'pressed' => [true]];
    }

    #[DataProvider('waysToSayYes')]
    public function test_a_customer_orders_in_the_website_chat_and_a_person_approves(bool $pressed): void
    {
        $this->asksOnTheWebsite();

        $quote = OrderQuote::query()->sole();
        $summary = $this->newest();
        $this->assertSame('shop', $summary['from']);
        $this->assertStringContainsString('920', $summary['text']);
        $this->assertSame("quote:{$quote->id}:confirm", $summary['buttons'][0]['payload']);
        // Asking for it is no proof that it was shown.
        $this->assertSame(['pending'], $this->states());

        $this->seen($summary['id'])->assertNoContent();
        $this->assertSame(['sent'], $this->states());

        if ($pressed) {
            $this->say(['button' => $summary['buttons'][0]['payload']])->assertStatus(202);
        } else {
            $this->gemini->plan(FakeGemini::calls(['acceptQuote']), FakeGemini::reply(self::FILLER));
            $this->say(['text' => 'yes'])->assertStatus(202);
        }

        $order = Order::query()->where('conversation_id', Conversation::query()->sole()->id)->sole();
        $this->assertSame(['pending', '920.00'], [$order->status, (string) $order->grand_total]);
        $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->postJson("/merchant/shops/{$this->a['shop']->id}/orders/{$order->id}/confirm", ['version' => $order->version])->assertOk();
        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertSame([], $this->meta->texts());
    }

    public function test_what_was_seen_may_come_with_the_next_message_and_a_yes_to_an_unseen_total_orders_nothing(): void
    {
        $this->asksOnTheWebsite();
        $summary = $this->newest();

        $this->gemini->plan(FakeGemini::calls(['acceptQuote']), FakeGemini::reply(self::FILLER));
        $this->say(['text' => 'yes'])->assertStatus(202);
        $this->assertSame(0, Order::query()->where('conversation_id', Conversation::query()->sole()->id)->count());

        $again = $this->newest();
        $this->assertGreaterThan($summary['id'], $again['id']);
        $this->gemini->plan(FakeGemini::calls(['acceptQuote']), FakeGemini::reply(self::FILLER));
        $this->say(['text' => 'yes', 'seen_through' => $again['id']])->assertStatus(202);
        $this->assertSame(1, Order::query()->where('conversation_id', Conversation::query()->sole()->id)->count());
    }

    public function test_the_same_message_twice_is_one_message_and_two_visitors_do_not_collide(): void
    {
        $this->fixedReplies();
        $first = $this->say(['client_id' => 'one', 'text' => 'Hello'])->assertStatus(202)->json('key');
        $this->say(['client_id' => 'one', 'text' => 'Hello'])->assertStatus(202)->assertJson(['key' => $first]);

        $this->assertSame([['customer', 'Hello'], ['shop', self::REPLY]], $this->shown());
        $this->assertSame($first, $this->messages()['messages'][0]['key']);

        $this->token = $this->newVisitor();
        $this->assertNotSame($first, $this->say(['client_id' => 'one', 'text' => 'Hi'])->json('key'));
        $this->assertSame([['customer', 'Hi'], ['shop', self::REPLY]], $this->shown());
    }

    public function test_the_same_message_twice_at_the_same_moment_is_one_message(): void
    {
        $send = fn () => new RequestProcess(null, [['POST', '/widget/web-a/messages', ['client_id' => 'one', 'text' => 'Hello'],
            ['HTTP_ORIGIN' => self::SITE, 'HTTP_AUTHORIZATION' => "Bearer {$this->token}"]]], environment: ['AUTO_REPLY' => 'fixed', 'AUTO_REPLY_TEXT' => self::REPLY, 'AUTO_REPLY_QUIET_SECONDS' => '0']);

        $answers = $this->whileHolding('channels', ['id' => $this->website->id, 'tenant_id' => $this->a['tenant']->id], [$send, $send], 'uq_ch_id_tenant');

        $this->assertSame([202, 202], array_column($answers, 'status'), (string) json_encode($answers));
        $this->assertSame([['customer', 'Hello'], ['shop', self::REPLY]], $this->shown());
    }

    public function test_after_a_lost_answer_or_a_reload_nothing_is_missing_or_doubled(): void
    {
        $this->fixedReplies();
        $this->say(['text' => 'Hello']);

        $first = $this->messages();
        $this->assertSame($first, $this->messages());
        $this->assertSame('open', $first['chat']);
        $this->assertSame(['id', 'from', 'text', 'sent_at_ms', 'buttons'], array_keys($first['messages'][1]));
        $this->assertSame([], $this->messages($first['messages'][1]['id'])['messages']);
        $this->assertSame(['Waiting until the customer opens the chat'], [$this->labels()[1]]);

        $this->seen($first['messages'][1]['id']);
        $this->seen($first['messages'][1]['id']);
        $this->assertSame('Sent', $this->labels()[1]);
        $this->assertCount(1, $this->audit('message.sent'));
        $this->assertSame($first, $this->messages());
    }

    public function test_after_a_person_takes_over_the_waiting_reply_of_the_ai_is_not_shown(): void
    {
        $this->asksOnTheWebsite();
        $this->setChat('human');
        $chatId = Conversation::query()->sole()->id;
        $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->postJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$chatId}/replies", ['body' => 'I am here.'])->assertCreated();

        $this->assertSame([['customer', 'I want to order'], ['shop', 'I am here.']], $this->shown());
        $this->assertSame(['skipped', 'pending'], $this->states());

        $this->seen($this->newest()['id']);
        $this->assertSame(['skipped', 'sent'], $this->states());
    }

    public function test_a_closed_chat_takes_no_message_and_a_new_one_can_be_started(): void
    {
        $this->fixedReplies();
        $this->say(['client_id' => 'one', 'text' => 'Hello']);
        $this->setChat('closed');
        $before = $this->databaseChecksum();

        $this->say(['text' => 'Still there?'])->assertUnprocessable()->assertHeader('Access-Control-Allow-Origin', self::SITE);
        $this->assertSame($before, $this->databaseChecksum());
        $this->assertSame('closed', $this->messages()['chat']);
        // A message that was accepted before is still accepted when the browser asks again.
        $this->say(['client_id' => 'one', 'text' => 'Hello'])->assertStatus(202);

        $this->token = $this->newVisitor();
        $this->say(['text' => 'Hello again'])->assertStatus(202);
        $this->assertSame('open', $this->messages()['chat']);
    }

    public function test_with_the_queue_down_the_message_is_accepted_and_answered_later(): void
    {
        $this->fixedReplies();
        config()->set('queue.default', 'nowhere');

        $this->say(['text' => 'Hello'])->assertStatus(202);
        $this->assertSame([WebhookEvent::RECEIVED], WebhookEvent::query()->pluck('status')->all());
        $this->assertSame([], $this->shown());

        config()->set('queue.default', 'sync');
        $this->timePasses();
        $this->assertSame([['customer', 'Hello'], ['shop', self::REPLY]], $this->shown());
    }

    public function test_a_message_that_cannot_be_read_writes_nothing(): void
    {
        $this->fixedReplies();
        $before = $this->databaseChecksum();

        foreach ([[], ['text' => ''], ['text' => str_repeat('a', 4001)], ['text' => 'a', 'button' => 'quote:1:confirm'], ['button' => 'quote:1:confirm']] as $body) {
            $this->say($body)->assertUnprocessable();
        }
        $this->assertSame($before, $this->databaseChecksum());
    }

    private function fixedReplies(): void
    {
        config()->set('messaging.auto_reply', 'fixed');
    }

    private function asksOnTheWebsite(): void
    {
        $this->gemini->plan(
            FakeGemini::calls($this->item(), ...$this->details()),
            FakeGemini::calls(['quoteOrder']),
            FakeGemini::reply(self::FILLER),
        );
        $this->say(['text' => 'I want to order'])->assertStatus(202);
    }

    private function newVisitor(): string
    {
        $this->flushHeaders();

        return (string) $this->postJson('/widget/web-a/sessions', [], ['Origin' => self::SITE])->assertCreated()->json('token');
    }

    /** @param  array<string, mixed>  $body */
    private function say(array $body): TestResponse
    {
        $this->travel(5)->seconds();

        return $this->visitor('POST', '/widget/web-a/messages', $body + ['client_id' => 'message-'.++$this->sent]);
    }

    /** @return array{chat: string, messages: list<array<string, mixed>>} */
    private function messages(int $after = 0): array
    {
        return $this->visitor('GET', "/widget/web-a/messages?after={$after}")->assertOk()->json();
    }

    private function seen(int $through): TestResponse
    {
        return $this->visitor('POST', '/widget/web-a/seen', ['through' => $through]);
    }

    /** @return array<string, mixed> */
    private function newest(): array
    {
        $messages = $this->messages()['messages'];

        return (array) end($messages);
    }

    /** @return list<array{string, string}> */
    private function shown(): array
    {
        return array_map(static fn (array $m): array => [$m['from'], $m['text']], $this->messages()['messages']);
    }

    /** @param  array<string, mixed>  $body */
    private function visitor(string $method, string $uri, array $body = []): TestResponse
    {
        $this->flushHeaders();

        return $this->json($method, $uri, $body, ['Origin' => self::SITE, 'Authorization' => "Bearer {$this->token}"]);
    }
}
