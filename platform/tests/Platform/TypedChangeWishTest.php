<?php

declare(strict_types=1);

namespace Tests\Platform;

use PHPUnit\Framework\Attributes\DataProvider;

/** "I want to change" about an order that can still be changed is no question about exchanging goods. */
class TypedChangeWishTest extends OrderedByChatTestCase
{
    /** @return array<string, array{string}> */
    public static function wishes(): array
    {
        return [
            'the words of the button' => ['bodlate chai'],
            'Banglish' => ['ami order ta bodlate chai'],
            'Bangla' => ['বদলাতে চাই'],
            'Bangla, the order' => ['অর্ডারটা বদলাতে চাচ্ছি'],
        ];
    }

    #[DataProvider('wishes')]
    public function test_after_a_quote_it_reaches_the_ai(string $wish): void
    {
        $this->asksForQuote();

        $this->assertReachesTheAi($wish);
    }

    #[DataProvider('wishes')]
    public function test_with_a_pending_order_it_reaches_the_ai(string $wish): void
    {
        $this->placeOrder();

        $this->assertReachesTheAi($wish);
    }

    private function assertReachesTheAi(string $wish): void
    {
        $asked = count($this->gemini->requests());

        $this->says2($wish, reply: 'What would you like instead?');

        $this->assertCount($asked + 1, $this->gemini->requests());
        $this->assertSame('ai', $this->chatRow()->handling_mode);
        $this->assertSame('What would you like instead?', $this->lastSent());
    }

    /** @return array<string, array{string}> */
    public static function stillAboutGoods(): array
    {
        return [
            'a return' => ['ferot dite chai, bodlate chai'],
            'goods that arrived' => ['product peyechi, bodlate chai'],
            'goods that arrived, Bangla' => ['প্রোডাক্ট পেয়েছি, বদলাতে চাই'],
            'whether it can be exchanged' => ['size bodle dewa jabe?'],
        ];
    }

    #[DataProvider('stillAboutGoods')]
    public function test_refund_and_exchange_are_still_found(string $text): void
    {
        $this->placeOrder();
        $asked = count($this->gemini->requests());

        $this->says2($text);

        // The shop of this test has no refund text, so a person answers.
        $this->assertCount($asked, $this->gemini->requests());
        $this->assertSame('human', $this->chatRow()->handling_mode);
    }

    public function test_without_a_quote_or_a_pending_order_it_is_a_question_about_exchange(): void
    {
        $this->says2('bodlate chai');

        $this->assertSame('human', $this->chatRow()->handling_mode);
    }

    public function test_after_approval_it_is_a_question_about_exchange(): void
    {
        $this->approveByMember($this->placeOrder())->assertOk();

        $this->says2('বদলাতে চাই');

        $this->assertSame('human', $this->chatRow()->handling_mode);
    }
}
