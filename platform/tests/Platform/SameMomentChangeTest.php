<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Orders\Models\Order;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppProcess;
use Tests\Support\FakeGemini;
use Tests\Support\HoldsLocks;
use Tests\Support\RequestProcess;

/**
 * A member approves an order at the moment the customer cancels it or accepts a change of it, each in its own process
 * and database connection. One of the two wins, and the customer gets one message about that.
 */
class SameMomentChangeTest extends OrderedByChatTestCase
{
    use HoldsLocks;

    private Order $order;

    private int $before;

    /** @return array<string, array{string, bool, bool}> What the customer does, whether by button, who comes first. */
    public static function rows(): array
    {
        $rows = [];
        foreach (['cancel', 'change'] as $does) {
            foreach (['button' => true, 'typed' => false] as $how => $isPressed) {
                $rows["{$does}, {$how}, approval first"] = [$does, $isPressed, true];
                $rows["{$does}, {$how}, customer first"] = [$does, $isPressed, false];
            }
        }

        return $rows;
    }

    #[DataProvider('rows')]
    public function test_one_wins_and_the_customer_gets_one_message(string $does, bool $isPressed, bool $isApprovalFirst): void
    {
        $this->order = $this->placeOrder();
        $does === 'cancel' ? $this->saysCancel($this->order) : $this->changesTo($this->order, 2);
        $customer = $this->customerAnswers($does, $isPressed);
        $approval = fn (): RequestProcess => new RequestProcess($this->a['user'], [
            ['POST', '/merchant/tenant/switch', ['tenant_id' => $this->a['tenant']->id]],
            ['POST', "/merchant/shops/{$this->a['shop']->id}/orders/{$this->order->id}/confirm", ['version' => 1]],
        ], environment: $this->environment());

        $answers = $this->whileHolding('orders', ['id' => $this->order->id], $isApprovalFirst ? [$approval, $customer] : [$customer, $approval]);
        $this->work();

        $approved = $answers[$isApprovalFirst ? 0 : 1];
        $this->assertSame($isApprovalFirst ? 200 : 422, $approved['status'], json_encode($answers));
        $isApprovalFirst ? $this->assertApprovalWon() : $this->assertCustomerWon($does, $approved['body']);
    }

    private function assertApprovalWon(): void
    {
        $this->assertSame(['confirmed'], Order::query()->pluck('status')->all());
        $this->assertOneMessage('Our team has confirmed your order');
        $this->assertSame(['human', 'order_already_handled'], [$this->chatRow()->handling_mode, $this->chat()['conversation']['handoff_reason']]);
        $this->assertSame(1, AuditLog::query()->where('event', 'order.confirmed')->count());
        $this->assertSame(0, AuditLog::query()->where('event', 'order.cancelled')->count());
    }

    private function assertCustomerWon(string $does, string $body): void
    {
        $said = $does === 'cancel' ? 'cancelled this order' : 'changed this order';
        $this->assertMatchesRegularExpression("/^The customer {$said} at \\d\\d:\\d\\d.*It was not approved\\.\$/", json_decode($body, true)['error']);
        $this->assertSame($does === 'cancel' ? ['cancelled'] : ['cancelled', 'pending'], Order::query()->orderBy('id')->pluck('status')->all());
        $this->assertOneMessage($does === 'cancel' ? 'has been cancelled' : 'has been taken');
        $this->assertSame(1, AuditLog::query()->where('event', 'order.cancelled')->count());
        $this->assertSame(1, AuditLog::query()->where('event', 'order.transition_rejected')->count());
        $this->assertSame(0, AuditLog::query()->where('event', 'order.confirmed')->count());
    }

    private function assertOneMessage(string $part): void
    {
        $texts = array_slice($this->meta->texts(), $this->before);

        $this->assertCount(1, $texts, json_encode($texts));
        $this->assertStringContainsString($part, $texts[0]);
    }

    /** The customer answers; the webhook job runs, and the turn waits in the queue for a worker. */
    private function customerAnswers(string $does, bool $isPressed): \Closure
    {
        config()->set('queue.default', 'database');
        $this->travelBack();
        DB::table('message_deliveries')->update(['sent_at_ms' => now()->subMinute()->getTimestampMs()]);
        $this->before = count($this->meta->texts());
        $tool = $does === 'cancel' ? ['cancelPendingOrder', ['order_id' => $this->order->id]] : ['acceptQuote'];
        $this->gemini->plan(FakeGemini::calls($tool), FakeGemini::reply(self::FILLER));
        $payload = $does === 'cancel' ? "order:{$this->order->id}:cancel" : "quote:{$this->newestQuote()->id}:confirm";
        $this->messenger(self::says('ann', 'mid.answer', 'yes', $isPressed ? ['quick_reply' => ['payload' => $payload]] : []))->assertOk();
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();

        return fn (): AppProcess => AppProcess::artisan(['queue:work', 'database', '--once', '--sleep=0'], $this->environment());
    }

    /** @return array<string, string> */
    private function environment(): array
    {
        return ['AUTO_REPLY' => 'ai', 'AUTO_REPLY_QUIET_SECONDS' => '0', 'QUEUE_CONNECTION' => 'database', 'GEMINI_TEST_URL' => $this->gemini->url];
    }
}
