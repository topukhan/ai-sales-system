<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Orders\Models\Order;
use Illuminate\Support\Facades\DB;
use Tests\Support\RunsServer;

/** An order nobody decides about stays as it is, and the list says how old it is. */
class PendingOrderAgeTest extends ApprovalTestCase
{
    use RunsServer;

    public function test_weeks_later_after_the_scheduler_the_order_still_waits_and_comes_first(): void
    {
        $old = $this->order();
        $approved = $this->order();
        $this->approve($approved)->assertOk();
        DB::table('orders')->where('id', $old->id)->update(['created_at' => now()->subDays(21), 'updated_at' => now()->subDays(21)]);
        $before = Order::query()->findOrFail($old->id)->getAttributes();
        $sent = count($this->meta->texts());

        $this->minutesPass(21 * 24 * 60);
        $this->schedulerRuns();
        $this->workerRuns();

        $this->assertSame($before, Order::query()->findOrFail($old->id)->getAttributes());
        $this->assertCount($sent, $this->meta->texts());

        $this->signIn($this->a['user'], $this->a['tenant']->id);
        $list = $this->getJson("/merchant/shops/{$this->a['shop']->id}/orders")->assertOk()->json('data');
        $this->assertSame([$old->id, $approved->id], array_column($list, 'id'));
        $this->assertSame('pending', strtolower($list[0]['status']));
        $this->assertSame(21, (int) now()->parse($list[0]['created_at'])->diffInDays(now()));
    }
}
