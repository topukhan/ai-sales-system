<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use Illuminate\Support\Arr;
use Tests\Support\FakeGemini;

/** One scenario on the website, Messenger and WhatsApp: an order by button, then a complaint. */
class ThreeChannelsTest extends ChatWidgetTestCase
{
    private const NUMBER = '555000111';

    private int $written = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Channel::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'type' => 'whatsapp', 'name' => 'WA Shop',
            'external_identifier' => self::NUMBER, 'encrypted_credentials' => 'fake-token-wa', 'status' => 'active', 'connection' => 'confirmed',
        ]);
        $this->meta->knowsAccount('700800900', [self::NUMBER], 'fake-token-wa');
    }

    public function test_the_same_scenario_gives_the_same_quote_order_and_handoff_on_all_three(): void
    {
        $results = [];
        foreach (['website', 'messenger', 'whatsapp'] as $channel) {
            $results[$channel] = $this->scenario($channel);
        }

        $this->assertSame($results['website'], $results['messenger']);
        $this->assertSame($results['website'], $results['whatsapp']);
        $this->assertSame('pending', $results['website']['order']['status']);
        $this->assertSame(['human', 'complaint'], [$results['website']['handoff']['mode'], $results['website']['handoff']['reason']]);
    }

    /** @return array{quote: array<string, mixed>, order: array<string, mixed>, handoff: array<string, mixed>} */
    private function scenario(string $channel): array
    {
        $this->gemini->plan(
            FakeGemini::calls($this->item(), ...$this->details()),
            FakeGemini::calls(['quoteOrder']),
            FakeGemini::reply(self::FILLER),
        );
        $this->writes($channel, 'I want to order');
        $quote = OrderQuote::query()->latest('id')->firstOrFail();
        [$summary, $buttons] = $this->received($channel);

        $this->writes($channel, 'Confirm', "quote:{$quote->id}:confirm");
        $order = Order::query()->where('quote_id', $quote->id)->sole();
        $confirmation = str_replace((string) $order->id, '#', $this->received($channel)[0]);

        $this->gemini->plan(FakeGemini::calls(['requestHumanHandoff', ['reason' => 'complaint']]), FakeGemini::reply('A person will answer you.'));
        $this->writes($channel, 'The last one was torn');
        $chat = Conversation::query()->findOrFail($order->conversation_id);
        $seen = $this->chat($chat->id)['conversation'];

        return [
            'quote' => ['text' => $summary, 'buttons' => $buttons, 'facts' => Arr::except($quote->facts, ['draft_id'])],
            'order' => [
                'confirmation' => $confirmation, 'status' => $order->status, 'total' => $order->grand_total,
                'payment' => $order->payment_status, 'items' => $order->items->map->only(['product_id', 'quantity', 'unit_price'])->all(),
            ],
            'handoff' => [
                'mode' => $seen['handling_mode'], 'inbox' => $seen['inbox_status'], 'waiting' => $seen['waiting_reason'],
                'reason' => $seen['handoff_reason'], 'said' => $this->received($channel)[0],
            ],
        ];
    }

    private function writes(string $channel, string $text, ?string $button = null): void
    {
        if ($channel === 'website') {
            $this->say($button === null ? ['text' => $text] : ['button' => $button])->assertStatus(202);
            // The widget shows the answer and says so.
            $this->seen($this->newest()['id'])->assertNoContent();

            return;
        }
        $this->travel(5)->seconds();
        $id = 'in.'.++$this->written;
        if ($channel === 'messenger') {
            $this->messenger(self::says('ann', $id, $text, $button === null ? [] : ['quick_reply' => ['payload' => $button]]))->assertOk();

            return;
        }
        $message = $button === null ? ['type' => 'text', 'text' => ['body' => $text]]
            : ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $button, 'title' => $text]]];
        $this->webhook('whatsapp', ['object' => 'whatsapp_business_account', 'entry' => [['id' => '700800900', 'changes' => [[
            'field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => self::NUMBER],
                'messages' => [$message + ['id' => $id, 'from' => '8801700000001', 'timestamp' => (string) now()->getTimestamp()]]],
        ]]]]])->assertOk();
    }

    /** @return array{string, list<string>} The last text the customer got, and the titles of the buttons under it. */
    private function received(string $channel): array
    {
        if ($channel === 'website') {
            $newest = $this->newest();

            return [$newest['text'], array_column($newest['buttons'] ?? [], 'title')];
        }
        $requests = $this->meta->requests('/messages');
        $body = end($requests)['body'];
        if ($channel === 'messenger') {
            return [$body['message']['text'], array_column($body['message']['quick_replies'] ?? [], 'title')];
        }

        return isset($body['interactive'])
            ? [$body['interactive']['body']['text'], array_column(array_column($body['interactive']['action']['buttons'], 'reply'), 'title')]
            : [$body['text']['body'], []];
    }
}
