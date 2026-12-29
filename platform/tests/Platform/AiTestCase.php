<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Catalog\Models\Product;
use Tests\Support\FakeGemini;

/** The shop of MessagingTestCase with its own Gemini key, its own products and the AI answering. */
abstract class AiTestCase extends MessagingTestCase
{
    protected const KEY = 'fake-ai-key-0000000001';

    protected FakeGemini $gemini;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gemini = $this->fakeGemini();
        config()->set('messaging.auto_reply', 'ai');
        $this->a['source']->update(['authority_mode' => 'internal']);
        $this->stock($this->a['product']);
        $this->saveKey();
    }

    /** The key of the shop of this test. */
    protected function saveKey(string $key = self::KEY, string $provider = 'gemini'): void
    {
        $this->giveAiKey($this->a['tenant']->id, $this->a['shop']->id, $key, $provider);
    }

    protected function stock(Product $product, string $status = 'in_stock'): void
    {
        AvailabilityRecord::query()->create([
            'tenant_id' => $product->tenant_id, 'shop_id' => $product->shop_id, 'product_id' => $product->id,
            'source_type' => 'status', 'status' => $status,
        ]);
    }

    /** @param  array<string, mixed>  $values */
    protected function product(string $name, string $price = '100', array $values = []): Product
    {
        $product = Product::query()->create($values + [
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'name' => $name, 'price' => $price,
        ]);
        $this->stock($product);

        return $product;
    }

    protected function customerSays(string $text, int $number = 1): void
    {
        $this->messenger(self::says('ann', "mid.{$number}", $text))->assertOk();
    }
}
