<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\MerchantQuestion;
use App\Domain\Orders\Models\Order;
use PHPUnit\Framework\Attributes\DataProvider;

/** A question about an order gets the server's words about its state, never the model's. */
class OrderStatusTest extends OrderedByChatTestCase
{
    /** @return array<string, array{string, string, string, string, string}> Wish, question, pending, approved, cancelled. */
    public static function languages(): array
    {
        return [
            'Bangla' => ['আমি অর্ডার করতে চাই', 'আমার অর্ডারের কি অবস্থা', 'অর্ডার #:order আমাদের টিম এখনো নিশ্চিত করেনি।',
                'আমাদের টিম আপনার অর্ডার #:order নিশ্চিত করেছে।', 'আপনার অর্ডার #:order বাতিল হয়েছে।'],
            'Banglish' => ['Ami order korte chai', 'amar order er ki obostha', 'Order #:order amader team ekhono confirm koreni.',
                'Amader team apnar order #:order confirm koreche.', 'Apnar order #:order cancel hoyeche.'],
            'English' => ['I want to order this please', 'where is my order', 'Our team has not confirmed order #:order yet.',
                'Our team has confirmed your order #:order.', 'Your order #:order has been cancelled.'],
        ];
    }

    #[DataProvider('languages')]
    public function test_each_state_is_told_in_the_customers_language(string $wish, string $ask, string $pending, string $approved, string $cancelled): void
    {
        $order = $this->placeOrder($wish);
        $number = static fn (string $text): string => str_replace(':order', (string) $order->id, $text);

        $this->says2($ask, reply: 'It comes tomorrow.', topic: 'order_status');

        $this->assertSame($number($pending), $this->lastSent());
        $this->assertSame(0, MerchantQuestion::query()->count());

        $this->approveByMember($order)->assertOk();
        $this->says2($ask, reply: 'It comes tomorrow.', topic: 'order_status');
        $this->assertStringStartsWith($number($approved), $this->lastSent());
        // When it comes, the team has to say.
        $this->assertSame($ask, MerchantQuestion::query()->sole()->question);

        $this->signIn($this->a['user'], $this->a['tenant']->id)->postJson(
            "/merchant/shops/{$this->a['shop']->id}/orders/{$order->id}/cancel", ['version' => 2, 'cancellation_reason' => 'No stock'],
        )->assertOk();
        $this->says2($ask, reply: 'It comes tomorrow.', topic: 'order_status');
        $this->assertStringStartsWith($number($cancelled), $this->lastSent());
        $this->assertStringNotContainsString('No stock', implode(' ', $this->meta->texts()));
        $this->assertSame('ai', $this->chatRow()->handling_mode);
    }

    public function test_without_an_order_only_the_question_goes_to_the_team(): void
    {
        $this->says2('where is my order', reply: 'It comes tomorrow.', topic: 'order_status');

        $this->assertSame(['I have passed your question to the shop. The shop will answer you.'], $this->meta->texts());
        $this->assertSame('where is my order', MerchantQuestion::query()->sole()->question);
        $this->assertSame('ai', $this->chatRow()->handling_mode);
    }

    public function test_the_order_still_open_is_told_before_a_newer_cancelled_one(): void
    {
        $first = $this->placeOrder();
        $this->says2('one more', [[$this->item()], [['quoteOrder']]]);
        $this->press('confirm', $this->newestQuote()->id);
        $second = Order::query()->whereKeyNot($first->id)->sole();
        $this->saysCancel($second);
        $this->pressCancel($second);

        $this->says2('where is my order', reply: 'x', topic: 'order_status');

        $this->assertSame("Our team has not confirmed order #{$first->id} yet.", $this->lastSent());
    }
}
