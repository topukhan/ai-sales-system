<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Orders\Models\Order;
use App\Domain\Tenancy\Models\ShopPolicy;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeGemini;

/** Money reported before the order exists, or before anyone knows which order it is for. */
class EarlyPaymentTest extends ClaimTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['https://scontent.xx.fbcdn.net/*' => Http::response('', 404)]);
    }

    /** @return array<string, array{bool}> */
    public static function how(): array
    {
        return ['words' => [false], 'a picture' => [true]];
    }

    #[DataProvider('how')]
    public function test_money_reported_before_the_confirmation_belongs_to_the_order(bool $isPicture): void
    {
        $this->asksForQuote();
        $this->gemini->plan(FakeGemini::reply('Noted.'));

        $isPicture ? $this->sendsPicture() : $this->says2('I have paid');
        $this->assertNull($this->claimRow()->order_id);
        $this->press('confirm', $this->newestQuote()->id);

        $order = Order::query()->sole();
        $this->assertSame([$order->id, null], [$this->claimRow()->order_id, $this->claimRow()->flag]);
        $this->assertSame('proof_submitted', $order->payment_status);
    }

    public function test_a_picture_for_a_new_quote_is_not_put_on_a_cancelled_order(): void
    {
        $old = $this->placeOrder();
        $this->asOwner()->postJson("/merchant/shops/{$this->a['shop']->id}/orders/{$old->id}/cancel", ['version' => 1, 'cancellation_reason' => 'No cloth'])->assertOk();
        $this->says2('one more', [[$this->item()], [['quoteOrder']]]);
        $this->gemini->plan(FakeGemini::reply('Noted.'));

        $this->sendsPicture();
        $this->press('confirm', $this->newestQuote()->id);

        $this->assertSame(Order::query()->whereKeyNot($old->id)->value('id'), $this->claimRow()->order_id);
    }

    /** @return array<string, array{bool, bool}> Is the older order approved, and is it a picture? */
    public static function olderOrders(): array
    {
        return [
            'confirmed, a picture' => [true, true], 'confirmed, words' => [true, false],
            'pending, a picture' => [false, true], 'pending, words' => [false, false],
        ];
    }

    #[DataProvider('olderOrders')]
    public function test_money_for_a_new_quote_goes_to_the_new_order_and_not_to_an_older_one_that_awaits_nothing(bool $isApproved, bool $isPicture): void
    {
        ShopPolicy::query()->update(['advance_rule' => 'off', 'advance_amount' => null]);
        $old = $this->placeOrder();
        if ($isApproved) {
            $this->approveByMember($old)->assertOk();
        }
        ShopPolicy::query()->update(['advance_rule' => 'required', 'advance_amount' => '200.00']);
        $this->says2('one more', [[$this->item()], [['quoteOrder']]]);
        $this->gemini->plan(FakeGemini::reply('Noted.'));

        $isPicture ? $this->sendsPicture() : $this->says2('I have paid');
        $this->assertNull($this->claimRow()->order_id);
        $this->press('confirm', $this->newestQuote()->id);

        $new = Order::query()->whereKeyNot($old->id)->sole();
        $this->assertSame([$new->id, null], [$this->claimRow()->order_id, $this->claimRow()->flag]);
        $this->assertSame('proof_submitted', $new->payment_status);
        $this->assertNotSame('proof_submitted', $old->fresh()->payment_status);
    }

    #[DataProvider('how')]
    public function test_money_that_could_be_for_an_unpaid_order_or_for_a_new_quote_is_left_to_a_person(bool $isPicture): void
    {
        $this->placeOrder();
        $this->says2('one more', [[$this->item()], [['quoteOrder']]]);
        $this->gemini->plan(FakeGemini::reply('Noted.'));

        $isPicture ? $this->sendsPicture() : $this->says2('I have paid');
        $this->assertNull($this->claimRow()->order_id);
        $this->press('confirm', $this->newestQuote()->id);

        $this->assertSame(2, Order::query()->count());
        $this->assertNull($this->claimRow()->order_id);
    }

    public function test_money_that_nobody_could_place_before_the_quote_does_not_move_to_its_order(): void
    {
        ShopPolicy::query()->update(['advance_rule' => 'off', 'advance_amount' => null]);
        $this->placeOrder();
        $this->says2('one more', [[$this->item()], [['quoteOrder']]]);
        $this->press('confirm', $this->newestQuote()->id);
        $this->says2('I have paid');
        ShopPolicy::query()->update(['advance_rule' => 'required', 'advance_amount' => '200.00']);
        $this->says2('one more', [[$this->item()], [['quoteOrder']]]);

        $this->press('confirm', $this->newestQuote()->id);

        $this->assertSame(3, Order::query()->count());
        $this->assertNull($this->claimRow()->order_id);
    }

    public function test_a_claim_of_the_chat_without_an_order_stops_the_customer_from_cancelling(): void
    {
        $first = $this->placeOrder();
        $this->says2('one more', [[$this->item()], [['quoteOrder']]]);
        $this->press('confirm', $this->newestQuote()->id);
        $this->sendsPicture();
        $this->assertNull($this->claimRow()->order_id);

        $this->saysCancel($first);

        $this->assertSame(['pending', 'human', 'order_has_payment'], [
            $first->fresh()->status, $this->chatRow()->handling_mode, $this->chat()['conversation']['handoff_reason'],
        ]);
    }

    public function test_staff_cannot_bring_back_a_claim_that_was_removed(): void
    {
        $this->placeOrder();
        $this->says2('I have paid');
        $claim = $this->claimRow();
        $this->asOwner()->postJson($this->claimsUrl("/{$claim->id}/remove"), ['reason' => 'Not a payment'])->assertOk();

        $this->asStaff()->postJson($this->claimsUrl(), ['message_id' => $claim->message_id])->assertForbidden();
        $this->assertSame('removed', $claim->fresh()->status);

        $this->asOwner()->postJson($this->claimsUrl(), ['message_id' => $claim->message_id])->assertCreated()->assertJsonPath('status', 'submitted');
    }
}
