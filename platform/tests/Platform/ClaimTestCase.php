<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Tenancy\Models\ShopPolicy;
use Illuminate\Testing\TestResponse;

/** A customer who ordered by chat from a shop that asks for 200 in advance, and what arrives about money. */
abstract class ClaimTestCase extends OrderedByChatTestCase
{
    protected const PICTURE = 'https://scontent.xx.fbcdn.net/v/t1/proof.png?oh=1';

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();

        ShopPolicy::query()->update(['advance_rule' => 'required', 'advance_amount' => '200.00']);
    }

    /** A message with no words: a picture, or a sticker. */
    protected function sendsPicture(string $url = self::PICTURE, array $payload = [], string $mid = ''): void
    {
        $this->travel(5)->seconds();
        $mid = $mid === '' ? 'mid.pic'.++$this->sent : $mid;
        $this->messenger(self::says('ann', $mid, '', ['attachments' => [['type' => 'image', 'payload' => ['url' => $url] + $payload]]]))->assertOk();
    }

    protected function claimRow(): OrderPaymentSubmission
    {
        return OrderPaymentSubmission::query()->sole();
    }

    protected function claimsUrl(string $path = ''): string
    {
        return "/merchant/shops/{$this->a['shop']->id}/claims{$path}";
    }

    protected function asOwner(): static
    {
        return $this->signIn($this->a['user'], $this->a['tenant']->id);
    }

    protected function asStaff(): static
    {
        return $this->signIn($this->member($this->a['tenant']->id, 'staff'.++$this->sent, 'staff')->user, $this->a['tenant']->id);
    }

    protected function verifyClaim(Order $order, OrderPaymentSubmission $claim, string $amount): TestResponse
    {
        return $this->asOwner()->postJson(
            "/merchant/shops/{$this->a['shop']->id}/orders/{$order->id}/payments/{$claim->id}/verify", ['verified_amount' => $amount],
        );
    }
}
