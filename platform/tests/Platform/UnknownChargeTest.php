<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\Order;
use App\Domain\Tenancy\Models\ShopPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\OrdersByAPerson;

/** A charge nobody set is told as not set, in the quote and on the order, never as 0. The person's way. */
class UnknownChargeTest extends ShopSetupTestCase
{
    use OrdersByAPerson;

    /** @return array<string, array{?array<string, mixed>, string, string, string}> Settings, message, delivery and total line. */
    public static function cases(): array
    {
        $fee = ['cod_enabled' => true, 'cod_fee' => '10.00'];

        return [
            'Bangla, no area' => [$fee, 'অর্ডার করব', 'ডেলিভারি: এখনো ঠিক হয়নি, আমাদের টিম আপনাকে জানাবে', 'মোট: এখনো ঠিক হয়নি, আমাদের টিম আপনাকে জানাবে'],
            'Banglish, no area' => [$fee, 'order korbo', 'Delivery: ekhono thik hoyni, amader team apnake janabe', 'Mot: ekhono thik hoyni, amader team apnake janabe'],
            'English, no area' => [$fee, 'I want this', 'Delivery: not set yet, our team will tell you', 'Total: not set yet, our team will tell you'],
            'no payment settings' => [null, 'I want this', 'Cash-on-delivery fee: not set yet, our team will tell you', 'Total: not set yet, our team will tell you'],
        ];
    }

    /** @param  ?array<string, mixed>  $settings */
    #[DataProvider('cases')]
    public function test_the_quote_and_the_order_say_not_set(?array $settings, string $message, string $charge, string $total): void
    {
        $this->stockProduct();
        $this->takeOver();
        if ($settings !== null) {
            ShopPolicy::query()->create($settings + ['tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'policy_version' => 1]);
        }
        $chat = $this->a['conversation'];
        Message::query()->create([
            ...$chat->only(['tenant_id', 'shop_id', 'channel_id']), 'conversation_id' => $chat->id, 'role' => 'customer', 'body' => $message,
        ]);
        $chat->update(['last_customer_message_at' => now()]);
        $this->draft()->assertOk();

        $quote = $this->quote(true)->assertCreated()->assertJsonPath('facts.grand_total', null)->json('id');
        $text = (string) Message::query()->where('metadata->kind', 'order_quote')->firstOrFail()->body;
        $this->assertStringContainsString("\n{$charge}\n", $text);
        $this->assertStringContainsString("\n{$total}\n", $text);
        $this->assertDoesNotMatchRegularExpression('/(?<![\d.])0(\.00)? ?(BDT|taka|টাকা)/u', $text);

        $id = $this->orderQuote((int) $quote)->assertCreated()->assertJsonPath('grand_total', null)->assertJsonPath('due_amount', null)->json('id');
        $this->assertNull(Order::query()->findOrFail($id)->delivery_charge);
    }
}
