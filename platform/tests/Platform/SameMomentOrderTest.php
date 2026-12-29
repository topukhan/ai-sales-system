<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\HoldsLocks;
use Tests\Support\OrdersByAPerson;
use Tests\Support\RequestProcess;

/** The order of a quote and another change at the same moment, each in its own process and database connection. */
class SameMomentOrderTest extends ShopSetupTestCase
{
    use HoldsLocks;
    use OrdersByAPerson;

    private int $quoteId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stockProduct();
        $this->takeOver();
        $this->draft()->assertOk();
        $this->quoteId = (int) $this->quote()->assertCreated()->json('id');
    }

    /** @return array<string, array{bool}> */
    public static function whoComesFirst(): array
    {
        return ['the price change is first' => [true], 'the yes is first' => [false]];
    }

    #[DataProvider('whoComesFirst')]
    public function test_a_yes_and_a_price_change_never_mix(bool $priceFirst): void
    {
        $price = fn () => $this->send('PATCH', "{$this->shop}/products/{$this->a['product']->id}", ['price' => '999']);
        $order = fn () => $this->ordering();

        // Each holds its lock on the shop while it waits for the row held here, so the other one comes second.
        $answers = $priceFirst
            ? $this->whileHolding('products', ['id' => $this->a['product']->id], ['price' => $price, 'order' => $order])
            : $this->whileHolding('conversations', ['id' => $this->a['conversation']->id], ['order' => $order, 'price' => $price]);

        $this->assertSame([200, $priceFirst ? 422 : 201], [$answers['price']['status'], $answers['order']['status']], json_encode($answers));
        $body = json_decode($answers['order']['body'], true);
        if ($priceFirst) {
            $this->assertSame(0, Order::query()->where('quote_id', $this->quoteId)->count());
            $this->assertSame('999.00', $body['quote']['facts']['subtotal']);
            $this->assertSame('outdated', OrderQuote::query()->findOrFail($this->quoteId)->result);
        } else {
            $this->assertSame('850.00', $body['subtotal']);
        }
    }

    public function test_two_yes_at_once_make_one_order(): void
    {
        $order = fn () => $this->ordering();

        $answers = $this->whileHolding('conversations', ['id' => $this->a['conversation']->id], [$order, $order]);

        $this->assertSame([201, 201], array_column($answers, 'status'), json_encode($answers));
        $this->assertSame(json_decode($answers[0]['body'], true)['id'], json_decode($answers[1]['body'], true)['id']);
        $this->assertSame(1, Order::query()->where('quote_id', $this->quoteId)->count());
    }

    private function ordering(): RequestProcess
    {
        return $this->send('POST', $this->chatUrl().'/orders', ['quote_id' => $this->quoteId, 'customer_yes' => 'by phone']);
    }

    /** @param  array<string, mixed>  $data */
    private function send(string $method, string $uri, array $data): RequestProcess
    {
        return new RequestProcess($this->a['user'], [['POST', '/merchant/tenant/switch', ['tenant_id' => $this->a['tenant']->id]], [$method, $uri, $data]]);
    }
}
