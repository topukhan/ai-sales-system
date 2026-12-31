<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\MessageDelivery;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeGemini;

/** What WhatsApp reports about our messages: sent, delivered, read and failed. */
class WhatsAppReportsTest extends ChatOrderTestCase
{
    private const NUMBER = '555000111';

    private const TOKEN = 'fake-token-wa';

    private const USER_ID = 'BD.1A2B3C4D5E';

    private int $written = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Channel::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'type' => 'whatsapp', 'name' => 'WA Shop',
            'external_identifier' => self::NUMBER, 'encrypted_credentials' => self::TOKEN, 'status' => 'active', 'connection' => 'confirmed',
        ]);
        $this->meta->knowsAccount('700800900', [self::NUMBER], self::TOKEN);
    }

    public function test_a_customer_orders_from_signed_whatsapp_webhooks(): void
    {
        $this->writes('I want to order', [[$this->item(), ...$this->details()], [['quoteOrder']]]);
        $quote = OrderQuote::query()->sole();
        $this->reports('delivered')->assertOk();

        $this->writes('yes', [[['acceptQuote']]]);

        $order = Order::query()->where('quote_id', $quote->id)->sole();
        $this->assertSame(['pending', '920.00'], [$order->status, $order->grand_total]);
        $this->assertStringContainsString((string) $order->id, (string) collect($this->meta->texts())->last());
        $this->assertSame(['delivered', 'sent'], $this->states());
    }

    public function test_our_reference_proves_a_send_that_got_no_answer(): void
    {
        $this->sendGetsNoAnswer();
        $this->assertSame(['ai', 'waiting_merchant', 'delivery_unknown'], $this->summary());

        $this->reports('sent', ['id' => 'wamid.late'])->assertOk();

        $delivery = MessageDelivery::query()->sole();
        $this->assertSame([['sent'], 'wamid.late'], [$this->states(), $delivery->provider_message_id]);
        $this->assertSame(['ai', 'open', null], $this->summary());
        $this->assertCount(1, $this->audit('message.sent'));
        $this->assertCount(1, $this->meta->texts());
    }

    public function test_failed_after_accepted_makes_the_message_failed_and_marks_the_chat(): void
    {
        $this->writes('Hi');

        $this->reports('failed', ['errors' => [['code' => 131047]]])->assertOk();
        $this->reports('failed', ['errors' => [['code' => 131047]]])->assertOk();
        $this->timePasses();

        $this->assertSame([['failed_permanent'], 1], [$this->states(), count($this->meta->texts())]);
        $this->assertSame(['ai', 'waiting_merchant', 'delivery_failed'], $this->summary());
        $this->assertSame('Not sent. More than 24 hours have passed since the customer wrote. (Meta error 131047)', $this->labels()[1]);
        $this->assertCount(1, $this->audit('message.send_failed'));

        // A late "sent" does not undo it.
        $this->reports('sent')->assertOk();
        $this->assertSame(['failed_permanent'], $this->states());
    }

    public function test_failed_while_sending_stays_failed_when_our_accepted_answer_comes(): void
    {
        $this->whenMetaIsAsked(fn () => $this->reports('failed', ['id' => 'wamid.early'])->assertOk());

        $this->writes('Hi');

        $this->assertSame(['failed_permanent'], $this->states());
        $this->assertSame(['ai', 'waiting_merchant', 'delivery_failed'], $this->summary());
        $this->assertSame([], $this->audit('message.sent'));
    }

    /** Without our reference and before we know the ID, nobody can tell which message a report means. */
    public function test_a_report_that_cannot_be_told_apart_yet_waits_for_the_answer(): void
    {
        $this->whenMetaIsAsked(fn (array $request) => $this->reports('read', ['id' => $request['message_id'], 'biz_opaque_callback_data' => null])->assertOk());

        $this->writes('Hi');
        $this->timePasses();

        $this->assertSame(['read'], $this->states());
        $this->assertSame([], WebhookEvent::query()->where('status', '!=', 'processed')->pluck('kind')->all());
    }

    /** A failure of an unclear send does not take the mark away: only a person, or proof of delivery, does. */
    public function test_an_unknown_send_that_failed_keeps_the_unknown_mark(): void
    {
        $this->sendGetsNoAnswer();

        $this->reports('failed')->assertOk();

        $this->assertSame(['failed_permanent'], $this->states());
        $this->assertSame(['ai', 'waiting_merchant', 'delivery_unknown'], $this->summary());
    }

    public function test_delivered_wins_over_failed_and_an_id_is_enough(): void
    {
        $this->writes('Hi');
        $this->reports('failed')->assertOk();

        $this->reports('delivered', ['biz_opaque_callback_data' => null])->assertOk();

        $this->assertSame(['delivered'], $this->states());
        $this->reports('failed', ['timestamp' => '1'])->assertOk();
        $this->assertSame(['delivered'], $this->states());
    }

    /** @return array<string, array{list<string>, string}> */
    public static function orders(): array
    {
        $cases = [];
        foreach ([
            'read' => ['sent', 'delivered', 'read', 'failed'],
            'delivered' => ['sent', 'delivered', 'failed'],
            'failed_permanent' => ['sent', 'failed'],
        ] as $expected => $statuses) {
            foreach (self::permutations($statuses) as $order) {
                $cases[implode(' ', $order)] = [$order, $expected];
            }
        }

        return $cases;
    }

    /** @param  list<string>  $order */
    #[DataProvider('orders')]
    public function test_reports_in_any_order_and_repeated_end_the_same(array $order, string $expected): void
    {
        $this->writes('Hi');

        foreach ([...$order, ...$order] as $number => $status) {
            $this->reports($status, ['timestamp' => (string) (now()->getTimestamp() + $number)])->assertOk();
        }

        $this->assertSame([$expected], $this->states());
        $this->assertCount(1, $this->audit('message.sent'));
    }

    public function test_a_report_about_a_stranger_changes_nothing(): void
    {
        $this->writes('Hi');

        $this->reports('failed', ['recipient_user_id' => 'BD.9Z', 'recipient_id' => '8801999999999'])->assertOk();

        $this->assertSame(['sent'], $this->states());
    }

    /**
     * @param  list<string>  $items
     * @return list<list<string>>
     */
    private static function permutations(array $items): array
    {
        if (count($items) < 2) {
            return [$items];
        }
        $all = [];
        foreach ($items as $i => $first) {
            foreach (self::permutations(array_values(array_diff_key($items, [$i => true]))) as $rest) {
                $all[] = [$first, ...$rest];
            }
        }

        return $all;
    }

    private function sendGetsNoAnswer(): void
    {
        $this->meta->plan(['do' => 'close']);
        $this->writes('Hi');
        $this->timePasses();
        $this->assertSame(['unknown'], $this->states());
    }

    /** The next message of the customer, and what the model does with it. */
    private function writes(string $text, array $rounds = []): void
    {
        $this->travel(5)->seconds();
        $plan = array_map(static fn (array $calls): array => FakeGemini::calls(...$calls), $rounds);
        $this->gemini->plan(...$plan, ...[FakeGemini::reply(self::FILLER, 'other')]);
        $this->whatsapp(['messages' => [[
            'id' => 'wamid.in'.++$this->written, 'from' => '8801700000001', 'from_user_id' => self::USER_ID, 'type' => 'text',
            'text' => ['body' => $text], 'timestamp' => (string) now()->getTimestamp(),
        ]]])->assertOk();
    }

    /** @param  array<string, mixed>  $replaced  About the first message we sent. Null removes a field. */
    private function reports(string $status, array $replaced = []): TestResponse
    {
        $delivery = MessageDelivery::query()->orderBy('id')->firstOrFail();

        return $this->whatsapp(['statuses' => [array_filter(array_merge([
            'id' => $delivery->provider_message_id ?? 'wamid.unsaved', 'status' => $status, 'timestamp' => (string) now()->getTimestamp(),
            'recipient_user_id' => self::USER_ID, 'recipient_id' => '8801700000001', 'biz_opaque_callback_data' => $delivery->reference,
        ], $replaced), static fn (mixed $value): bool => $value !== null)]]);
    }

    /** @param  array<string, mixed>  $value */
    private function whatsapp(array $value): TestResponse
    {
        return $this->webhook('whatsapp', ['object' => 'whatsapp_business_account', 'entry' => [['id' => '700800900', 'changes' => [[
            'field' => 'messages', 'value' => $value + ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => self::NUMBER]],
        ]]]]]);
    }

    /** @param  callable(array<string, mixed>): mixed  $react  Runs after Meta has the request and before we have its answer. */
    private function whenMetaIsAsked(callable $react): void
    {
        $done = false;
        Http::globalResponseMiddleware(function ($response) use ($react, &$done) {
            if (! $done && str_contains((string) $response->getBody(), 'messaging_product')) {
                $done = true;
                $requests = $this->meta->requests('/messages');
                $react(end($requests));
            }

            return $response;
        });
    }
}
