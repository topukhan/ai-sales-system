<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\Models\ToolCallRecord;
use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Orders\Models\OrderQuote;
use PHPUnit\Framework\Attributes\DataProvider;

/** A yes counts only for the newest quote, as the customer got it, with the facts of today. */
class OldQuoteTest extends ChatOrderTestCase
{
    public function test_a_yes_written_before_the_quote_was_sent_gets_the_quote_again(): void
    {
        $this->asksForQuote();
        $sent = $this->lastSent();

        $this->says2('yes', [[['acceptQuote']]], atMs: now()->subMinute()->getTimestampMs());

        $this->assertSame(0, $this->ordered());
        $this->assertSame([$sent, $sent], $this->meta->texts());
        $this->assertNotEmpty($this->lastButtons());
    }

    public function test_an_accept_without_a_word_of_the_customer_after_the_quote_orders_nothing(): void
    {
        $this->says2('I want to order', [[$this->item(), ...$this->details()], [['quoteOrder']], [['acceptQuote']]]);

        $this->assertSame(0, $this->ordered());
        $this->assertCount(1, $this->meta->texts());
        $this->assertStringStartsWith('Your order:', $this->lastSent());
    }

    /** @return array<string, array{string}> */
    public static function notSent(): array
    {
        return ['skipped' => ['skipped'], 'failed' => ['failed_permanent'], 'unknown' => ['unknown']];
    }

    #[DataProvider('notSent')]
    public function test_a_quote_that_was_not_sent_cannot_be_accepted_by_words(string $state): void
    {
        $this->asksForQuote();
        $this->lastDeliveryBecomes($state);

        $this->says2('yes', [[['acceptQuote']]]);

        $this->assertSame(0, $this->ordered());
        $this->assertStringStartsWith('Your order:', $this->lastSent());
        $this->assertSame(1, OrderQuote::query()->count());

        // The quote that came again can be accepted.
        $this->says2('yes', [[['acceptQuote']]]);
        $this->assertSame(1, $this->ordered());
    }

    public function test_after_a_change_the_yes_is_for_the_new_quote_only(): void
    {
        $this->asksForQuote();
        $old = OrderQuote::query()->sole();

        $this->says2('make it 2 pieces', [[$this->item(quantity: 2)], [['acceptQuote']]]);

        $this->assertSame(0, $this->ordered());
        $this->assertStringContainsString('2 x 850 BDT = 1700 BDT', $this->lastSent());
        $this->assertSame('replaced', $old->fresh()->result);

        $this->press('confirm', (int) $old->id);
        $this->assertSame(0, $this->ordered());
        $this->assertStringContainsString('2 x 850 BDT', $this->lastSent());
        $this->assertNotEmpty($this->lastButtons());
    }

    /** @return array<string, array{string}> */
    public static function ways(): array
    {
        return ['typed' => ['typed'], 'pressed' => ['pressed']];
    }

    #[DataProvider('ways')]
    public function test_a_changed_price_sends_a_new_quote_instead(string $way): void
    {
        $this->asksForQuote();
        $old = OrderQuote::query()->sole();
        $this->a['product']->update(['price' => '900.00']);
        $asked = Message::query()->where('role', 'customer')->count();

        $way === 'typed' ? $this->says2('yes', [[['acceptQuote']]]) : $this->press('confirm', (int) $old->id);

        $this->assertSame($asked + 1, Message::query()->where('role', 'customer')->count());
        $this->assertSame(0, $this->ordered());
        $this->assertStringStartsWith('Something has changed.', $this->lastSent());
        $this->assertStringContainsString('970 BDT', $this->lastSent());
        $this->assertCount(2, $this->meta->texts());
        $this->assertNotEmpty($this->lastButtons());
    }

    public function test_a_changed_delivery_charge_sends_a_new_quote_instead(): void
    {
        $this->asksForQuote();
        $old = OrderQuote::query()->sole();
        DeliveryZone::query()->sole()->update(['charge' => '80.00']);

        $this->says2('yes', [[['acceptQuote']]]);

        $this->assertSame(0, $this->ordered());
        $this->assertSame('outdated', $old->fresh()->result);
        $this->assertStringStartsWith('Something has changed.', $this->lastSent());
        $this->assertStringContainsString('940 BDT', $this->lastSent());
        $this->assertCount(2, $this->meta->texts());
        $this->assertNotEmpty($this->lastButtons());
    }

    /** Nothing can be offered for an item that sold out, so no new quote follows. */
    public function test_an_item_that_sold_out_after_the_quote_is_not_ordered(): void
    {
        $this->asksForQuote();
        AvailabilityRecord::query()->where('product_id', $this->a['product']->id)->update(['status' => 'out_of_stock']);

        $this->says2('yes', [[['acceptQuote']]], 'Sorry, it is sold out now.');

        $this->assertSame(0, $this->ordered());
        $this->assertSame('outdated', OrderQuote::query()->sole()->result);
        $this->assertSame('cannot_be_ordered', ToolCallRecord::query()->where('tool', 'acceptQuote')->sole()->code);
        $this->assertSame('Sorry, it is sold out now.', $this->lastSent());
        $this->assertCount(2, $this->meta->texts());
    }
}
