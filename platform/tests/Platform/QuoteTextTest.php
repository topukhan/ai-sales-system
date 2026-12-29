<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Catalog\Models\AvailabilityRecord;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\DeliveryZone;
use App\Domain\Tenancy\Models\ShopPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\OrdersByAPerson;

/** The quote as the customer reads it, sent by a person. */
class QuoteTextTest extends ShopSetupTestCase
{
    use OrdersByAPerson;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stockProduct();
        $this->takeOver();
        $this->a['product']->update(['name' => 'White Panjabi M', 'price' => '600.00']);
    }

    public function test_every_line_is_written_by_the_server(): void
    {
        // The order of the fixture would make this the second one of the chat.
        $this->a['order']->delete();
        $this->policy(['cod_fee' => '10.00']);
        $zone = $this->zone('Inside Dhaka', '60.00');
        $this->customerWrites('I want two');
        $this->draft([
            'items' => [['product_id' => $this->a['product']->id, 'quantity' => 2]], 'delivery_zone_id' => $zone,
            'customer_name' => 'Ann', 'phone' => '01711000009', 'delivery_address' => 'House 5, Dhaka',
        ])->assertOk();

        $this->assertSame(implode("\n", [
            'Your order:',
            'White Panjabi M: 2 x 600 BDT = 1200 BDT',
            'Products: 1200 BDT',
            'Delivery (Inside Dhaka): 60 BDT',
            'Cash-on-delivery fee: 10 BDT',
            'Total: 1270 BDT',
            'Ann, 01711000009, House 5, Dhaka',
            'If everything is right, press "Confirm" or write "yes". To change something, write what.',
        ]), $this->sentQuote());
    }

    public function test_an_advance_brings_the_accounts_and_a_second_order_says_so(): void
    {
        $this->policy([
            'cod_fee' => '0.00', 'advance_rule' => 'required', 'advance_amount' => '200.00', 'payment_note' => 'Write your name.',
            'payment_accounts' => [
                ['method' => 'bkash', 'type' => 'send_money', 'number' => '01711000001'],
                ['method' => 'rocket', 'type' => 'cash_out', 'number' => '017110000018'],
            ],
        ]);
        $this->customerWrites('আমি অর্ডার করব');
        $this->draft()->assertOk();

        $text = $this->sentQuote();
        $this->assertStringContainsString("এটি একটি আলাদা নতুন অর্ডার। অর্ডার #{$this->a['order']->id} আগের মতোই থাকবে।", $text);
        $this->assertStringContainsString("আমাদের টিম 200 টাকা অগ্রিম চায়।\nপেমেন্ট করার নিয়ম: বিকাশ (Send Money): 01711000001\nরকেট (Cash Out): 017110000018\nWrite your name.\n", $text);
    }

    public function test_an_asked_advance_prepayment_and_no_account(): void
    {
        $this->a['order']->delete();
        $this->policy(['cod_fee' => '0.00', 'advance_rule' => 'ask', 'advance_amount' => '100.00']);
        $this->customerWrites('Amar order lagbe');
        $this->draft();
        $this->assertStringContainsString("Chaile 100 taka advance dite paren.\nKivabe payment korben, amader team apnake janabe.\n", $this->sentQuote());

        $this->draft(['payment_method' => 'prepaid']);
        $text = $this->sentQuote();
        $this->assertStringContainsString("Delivery er age puro taka dite hobe.\n", $text);
        $this->assertStringNotContainsString('Cash on delivery fee', $text);
        $this->assertStringNotContainsString('alada', $text);
    }

    /** @return array<string, array{string}> */
    public static function languages(): array
    {
        return ['Bangla' => ['অর্ডার করব'], 'Banglish' => ['order korbo'], 'English' => ['I want this']];
    }

    #[DataProvider('languages')]
    public function test_the_longest_quote_fits_into_one_message(string $customerText): void
    {
        $account = ['method' => 'rocket', 'type' => 'send_money', 'number' => '017110000018'];
        $this->policy([
            'cod_fee' => '1000000.00', 'advance_rule' => 'required', 'advance_amount' => '1000000.00',
            'payment_accounts' => array_fill(0, 10, $account), 'payment_note' => str_repeat('ন', 300),
        ]);
        $items = [];
        foreach (range(1, 10) as $n) {
            $product = $this->postJson("{$this->shop}/products", ['name' => str_repeat('প', 189)."{$n}", 'price' => '999999'])->assertCreated()->json('id');
            $items[] = ['product_id' => $product, 'quantity' => 1000];
        }
        $this->customerWrites($customerText);
        $this->draft([
            'items' => $items, 'delivery_zone_id' => $this->zone(str_repeat('z', 128), '1000000.00'),
            'customer_name' => str_repeat('a', 191), 'delivery_address' => str_repeat('ঢ', 1000),
        ])->assertOk();

        $text = $this->sentQuote();
        $this->assertLessThan(2000, mb_strlen($text));
        $this->assertSame(10, substr_count($text, ' x '));
        $this->assertSame(10, substr_count($text, '017110000018'));
        $this->assertStringContainsString(str_repeat('ন', 300), $text);
    }

    /** @param  array<string, mixed>  $values */
    private function policy(array $values): void
    {
        ShopPolicy::query()->create($values + [
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'policy_version' => 1, 'cod_enabled' => true,
        ]);
    }

    private function zone(string $name, string $charge): int
    {
        return (int) DeliveryZone::query()->create([
            'tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'name' => $name, 'charge' => $charge,
        ])->id;
    }

    private function customerWrites(string $text): void
    {
        $chat = $this->a['conversation'];
        Message::query()->create([
            ...$chat->only(['tenant_id', 'shop_id', 'channel_id']), 'conversation_id' => $chat->id, 'role' => 'customer', 'body' => $text,
        ]);
        $chat->update(['last_customer_message_at' => now()]);
        AvailabilityRecord::query()->where('tenant_id', $this->a['tenant']->id)->update(['status' => 'in_stock']);
    }

    private function sentQuote(): string
    {
        $this->quote(true)->assertCreated()->assertJsonPath('not_sent', null);

        return (string) Message::query()->where('metadata->kind', 'order_quote')->latest('id')->firstOrFail()->body;
    }
}
