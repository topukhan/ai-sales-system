<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Orders\OrderAcceptance;
use App\Application\Orders\OrderDrafts;
use App\Application\Orders\OrderQuotes;
use App\Application\Orders\QuotePricing;
use App\Domain\Conversations\Enums\MessageOrigin;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Acceptance;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use Illuminate\Support\Facades\DB;
use Tests\Support\OrdersByAPerson;

/** A yes of the customer to the AI counts only with its evidence. The services, before any tool or button uses them. */
class AcceptanceEvidenceTest extends MessagingTestCase
{
    use OrdersByAPerson;

    private Conversation $chat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stockProduct();
        config()->set('messaging.auto_reply', 'ai');
        $this->chat = $this->newChat();
    }

    public function test_a_typed_yes_after_the_quote_was_sent_makes_one_order(): void
    {
        $quote = $this->sentQuote();
        $yes = $this->says2('yes', seconds: 5);

        $first = $this->byMessage($yes);
        $this->assertSame(['message', (int) $yes->id, (int) $quote->id], array_values($first->order->only(['customer_yes_source', 'customer_yes_message_id', 'quote_id'])));
        $this->assertSame($first->order->id, $this->byMessage($yes)->order->id);
        $this->assertSame(1, Order::query()->count());
        $this->assertSame('accepted', $quote->fresh()->result);
    }

    public function test_a_yes_written_before_the_quote_was_sent_does_not_count(): void
    {
        $yes = $this->says2('yes', seconds: -5);
        $this->sentQuote();
        $sent = count($this->meta->texts());

        $result = $this->byMessage($yes);
        $this->assertSame([null, 'quote_not_sent'], [$result->order, $result->refused]);
        $this->assertCount($sent + 1, $this->meta->texts(), 'The quote is sent again.');
    }

    public function test_a_quote_that_was_not_sent_cannot_be_accepted_by_words(): void
    {
        $this->makeQuote();
        $result = $this->byMessage($this->says2('yes', seconds: 5));

        $this->assertSame('quote_not_sent', $result->refused);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_press_counts_and_an_old_quote_does_not(): void
    {
        $old = $this->sentQuote();
        $this->change(['customer_name' => 'Rahim']);
        $new = $this->sentQuote();

        $refused = $this->byButton($this->presses($old));
        $this->assertSame(['old_quote', (int) $new->id], [$refused->refused, (int) $refused->quote->id]);
        $press = $this->presses($new);
        $this->assertSame('button', $this->byButton($press)->order->customer_yes_source);
    }

    public function test_nothing_is_ordered_behind_a_newer_message_a_takeover_or_for_another_chat(): void
    {
        $quote = $this->sentQuote();
        $press = $this->presses($quote);
        $this->says2('wait');
        $sent = count($this->meta->texts());
        $this->assertSame('newer_message', $this->byButton($press)->refused);

        $other = $this->newChat('bob');
        $foreign = $this->presses($quote, $other);
        $this->assertSame('unknown_quote', $this->byButton($foreign, $other)->refused);
        $this->assertSame('no_evidence', $this->byButton($foreign)->refused);

        $latest = $this->presses($quote);
        $this->chat->update(['handling_mode' => 'human']);
        $this->assertSame('with_person', $this->byButton($latest)->refused);
        $this->chat->update(['handling_mode' => 'ai', 'inbox_status' => 'closed']);
        $this->assertSame('chat_closed', $this->byButton($latest)->refused);

        $this->assertSame(0, Order::query()->count());
        $this->assertCount($sent, $this->meta->texts());
    }

    public function test_changed_facts_send_a_new_quote_instead(): void
    {
        $old = $this->sentQuote();
        $this->a['product']->update(['price' => '900.00']);

        $result = $this->byButton($this->presses($old));
        $this->assertSame(['facts_changed', '900.00'], [$result->refused, $result->quote->facts['subtotal']]);
        $this->assertSame('outdated', $old->fresh()->result);
        $sent = $this->meta->texts();
        $this->assertStringStartsWith('Something has changed.', end($sent));
    }

    private function newChat(string $customer = 'ann'): Conversation
    {
        $before = config('messaging.auto_reply');
        config()->set('messaging.auto_reply', 'off');
        $this->messenger(self::says($customer, "mid.first.{$customer}", 'I want to order'))->assertOk();
        config()->set('messaging.auto_reply', $before);

        return Conversation::query()->latest('id')->firstOrFail();
    }

    private function says2(string $text, int $seconds = 0, ?Conversation $chat = null): Message
    {
        $chat ??= $this->chat;

        return Message::query()->create([
            ...$chat->only(['tenant_id', 'shop_id', 'channel_id']), 'conversation_id' => $chat->id,
            'role' => 'customer', 'body' => $text, 'sent_at_ms' => now()->addSeconds($seconds)->getTimestampMs(),
        ]);
    }

    private function presses(OrderQuote $quote, ?Conversation $chat = null): Message
    {
        $message = $this->says2('Confirm', chat: $chat);
        $message->update(['metadata' => ['button' => "quote:{$quote->id}:confirm"]]);

        return $message;
    }

    /** @param  array<string, mixed>  $fields */
    private function change(array $fields): void
    {
        DB::transaction(fn () => app(OrderDrafts::class)->change($this->chat->fresh(), $fields));
    }

    private function makeQuote(): OrderQuote
    {
        $this->change([
            'items' => [['product_id' => $this->a['product']->id, 'quantity' => 1]], 'phone' => '01711000009', 'delivery_address' => 'Dhaka',
            ...(app(OrderDrafts::class)->of($this->chat)->customer_name === null ? ['customer_name' => 'Buyer'] : []),
        ]);

        return DB::transaction(function (): OrderQuote {
            $draft = app(OrderDrafts::class)->of($this->chat->fresh());

            return app(OrderQuotes::class)->current($this->chat->fresh(), $draft, app(QuotePricing::class)->facts($draft));
        });
    }

    private function sentQuote(): OrderQuote
    {
        $quote = $this->makeQuote();
        $read = (int) Message::query()->where('conversation_id', $this->chat->id)->where('role', 'customer')->max('id');
        DB::transaction(fn () => app(OrderQuotes::class)->send($this->chat->fresh(), $quote, MessageOrigin::Ai, ['read_through_message_id' => $read]));

        return $quote->fresh();
    }

    private function byMessage(Message $yes): Acceptance
    {
        return app(OrderAcceptance::class)->byMessage((int) $yes->tenant_id, (int) $yes->shop_id, (int) $yes->conversation_id, $yes->id - 1, (int) $yes->id);
    }

    private function byButton(Message $press, ?Conversation $chat = null): Acceptance
    {
        $chat ??= $this->chat;

        return app(OrderAcceptance::class)->byButton((int) $chat->tenant_id, (int) $chat->shop_id, (int) $chat->id, (int) $press->id);
    }
}
