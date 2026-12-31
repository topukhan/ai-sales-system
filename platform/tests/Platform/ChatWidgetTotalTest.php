<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Ai\Prompt\ChatHistory;
use App\Application\Conversations\ServerTexts;
use App\Application\Conversations\Turns\TurnReader;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Models\MessageDelivery;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeGemini;
use Tests\Support\HoldsLocks;
use Tests\Support\RequestProcess;

/** A total that was filled in after the order counts once the website customer presses Confirm under it. */
class ChatWidgetTotalTest extends ChatWidgetTestCase
{
    use HoldsLocks;

    public function test_a_press_lets_a_person_approve_and_never_confirms_the_order_itself(): void
    {
        $order = $this->orderWithTotalFilledIn();
        $total = $this->newest();
        $this->assertSame(['Confirm'], array_column($total['buttons'], 'title'));
        $this->assertStringStartsWith("total:{$order->id}:", $total['buttons'][0]['payload']);
        $this->seen($total['id']);

        // Without the press a saved message is no proof.
        $this->approve($order)->assertUnprocessable();
        $calls = count($this->gemini->requests());

        $this->pressUnder($total);

        $this->assertNotNull($order->fresh()->total_agreed_message_id);
        $this->assertSame('pending', $order->fresh()->status);
        // No reply is started, and no AI is asked.
        $this->assertNull(Conversation::query()->sole()->needs_reply_since);
        $this->assertCount($calls, $this->gemini->requests());
        $this->assertSame('Confirm', $this->newest()['text']);
        $this->assertCount(1, $this->audit('order.total_agreed'));
        $this->signIn($this->a['user'], $this->a['tenant']->id)->getJson($this->orderUrl($order))
            ->assertJsonPath('total_sent.arrived', true)->assertJsonPath('total_sent.needs_agreement', false);

        $this->approve($order)->assertOk()->assertJsonPath('status', 'confirmed')->assertJsonPath('total_told_at', null);
        $this->assertSame([], $this->meta->texts());
    }

    public function test_the_press_is_not_read_with_the_next_message(): void
    {
        $this->orderWithTotalFilledIn();
        $total = $this->newest();
        $this->seen($total['id']);
        $this->pressUnder($total);
        $chat = Conversation::query()->sole();

        $this->assertNull(app(TurnReader::class)->read($chat));
    }

    public function test_the_press_is_not_told_to_the_model_and_hides_no_older_message(): void
    {
        $this->orderWithTotalFilledIn();
        $total = $this->newest();
        $this->seen($total['id']);
        $chat = Conversation::query()->sole();
        $unanswered = Message::query()->where('conversation_id', $chat->id)->where('role', 'customer')->orderBy('id')->firstOrFail();
        $chat->forceFill(['answered_through_message_id' => $unanswered->id - 1])->save();
        $language = ServerTexts::languageOf((int) $chat->tenant_id, (int) $chat->id);
        $before = app(TurnReader::class)->read($chat->fresh());
        $this->assertNotNull($before);
        $told = app(ChatHistory::class)->for($before);
        foreach (range(1, 20) as $n) {
            $this->pressUnder($total);
        }

        $turn = app(TurnReader::class)->read($chat->fresh());

        $this->assertEquals($before, $turn);
        $this->assertEquals($told, app(ChatHistory::class)->for($turn));
        $this->assertSame($language, ServerTexts::languageOf((int) $chat->tenant_id, (int) $chat->id));
    }

    public function test_staff_may_approve_after_a_press(): void
    {
        $order = $this->orderWithTotalFilledIn();
        $this->pressUnder($this->seenNewest());

        $staff = $this->member($this->a['tenant']->id, 'staff', 'staff')->user;
        $this->signIn($staff, $this->a['tenant']->id)->postJson($this->orderUrl($order).'/confirm', ['version' => $order->fresh()->version])
            ->assertOk()->assertJsonPath('status', 'confirmed');
    }

    public function test_the_press_counts_while_a_person_handles_the_chat(): void
    {
        $order = $this->orderWithTotalFilledIn();
        $total = $this->seenNewest();
        $this->setChat('human');

        $this->pressUnder($total);

        $this->assertNotNull($order->fresh()->total_agreed_message_id);
    }

    public function test_a_second_press_changes_nothing(): void
    {
        $order = $this->orderWithTotalFilledIn();
        $total = $this->seenNewest();
        $this->pressUnder($total);
        $first = $order->fresh()->total_agreed_message_id;

        $this->pressUnder($total);

        $this->assertSame($first, $order->fresh()->total_agreed_message_id);
        $this->assertCount(1, $this->audit('order.total_agreed'));
    }

    public function test_a_press_under_an_old_total_does_not_count(): void
    {
        $order = $this->orderWithTotalFilledIn();
        $old = $this->seenNewest();
        // The first total counts as lost, so it is sent once more.
        $this->deliveryOf($old['id'])->update(['state' => 'failed_permanent']);
        $this->setCharges($order, ['delivery_charge' => '60'])->assertOk();
        $this->deliveryOf($old['id'])->update(['state' => 'sent']);
        $new = $this->seenNewest();
        $this->assertGreaterThan($old['id'], $new['id']);

        $this->pressUnder($old);
        $this->assertNull($order->fresh()->total_agreed_message_id);
        $this->approve($order)->assertUnprocessable();

        $this->pressUnder($new);
        $this->approve($order)->assertOk();
    }

    public function test_a_press_of_another_visitor_or_in_another_chat_or_shop_is_refused(): void
    {
        $order = $this->orderWithTotalFilledIn();
        $payload = $this->seenNewest()['buttons'][0]['payload'];
        $owner = $this->token;

        $this->token = $this->newVisitor();
        $this->say(['button' => $payload])->assertUnprocessable();

        $this->token = $owner;
        $this->setChat('closed');
        $this->say(['button' => $payload])->assertUnprocessable();

        $b = $this->seedTenantFixture('other');
        $this->website->newQuery()->create([
            'tenant_id' => $b['tenant']->id, 'shop_id' => $b['shop']->id, 'type' => 'website', 'name' => 'Other',
            'external_identifier' => 'web-b', 'status' => 'active', 'connection' => 'confirmed',
            'config_json' => ['allowed_addresses' => [self::SITE]],
        ]);
        $this->flushHeaders();
        $other = (string) $this->postJson('/widget/web-b/sessions', [], ['Origin' => self::SITE])->assertCreated()->json('token');
        $this->flushHeaders();
        $this->postJson('/widget/web-b/messages', ['client_id' => 'x', 'button' => $payload], ['Origin' => self::SITE, 'Authorization' => "Bearer {$other}"])
            ->assertUnprocessable();

        $this->assertNull($order->fresh()->total_agreed_message_id);
    }

    public function test_a_press_for_a_cancelled_order_does_not_count(): void
    {
        $order = $this->orderWithTotalFilledIn();
        $total = $this->seenNewest();
        $this->cancel($order)->assertOk();

        $this->pressUnder($total);

        $this->assertNull($order->fresh()->total_agreed_message_id);
    }

    public function test_a_press_does_not_drop_a_reply_that_was_not_shown_yet(): void
    {
        $this->orderWithTotalFilledIn();
        $total = $this->seenNewest();
        $this->gemini->plan(FakeGemini::reply('We are open daily.'));
        $this->say(['text' => 'When are you open?'])->assertStatus(202);

        $this->say(['button' => $total['buttons'][0]['payload'], 'seen_through' => $total['id']])->assertStatus(202);

        $this->assertContains(['shop', 'We are open daily.'], $this->shown());
    }

    /** @return array<string, array{bool}> */
    public static function whoComesFirst(): array
    {
        return ['the press' => [true], 'the cancel' => [false]];
    }

    #[DataProvider('whoComesFirst')]
    public function test_a_press_and_a_cancel_at_the_same_moment_leave_a_cancelled_order(bool $pressFirst): void
    {
        $order = $this->orderWithTotalFilledIn();
        $payload = $this->seenNewest()['buttons'][0]['payload'];
        $press = fn () => new RequestProcess(null, [['POST', '/widget/web-a/messages', ['client_id' => 'press', 'button' => $payload],
            ['HTTP_ORIGIN' => self::SITE, 'HTTP_AUTHORIZATION' => "Bearer {$this->token}"]]]);
        $cancel = fn () => new RequestProcess($this->a['user'], [['POST', '/merchant/tenant/switch', ['tenant_id' => $this->a['tenant']->id]], ['POST', $this->orderUrl($order).'/cancel',
            ['version' => $order->fresh()->version, 'cancellation_reason' => 'Out of cloth']]]);
        $identity = Conversation::query()->sole()->channel_identity_id;

        $answers = $this->whileHolding('channel_identities', ['id' => $identity], $pressFirst ? [$press, $cancel] : [$cancel, $press]);

        $this->assertSame($pressFirst ? [202, 200] : [200, 202], array_column($answers, 'status'), (string) json_encode($answers));
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame($pressFirst, $order->fresh()->total_agreed_message_id !== null);
        $this->approve($order)->assertUnprocessable();
    }

    public function test_on_messenger_the_total_has_no_button_and_such_a_payload_is_an_ordinary_message(): void
    {
        $this->asksForQuote(withArea: false);
        $this->press('confirm', (int) OrderQuote::query()->latest('id')->value('id'));
        $order = Order::query()->sole();
        $this->setCharges($order, ['delivery_charge' => '60'])->assertOk();
        $this->assertSame([], $this->lastButtons());

        $this->gemini->plan(FakeGemini::reply(self::FILLER));
        $this->travel(5)->seconds();
        $this->messenger(self::says('ann', 'mid.forged', 'Confirm', ['quick_reply' => ['payload' => "total:{$order->id}:{$order->fresh()->total_message_id}"]]))->assertOk();

        $this->assertNull($order->fresh()->total_agreed_message_id);
        $this->assertSame(self::FILLER, $this->lastSent());
    }

    /** Ordered without an area in the chat of the website, so a member fills in the delivery charge. */
    private function orderWithTotalFilledIn(): Order
    {
        $this->gemini->plan(
            FakeGemini::calls($this->item(), ...$this->details(false)),
            FakeGemini::calls(['quoteOrder']),
            FakeGemini::reply(self::FILLER),
        );
        $this->say(['text' => 'I want to order'])->assertStatus(202);
        $quote = $this->seenNewest();
        $this->say(['button' => $quote['buttons'][0]['payload']])->assertStatus(202);
        $order = Order::query()->sole();
        $this->setCharges($order, ['delivery_charge' => '60'])->assertOk();

        return $order->fresh();
    }

    /** @return array<string, mixed> */
    private function seenNewest(): array
    {
        $newest = $this->newest();
        $this->seen($newest['id'])->assertNoContent();

        return $newest;
    }

    /** @param  array<string, mixed>  $message */
    private function pressUnder(array $message): void
    {
        $this->say(['button' => $message['buttons'][0]['payload']])->assertStatus(202);
    }

    private function deliveryOf(int $messageId): MessageDelivery
    {
        return MessageDelivery::query()->where('message_id', $messageId)->sole();
    }

    private function orderUrl(Order $order): string
    {
        return "/merchant/shops/{$this->a['shop']->id}/orders/{$order->id}";
    }

    /** @param  array<string, mixed>  $data */
    private function setCharges(Order $order, array $data): TestResponse
    {
        return $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->postJson($this->orderUrl($order).'/charges', $data + ['version' => $order->fresh()->version]);
    }

    private function approve(Order $order): TestResponse
    {
        return $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->postJson($this->orderUrl($order).'/confirm', ['version' => $order->fresh()->version]);
    }

    private function cancel(Order $order): TestResponse
    {
        return $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->postJson($this->orderUrl($order).'/cancel', ['version' => $order->fresh()->version, 'cancellation_reason' => 'Out of cloth']);
    }
}
