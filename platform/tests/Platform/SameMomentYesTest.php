<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppProcess;
use Tests\Support\FakeGemini;
use Tests\Support\HoldsLocks;
use Tests\Support\RequestProcess;

/** A yes to the AI at the moment of another yes or of a takeover, each in its own process and database connection. */
class SameMomentYesTest extends ChatOrderTestCase
{
    use HoldsLocks;

    private int $conversationId;

    private OrderQuote $quote;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asksForQuote();
        $this->quote = OrderQuote::query()->sole();
        $this->conversationId = (int) Conversation::query()->sole()->id;

        // The customer writes yes; its webhook job runs, and the turn waits in the queue for a worker.
        config()->set('queue.default', 'database');
        $this->travelBack();
        $this->gemini->plan(FakeGemini::calls(['acceptQuote']), FakeGemini::calls(['acceptQuote']), FakeGemini::reply(self::FILLER), FakeGemini::reply(self::FILLER));
        DB::table('message_deliveries')->update(['sent_at_ms' => now()->subMinute()->getTimestampMs()]);
        $this->messenger(self::says('ann', 'mid.yes', 'yes'))->assertOk();
        $this->saveTheMessage();
    }

    public function test_two_turns_for_one_yes_make_one_order(): void
    {
        // Both wait for the shop, which an acceptance reads before it locks the chat.
        $answers = $this->whileHolding('shops', ['id' => $this->a['shop']->id], [
            fn (): AppProcess => $this->worker(),
            function (): AppProcess {
                // The claim of the first one has ended, as if it took too long, and the scheduler takes the turn up.
                $this->elsewhere()->table('conversations')->where('id', $this->conversationId)
                    ->update(['turn_claimed_until' => now()->subMinute(), 'turn_next_check_at' => now()->subMinute()]);

                return AppProcess::artisan(['messages:sweep'], ['QUEUE_CONNECTION' => 'sync'] + $this->environment());
            },
        ]);

        $this->assertSame([0, 0], array_column($answers, 'status'), json_encode($answers));
        $this->assertOneOrder();
    }

    public function test_a_button_and_a_typed_yes_make_one_order(): void
    {
        $answers = $this->whileHolding('shops', ['id' => $this->a['shop']->id], [
            fn (): AppProcess => $this->worker(),
            function (): AppProcess {
                $press = self::says('ann', 'mid.press', 'Confirm', ['quick_reply' => ['payload' => "quote:{$this->quote->id}:confirm"]]);
                AppProcess::webhook(self::page($this->page, $press), ['QUEUE_CONNECTION' => 'database'])->answer();
                AppProcess::artisan(['queue:work', 'database', '--once', '--sleep=0'], $this->environment())->answer();
                $this->elsewhere()->table('conversations')->where('id', $this->conversationId)->update(['turn_claimed_until' => now()->subMinute()]);

                return $this->worker();
            },
        ]);

        $this->assertSame([0, 0], array_column($answers, 'status'), json_encode($answers));
        $this->assertOneOrder();
    }

    /** @return array<string, array{bool}> */
    public static function whoComesFirst(): array
    {
        return ['the yes is first' => [true], 'the takeover is first' => [false]];
    }

    #[DataProvider('whoComesFirst')]
    public function test_a_yes_at_the_moment_of_a_takeover(bool $isYesFirst): void
    {
        $yes = fn (): AppProcess => $this->worker();
        $takeover = fn (): RequestProcess => new RequestProcess($this->a['user'], [
            ['POST', '/merchant/tenant/switch', ['tenant_id' => $this->a['tenant']->id]],
            ['PATCH', "/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$this->conversationId}/status", ['status' => 'human']],
        ], environment: ['AUTO_REPLY' => 'ai']);

        if ($isYesFirst) {
            // The yes holds the chat and waits at the draft it clears; the takeover waits for the chat.
            $this->whileHolding('order_drafts', ['conversation_id' => $this->conversationId], [$yes, $takeover]);
        } else {
            DB::beginTransaction();
            DB::table('shops')->where('id', $this->a['shop']->id)->lockForUpdate()->sole();
            $this->processes[] = $waiting = $yes();
            $this->waitUntilBlocked(1, $waiting);
            $this->assertSame(200, $takeover()->answer()['status']);
            DB::commit();
            $waiting->answer();
        }
        $this->work();

        $this->assertSame($isYesFirst ? 1 : 0, Order::query()->where('quote_id', $this->quote->id)->count());
        $this->assertCount($isYesFirst ? 2 : 1, $this->meta->texts(), 'Order received is sent also after the takeover.');
        $this->assertSame('human', $this->summary()[0]);
    }

    private function assertOneOrder(): void
    {
        $this->work();

        $this->assertSame(1, Order::query()->where('quote_id', $this->quote->id)->count());
        $this->assertCount(2, $this->meta->texts());
        $this->assertStringStartsWith('Your order has been taken', $this->lastSent());
    }

    /** A connection of its own, outside the transaction that holds the row. */
    private function elsewhere(): Connection
    {
        config()->set('database.connections.elsewhere', config('database.connections.mysql'));

        return DB::connection('elsewhere');
    }

    private function saveTheMessage(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();
    }

    private function worker(): AppProcess
    {
        return AppProcess::artisan(['queue:work', 'database', '--once', '--sleep=0'], $this->environment());
    }

    /** @return array<string, string> */
    private function environment(): array
    {
        return ['AUTO_REPLY' => 'ai', 'AUTO_REPLY_QUIET_SECONDS' => '0', 'QUEUE_CONNECTION' => 'database', 'GEMINI_TEST_URL' => $this->gemini->url];
    }
}
