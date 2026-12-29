<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Orders\Models\Order;
use Tests\Support\FakeGemini;

/** A message with no words, such as a voice message, is no yes, whatever a model makes of it. */
class WordlessYesTest extends OrderedByChatTestCase
{
    public function test_a_voice_message_does_not_accept_a_quote_and_the_quote_is_sent_again(): void
    {
        $this->asksForQuote();
        $quote = $this->lastSent();

        $this->sendsVoice([['acceptQuote']]);

        $this->assertSame(0, Order::query()->count());
        $this->assertSame($quote, $this->lastSent());
    }

    public function test_a_voice_message_does_not_cancel_an_order(): void
    {
        $order = $this->placeOrder();
        $this->saysCancel($order);

        $this->sendsVoice([['cancelPendingOrder', ['order_id' => $order->id]]]);

        $this->assertSame('pending', $order->fresh()->status);
    }

    /** @param  list<array{0: string, 1?: array<string, mixed>}>  $calls */
    private function sendsVoice(array $calls): void
    {
        $this->travel(5)->seconds();
        $this->gemini->plan(FakeGemini::calls(...$calls), FakeGemini::reply(self::FILLER));
        $this->messenger(self::says('ann', 'mid.voice', '', [
            'attachments' => [['type' => 'audio', 'payload' => ['url' => 'https://scontent.xx.fbcdn.net/v/a.mp4']]],
        ]))->assertOk();
    }
}
