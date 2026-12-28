<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\HandoffEpisode;
use App\Domain\Tenancy\Models\ShopPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppProcess;
use Tests\Support\HoldsLocks;
use Tests\Support\RequestProcess;
use Tests\Support\RunsServer;

/** The time limit of a chat is over at the moment something else happens to it. See HoldsLocks. */
class SameMomentHandoffTest extends MessagingTestCase
{
    use HoldsLocks, RunsServer;

    private const APOLOGY = 'Sorry for the wait. Our team has your message and will reply as soon as possible.';

    /** @return array<string, array{bool, list<string>}> */
    public static function whoComesFirst(): array
    {
        return ['the person is first' => [true, ['sent', 'sent']], 'the scheduler is first' => [false, ['sent', 'skipped', 'sent']]];
    }

    /** @param  list<string>  $states */
    #[DataProvider('whoComesFirst')]
    public function test_no_apology_follows_the_reply_of_a_person(bool $personFirst, array $states): void
    {
        $chat = $this->timeIsOver();
        $starts = ['person' => fn (): RequestProcess => new RequestProcess($this->a['user'], [
            ['POST', '/merchant/tenant/switch', ['tenant_id' => $this->a['tenant']->id]],
            ['POST', "/merchant/shops/{$this->a['shop']->id}/inbox/conversations/{$chat->id}/replies", ['body' => 'Here I am.']],
        ]), 'scheduler' => $this->sweeps(...)];

        $answers = $this->whileHolding('conversations', ['id' => $chat->id], $personFirst ? $starts : array_reverse($starts));
        $this->assertSame([201, 0], [$answers['person']['status'], $answers['scheduler']['status']], (string) json_encode($answers));
        $this->workerRuns();
        $this->timePassesAndTheSchedulerWorks();

        $this->assertSame([self::REPLY, 'Here I am.'], $this->meta->texts());
        $this->assertSame($states, $this->states());
        $this->assertSame('human', $chat->fresh()->handling_mode);
    }

    public function test_two_schedulers_at_once_write_one_apology_and_send_it_once(): void
    {
        $this->timeIsOver();

        // Both have already read that the time is over.
        $this->whileHolding('handoff_episodes', ['id' => HandoffEpisode::query()->sole()->id], [$this->sweeps(...), $this->sweeps(...)]);
        $workers = [$this->worker(null), $this->worker(null)];
        array_map(static fn (AppProcess $worker): array => $worker->answer(), $workers);
        $this->timePassesAndTheSchedulerWorks();

        $this->assertSame([self::REPLY, self::APOLOGY], $this->meta->texts());
        $this->assertCount(1, $this->audit('handoff.apology_saved'));
    }

    private function sweeps(): AppProcess
    {
        return AppProcess::artisan(['messages:sweep'], self::SERVER);
    }

    private function timeIsOver(): Conversation
    {
        ShopPolicy::query()->create(['tenant_id' => $this->a['tenant']->id, 'shop_id' => $this->a['shop']->id, 'policy_version' => 1, 'handoff_timeout_minutes' => 15]);
        $this->messenger(self::says('ann', 'mid.1'))->assertOk();
        $this->setChat('human');
        $this->minutesPass(20);
        config()->set('queue.default', 'database');

        return Conversation::query()->sole();
    }
}
