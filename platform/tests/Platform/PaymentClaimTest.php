<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeGemini;

/** The server finds a claim of a payment when the message arrives. A claim is never a payment. */
class PaymentClaimTest extends ClaimTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['https://scontent.xx.fbcdn.net/*' => Http::response('', 404)]);
    }

    /** @return array<string, array{string}> */
    public static function saysPaid(): array
    {
        return ['Bangla' => ['আমি বিকাশে টাকা পাঠিয়েছি'], 'Banglish' => ['taka pathaisi bkash e'], 'English' => ['I have paid']];
    }

    #[DataProvider('saysPaid')]
    public function test_words_about_a_payment_make_one_claim_on_the_open_order(string $words): void
    {
        $order = $this->placeOrder();

        $this->says2($words);

        $claim = $this->claimRow();
        $this->assertSame([$order->id, 'submitted', null, null], [$claim->order_id, $claim->status, $claim->flag, $claim->image_state]);
        $this->assertSame(['pending', 'proof_submitted', '0.00'], [
            $order->fresh()->status, $order->fresh()->payment_status, (string) $order->fresh()->advance_paid,
        ]);
        $this->assertSame(1, preg_match('/payment|পেমেন্ট/iu', $this->lastSent()));
        // The same webhook again.
        $this->messenger(self::says('ann', (string) Message::query()->whereKey($claim->message_id)->value('channel_message_id'), $words))->assertOk();
        $this->assertSame(1, OrderPaymentSubmission::query()->count());
    }

    public function test_a_picture_while_money_is_awaited_is_a_claim_and_gets_the_text_about_payments(): void
    {
        $order = $this->placeOrder();
        $count = count($this->meta->texts());
        $this->gemini->plan(FakeGemini::reply('A lovely picture.'));

        $this->sendsPicture();

        $this->assertSame([$order->id, 'unavailable'], [$this->claimRow()->order_id, $this->claimRow()->image_state]);
        $this->assertSame(['The shop will check your payment itself and tell you.'], array_slice($this->meta->texts(), $count));
        $this->assertSame('0.00', (string) $order->fresh()->advance_paid);
    }

    public function test_the_claim_is_saved_while_the_ai_is_down_and_with_a_person(): void
    {
        $order = $this->placeOrder();
        $this->travel(5)->seconds();
        $this->gemini->plan(FakeGemini::status(500));
        $this->messenger(self::says('ann', 'mid.down', 'I have paid'))->assertOk();
        $this->assertSame($order->id, $this->claimRow()->order_id);

        $this->chatRow()->update(['handling_mode' => 'human']);
        $count = count($this->meta->texts());
        $this->sendsPicture();

        $this->assertSame(2, OrderPaymentSubmission::query()->where('order_id', $order->id)->count());
        $this->assertCount($count, $this->meta->texts());
    }

    public function test_a_picture_is_no_claim_when_nothing_waits_for_money_and_a_sticker_never_is(): void
    {
        $this->sendsPicture();
        $order = $this->placeOrder();
        $this->sendsPicture(payload: ['sticker_id' => 369239263222822]);
        $this->verifyAll($order);
        $this->sendsPicture();

        $this->assertSame(1, OrderPaymentSubmission::query()->count());
    }

    private function verifyAll(Order $order): void
    {
        $this->says2('I have paid');
        $this->verifyClaim($order, $this->claimRow(), '200')->assertOk();
    }

    public function test_with_several_open_orders_the_claim_waits_for_a_person(): void
    {
        $first = $this->placeOrder();
        $this->says2('one more', [[$this->item()], [['quoteOrder']]]);
        $this->press('confirm', $this->newestQuote()->id);
        $second = Order::query()->whereKeyNot($first->id)->sole();

        $this->sendsPicture();

        $claim = $this->claimRow();
        $this->assertSame([null, $this->chatRow()->id], [$claim->order_id, $claim->conversation_id]);
        $this->asStaff()->getJson($this->claimsUrl())->assertOk()->assertJsonPath('data.0.order_id', null);
        $this->postJson($this->claimsUrl("/{$claim->id}/order"), ['order_id' => $second->id])->assertOk()->assertJsonPath('order_id', $second->id);
        $this->postJson($this->claimsUrl("/{$claim->id}/order"), ['order_id' => $second->id])->assertOk();
        $this->postJson($this->claimsUrl("/{$claim->id}/order"), ['order_id' => $first->id])->assertUnprocessable();
        $this->assertSame('proof_submitted', $second->fresh()->payment_status);
    }

    public function test_an_order_of_another_shop_cannot_be_chosen(): void
    {
        $this->placeOrder();
        $this->says2('I have paid');
        $claim = $this->claimRow();
        $claim->update(['order_id' => null]);
        $other = $this->seedTenantFixture('other');

        $this->asOwner()->postJson($this->claimsUrl("/{$claim->id}/order"), ['order_id' => $other['order']->id])->assertNotFound();
        $this->assertNull($claim->fresh()->order_id);
    }

    public function test_a_claim_on_a_cancelled_order_is_flagged_and_can_be_verified(): void
    {
        $order = $this->placeOrder();
        $this->asOwner()->postJson("/merchant/shops/{$this->a['shop']->id}/orders/{$order->id}/cancel", ['version' => 1, 'cancellation_reason' => 'No cloth'])->assertOk();
        $cancelled = $order->fresh()->only(['status', 'version', 'cancellation_reason']);

        $this->says2('I have paid');

        $claim = $this->claimRow();
        $this->assertSame([$order->id, 'order_cancelled'], [$claim->order_id, $claim->flag]);
        $count = count($this->meta->texts());
        $this->verifyClaim($order, $claim, '500')->assertOk()->assertJsonPath('advance_paid', '500.00')->assertJsonPath('status', 'cancelled');
        $this->assertSame($cancelled, $order->fresh()->only(['status', 'version', 'cancellation_reason']));
        $this->assertCount($count, $this->meta->texts());
    }

    public function test_a_claim_after_approval_is_flagged_and_a_reference_used_twice_is_a_warning(): void
    {
        $order = $this->placeOrder();
        $this->approveByMember($order)->assertOk();
        $this->says2('I have paid');
        $this->assertSame(['after_approval', 'confirmed'], [$this->claimRow()->flag, $order->fresh()->status]);

        $url = "/merchant/shops/{$this->a['shop']->id}/orders/{$order->id}";
        $this->asOwner()->postJson("{$url}/payments", ['method' => 'bkash', 'reference' => 'AB 12-cd34'])->assertCreated()->assertJsonPath('flag', 'after_approval');
        $this->getJson($url)->assertJsonPath('warnings', []);
        $this->postJson("{$url}/payments", ['method' => 'bkash', 'reference' => 'ab12CD34'])->assertCreated();
        $this->getJson($url)->assertJsonPath('warnings.0.code', 'reference_used_twice');
        $this->getJson($this->claimsUrl())->assertJsonPath('data.0.warnings.0.code', 'reference_used_twice');
    }

    public function test_a_person_marks_a_message_and_removes_a_wrong_claim(): void
    {
        $order = $this->placeOrder();
        $this->says2('see this');
        $message = (int) Message::query()->where('role', 'customer')->latest('id')->value('id');

        $claim = (int) $this->asStaff()->postJson($this->claimsUrl(), ['message_id' => $message])->assertCreated()->json('id');
        $this->postJson($this->claimsUrl(), ['message_id' => $message])->assertCreated()->assertJsonPath('id', $claim);
        $this->assertSame('proof_submitted', $order->fresh()->payment_status);
        $this->getJson("/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$this->chatRow()->id}")->assertOk()
            ->assertJsonFragment(['claim' => ['id' => $claim, 'order_id' => $order->id, 'status' => 'submitted', 'picture' => null]]);

        // Taking a claim away decides about money: Owner and Admin only.
        $this->postJson($this->claimsUrl("/{$claim}/remove"), ['reason' => 'Not a payment'])->assertForbidden();
        $this->asOwner()->postJson($this->claimsUrl("/{$claim}/remove"), [])->assertUnprocessable();
        $this->postJson($this->claimsUrl("/{$claim}/remove"), ['reason' => 'Not a payment'])->assertOk()->assertJsonPath('status', 'removed');
        $this->assertSame(['awaiting_payment', '0.00'], [$order->fresh()->payment_status, (string) $order->fresh()->advance_paid]);
        $this->verifyClaim($order, OrderPaymentSubmission::query()->findOrFail($claim), '100')->assertUnprocessable();
        // Marked again, it is the same claim.
        $this->asOwner()->postJson($this->claimsUrl(), ['message_id' => $message])->assertCreated()->assertJsonPath('id', $claim)->assertJsonPath('status', 'submitted');
    }

    public function test_the_tool_adds_only_a_reference_the_customer_wrote(): void
    {
        $this->placeOrder();

        $this->says2('I have paid, trx 9A8B7C6D5E', [[['submitPaymentProof', ['reference' => 'ZZZZ999999']]], [['submitPaymentProof', ['reference' => '9a8b7c6d5e']]]]);

        $this->assertSame('9A8B7C6D5E', $this->claimRow()->reference_key);
        $this->assertSame('9a8b7c6d5e', $this->claimRow()->reference);
    }

    public function test_the_tool_makes_no_claim_of_its_own(): void
    {
        $this->placeOrder();

        $this->says2('my trx is 9A8B7C6D5E', [[['submitPaymentProof', ['reference' => '9A8B7C6D5E']]]]);

        $this->assertSame(0, OrderPaymentSubmission::query()->count());
    }
}
