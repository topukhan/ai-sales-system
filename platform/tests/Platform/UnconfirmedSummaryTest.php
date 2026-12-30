<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\Models\ToolCallRecord;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Conversations\Models\MerchantQuestion;
use App\Domain\Orders\Models\OrderQuote;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeGemini;
use Tests\Support\FakeMeta;

/**
 * A summary of which nobody knows whether the customer got it goes again only for an act of a person, and the chat says
 * so until somebody has acted or there is proof. A handover wins over a catalog that is down.
 */
class UnconfirmedSummaryTest extends ChatOrderTestCase
{
    private const MARK = 'delivery_unknown';

    /** @return array<string, array{bool}> */
    public static function orders(): array
    {
        return ['catalog first' => [true], 'handover first' => [false]];
    }

    #[DataProvider('orders')]
    public function test_a_handover_wins_over_a_catalog_that_is_down(bool $catalogFirst): void
    {
        $this->a['source']->update(['authority_mode' => 'external_api', 'base_url' => 'https://merchant.example.test/api', 'encrypted_api_token' => 'tok-1']);
        $this->a['product']->update(['product_source_id' => $this->a['source']->id]);
        AvailabilityRecord::query()->where('product_id', $this->a['product']->id)->update(['synced_at' => now()->addMinute()]);
        $cap = $this->product('Cap', '100', ['product_source_id' => $this->a['source']->id, 'external_product_id' => 'ext-cap']);
        Http::fake(['https://merchant.example.test/*' => Http::response([], 503)]);
        $calls = [['getProductDetails', ['product_id' => $cap->id]], ['requestHumanHandoff', ['reason' => 'complaint']]];

        $this->says2('I want to order', [[$this->item(), ...$this->details()], [['quoteOrder']], $catalogFirst ? $calls : array_reverse($calls)]);

        $this->assertSame('source_unavailable', $this->gemini_code('getProductDetails'));
        $this->assertSame('human', $this->summary()[0]);
        $this->assertSame(0, $this->summaries());
        $this->assertSame([], array_values(array_intersect($this->states(), ['pending', 'failed_retryable', 'sending'])));
        $this->assertSame(0, $this->ordered());
    }

    public function test_the_ai_alone_does_not_send_an_unconfirmed_summary_again(): void
    {
        $cap = $this->product('Unpriced Cap', '0');
        $this->unconfirmedSummary();

        $this->says2('any news?', reply: 'We are on it.');
        $this->assertStays(1);
        $this->says2('send it to me', [[['quoteOrder']]]);
        $this->assertStays(1);
        $this->says2('and the cap', [[$this->item((int) $cap->id)]], 'I have asked about the cap.');
        $this->assertStays(1);
    }

    public function test_a_retried_turn_does_not_send_an_unconfirmed_summary_again(): void
    {
        $this->unconfirmedSummary();

        $this->gemini->plan(FakeGemini::calls(['quoteOrder']), ['do' => 'close'], FakeGemini::reply('We are on it.'));
        $this->messenger(self::says('ann', 'mid.retry', 'send it to me'))->assertOk();
        $this->timePasses();

        $this->assertStays(1);
    }

    /** @return array<string, array{string}> */
    public static function yeses(): array
    {
        return ['typed' => ['yes'], 'typed with a question' => ['yes, when will it come?']];
    }

    #[DataProvider('yeses')]
    public function test_a_typed_yes_sends_it_once_more(string $yes): void
    {
        $this->unconfirmedSummary();

        $this->says2($yes, [[['acceptQuote']]]);

        $this->assertSame([2, 0], [$this->summaries(), $this->ordered()]);
        $this->says2('yes', [[['acceptQuote']]]);
        $this->assertSame(1, $this->ordered());
    }

    public function test_an_older_confirm_button_sends_it_once_more(): void
    {
        $this->asksForQuote();
        $old = OrderQuote::query()->sole();
        $this->meta->plan(['do' => 'close']);
        $this->says2('make it 2 pieces', [[$this->item(quantity: 2)], [['quoteOrder']]]);
        $this->timePasses();

        $this->press('confirm', (int) $old->id);

        $this->assertSame([3, 0], [$this->summaries(), $this->ordered()]);
        $this->assertStringContainsString('2 x 850 BDT', $this->lastSent());
    }

    public function test_a_member_sends_it_once_more(): void
    {
        $this->unconfirmedSummary();
        $this->setChat('human');
        $this->assertSame(self::MARK, $this->summary()[2]);

        $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->postJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$this->chatId()}/order-quotes", ['send' => true])->assertSuccessful();

        $this->assertSame(2, $this->summaries());
        $this->assertSame(['human', 'waiting_customer', null], $this->summary());
    }

    /** @return array<string, array{string}> */
    public static function happenings(): array
    {
        return array_map(static fn (string $event): array => [$event], array_combine(
            $all = ['unpriced product', 'ai outage', 'handover', 'question answered', 'ordinary turn', 'failed', 'window closed', 'taken over first'], $all,
        ));
    }

    #[DataProvider('happenings')]
    public function test_the_chat_keeps_the_mark(string $event): void
    {
        $cap = $this->product('Unpriced Cap', '0');
        if ($event === 'taken over first') {
            $this->meta->plan(['do' => 'close']);
            $this->asksForQuote();
            $this->setChat('human');
            $this->timePasses();
        } else {
            $this->unconfirmedSummary();
        }

        match ($event) {
            'unpriced product' => $this->says2('the cap too', [[$this->item((int) $cap->id)]], 'I have asked about the cap.'),
            'ai outage' => $this->aiGoesDown(),
            'handover' => $this->says2('a person please', [[['requestHumanHandoff', ['reason' => 'asked_for_person']]]]),
            'question answered' => $this->questionIsAnswered($cap->id),
            'ordinary turn' => $this->says2('ok', reply: 'Sure.'),
            'failed' => $this->nextReplyIsRefused(FakeMeta::refuse(551)),
            'window closed' => $this->nextReplyIsRefused(FakeMeta::refuse(10, 2018278)),
            'taken over first' => null,
        };

        $this->assertSame(['waiting_merchant', self::MARK], array_slice($this->summary(), 1));
    }

    /** @return array<string, array{string}> */
    public static function acts(): array
    {
        return array_map(static fn (string $act): array => [$act], array_combine(
            $all = ['member writes', 'answered outside', 'answered outside, more asked since', 'back to the ai', 'closed', 'proof'], $all,
        ));
    }

    #[DataProvider('acts')]
    public function test_an_act_of_a_person_or_proof_ends_the_mark(string $act): void
    {
        $this->unconfirmedSummary();
        $this->assertSame(self::MARK, $this->summary()[2]);

        match ($act) {
            'member writes' => $this->memberWrites(),
            'answered outside' => $this->answeredOutside(now()->getTimestampMs()),
            'answered outside, more asked since' => $this->answeredOutside(now()->subHour()->getTimestampMs()),
            'back to the ai' => $this->setChat('ai'),
            'closed' => $this->setChat('closed'),
            'proof' => $this->messenger($this->echoOf($this->meta->requests('/messages')[0]))->assertOk(),
        };

        $this->assertNull($this->summary()[2]);
    }

    /** The summary went to Meta and no answer came; the time for an echo is over. */
    private function unconfirmedSummary(): void
    {
        $this->meta->plan(['do' => 'close']);
        $this->asksForQuote();
        $this->timePasses();
        $this->assertSame([self::MARK, 1], [$this->summary()[2], $this->summaries()]);
    }

    private function assertStays(int $summaries): void
    {
        $this->assertSame([$summaries, self::MARK, 0], [$this->summaries(), $this->summary()[2], $this->ordered()]);
    }

    private function summaries(): int
    {
        return count(array_filter($this->meta->texts(), static fn (string $text): bool => str_contains($text, 'Prod msg:')));
    }

    private function chatId(): int
    {
        return (int) $this->inbox()['data'][0]['id'];
    }

    private function gemini_code(string $tool): string
    {
        return (string) ToolCallRecord::query()->where('tool', $tool)->value('code');
    }

    private function aiGoesDown(): void
    {
        $this->gemini->plan(...array_fill(0, 6, ['do' => 'close']));
        $this->messenger(self::says('ann', 'mid.down', 'hello?'))->assertOk();
        $this->timePasses();
    }

    private function questionIsAnswered(int $productId): void
    {
        $this->says2('the cap too', [[$this->item($productId)]], 'I have asked about the cap.');
        $question = MerchantQuestion::query()->sole()->id;
        $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->postJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$this->chatId()}/questions/{$question}/answer", ['answer' => 'It is 100.'])
            ->assertOk();
    }

    /** @param  array<string, mixed>  $refusal */
    private function nextReplyIsRefused(array $refusal): void
    {
        $this->meta->plan($refusal);
        $this->says2('ok', reply: 'Sure.');
        $this->assertContains('failed_permanent', $this->states());
    }

    private function memberWrites(): void
    {
        $this->setChat('human');
        $this->signIn($this->a['user'], $this->a['tenant']->id)
            ->postJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$this->chatId()}/replies", ['body' => 'Did you get it?'])
            ->assertSuccessful();
    }

    private function answeredOutside(int $atMs): void
    {
        $this->travel(2)->seconds();
        $this->messenger(self::answersOnFacebook('ann', 'm_fb_1', atMs: $atMs))->assertOk();
    }
}
