<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Orders\Models\Order;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeGemini;

/** With the order tools present, the model still cannot say that an order exists. */
class FalseOrderClaimTest extends ChatOrderTestCase
{
    /** @return array<string, array{string, string}> */
    public static function claims(): array
    {
        return [
            'Bangla' => ['অর্ডার করব', 'আপনার অর্ডার নেওয়া হয়েছে।'],
            'Banglish' => ['order korbo', 'Apnar order confirm kora hoyeche.'],
            'English' => ['I want to order', 'Your order has been placed.'],
            'a cancellation, Bangla' => ['অর্ডার করব', 'আপনার অর্ডার বাতিল করা হয়েছে।'],
            'a cancellation, Banglish' => ['order korbo', 'Apnar order cancel kora hoyeche.'],
            'a cancellation, English' => ['I want to order', 'Your order has been cancelled.'],
        ];
    }

    #[DataProvider('claims')]
    public function test_a_claim_of_an_order_is_not_sent(string $wish, string $claim): void
    {
        $this->travel(5)->seconds();
        $this->gemini->plan(FakeGemini::calls($this->item()), FakeGemini::reply($claim), FakeGemini::reply($claim));

        $this->messenger(self::says('ann', 'mid.1', $wish))->assertOk();

        $this->assertNotContains($claim, $this->meta->texts());
        $this->assertStringNotContainsString($claim, implode("\n", $this->meta->texts()));
        $this->assertSame(0, Order::query()->where('conversation_id', '!=', 0)->count());
        $this->assertSame('order_claim', $this->audit('ai.output_rejected_guard')[0]['reason']);
    }
}
