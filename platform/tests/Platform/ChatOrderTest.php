<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Orders\OrderTexts;
use App\Domain\Conversations\CustomerLanguage;
use App\Domain\Conversations\Models\MerchantQuestion;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use App\Domain\Tenancy\Models\ShopPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeGemini;

/** Ordering with the AI, from the webhook to the inbox. */
class ChatOrderTest extends ChatOrderTestCase
{
    private const PASSED_ON = 'Your question has been passed to our team. They will answer you.';

    /** @return array<string, array{string, string, string, CustomerLanguage}> */
    public static function languages(): array
    {
        return [
            'Bangla' => ['আমি অর্ডার করতে চাই', 'হ্যাঁ', 'মোট: 920 টাকা', CustomerLanguage::Bangla],
            'Banglish' => ['ami order korte chai', 'ha thik ache', 'Mot: 920 taka', CustomerLanguage::Banglish],
            'English' => ['I want to order this please', 'yes', 'Total: 920 BDT', CustomerLanguage::English],
        ];
    }

    #[DataProvider('languages')]
    public function test_a_customer_orders_by_chat(string $wish, string $yes, string $total, CustomerLanguage $language): void
    {
        $this->asksForQuote($wish);

        $quote = OrderQuote::query()->sole();
        $this->assertCount(1, $this->meta->texts());
        $this->assertStringContainsString("\n{$total}\n", $this->lastSent());
        $this->assertStringNotContainsString(self::FILLER, $this->lastSent());
        $this->assertSame("quote:{$quote->id}:confirm", $this->lastButtons()[0]['payload']);
        // The model is told that the quote goes out, and no amount of it.
        $told = $this->gemini->results(2);
        $this->assertSame('quote_will_be_sent', end($told)['response']['code']);
        $this->assertStringNotContainsString('920', (string) json_encode(end($told)));

        $this->says2($yes, [[['acceptQuote']]]);

        $order = Order::query()->where('quote_id', $quote->id)->sole();
        $this->assertSame(['pending', 'message', '920.00', '+8801711000009'], array_values($order->only(['status', 'customer_yes_source', 'grand_total', 'normalized_phone'])));
        $this->assertCount(2, $this->meta->texts());
        $this->assertSame(OrderTexts::get(OrderTexts::ORDER_RECEIVED, $language, [':order' => (string) $order->id]), $this->lastSent());
        $this->assertSame(['ai', 'open', null], $this->summary());
        $this->assertContains("system: {$this->lastSent()}", $this->lines());
    }

    public function test_details_given_one_by_one_are_kept_and_the_model_is_told_what_is_missing(): void
    {
        $this->says2('I want to order', [[$this->item()]], 'What is your name, phone and address?');
        $this->assertSame(['name', 'phone', 'address'], $this->gemini->results(1)[0]['response']['data']['missing']);

        $this->says2('Rahim, 01711000009, House 1, Mirpur', [$this->details(false), [['quoteOrder']]]);

        $this->assertStringContainsString('Rahim, 01711000009, House 1, Mirpur', $this->lastSent());
        $this->assertStringContainsString('order_so_far', $this->gemini->requests()[2]['raw']);
    }

    /** @return array<string, array{string, ?string, bool, string}> Wish, area, whether the COD fee is set, and the total line. */
    public static function unknownCharges(): array
    {
        return [
            'Bangla, no area' => ['অর্ডার করব', null, true, 'মোট: এখনো ঠিক হয়নি, আমাদের টিম আপনাকে জানাবে'],
            'Banglish, unlisted area' => ['order korbo', 'Sylhet', true, 'Mot: ekhono thik hoyni, amader team apnake janabe'],
            'English, no COD fee' => ['I want this', 'Inside Dhaka', false, 'Total: not set yet, our team will tell you'],
        ];
    }

    #[DataProvider('unknownCharges')]
    public function test_an_unknown_charge_is_told_as_not_set_and_never_as_zero(string $wish, ?string $area, bool $hasFee, string $total): void
    {
        if (! $hasFee) {
            ShopPolicy::query()->sole()->update(['cod_fee' => null]);
        }
        $details = [...$this->details(false), ...($area === null ? [] : [['setOrderDetail', ['field' => 'area', 'value' => $area]]])];

        $this->says2($wish, [[$this->item(), ...$details], [['quoteOrder']]]);

        $this->assertStringContainsString("\n{$total}\n", $this->lastSent());
        $this->assertDoesNotMatchRegularExpression('/(?<![\d.])0(\.00)? ?(BDT|taka|টাকা)/u', $this->lastSent());
        $this->says2('yes', [[['acceptQuote']]]);
        $this->assertNull(Order::query()->where('normalized_phone', '+8801711000009')->sole()->grand_total);
    }

    public function test_a_product_without_a_price_is_left_out_and_the_team_is_asked(): void
    {
        $free = $this->product('Unpriced Cap', '0');

        $this->says2('I want the cap and the other one', [[$this->item((int) $free->id), $this->item(), ...$this->details()], [['quoteOrder']]]);

        $this->assertSame('price_not_set', $this->gemini->results(1)[0]['response']['code']);
        $this->assertStringContainsString('Prod msg: 1 x 850 BDT', $this->lastSent());
        $this->assertStringNotContainsString('Unpriced Cap', $this->lastSent());
        $this->assertStringEndsWith(self::PASSED_ON, $this->lastSent());
        $this->assertNotEmpty($this->lastButtons());
        $this->assertStringContainsString('Unpriced Cap', MerchantQuestion::query()->sole()->question);
        $this->assertSame(['ai', 'waiting_merchant', 'question_open'], $this->summary());
    }

    public function test_the_priced_products_are_quoted_even_when_the_model_does_not_ask_for_it(): void
    {
        $free = $this->product('Unpriced Cap', '0');

        $this->says2('I want the cap and the other one', [[$this->item(), $this->item((int) $free->id), ...$this->details()]], 'I have asked about the price of the cap.');

        $this->assertStringContainsString('Prod msg: 1 x 850 BDT', $this->lastSent());
        $this->assertNotEmpty($this->lastButtons());
        $this->assertSame(1, MerchantQuestion::query()->count());
    }

    public function test_the_server_quotes_nothing_on_its_own_when_the_customer_already_has_that_summary(): void
    {
        $free = $this->product('Unpriced Cap', '0');
        $this->says2('I want it', [[$this->item(), ...$this->details()], [['quoteOrder']]]);
        $sent = count($this->meta->texts());

        $this->says2('the cap instead', [[$this->item((int) $free->id)]], 'I have asked about the price of the cap.');

        $this->assertStringNotContainsString('Prod msg:', implode('', array_slice($this->meta->texts(), $sent)));
    }

    public function test_the_server_quotes_nothing_on_its_own_over_a_cancel_question(): void
    {
        $free = $this->product('Unpriced Cap', '0');
        $this->says2('I want it', [[$this->item(), ...$this->details()], [['quoteOrder']]]);
        $this->says2('yes', [[['acceptQuote']]]);
        $order = Order::query()->sole();

        $this->says2('cancel it, and one more and the cap', [[['cancelPendingOrder', ['order_id' => $order->id]], $this->item(), $this->item((int) $free->id)]], 'I have asked about the price of the cap.');

        $this->assertStringNotContainsString('Prod msg:', $this->lastSent());
        $this->assertNotNull($order->refresh()->cancel_requested_message_id);
    }

    public function test_a_price_that_is_taken_away_after_it_was_chosen_leaves_the_rest_to_be_ordered(): void
    {
        $cap = $this->product('Cap', '100');
        $this->says2('both please', [[$this->item((int) $cap->id), $this->item()]], 'Your name?');
        $cap->update(['price' => '0']);

        $this->says2('Rahim...', [$this->details(), [['quoteOrder']]]);

        $this->assertStringNotContainsString('Cap:', $this->lastSent());
        $this->assertStringContainsString('Prod msg: 1 x 850 BDT', $this->lastSent());
        $this->assertStringContainsString('Cap', MerchantQuestion::query()->sole()->question);
    }

    public function test_more_than_ten_products_go_to_a_person(): void
    {
        $items = array_map(fn (int $n): array => $this->item((int) $this->product("Thing {$n}")->id), range(1, 11));

        $this->says2('all of these', [array_slice($items, 0, 8), array_slice($items, 8)]);

        $this->assertSame(['human', 'large_order'], [$this->summary()[0], $this->chat()['conversation']['handoff_reason']]);
    }

    public function test_the_accounts_to_pay_to_are_written_by_the_server_only(): void
    {
        ShopPolicy::query()->sole()->update([
            'advance_rule' => 'required', 'advance_amount' => '200.00', 'payment_note' => 'Use your phone number as reference.',
            'payment_accounts' => [['method' => 'bkash', 'type' => 'send_money', 'number' => '01711000055']],
        ]);
        $how = "How to pay: bKash (Send Money): 01711000055\nUse your phone number as reference.";

        $this->asksForQuote();
        $this->assertStringContainsString($how, $this->lastSent());

        $this->says2('how can I pay?', reply: 'Send to 01999999999.', topic: 'payment');
        $this->assertStringContainsString($how, $this->lastSent());
        $this->assertStringNotContainsString('01999999999', $this->lastSent());
        foreach ($this->gemini->requests() as $request) {
            $this->assertStringNotContainsString('01711000055', (string) json_encode($request['body']['systemInstruction']));
        }
    }

    public function test_another_question_is_answered_in_front_of_the_quote(): void
    {
        $this->says2('I want it. Do you deliver?', [[$this->item(), ...$this->details()], [['quoteOrder']]], 'Yes, we deliver there.', 'delivery');

        $this->assertStringStartsWith("Yes, we deliver there.\n\nYour order:", $this->lastSent());
        $this->assertNotEmpty($this->lastButtons());
    }

    public function test_the_buttons_need_no_ai(): void
    {
        $this->asksForQuote();
        $quote = OrderQuote::query()->sole();
        $asked = count($this->gemini->requests());
        $this->gemini->plan(FakeGemini::status(500) + ['repeat' => true]);

        $this->press('change', (int) $quote->id, 'Change');
        $this->assertSame('What would you like to change?', $this->lastSent());
        $this->press('confirm', (int) $quote->id);

        $order = Order::query()->where('quote_id', $quote->id)->sole();
        $this->assertSame('button', $order->customer_yes_source);
        $this->assertStringContainsString("#{$order->id}.", $this->lastSent());
        $this->assertCount(3, $this->meta->texts());
        $this->assertCount($asked, $this->gemini->requests());
        $this->assertSame(['ai', 'open', null], $this->summary());
    }

    public function test_a_quote_stored_before_the_ai_failed_still_goes_out_without_an_outage_notice(): void
    {
        $this->travel(5)->seconds();
        $this->gemini->plan(
            FakeGemini::calls($this->item(), ...$this->details()),
            FakeGemini::calls(['quoteOrder']),
            FakeGemini::status(403),
        );
        $this->messenger(self::says('ann', 'mid.x', 'I want to order'))->assertOk();

        $this->assertCount(1, $this->meta->texts());
        $this->assertStringStartsWith('Your order:', $this->lastSent());
        $this->assertNotEmpty($this->lastButtons());
    }

    public function test_the_server_quotes_nothing_on_its_own_after_the_ai_failed(): void
    {
        $free = $this->product('Unpriced Cap', '0');
        $this->travel(5)->seconds();
        $this->gemini->plan(FakeGemini::calls($this->item(), $this->item((int) $free->id), ...$this->details()), FakeGemini::status(403));

        $this->messenger(self::says('ann', 'mid.x', 'I want the cap and the other one'))->assertOk();

        $this->assertStringNotContainsString('Prod msg:', implode('', $this->meta->texts()));
        $this->assertSame(0, OrderQuote::query()->count());
    }

    public function test_the_server_quotes_nothing_on_its_own_when_the_chat_goes_to_a_person(): void
    {
        $free = $this->product('Unpriced Cap', '0');
        $items = array_map(fn (int $n): array => $this->item((int) $this->product("Thing {$n}")->id), range(1, 11));

        $this->says2('all of these', [[$this->item((int) $free->id), ...$this->details()], array_slice($items, 0, 8), array_slice($items, 8)]);

        $this->assertSame('large_order', $this->chat()['conversation']['handoff_reason']);
        $this->assertSame(0, OrderQuote::query()->count());
    }

    public function test_a_summary_that_never_went_out_is_quoted_again_beside_an_unpriced_product(): void
    {
        $free = $this->product('Unpriced Cap', '0');
        $this->says2('I want it', [[$this->item(), ...$this->details()], [['quoteOrder']]]);
        OrderQuote::query()->sole()->update(['message_id' => null]);
        $sent = count($this->meta->texts());

        $this->says2('and the cap', [[$this->item((int) $free->id)]], 'I have asked about the price of the cap.');

        $this->assertStringContainsString('Prod msg:', implode('', array_slice($this->meta->texts(), $sent)));
    }
}
