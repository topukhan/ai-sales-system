<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppProcess;

/** A worker that dies around the saving of an order leaves one order and one "received", or none yet. */
class OrderProcessDeathTest extends ChatOrderTestCase
{
    /** @return array<string, array{string, int}> Where the worker dies, and how many orders exist then. */
    public static function points(): array
    {
        return ['before the commit' => ['order written', 0], 'right after the commit' => ['order saved', 1]];
    }

    #[DataProvider('points')]
    public function test_the_order_and_its_message_are_saved_together_and_once(string $point, int $saved): void
    {
        $this->asksForQuote();
        $quote = OrderQuote::query()->sole();
        config()->set('queue.default', 'database');
        // The workers below run by the real clock.
        $this->travelBack();
        $this->messenger(self::says('ann', 'mid.press', 'Confirm', ['quick_reply' => ['payload' => "quote:{$quote->id}:confirm"]]))->assertOk();
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();

        $worker = AppProcess::artisan(['queue:work', 'database', '--once', '--sleep=0'], [
            'AUTO_REPLY' => 'ai', 'AUTO_REPLY_QUIET_SECONDS' => '0', 'QUEUE_CONNECTION' => 'database', 'GEMINI_TEST_URL' => $this->gemini->url,
        ], $point);
        $this->assertTrue($worker->wasKilled());

        $this->assertSame($saved, Order::query()->where('quote_id', $quote->id)->count());
        $this->timePasses();
        $this->work();
        $this->timePasses();
        $this->work();

        $order = Order::query()->where('quote_id', $quote->id)->sole();
        $this->assertCount(2, $this->meta->texts());
        $this->assertStringContainsString("#{$order->id}.", $this->lastSent());
    }
}
